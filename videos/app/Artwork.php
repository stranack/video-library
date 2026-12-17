<?php
declare(strict_types=1);

/**
 * Cover art from TVmaze and TMDB, for titles whose Dropbox folder has no
 * picture of its own. A poster.jpg (or folder.jpg, cover.jpg...) in Dropbox
 * always wins; this only fills the gaps.
 *
 *  - TV shows try TVmaze first (no key needed), then TMDB.
 *  - Films and documentaries try TMDB (needs 'tmdb_token' in config.php).
 *  - Every choice is kept in data/art.json. A choice made by hand on art.php
 *    is "pinned" and never replaced by an automatic lookup.
 *
 * TVmaze: https://www.tvmaze.com/api  (CC BY-SA; credit with a link back)
 * TMDB:   https://developer.themoviedb.org/docs  (free for non-commercial
 *         use; credit TMDB with the notice in TMDB_NOTICE)
 */

const ART_FILE_NAME = 'art.json';
const TMDB_NOTICE = 'This product uses the TMDB API but is not endorsed or certified by TMDB.';
const ART_IMAGE_HOSTS = ['image.tmdb.org', 'static.tvmaze.com'];
const ART_RETRY_DAYS = 14; // look again for titles nothing was found for

function art_file(): string
{
    return DATA_DIR . '/' . ART_FILE_NAME;
}

/** The saved picture for a title's looked-up art (kept apart from Dropbox posters). */
function art_image_file(string $tid): string
{
    return POSTER_DIR . '/art-' . preg_replace('/[^a-f0-9]/', '', $tid) . '.jpg';
}

/** data/art.json, read once per request. */
function art_entries(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = read_json(art_file());
    }
    return $cache;
}

function save_art_entries(array $entries): void
{
    write_json(art_file(), $entries);
    art_entries(true);
}

function art_hosts(): array
{
    $h = (array) cfg('_art_hosts', []);
    return [
        'tvmaze' => rtrim((string) ($h['tvmaze'] ?? 'https://api.tvmaze.com'), '/'),
        'tmdb'   => rtrim((string) ($h['tmdb'] ?? 'https://api.themoviedb.org/3'), '/'),
        'tmdb_img' => rtrim((string) ($h['tmdb_img'] ?? 'https://image.tmdb.org/t/p'), '/'),
    ];
}

function tmdb_enabled(): bool
{
    return trim((string) cfg('tmdb_token', '')) !== '';
}

function http_get(string $url, array $headers = [], int $timeout = 20): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP curl extension is not available on this server.');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT      => 'VideoLibrary/1.0 (private family site)',
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("Network error contacting $url: $err");
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, (string) $body];
}

/** A search request; null when the service says "nothing", an exception when it can't be reached. */
function art_get_json(string $url, array $headers = []): ?array
{
    for ($try = 0; $try < 3; $try++) {
        [$status, $body] = http_get($url, $headers);
        if ($status === 429) {
            // Both services ask clients to back off and retry when rate limited.
            sleep(2 + $try * 3);
            continue;
        }
        if ($status === 404) {
            return null;
        }
        if ($status === 401) {
            throw new RuntimeException('TMDB refused the key in config.php (tmdb_token). Check that it is the API Read Access Token or the API key.');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("TVmaze/TMDB lookup failed with HTTP $status.");
        }
        $data = json_decode($body, true);
        return is_array($data) ? $data : null;
    }
    throw new RuntimeException('TVmaze/TMDB lookups are being rate limited; it will try again next sync.');
}

function tmdb_request(string $path, array $params): ?array
{
    $token = trim((string) cfg('tmdb_token', ''));
    $headers = [];
    // TMDB accepts either the long "API Read Access Token" as a Bearer header
    // or the short "API key" as ?api_key=. Accept whichever is pasted.
    if (strlen($token) > 40) {
        $headers[] = 'Authorization: Bearer ' . $token;
    } else {
        $params['api_key'] = $token;
    }
    return art_get_json(art_hosts()['tmdb'] . $path . '?' . http_build_query($params), $headers);
}

