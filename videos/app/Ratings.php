<?php
declare(strict_types=1);

/*
 * Rotten Tomatoes scores, from OMDb (omdbapi.com).
 *
 * OMDb looks a title up by its IMDb ID (?i=tt…&apikey=…) and returns a
 * "Ratings" list of {Source, Value}; the "Rotten Tomatoes" entry's Value is a
 * percentage such as "83%". Many TV shows and documentaries have none.
 * The IMDb ID comes from the title's TVmaze match (externals.imdb) or its
 * TMDB match (/movie/{id}/external_ids, /tv/{id}/external_ids: imdb_id).
 *
 * Free OMDb keys allow 1,000 requests a day, so lookups are capped per sync
 * and per day, and each result is kept for RT_REFRESH_DAYS.
 * OMDb's content is licensed CC BY-NC 4.0; the footer gives the credit.
 */

const RT_REFRESH_DAYS = 30;   // look a score up again after this long
const RT_PER_SYNC = 40;       // hourly cron: at most 960 a day, and the daily cap below stops it first
const RT_PER_DAY = 900;       // stay under the free key's 1,000 a day

function omdb_enabled(): bool
{
    return trim((string) cfg('omdb_key', '')) !== '' && cfg('cover_art_lookup', true);
}

function omdb_usage_file(): string
{
    return DATA_DIR . '/omdb_usage.json';
}

/** Requests made today (server time), and whether OMDb said the daily limit is reached. */
function omdb_usage(): array
{
    $u = read_json(omdb_usage_file());
    if (($u['date'] ?? '') !== date('Y-m-d')) {
        $u = ['date' => date('Y-m-d'), 'count' => 0, 'full' => false];
    }
    return $u + ['count' => 0, 'full' => false];
}

function omdb_count_request(bool $full = false): void
{
    $u = omdb_usage();
    $u['count']++;
    if ($full) {
        $u['full'] = true;
    }
    write_json(omdb_usage_file(), $u);
}

/** A title's Rotten Tomatoes score (0–100), or null. */
function title_rt_score(array $t): ?int
{
    $e = art_entries()[$t['id']] ?? null;
    if (!$e || ($e['status'] ?? '') !== 'found' || !isset($e['rt'])) {
        return null;
    }
    return (int) $e['rt'];
}

/**
 * The title's Rotten Tomatoes page: OMDb's tomatoURL when it gave one,
 * otherwise a Rotten Tomatoes search for the name.
 */
function title_rt_url(array $t): string
{
    $url = (string) (art_entries()[$t['id']]['rt_url'] ?? '');
    if ($url !== '') {
        return $url;
    }
    return 'https://www.rottentomatoes.com/search?search=' . rawurlencode((string) $t['name']);
}

/** Does this matched title need its score (re)checked? */
function rt_needs_lookup(?array $e): bool
{
    if (!$e || ($e['status'] ?? '') !== 'found') {
        return false;
    }
    if (!empty($e['rt_err_at']) && strtotime((string) $e['rt_err_at']) > time() - 86400) {
        return false;
    }
    if (isset($e['rt']) && !array_key_exists('rt_url', $e)) {
        return true; // scored before links were kept: ask once more for the page address
    }
    return empty($e['rt_at']) || strtotime((string) $e['rt_at']) < time() - RT_REFRESH_DAYS * 86400;
}

/** The IMDb ID of a title's TVmaze/TMDB match ('' when it has none). */
function art_imdb_id(array $e): string
{
    $id = (int) ($e['ext_id'] ?? 0);
    if ($e['source'] === 'tvmaze') {
        $show = art_get_json(art_hosts()['tvmaze'] . '/shows/' . $id) ?? [];
        $imdb = (string) ($show['externals']['imdb'] ?? '');
    } elseif (tmdb_enabled()) {
        $type = ($e['kind'] ?? '') === 'tv' ? 'tv' : 'movie';
        $ids = tmdb_request("/$type/$id/external_ids", []) ?? [];
        $imdb = (string) ($ids['imdb_id'] ?? '');
    } else {
        return '';
    }
    return preg_match('/^tt\d+$/', $imdb) ? $imdb : '';
}

/**
 * Ask OMDb for one IMDb ID's Rotten Tomatoes score.
 * tomatoes=true asks OMDb for its extra Rotten Tomatoes fields; of those only
 * tomatoURL is still filled in (OMDb-API issue #102), the score is in Ratings.
 * @return array{0:string, 1:?int, 2:string} ['ok', score|null, page url or ''], ['limit', null, ''] or ['key', null, '']
 */
