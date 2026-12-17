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
            throw new RuntimeException("Cover art lookup failed with HTTP $status.");
        }
        $data = json_decode($body, true);
        return is_array($data) ? $data : null;
    }
    throw new RuntimeException('Cover art lookup is being rate limited; it will try again next sync.');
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

/** 'tv' when the title looks like a series, otherwise 'movie'. */
function art_kind(array $t): string
{
    if ($t['section'] === 'tv') {
        return 'tv';
    }
    $videos = (array) ($t['videos'] ?? []);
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
    $q = preg_replace('/\s*[\[(][^\])]*[\])]\s*$/u', '', (string) $t['name']);
    return trim((string) $q) !== '' ? trim((string) $q) : (string) $t['name'];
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

/** Record a choice (automatic or by hand) and fetch its picture. */
function art_apply(string $tid, array $choice, bool $pinned, string $query): bool
{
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
    return true;
}

function art_clear(string $tid, string $status, string $query, bool $pinned): void
{
    @unlink(art_image_file($tid));
    $entries = art_entries(true);
    $entries[$tid] = ['status' => $status, 'query' => $query, 'pinned' => $pinned, 'tmdb' => tmdb_enabled(), 'at' => date('c')];
    save_art_entries($entries);
}

/** Does this title need an automatic lookup now? */
function art_needs_lookup(array $t, ?array $entry): bool
{
    if (!empty($t['poster'])) {
        return false; // Dropbox has a picture
    }
    if ($entry === null) {
        return true;
    }
    if (!empty($entry['pinned'])) {
        return false;
    }
    if (($entry['query'] ?? '') !== art_query($t)) {
        return true; // renamed in Dropbox
    }
    if (($entry['status'] ?? '') === 'found') {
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
    foreach (art_alt_queries($query) as $q) {
        foreach (art_stages(art_kind($t)) as $stage) {
            $best = art_best_match(art_search_stage($stage, $q, $year), $q, $year);
            if ($best !== null) {
                if (art_apply($t['id'], $best, false, $query)) {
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
            unset($entries[$tid]);
            $changed = true;
        }
    }
    if ($changed) {
        save_art_entries($entries);
    }
}

/** For the title page: where the cover art came from, when it's looked-up art in use. */
function art_credit(array $t): ?array
{
    if (!empty($t['poster']) && is_file(poster_file($t['id']))) {
        return null;
    }
    $e = art_entries()[$t['id']] ?? null;
    if (!$e || ($e['status'] ?? '') !== 'found' || !is_file(art_image_file($t['id']))) {
        return null;
    }
    return ['label' => $e['source'] === 'tmdb' ? 'TMDB' : 'TVmaze', 'link' => (string) $e['link']];
}