/**
 * Candidate pictures for a name, best first.
 * @param string $kind 'tv', 'movie', or 'any'
 * @return list<array{source:string, ext_id:string, name:string, year:?int, img:string, thumb:string, link:string, kind:string}>
 */
function art_search(string $query, ?int $year, string $kind): array
{
    $out = [];
    foreach (art_stages($kind) as $stage) {
        $out = array_merge($out, art_search_stage($stage, $query, $year));
    }
    return $out;
}

/** Where to look, in order: TV shows try TVmaze first, everything else TMDB films first. */
function art_stages(string $kind): array
{
    $stages = $kind === 'tv' ? ['tvmaze', 'tmdb-tv', 'tmdb-movie'] : ['tmdb-movie', 'tmdb-tv', 'tvmaze'];
    return array_values(array_filter($stages, fn($s) => $s === 'tvmaze' || tmdb_enabled()));
}

function art_search_stage(string $stage, string $query, ?int $year): array
{
    $query = trim($query);
    if ($query === '') {
        return [];
    }
    return $stage === 'tvmaze' ? tvmaze_search($query) : tmdb_search($stage === 'tmdb-tv' ? 'tv' : 'movie', $query, $year);
}

function tvmaze_search(string $query): array
{
    $data = art_get_json(art_hosts()['tvmaze'] . '/search/shows?' . http_build_query(['q' => $query]));
    $out = [];
    foreach ((array) $data as $row) {
        $show = $row['show'] ?? null;
        if (!is_array($show) || empty($show['image']['original']) && empty($show['image']['medium'])) {
            continue;
        }
        $premiered = (string) ($show['premiered'] ?? '');
        $out[] = [
            'source' => 'tvmaze',
            'kind'   => 'tv',
            'ext_id' => (string) ($show['id'] ?? ''),
            'name'   => (string) ($show['name'] ?? ''),
            'year'   => preg_match('/^(\d{4})/', $premiered, $m) ? (int) $m[1] : null,
            'img'    => (string) ($show['image']['original'] ?? $show['image']['medium']),
            'thumb'  => (string) ($show['image']['medium'] ?? $show['image']['original']),
            'link'   => (string) ($show['url'] ?? ''),
        ];
    }
    return $out;
}

function tmdb_search(string $type, string $query, ?int $year): array
{
    $params = ['query' => $query, 'include_adult' => 'false', 'language' => 'en-US'];
    $rows = [];
    if ($year) {
        $data = tmdb_request("/search/$type", $params + [$type === 'tv' ? 'first_air_date_year' : 'year' => $year]);
        $rows = (array) ($data['results'] ?? []);
    }
    if (!$rows) {
        $data = tmdb_request("/search/$type", $params);
        $rows = (array) ($data['results'] ?? []);
    }
    $img = art_hosts()['tmdb_img'];
    $out = [];
    foreach ($rows as $r) {
        if (!is_array($r) || empty($r['poster_path']) || empty($r['id'])) {
            continue;
        }
        $date = (string) ($type === 'tv' ? ($r['first_air_date'] ?? '') : ($r['release_date'] ?? ''));
        $out[] = [
            'source' => 'tmdb',
            'kind'   => $type,
            'ext_id' => (string) $r['id'],
            'name'   => (string) ($type === 'tv' ? ($r['name'] ?? '') : ($r['title'] ?? '')),
            'year'   => preg_match('/^(\d{4})/', $date, $m) ? (int) $m[1] : null,
            'img'    => $img . '/w780' . $r['poster_path'],
            'thumb'  => $img . '/w185' . $r['poster_path'],
            'link'   => 'https://www.themoviedb.org/' . $type . '/' . (int) $r['id'],
        ];
    }
    return $out;
}

/** Lower case, no accents, punctuation or leading "the", "&" as "and". */
function art_norm(string $s): string
{
    $s = mb_strtolower($s);
    if (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
        if ($t !== false) {
            $s = $t;
        }
    }
    $s = str_replace('&', ' and ', $s);
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
    $s = preg_replace('/^(the|a|an) /', '', trim((string) $s));
    return trim((string) $s);
}

/**
 * The candidate that clearly matches the title, or null. Wrong art is worse
 * than none, so only close name matches count, and the year must agree when
 * both sides have one.
 */
