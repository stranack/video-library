<?php
/*
 * A small JSON interface for the Roku channel (or any other player).
 *
 *   POST api.php?action=login      password=...   → {"key": "...", "owner": bool}
 *   GET  api.php?action=catalogue  (key)          → sections, titles and playable videos
 *   GET  api.php?action=stream&v=ID (key)         → {"url": "..."} to play, valid for hours
 *   POST api.php?action=watched    t=ID&watched=1|0 (admin key) → mark a title watched or not
 *   POST api.php?action=hide       t=ID           (admin key) → remove a title from the library
 *
 * The key goes in an X-Video-Key header or a key=... parameter. It is made
 * from the family password, so changing the password signs the Roku out too.
 * Signing in with the admin password instead gives the admin key (header
 * only), which also allows the watched marks and removing titles.
 */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

$action = (string) ($_GET['action'] ?? '');

if ($action === 'login') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_out(['error' => 'Use POST.'], 405);
    }
    $typed = (string) ($_POST['password'] ?? '');
    if (admin_password_usable() && hash_equals((string) cfg('admin_password'), $typed)) {
        json_out(['key' => owner_token(), 'owner' => true, 'site' => (string) cfg('site_title')]);
    }
    if (family_password_usable() && hash_equals((string) cfg('family_password'), $typed)) {
        json_out(['key' => family_token(), 'owner' => false, 'site' => (string) cfg('site_title')]);
    }
    failed_attempt_pause();
    json_out(['error' => 'That password isn’t right.'], 403);
}

require_family_api();
$lib = Library::open();
if (!$lib) {
    json_out(['error' => 'The library hasn’t been loaded yet.'], 503);
}

if ($action === 'catalogue') {
    $base = site_base_url();
    $key = family_token();
    $out = ['site' => (string) cfg('site_title'), 'updated' => $lib->data['built'] ?? null, 'owner' => is_owner(), 'sections' => []];
    foreach ($lib->sections() as $skey => $sec) {
        $titles = [];
        foreach ($lib->titlesIn($skey) as $t) {
            $videos = [];
            $info = title_info($t);
            $epInfo = episode_info($t);
            foreach ($lib->videosOf($t) as $v) {
                if ($v['playable']) {
                    $ei = $epInfo[$v['id']] ?? null;
                    $videos[] = [
                        'id'      => $v['id'],
                        'name'    => $ei && $ei['name'] !== '' && is_generic_episode_name((string) $v['name']) ? $ei['name'] : $v['name'],
                        'description' => $ei['summary'] ?? '',
                        'group'   => $v['group'],
                        'episode' => $v['episode'],
                        // .srt files only: the Roku reads sideloaded .srt but not WebVTT.
                        'subtitles' => array_values(array_map(
                            fn($i) => $base . '/subs.php?' . http_build_query(['v' => $v['id'], 'i' => $i, 'fmt' => 'srt', 'key' => $key]),
                            array_keys(array_filter($v['subs'], fn($s) => ext_of($s['path']) === 'srt'))
                        )),
                    ];
                }
            }
            if (!$videos) {
                continue;
            }
            $poster = poster_url($t);
            $titles[] = [
                'id'     => $t['id'],
                'name'   => $t['name'],
                'year'   => $t['year'],
                'years'  => title_years($t),
                'watched' => is_watched($t['id']),
                'description' => $info['summary'],
                'genres' => $info['genres'],
                'rt_score' => title_rt_score($t),
                'directors' => $info['directors'],
                'creators' => $info['creators'],
                'cast'   => array_column(array_slice($info['cast'], 0, 6), 'name'),
                'added'  => $t['added'],
                'poster' => $poster ? $base . '/' . $poster . '&key=' . rawurlencode($key) : null,
                'videos' => $videos,
            ];
        }
        $out['sections'][] = ['key' => (string) $skey, 'label' => $sec['label'], 'titles' => $titles];
    }
    json_out($out);
}

if ($action === 'watched' || $action === 'hide') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_out(['error' => 'Use POST.'], 405);
    }
    if (!is_owner()) {
        json_out(['error' => 'Sign in with the admin password for this.'], 403);
    }
    $t = $lib->title((string) ($_POST['t'] ?? ''));
    if (!$t) {
        json_out(['error' => 'No such title.'], 404);
    }
    if ($action === 'hide') {
        set_title_hidden($t, true);
        json_out(['ok' => true]);
    }
    set_watched($t['id'], !empty($_POST['watched']), (string) ($_POST['how'] ?? 'manual'));
    json_out(['ok' => true, 'watched' => isset(watched_titles()[$t['id']])]);
}

if ($action === 'stream') {
    $v = $lib->video((string) ($_GET['v'] ?? ''));
    if (!$v || !$v['playable']) {
        json_out(['error' => 'No such video.'], 404);
    }
    try {
        $link = stream_link($v, isset($_GET['fresh']));
    } catch (Throwable $e) {
        json_out(['error' => 'Dropbox didn’t give a link for this video.'], 502);
    }
    $url = $link['url'];
    if (!preg_match('~^https?://~', $url)) {
        $url = site_base_url() . '/' . $url . '&key=' . rawurlencode(family_token());
    }
    json_out(['url' => $url, 'expires_in' => max(0, $link['expires'] - time())]);
}

json_out(['error' => 'Unknown action.'], 400);
