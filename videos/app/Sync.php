<?php
declare(strict_types=1);

/**
 * Keeps data/library.json and posters/ in step with the Dropbox folders.
 *
 * Each run:
 *  1. lists every section folder and rebuilds the catalogue if anything changed;
 *  2. works out which posters are new, changed or gone;
 *  3. fetches posters 25 at a time until done or the time budget runs out.
 * Unfinished work carries over to the next run, so a short budget is safe.
 */
final class Sync
{
    private const BATCH = 25;

    /** @var callable */
    private $log;

    public function __construct(private VideoSource $source, ?callable $log = null)
    {
        $this->log = $log ?? static function (string $m): void {};
    }

    public function run(float $budgetSeconds, bool $force = false): array
    {
        $started = microtime(true);
        ensure_data_dir();
        if (!is_dir(POSTER_DIR) && !@mkdir(POSTER_DIR, 0755, true)) {
            throw new RuntimeException('Cannot create the posters folder: ' . POSTER_DIR);
        }
        $lock = fopen(DATA_DIR . '/sync.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $this->say('Another sync is already running. Skipping this one.');
            return ['status' => 'busy'];
        }

        $state = read_json(STATE_FILE);
        $summary = ['status' => 'ok', 'updated' => false, 'posters_fetched' => 0, 'posters_failed' => 0, 'pending' => 0];
        try {
            $state['last_check'] = date('c');

            // 1. Catalogue
            $sections = [];
            foreach ((array) cfg('sections', []) as $key => $sec) {
                $path = '/' . trim((string) ($sec['path'] ?? ''), '/');
                $files = $this->source->listFiles($path);
                if ($files === null) {
                    $this->say("$path isn't in Dropbox yet; showing it as empty.");
                }
                $sections[(string) $key] = ['label' => (string) ($sec['label'] ?? $key), 'path' => $path, 'files' => $files];
            }
            $signature = sha1((string) json_encode(array_map(
                fn($s) => [$s['label'], $s['path'], $s['files'] === null ? null : array_map(fn($f) => $f['path'] . '|' . $f['rev'], $s['files'])],
                $sections
            )));
            $lib = read_json(LIBRARY_FILE, null);
            if ($force || !is_array($lib) || $signature !== ($state['signature'] ?? null) || ($lib['format'] ?? 0) !== LIBRARY_FORMAT) {
                $lib = build_library($sections);
                $lib['format'] = LIBRARY_FORMAT;
                write_json(LIBRARY_FILE, $lib);
                $state['signature'] = $signature;
                $state['last_change'] = date('c');
                $summary['updated'] = true;
                $this->say(sprintf('Catalogue rebuilt: %d titles, %d videos.', count($lib['titles']), count($lib['videos'])));
            } else {
                $this->say('No changes in the video folders.');
            }

            // 2. Which posters need work?
            $wanted = [];
            foreach ($lib['titles'] as $t) {
                if (!empty($t['poster'])) {
                    $wanted[$t['id']] = $t['poster'];
                }
            }
            $have = $state['posters'] ?? [];
            $failed = $force ? [] : ($state['failed'] ?? []);
            foreach (array_keys($have) as $tid) {
                if (!isset($wanted[$tid]) || $wanted[$tid]['rev'] !== $have[$tid]) {
                    @unlink(poster_file((string) $tid));
                    unset($have[$tid]);
                }
            }
            foreach (array_keys($failed) as $tid) {
                if (!isset($wanted[$tid]) || $wanted[$tid]['rev'] !== $failed[$tid]) {
                    unset($failed[$tid]);
                }
            }
            $queue = [];
            foreach ($wanted as $tid => $p) {
                if (!isset($have[$tid]) && !isset($failed[$tid])) {
                    $queue[$tid] = $p;
                }
            }

            // 3. Fetch posters while there's time.
            while ($queue && microtime(true) - $started < $budgetSeconds) {
                $batch = array_slice($queue, 0, self::BATCH, true);
                $byPath = [];
                foreach ($batch as $tid => $p) {
                    $byPath[$p['path']][] = $tid;
                }
                $images = $this->source->fetchImages(array_keys($byPath));
                foreach ($byPath as $path => $tids) {
                    $jpeg = isset($images[$path]) ? resize_poster((string) $images[$path]) : null;
                    foreach ($tids as $tid) {
                        if ($jpeg !== null && write_atomic(poster_file((string) $tid), $jpeg)) {
                            $have[$tid] = $batch[$tid]['rev'];
                            $summary['posters_fetched']++;
                        } else {
                            $failed[$tid] = $batch[$tid]['rev'];
                            $summary['posters_failed']++;
                        }
                        unset($queue[$tid]);
                    }
                }
            }
            $summary['pending'] = count($queue);

            // 4. Descriptions, genres and (where Dropbox has no picture) cover art from TVmaze / TMDB.
            if (cfg('cover_art_lookup', true)) {
                art_prune(array_column($lib['titles'], 'id'));
                title_videos([], $lib);
                $art = art_entries(true);
                $hidden = hidden_titles();
                $artQueue = array_values(array_filter($lib['titles'], fn($t) => !isset($hidden[$t['id']]) && art_needs_lookup($t, $art[$t['id']] ?? null)));
                $summary['art_found'] = $summary['art_none'] = $summary['art_errors'] = 0;
                $failsInARow = 0;
                while ($artQueue && microtime(true) - $started < $budgetSeconds) {
                    $t = array_shift($artQueue);
                    try {
                        $result = art_lookup_title($t);
                        $summary[$result === 'found' ? 'art_found' : 'art_none']++;
                        $failsInARow = 0;
                    } catch (Throwable $e) {
                        // One title's trouble shouldn't hold up the rest.
                        art_note_error($t['id'], $e->getMessage());
                        $summary['art_errors']++;
                        $this->say('Details for ' . $t['name'] . ' failed: ' . $e->getMessage());
                        if (++$failsInARow >= 3) {
                            $this->say('Looking up details paused after 3 failures in a row; it carries on next sync.');
                            break;
                        }
                    }
                    usleep(300000); // stay well inside TVmaze's 20 calls per 10 seconds
                }
                $summary['art_pending'] = $state['art_pending'] = count($artQueue);
                if ($summary['art_found'] || $summary['art_none'] || $summary['art_errors']) {
                    $this->say(sprintf('Details and cover art: %d matched, %d not found, %d failed, %d still to look up.', $summary['art_found'], $summary['art_none'], $summary['art_errors'], $summary['art_pending']));
                }
                $summary['pending'] += $summary['art_pending'];

                // 5. Rotten Tomatoes scores from OMDb, a few at a time (the free key allows 1,000 requests a day).
                if (omdb_enabled()) {
                    [$rtChecked, $rtScored, $rtLeft, $rtNote] = rt_update($lib['titles'], $started + $budgetSeconds);
                    $summary['rt_checked'] = $rtChecked;
                    $state['rt_pending'] = $rtLeft;
                    if ($rtChecked) {
                        $this->say(sprintf('Rotten Tomatoes: %d checked, %d with a score, %d still to check.', $rtChecked, $rtScored, $rtLeft));
                    }
                    if ($rtNote !== '') {
                        $this->say($rtNote);
                    }
                }
            }

            $state['posters'] = $have;
            $state['failed'] = $failed;
            $state['pending'] = count($queue);
            $state['title_count'] = count($lib['titles']);
            $state['video_count'] = count($lib['videos']);
            unset($state['last_error']);
            if ($summary['posters_fetched'] || $summary['posters_failed']) {
                $this->say(sprintf('%d posters fetched, %d unavailable, %d still to fetch.', $summary['posters_fetched'], $summary['posters_failed'], count($queue)));
            }
        } catch (Throwable $e) {
            $state['last_error'] = $e->getMessage();
            $summary = ['status' => 'error', 'error' => $e->getMessage()];
            $this->say('Error: ' . $e->getMessage());
        } finally {
            write_json(STATE_FILE, $state);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $summary;
    }

    private function say(string $msg): void
    {
        ($this->log)($msg);
        log_line($msg);
    }
}

/** Bump when build_library() changes what it stores, so the next sync rebuilds. */
const LIBRARY_FORMAT = 3; // 3: posters say whether they are video stills

function poster_file(string $tid): string
{
    return POSTER_DIR . '/' . preg_replace('/[^a-f0-9]/', '', $tid) . '.jpg';
}

function write_atomic(string $file, string $bytes): bool
{
    $tmp = $file . '.tmp' . getmypid();
    if (file_put_contents($tmp, $bytes) === false) {
        return false;
    }
    @chmod($tmp, 0644);
    return rename($tmp, $file);
}