function art_best_match(array $candidates, string $name, ?int $year): ?array
{
    $want = art_norm($name);
    if ($want === '') {
        return null;
    }
    $best = null;
    $bestScore = 0.0;
    foreach ($candidates as $i => $c) {
        $got = art_norm($c['name']);
        if ($got === '') {
            continue;
        }
        if ($got === $want) {
            $score = 100.0;
        } else {
            similar_text($want, $got, $pct);
            $score = $pct;
            // "Cosmos" vs "Cosmos: A Personal Voyage": one name starting the other.
            if (str_starts_with($got, $want . ' ') || str_starts_with($want, $got . ' ')) {
                $score = max($score, 85.0);
            }
        }
        if ($year !== null && $c['year'] !== null) {
            if (abs($year - $c['year']) <= 1) {
                $score += 10;
            } else {
                $score -= 40;
            }
        }
        $score -= $i * 0.5; // the services' own ranking breaks ties
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $c;
        }
    }
    return $bestScore >= 80 ? $best : null;
}

/**
 * A title's videos as records ($t['videos'] holds only their ids). Sync passes
 * the freshly built catalogue in, since library.json may have just changed.
 */
function title_videos(array $t, ?array $libData = null): array
{
    static $data = null;
    if ($libData !== null) {
        $data = $libData;
        return [];
    }
    if ($data === null) {
        $lib = Library::open();
        $data = $lib ? $lib->data : ['videos' => []];
    }
    return array_values(array_filter(array_map(fn($id) => $data['videos'][$id] ?? null, (array) $t['videos'])));
}

/** 'tv' when the title looks like a series, otherwise 'movie'. */
function art_kind(array $t): string
{
    if ($t['section'] === 'tv') {
        return 'tv';
    }
    $videos = title_videos($t);
    foreach ($videos as $v) {
        if (($v['season'] ?? null) !== null || ($v['episode'] ?? null) !== null) {
            return 'tv';
        }
    }
    return count($videos) > 2 ? 'tv' : 'movie';
}

/** The text searched for a title: its name without a trailing "(Disc 1)" or similar. */
function art_query(array $t): string
{
    $name = (string) ($t['orig_name'] ?? $t['name']); // the name from Dropbox, not a chosen one
    $q = preg_replace('/\s*[\[(][^\])]*[\])]\s*$/u', '', $name);
    return trim((string) $q) !== '' ? trim((string) $q) : $name;
}

/**
 * A title takes its match's name, whether matched automatically or picked by
 * hand on the review page (the Dropbox folder keeps its own name). Applied when the catalogue is
 * opened, so search, sorting and the Roku all see the chosen name.
 */
function apply_chosen_names(array $d): array
{
    $changed = false;
    foreach (art_entries() as $tid => $e) {
        if (($e['status'] ?? '') !== 'found' || trim((string) ($e['name'] ?? '')) === '' || !isset($d['titles'][$tid])) {
            continue;
        }
        $t = &$d['titles'][$tid];
        $t['orig_name'] = $t['name'];
        $t['name'] = trim((string) $e['name']);
        $t['sort'] = natural_key($t['name']);
        if (!empty($e['year'])) {
            $t['year'] = (int) $e['year'];
        }
        unset($t);
        $changed = true;
    }
    if ($changed) {
        foreach ($d['sections'] as $key => $sec) {
            usort($d['sections'][$key]['titles'], fn($a, $b) => strnatcasecmp($d['titles'][$a]['sort'], $d['titles'][$b]['sort']));
        }
    }
    return $d;
}

/** Download a chosen picture and save it for the title. */
function art_save_image(string $tid, string $url): bool
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $allowed = ART_IMAGE_HOSTS;
    foreach ((array) cfg('_art_hosts', []) as $u) {
        $allowed[] = strtolower((string) parse_url((string) $u, PHP_URL_HOST));
    }
    if (!in_array($host, $allowed, true)) {
        return false;
    }
    [$status, $bytes] = http_get($url, ['Accept: image/*'], 30);
    if ($status !== 200 || $bytes === '') {
        return false;
    }
    $jpeg = resize_poster($bytes);
    return $jpeg !== null && write_atomic(art_image_file($tid), $jpeg);
}