function omdb_rt_lookup(string $imdbId): array
{
    $url = (string) (cfg('_art_hosts', [])['omdb'] ?? 'https://www.omdbapi.com/');
    $url .= '?' . http_build_query(['i' => $imdbId, 'tomatoes' => 'true', 'apikey' => trim((string) cfg('omdb_key', ''))]);
    [$status, $body] = http_get($url);
    $data = json_decode($body, true);
    if (!is_array($data)) {
        omdb_count_request();
        throw new RuntimeException("OMDb lookup failed with HTTP $status.");
    }
    if (($data['Response'] ?? '') === 'False') {
        $err = (string) ($data['Error'] ?? '');
        if (stripos($err, 'limit') !== false) {
            omdb_count_request(true);
            return ['limit', null, ''];
        }
        omdb_count_request();
        if (stripos($err, 'key') !== false) {
            return ['key', null, ''];
        }
        return ['ok', null, '']; // e.g. not found: no score
    }
    omdb_count_request();
    $page = trim((string) ($data['tomatoURL'] ?? ''));
    $page = preg_match('~^https?://(www\.)?rottentomatoes\.com/[^\s"<>]+$~i', $page) ? preg_replace('~^http://~i', 'https://', $page) : '';
    foreach ((array) ($data['Ratings'] ?? []) as $r) {
        if (is_array($r) && ($r['Source'] ?? '') === 'Rotten Tomatoes' && preg_match('/^(\d{1,3})%$/', trim((string) ($r['Value'] ?? '')), $m)) {
            return ['ok', min(100, (int) $m[1]), $page];
        }
    }
    return ['ok', null, $page];
}

/**
 * Fill in scores for some titles. Returns [checked, with a score, still to check, message or ''].
 */
function rt_update(array $titles, float $deadline): array
{
    $checked = $scored = 0;
    $note = '';
    $art = art_entries(true);
    $hidden = hidden_titles();
    $queue = array_values(array_filter($titles, fn($t) => !isset($hidden[$t['id']]) && rt_needs_lookup($art[$t['id']] ?? null)));
    // Titles never checked go first.
    usort($queue, fn($a, $b) => empty($art[$b['id']]['rt_at']) <=> empty($art[$a['id']]['rt_at']));
    $failsInARow = 0;
    while ($queue && microtime(true) < $deadline && $checked < RT_PER_SYNC) {
        $u = omdb_usage();
        if ($u['full'] || $u['count'] >= RT_PER_DAY) {
            $note = 'Rotten Tomatoes: daily OMDb limit reached; it carries on tomorrow.';
            break;
        }
        $t = $queue[0];
        $tid = $t['id'];
        try {
            $e = art_entries(true)[$tid] ?? [];
            // A match with no IMDb ID is asked again each refresh, in case one has been added since.
            $imdb = (string) ($e['imdb_id'] ?? '') !== '' ? (string) $e['imdb_id'] : art_imdb_id($e);
            $score = null;
            $page = '';
            if ($imdb !== '') {
                [$res, $score, $page] = omdb_rt_lookup($imdb);
                if ($res === 'limit') {
                    $note = 'Rotten Tomatoes: daily OMDb limit reached; it carries on tomorrow.';
                    break;
                }
                if ($res === 'key') {
                    $note = 'OMDb refused the key in config.php (omdb_key). Check it, and that you clicked the activation link OMDb emailed.';
                    $entries = art_entries(true);
                    $entries[$tid]['rt_error'] = $note;
                    $entries[$tid]['rt_err_at'] = date('c');
                    save_art_entries($entries);
                    break;
                }
            }
            $entries = art_entries(true);
            if (isset($entries[$tid])) {
                $entries[$tid]['imdb_id'] = $imdb;
                $entries[$tid]['rt'] = $score;
                $entries[$tid]['rt_url'] = $page;
                $entries[$tid]['rt_at'] = date('c');
                unset($entries[$tid]['rt_error'], $entries[$tid]['rt_err_at']);
                save_art_entries($entries);
            }
            $checked++;
            if ($score !== null) {
                $scored++;
            }
            $failsInARow = 0;
        } catch (Throwable $ex) {
            $entries = art_entries(true);
            if (isset($entries[$tid])) {
                $entries[$tid]['rt_error'] = $ex->getMessage();
                $entries[$tid]['rt_err_at'] = date('c');
                save_art_entries($entries);
            }
            if (++$failsInARow >= 3) {
                $note = 'Rotten Tomatoes lookups paused after 3 failures in a row: ' . $ex->getMessage();
                array_shift($queue);
                break;
            }
        }
        array_shift($queue);
        usleep(300000);
    }
    return [$checked, $scored, count($queue), $note];
}
