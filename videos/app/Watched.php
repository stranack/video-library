<?php
declare(strict_types=1);

/**
 * Titles the owner has watched, like the book library's "read" list: kept on
 * the server in data/watched.json, so every device signed in as admin sees
 * the same marks. Family viewers still get their own per-device episode
 * progress (assets/progress.js); this is the owner's own list.
 */

function watched_file(): string
{
    return DATA_DIR . '/watched.json';
}

/** @return array<string, string> title id => date marked (ISO 8601), newest first */
function watched_titles(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = [];
        foreach (read_json(watched_file()) as $tid => $w) {
            $cache[(string) $tid] = is_array($w) ? (string) ($w['at'] ?? '') : '';
        }
        arsort($cache);
    }
    return $cache;
}

function is_watched(string $tid): bool
{
    return is_owner() && isset(watched_titles()[$tid]);
}

/** Mark a title watched (or not). $how is 'end' when the last video played to the end, 'manual' for the button. */
function set_watched(string $tid, bool $done, string $how = 'manual'): void
{
    ensure_data_dir();
    $fh = fopen(watched_file() . '.lock', 'c');
    if ($fh) {
        flock($fh, LOCK_EX);
    }
    $d = read_json(watched_file());
    if ($done) {
        if (!isset($d[$tid])) {
            $d[$tid] = ['at' => date('c'), 'how' => $how === 'end' ? 'end' : 'manual'];
        }
    } else {
        unset($d[$tid]);
    }
    write_json(watched_file(), $d);
    if ($fh) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    watched_titles(true);
}

function check_icon(): string
{
    return '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path d="M9.5 16.2 5.3 12l-1.4 1.4 5.6 5.6 11-11-1.4-1.4z" fill="currentColor"/></svg>';
}