/** Record a choice (automatic or by hand), fetch its picture, then its description and genres. */
function art_apply(array $t, array $choice, bool $pinned, string $query): bool
{
    $tid = $t['id'];
    if (!art_save_image($tid, (string) $choice['img'])) {
        return false;
    }
    $entries = art_entries(true);
    $entries[$tid] = [
        'status' => 'found',
        'source' => $choice['source'],
        'kind'   => $choice['kind'],
        'ext_id' => $choice['ext_id'],
        'name'   => $choice['name'],
        'year'   => $choice['year'],
        'img'    => $choice['img'],
        'link'   => $choice['link'],
        'query'  => $query,
        'pinned' => $pinned,
        'at'     => date('c'),
    ];
    save_art_entries($entries);
    try {
        art_refresh_details($t);
    } catch (Throwable $e) {
        // The picture is in; the details are tried again next sync.
        log_line('Details for ' . $t['name'] . ' not fetched yet: ' . $e->getMessage());
    }
    return true;
}

function art_clear(string $tid, string $status, string $query, bool $pinned): void
{
    @unlink(art_image_file($tid));
    @unlink(meta_file($tid));
    $entries = art_entries(true);
    $entries[$tid] = ['status' => $status, 'query' => $query, 'pinned' => $pinned, 'tmdb' => tmdb_enabled(), 'at' => date('c')];
    save_art_entries($entries);
}

/** Does this title need an automatic lookup now? */
function art_needs_lookup(array $t, ?array $entry): bool
{
    if ($entry === null) {
        return true;
    }
    // After a failed lookup, wait a day before trying that title again.
    if (!empty($entry['err_at']) && strtotime((string) $entry['err_at']) > time() - 86400) {
        return false;
    }
    $found = ($entry['status'] ?? '') === 'found';
    if ($found && ($entry['meta_v'] ?? 0) < META_VERSION) {
        return true; // matched before details existed (also when you picked it by hand)
    }
    if (!empty($entry['pinned'])) {
        return false;
    }
    if (($entry['query'] ?? '') !== art_query($t)) {
        return true; // renamed in Dropbox
    }
    if ($found) {
        return !is_file(art_image_file($t['id']));
    }
    // Nothing found before: try again if a TMDB key has been added since, or after a while.
    if (empty($entry['tmdb']) && tmdb_enabled()) {
        return true;
    }
    return strtotime((string) ($entry['at'] ?? '')) < time() - ART_RETRY_DAYS * 86400;
}

/**
 * Other names worth trying: "Ram Dass - Becoming Nobody" is also tried as
 * "Becoming Nobody" and "Ram Dass".
 */
function art_alt_queries(string $q): array
{
    $out = [$q];
    if (preg_match('/^(.+?)\s+[-–:]\s+(.+)$/u', $q, $m)) {
        $out[] = trim($m[2]);
        $out[] = trim($m[1]);
    }
    return array_values(array_unique(array_filter($out, fn($x) => mb_strlen($x) >= 2)));
}

/** One automatic lookup. Returns 'found' or 'none'; throws when a service can't be reached. */
function art_lookup_title(array $t): string
{
    $query = art_query($t);
    $year = $t['year'] ?? null;
    $e = art_entries()[$t['id']] ?? null;
    $keep = $e && ($e['status'] ?? '') === 'found' && is_file(art_image_file($t['id']))
        && (!empty($e['pinned']) || ($e['query'] ?? '') === $query);
    if ($keep) {
        art_refresh_details($t);
        return 'found';
    }
    foreach (art_alt_queries($query) as $q) {
        foreach (art_stages(art_kind($t)) as $stage) {
            $best = art_best_match(art_search_stage($stage, $q, $year), $q, $year);
            if ($best !== null) {
                if (art_apply($t, $best, false, $query)) {
                    return 'found';
                }
                break 2;
            }
        }
    }
    art_clear($t['id'], 'none', $query, false);
    return 'none';
}

/** Drop art for titles that have left the library. */
function art_prune(array $titleIds): void
{
    $entries = art_entries(true);
    $keep = array_flip($titleIds);
    $changed = false;
    foreach (array_keys($entries) as $tid) {
        if (!isset($keep[$tid])) {
            @unlink(art_image_file((string) $tid));
            @unlink(meta_file((string) $tid));
            unset($entries[$tid]);
            $changed = true;
        }
    }
    if ($changed) {
        save_art_entries($entries);
    }
}

/** For the title page: where the description and (maybe) the cover art came from. */
function art_credit(array $t): ?array
{
    $e = art_entries()[$t['id']] ?? null;
    if (!$e || ($e['status'] ?? '') !== 'found') {
        return null;
    }
    $artUsed = !(!empty($t['poster']) && is_file(poster_file($t['id']))) && is_file(art_image_file($t['id']));
    $hasText = ($e['summary'] ?? '') !== '' || !empty($e['genres']);
    if (!$artUsed && !$hasText) {
        return null;
    }
    return [
        'what'  => $artUsed && $hasText ? 'Description and cover art' : ($artUsed ? 'Cover art' : 'Description'),
        'label' => $e['source'] === 'tmdb' ? 'TMDB' : 'TVmaze',
        'link'  => (string) $e['link'],
    ];
}

// ---- Descriptions, genres and episode summaries ---------------------------------

const META_VERSION = 4; // bump to fetch every title's details again

function meta_file(string $tid): string
{
    return DATA_DIR . '/meta/' . preg_replace('/[^a-f0-9]/', '', $tid) . '.json';
}

/** HTML from TVmaze (or plain text from TMDB) as tidy plain text. */
function plain_text(?string $s): string
{
    $s = (string) $s;
    $s = preg_replace('~<\s*br\s*/?>~i', "\n", $s);
    $s = preg_replace('~</p>~i', "\n\n", (string) $s);
    $s = html_entity_decode(strip_tags((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_replace("/[ \t]+/", ' ', $s);
    $s = preg_replace("/\n\s*\n+/", "\n\n", (string) $s);
    return trim((string) $s);
}

/** Fetch the description, genres and episode list for a title's current match. */
function art_refresh_details(array $t): void
{
    $tid = $t['id'];
    $e = art_entries(true)[$tid] ?? null;
    if (!$e || ($e['status'] ?? '') !== 'found') {
        return;
    }
    $id = (int) $e['ext_id'];
    $summary = '';
    $genres = [];
    $episodes = [];
    $directors = [];
    $creators = [];
    $cast = [];
    $endYear = null;
    $running = false;
    if ($e['source'] === 'tvmaze') {
        // Cast comes in billing order; crew "Creator" entries are the show's creators.
        foreach (array_slice((array) art_get_json(art_hosts()['tvmaze'] . '/shows/' . $id . '/cast'), 0, 8) as $c) {
            if (!empty($c['person']['name'])) {
                $cast[] = ['name' => (string) $c['person']['name'], 'role' => (string) ($c['character']['name'] ?? '')];
            }
        }
        foreach ((array) art_get_json(art_hosts()['tvmaze'] . '/shows/' . $id . '/crew') as $c) {
            if (($c['type'] ?? '') === 'Creator' && !empty($c['person']['name'])) {
                $creators[] = (string) $c['person']['name'];
            }
        }
        $show = art_get_json(art_hosts()['tvmaze'] . '/shows/' . $id) ?? [];
        $endYear = preg_match('/^(\d{4})/', (string) ($show['ended'] ?? ''), $m) ? (int) $m[1] : null;
        $running = ($show['status'] ?? '') === 'Running';
        $summary = plain_text($show['summary'] ?? '');
        $genres = array_values(array_filter(array_map('strval', (array) ($show['genres'] ?? []))));
        foreach ((array) art_get_json(art_hosts()['tvmaze'] . '/shows/' . $id . '/episodes') as $ep) {
            if (is_array($ep) && isset($ep['season'], $ep['number'])) {
                $episodes[] = ['season' => (int) $ep['season'], 'number' => (int) $ep['number'], 'name' => (string) ($ep['name'] ?? ''), 'summary' => plain_text($ep['summary'] ?? '')];
            }
        }
    } elseif (tmdb_enabled()) {
        $type = $e['kind'] === 'tv' ? 'tv' : 'movie';
        $d = tmdb_request("/$type/$id", ['language' => 'en-US']) ?? [];
        if ($type === 'tv') {
            $running = !empty($d['in_production']);
            $endYear = !$running && preg_match('/^(\d{4})/', (string) ($d['last_air_date'] ?? ''), $m) ? (int) $m[1] : null;
        }
        $summary = plain_text($d['overview'] ?? '');
        foreach ((array) ($d['genres'] ?? []) as $g) {
            if (!empty($g['name'])) {
                $genres[] = (string) $g['name'];
            }
        }
        foreach ((array) ($d['created_by'] ?? []) as $c) {
            if (!empty($c['name'])) {
                $creators[] = (string) $c['name'];
            }
        }
        $credits = tmdb_request("/$type/$id/credits", ['language' => 'en-US']) ?? [];
        $castRows = array_values(array_filter((array) ($credits['cast'] ?? []), fn($c) => is_array($c) && !empty($c['name'])));
        usort($castRows, fn($a, $b) => ($a['order'] ?? 999) <=> ($b['order'] ?? 999));
        foreach (array_slice($castRows, 0, 8) as $c) {
            $cast[] = ['name' => (string) $c['name'], 'role' => (string) ($c['character'] ?? '')];
        }
        foreach ((array) ($credits['crew'] ?? []) as $c) {
            if (is_array($c) && ($c['job'] ?? '') === 'Director' && !empty($c['name'])) {
                $directors[] = (string) $c['name'];
            }
        }
        if ($type === 'tv') {
            // Only the seasons this title has, to keep the number of requests down.
            $seasons = array_unique(array_map(fn($v) => (int) ($v['season'] ?? 1), array_filter(title_videos($t), fn($v) => $v['episode'] !== null || $v['season'] !== null)));
            foreach (array_slice($seasons ?: [1], 0, 40) as $n) {
                $sd = tmdb_request("/tv/$id/season/$n", ['language' => 'en-US']);
                foreach ((array) ($sd['episodes'] ?? []) as $ep) {
                    if (is_array($ep) && isset($ep['episode_number'])) {
                        $episodes[] = ['season' => (int) ($ep['season_number'] ?? $n), 'number' => (int) $ep['episode_number'], 'name' => (string) ($ep['name'] ?? ''), 'summary' => plain_text($ep['overview'] ?? '')];
                    }
                }
            }
        }
    } else {
        return; // a TMDB match chosen earlier, but the key has been removed
    }
    if (!is_dir(DATA_DIR . '/meta')) {
        @mkdir(DATA_DIR . '/meta', 0755, true);
    }
    write_json(meta_file($tid), $episodes);
    $entries = art_entries(true);
    $entries[$tid]['summary'] = $summary;
    $entries[$tid]['genres'] = $genres;
    $entries[$tid]['directors'] = array_values(array_unique($directors));
    $entries[$tid]['creators'] = array_values(array_unique($creators));
    $entries[$tid]['cast'] = $cast;
    $entries[$tid]['end_year'] = $endYear;
    $entries[$tid]['running'] = $running;
    $entries[$tid]['meta_v'] = META_VERSION;
    unset($entries[$tid]['error'], $entries[$tid]['err_at']);
    save_art_entries($entries);
}

/** A title's description and genres, if it has a match. */
function title_info(array $t): array
{
    $e = art_entries()[$t['id']] ?? null;
    if (!$e || ($e['status'] ?? '') !== 'found') {
        return ['summary' => '', 'genres' => [], 'directors' => [], 'creators' => [], 'cast' => []];
    }
    return [
        'summary'   => (string) ($e['summary'] ?? ''),
        'genres'    => (array) ($e['genres'] ?? []),
        'directors' => (array) ($e['directors'] ?? []),
        'creators'  => (array) ($e['creators'] ?? []),
        'cast'      => (array) ($e['cast'] ?? []),
    ];
}

function is_generic_episode_name(string $name): bool
{
    return $name === '' || (bool) preg_match('/^(episode|part)\s+\d+(, part \d+)?$/i', $name);
}

/**
 * Official names and summaries for a title's videos, keyed by video id.
 * A video with a real name is matched by name (numbering often differs
 * between a DVD set and the TV listings); one called just "Episode 3" is
 * matched by season and number.
 */
function episode_info(array $t): array
{
    $file = meta_file($t['id']);
    if (!is_file($file)) {
        return [];
    }
    $eps = read_json($file);
    if (!$eps) {
        return [];
    }
    $seasons = array_unique(array_column($eps, 'season'));
    $out = [];
    foreach (title_videos($t) as $v) {
        $found = null;
        if (!is_generic_episode_name((string) $v['name'])) {
            $want = art_norm((string) $v['name']);
            $bestScore = 0.0;
            foreach ($eps as $ep) {
                $got = art_norm((string) $ep['name']);
                if ($got === '' || $want === '') {
                    continue;
                }
                if ($got === $want) {
                    $score = 100.0;
                } else {
                    similar_text($want, $got, $score);
                }
                if ($v['season'] !== null && $ep['season'] === $v['season']) {
                    $score += 5;
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $found = $ep;
                }
            }
            if ($bestScore < 85) {
                $found = null;
            }
        } elseif ($v['episode'] !== null) {
            $season = $v['season'] ?? (count($seasons) === 1 ? reset($seasons) : 1);
            foreach ($eps as $ep) {
                if ($ep['season'] === $season && $ep['number'] === $v['episode']) {
                    $found = $ep;
                    break;
                }
            }
        }
        if ($found) {
            $out[$v['id']] = ['name' => (string) $found['name'], 'summary' => (string) $found['summary']];
        }
    }
    return $out;
}

/** Remember that a title's lookup failed, so the next sync moves on to others. */
function art_note_error(string $tid, string $msg): void
{
    $entries = art_entries(true);
    $entries[$tid] = ($entries[$tid] ?? ['status' => 'pending', 'query' => '', 'pinned' => false]) + [];
    $entries[$tid]['error'] = mb_substr($msg, 0, 300);
    $entries[$tid]['err_at'] = date('c');
    save_art_entries($entries);
}

// ---- Hidden titles ------------------------------------------------------------------

/** Titles taken off the site by the owner: id => [name, section, at]. Dropbox is untouched. */
function hidden_titles(): array
{
    return read_json(DATA_DIR . '/hidden.json');
}

function set_title_hidden(array $t, bool $hide): void
{
    $h = hidden_titles();
    if ($hide) {
        $h[$t['id']] = ['name' => (string) $t['name'], 'section' => (string) $t['section'], 'at' => date('c')];
    } else {
        unset($h[$t['id']]);
    }
    write_json(DATA_DIR . '/hidden.json', $h);
}

/** Leave hidden titles (and their videos) out of the catalogue the site and the Roku see. */
function apply_hidden(array $d): array
{
    $h = hidden_titles();
    if (!$h) {
        return $d;
    }
    foreach (array_keys($h) as $tid) {
        if (!isset($d['titles'][$tid])) {
            continue;
        }
        foreach ($d['titles'][$tid]['videos'] as $vid) {
            unset($d['videos'][$vid]);
        }
        unset($d['titles'][$tid]);
    }
    foreach ($d['sections'] as $key => $sec) {
        $d['sections'][$key]['titles'] = array_values(array_filter($sec['titles'], fn($id) => !isset($h[$id])));
    }
    return $d;
}

/** "1980", "1980–1984" or "2005–present" for the title page; "" when unknown. */
function title_years(array $t): string
{
    $start = $t['year'] ?? null;
    if (!$start) {
        return '';
    }
    $e = art_entries()[$t['id']] ?? null;
    if ($e && ($e['status'] ?? '') === 'found' && ($e['kind'] ?? '') === 'tv') {
        if (!empty($e['running'])) {
            return $start . '–present';
        }
        if (!empty($e['end_year']) && (int) $e['end_year'] > (int) $start) {
            return $start . '–' . (int) $e['end_year'];
        }
    }
    return (string) $start;
}
