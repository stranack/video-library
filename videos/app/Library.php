<?php
declare(strict_types=1);

/**
 * Turns folder listings into the catalogue, and answers questions about it.
 *
 * In each section folder (Movies, TV, Documentaries):
 *  - a video file sitting directly in the folder is a title on its own;
 *  - a subfolder is a title, and every video inside it, at any depth, is one
 *    of its episodes (a title with one video is shown as a film);
 *  - seasons come from "S2E7" or "2x07" in a file name, or from a folder
 *    called "Season 2" or "Series 2"; other subfolders (Disc 1, Extras) become
 *    groups of their own;
 *  - DVD folders (VIDEO_TS with VTS_01_1.VOB and so on) count as one video
 *    per title set;
 *  - a file that browsers can't play is hidden once a playable copy with the
 *    same name sits beside it (what tools/convert_videos.py makes).
 */

const PLAYABLE_EXTS = ['mp4', 'm4v', 'webm', 'mov'];
const VIDEO_EXTS = ['mp4', 'm4v', 'webm', 'mov', 'mkv', 'avi', 'wmv', 'mpg', 'mpeg', 'flv', 'ts', 'm2ts', 'mts', '3gp', 'divx', 'ogv', 'vob'];
const SUBTITLE_EXTS = ['srt', 'vtt'];
const MIN_DVD_SET_BYTES = 20 * 1024 * 1024; // smaller title sets are menus and logos
const MAX_POSTER_SOURCE_BYTES = 20 * 1024 * 1024; // Dropbox won't make thumbnails of bigger images

function ext_of(string $path): string
{
    return strtolower(pathinfo($path, PATHINFO_EXTENSION));
}

function short_id(string $s, int $len = 12): string
{
    return substr(sha1($s), 0, $len);
}

function natural_key(string $s): string
{
    return mb_strtolower(preg_replace('/^(the|a|an)\s+/i', '', trim($s)) ?? $s);
}

/** "Yes_Minister.S01E02" becomes "Yes Minister S01E02"; names with spaces are left alone. */
function tidy_name(string $s): string
{
    $s = trim($s);
    if (!str_contains($s, ' ')) {
        $s = str_replace(['_', '.'], ' ', $s);
    }
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s, " -_.\t");
}

/** Season and episode numbers in a file name, or nulls. */
/**
 * Season, episode and part numbers in a file name ("S2E7", "s25e03p01",
 * "2x07"), and the text that held them; nulls when there are none.
 */
function season_episode(string $name): array
{
    if (preg_match('/(?<![A-Za-z0-9])S(\d{1,2})\s*[._-]?\s*E(\d{1,3})(?:\s*[._-]?\s*P(?:art)?\s*(\d{1,2}))?(?!\d)/i', $name, $m)) {
        return [(int) $m[1], (int) $m[2], $m[0], isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null];
    }
    if (preg_match('/(?<![0-9])(\d{1,2})x(\d{2,3})(?!\d)/i', $name, $m)) {
        return [(int) $m[1], (int) $m[2], $m[0], null];
    }
    if (preg_match('/\b(?:episode|ep)\s*(\d{1,3})\b/i', $name, $m)) {
        return [null, (int) $m[1], null, null];
    }
    return [null, null, null, null];
}

/** Cut release-group clutter ("720p HDTV XviD AC3-RARBG") off a name. */
function strip_release_tags(string $name): string
{
    $cut = preg_split('/[\s.\[(_-]+(?=(?:480p|576p|720p|1080p|2160p|4k|HDTV|PDTV|WEB[ .-]?DL|WEBRip|BluRay|BDRip|BRRip|DVDRip|XviD|DivX|x264|x265|h\.?264|HEVC|AC3|AAC|DTS)\b)/i', $name, 2);
    return trim($cut[0] ?? $name);
}

/** "07 - Sylvester McCoy" shows as "Sylvester McCoy"; the number still sets the order. */
function strip_order_number(string $s): string
{
    $out = preg_replace('/^\d{1,3}\s*[-–.]\s+/u', '', $s) ?? $s;
    return $out === '' ? $s : $out;
}

function season_from_folder(string $folder): ?int
{
    if (preg_match('/\b(?:season|series|saison|staffel)\s*(\d{1,2})\b/i', $folder, $m)) {
        return (int) $m[1];
    }
    if (preg_match('/(?<![A-Za-z0-9])S(\d{1,2})(?![0-9E])/i', $folder, $m) && !preg_match('/\d{3,}/', $folder)) {
        return (int) $m[1];
    }
    return null;
}

/** "(1969)" in a name. */
function year_of(string $name): ?int
{
    return preg_match('/[(\[]((?:19|20)\d{2})[)\]]/', $name, $m) ? (int) $m[1] : null;
}

/**
 * Builds the catalogue from listings.
 * @param array<string, array{label:string, path:string, files:?array}> $sections
 */
function build_library(array $sections): array
{
    $lib = ['built' => date('c'), 'sections' => [], 'titles' => [], 'videos' => []];
    foreach ($sections as $key => $sec) {
        $root = '/' . trim((string) $sec['path'], '/');
        $lib['sections'][$key] = ['label' => (string) $sec['label'], 'path' => $root, 'found' => $sec['files'] !== null, 'titles' => []];
        $groups = [];
        foreach ($sec['files'] ?? [] as $f) {
            $rel = (string) $f['path'];
            $parts = explode('/', $rel);
            foreach ($parts as $p) {
                if ($p === '' || $p[0] === '.' || $p === '__MACOSX' || $p === '@eaDir') {
                    continue 2;
                }
            }
            if (count($parts) === 1) {
                // Loose files: each video is a title; images go with the video of the same name.
                $base = pathinfo($rel, PATHINFO_FILENAME);
                $groups['file:' . mb_strtolower($base)][] = $f + ['inner' => $rel];
            } else {
                $groups['dir:' . $parts[0]][] = $f + ['inner' => implode('/', array_slice($parts, 1))];
            }
        }
        foreach ($groups as $gkey => $files) {
            $isDir = str_starts_with($gkey, 'dir:');
            $folder = $isDir ? substr($gkey, 4) : null;
            $title = build_title($key, $root, $folder, $files);
            if ($title === null) {
                continue;
            }
            foreach ($title['videos'] as $v) {
                $lib['videos'][$v['id']] = $v + ['title' => $title['id']];
            }
            $title['videos'] = array_column($title['videos'], 'id');
            $lib['titles'][$title['id']] = $title;
            $lib['sections'][$key]['titles'][] = $title['id'];
        }
        usort($lib['sections'][$key]['titles'], fn($a, $b) => strnatcasecmp($lib['titles'][$a]['sort'], $lib['titles'][$b]['sort']));
    }
    return $lib;
}

/** One title (a film, or a show with episodes) from the files in its folder. */
function build_title(string $section, string $root, ?string $folder, array $files): ?array
{
    $base = $folder === null ? '' : $root . '/' . $folder;
    $full = fn(array $f) => $folder === null ? $root . '/' . $f['inner'] : $base . '/' . $f['inner'];

    $videos = [];
    $images = [];
    $subs = [];
    $dvd = [];
    foreach ($files as $f) {
        $ext = ext_of($f['inner']);
        if ($ext === 'vob') {
            // VTS_01_0.VOB is the title set's menu; VIDEO_TS.VOB is the disc menu.
            if (preg_match('/^VTS_(\d{2})_(\d+)\.VOB$/i', basename($f['inner']), $m) && (int) $m[2] > 0) {
                $dvd[dirname($f['inner']) . '|' . $m[1]][] = $f;
            }
            continue;
        }
        if (in_array($ext, VIDEO_EXTS, true)) {
            $videos[] = $f;
        } elseif (in_array($ext, IMAGE_EXTS, true)) {
            $images[] = $f;
        } elseif (in_array($ext, SUBTITLE_EXTS, true)) {
            $subs[] = $f;
        }
    }

    // DVD title sets: VTS_01_1.VOB, VTS_01_2.VOB ... are one video.
    foreach ($dvd as $k => $parts) {
        if (array_sum(array_column($parts, 'size')) < MIN_DVD_SET_BYTES) {
            unset($dvd[$k]);
        }
    }
    foreach ($dvd as $k => $parts) {
        [$dir, $n] = explode('|', $k);
        usort($parts, fn($a, $b) => strnatcasecmp($a['inner'], $b['inner']));
        $videos[] = [
            'inner'    => ($dir === '.' ? '' : $dir . '/') . 'VTS_' . $n . '.vob',
            'size'     => array_sum(array_column($parts, 'size')),
            'modified' => max(array_column($parts, 'modified')),
            'rev'      => implode(',', array_column($parts, 'rev')),
            'dvd'      => true,
        ];
    }
    if (!$videos) {
        return null;
    }

    // A file browsers can't play is left out once a playable copy sits beside it.
    $playableByStem = [];
    foreach ($videos as $v) {
        if (in_array(ext_of($v['inner']), PLAYABLE_EXTS, true)) {
            $playableByStem[mb_strtolower(preg_replace('/\.[^.\/]+$/', '', $v['inner']))] = true;
        }
    }
    $videos = array_values(array_filter($videos, function ($v) use ($playableByStem) {
        if (in_array(ext_of($v['inner']), PLAYABLE_EXTS, true)) {
            return true;
        }
        return !isset($playableByStem[mb_strtolower(preg_replace('/\.[^.\/]+$/', '', $v['inner']))]);
    }));

    // How many DVD title sets (VOB sets, or their converted VTS_01.mp4 copies) share a folder.
    $setsInDir = [];
    foreach ($videos as $v) {
        if (preg_match('/^VTS_\d{2}\./i', basename($v['inner']))) {
            $setsInDir[dirname($v['inner'])] = ($setsInDir[dirname($v['inner'])] ?? 0) + 1;
        }
    }

    $titleName = $folder ?? pathinfo($videos[0]['inner'], PATHINFO_FILENAME);
    // "Civilisation (1969)" shows as "Civilisation", with 1969 beside it.
    $display = tidy_name(preg_replace('/\s*[(\[](?:19|20)\d{2}[)\]]\s*/', ' ', $titleName) ?? $titleName);
    $tid = short_id($section . '|' . ($folder ?? $videos[0]['inner']), 10);

    // Subtitles: "Episode.srt", "Episode.en.srt" or "Episode.English.srt" next to the video.
    $subsByStem = [];
    foreach ($subs as $s) {
        $stem = mb_strtolower(preg_replace('/(\.[A-Za-z]{2,10})?\.(srt|vtt)$/i', '', $s['inner']));
        $lang = preg_match('/\.([A-Za-z]{2,10})\.(srt|vtt)$/i', $s['inner'], $m) ? $m[1] : '';
        $subsByStem[$stem][] = ['path' => $full($s), 'lang' => $lang];
    }

    $out = [];
    foreach ($videos as $v) {
        $inner = $v['inner'];
        $ext = ext_of($inner);
        $dir = dirname($inner);
        $dir = $dir === '.' ? '' : $dir;
        $stem = pathinfo($inner, PATHINFO_FILENAME);
        [$season, $episode, $token, $part] = season_episode($stem);
        $groupLabel = '';
        $groupSort = '';
        if ($season === null && $dir !== '') {
            foreach (explode('/', $dir) as $seg) {
                $s = season_from_folder($seg);
                if ($s !== null) {
                    $season = $s;
                }
            }
        }
        if ($season !== null) {
            $groupLabel = 'Season ' . $season;
            $groupSort = sprintf('%04d', $season);
        } elseif ($dir !== '' && $folder !== null) {
            $segs = array_filter(explode('/', $dir), fn($s) => strcasecmp($s, 'VIDEO_TS') !== 0);
            $groupSort = 'z' . mb_strtolower(implode('/', $segs));
            $groupLabel = tidy_name(implode(' › ', array_map('strip_order_number', $segs)));
        }

        // Episode name: drop the S2E7 token and a repeat of the show's name.
        $name = $stem;
        if (!empty($v['dvd']) || preg_match('/^VTS_(\d{2})$/i', $stem)) {
            $n = preg_match('/VTS_(\d{2})/i', $stem, $mm) ? (int) $mm[1] : 1;
            $segs = array_values(array_filter(explode('/', $dir), fn($s) => strcasecmp($s, 'VIDEO_TS') !== 0));
            $disc = $segs ? end($segs) : $display;
            $name = $disc . (($setsInDir[dirname($inner)] ?? 1) > 1 ? ' (part ' . $n . ')' : '');
            $groupLabel = '';
            $groupSort = '';
        } else {
            $name = tidy_name(strip_release_tags($name));
            if ($token !== null) {
                $name = tidy_name(str_ireplace(tidy_name($token), ' ', $name));
            }
            $name = tidy_name((string) preg_replace('/^(?:season|series)\s*\d+\s*[-–:,]\s*/iu', '', $name));
            $show = preg_quote(tidy_name(preg_replace('/\s*[(\[].*$/', '', $titleName) ?? $titleName), '/');
            if ($show !== '' && $folder !== null) {
                $name = trim((string) preg_replace('/^' . $show . '\s*[-–:]?\s*/iu', '', $name), " -–_.");
            }
            if ($name === '' && $episode !== null) {
                $name = 'Episode ' . $episode;
            }
            if ($part !== null) {
                $name .= ', part ' . $part;
            }
        }
        $path = $folder === null ? $root . '/' . $inner : $base . '/' . $inner;
        $subStem = mb_strtolower(preg_replace('/\.[^.\/]+$/', '', $inner));
        $out[] = [
            'id'       => short_id($path),
            'path'     => $path,
            'name'     => $name,
            'season'   => $season,
            'episode'  => $episode,
            'part'     => $part,
            'group'    => $groupLabel,
            'gsort'    => $groupSort,
            'ext'      => !empty($v['dvd']) ? 'vob' : $ext,
            'size'     => (int) $v['size'],
            'modified' => (string) $v['modified'],
            'playable' => empty($v['dvd']) && in_array($ext, PLAYABLE_EXTS, true),
            'subs'     => $subsByStem[$subStem] ?? [],
            'sortkey'  => $inner,
        ];
    }
    // "Cosmos - The Shores of the Cosmic Ocean", "Cosmos - Heaven and Hell": when
    // every episode starts the same way, the shared start is dropped.
    if (count($out) > 1) {
        $names = array_column($out, 'name');
        $prefix = $names[0];
        foreach ($names as $n) {
            while ($prefix !== '' && !str_starts_with($n, $prefix)) {
                $prefix = mb_substr($prefix, 0, -1);
            }
        }
        if (preg_match('/^(.*\S)\s+[-–:]\s*/u', $prefix, $m) && mb_strlen($m[0]) >= 4) {
            foreach ($out as &$v) {
                $v['name'] = trim(mb_substr($v['name'], mb_strlen($m[0])), " -–_.");
            }
            unset($v);
        }
    }
    foreach ($out as &$v) {
        if ($v['name'] === '') {
            $v['name'] = $v['episode'] !== null ? 'Episode ' . $v['episode'] . ($v['part'] !== null ? ', part ' . $v['part'] : '') : $display;
        }
    }
    unset($v);

    usort($out, function ($a, $b) {
        return [$a['gsort'], $a['episode'] ?? PHP_INT_MAX, $a['part'] ?? 0] <=> [$b['gsort'], $b['episode'] ?? PHP_INT_MAX, $b['part'] ?? 0]
            ?: strnatcasecmp($a['sortkey'], $b['sortkey']);
    });
    foreach ($out as &$v) {
        unset($v['sortkey'], $v['gsort']);
    }
    unset($v);

    return [
        'id'      => $tid,
        'section' => $section,
        'name'    => $display,
        'sort'    => natural_key($display),
        'year'    => year_of($titleName),
        'folder'  => $folder === null ? null : $base,
        'poster'  => pick_poster($images, $full, $folder === null ? pathinfo($videos[0]['inner'], PATHINFO_FILENAME) : null),
        'added'   => max(array_column($out, 'modified')),
        'videos'  => $out,
    ];
}

/**
 * Was this picture made by tools/convert_videos.py, a frame grabbed from the
 * video rather than real cover art? The script names them still.jpg (or
 * <video name>.still.jpg); before 2026-12-18 it named them poster.jpg (or
 * <video name>.jpg), and those first ones were all made from 2026-12-16 on.
 * Found cover art is shown in place of a still.
 */
function is_video_still(array $img, ?string $stem): bool
{
    $inner = mb_strtolower((string) $img['inner']);
    $name = pathinfo($inner, PATHINFO_FILENAME);
    if ($name === 'still' || str_ends_with($name, '.still')) {
        return true;
    }
    $scriptName = $stem === null ? $inner === 'poster.jpg' : $inner === mb_strtolower($stem) . '.jpg';
    return $scriptName && (string) ($img['modified'] ?? '') >= '2026-12-16';
}

/**
 * The best picture to use as a title's poster: poster.jpg, folder.jpg or
 * a cover, nearest the top of the folder. For a loose video, only an image
 * with the same name counts.
 */
function pick_poster(array $images, callable $full, ?string $stem): ?array
{
    $best = null;
    $bestScore = PHP_INT_MIN;
    foreach ($images as $img) {
        if ($img['size'] > MAX_POSTER_SOURCE_BYTES) {
            continue;
        }
        $name = mb_strtolower(pathinfo($img['inner'], PATHINFO_FILENAME));
        if ($stem !== null && $name !== mb_strtolower($stem) && $name !== mb_strtolower($stem) . '.still') {
            continue;
        }
        $score = -10 * substr_count($img['inner'], '/');
        foreach (['poster' => 50, 'folder' => 40, 'front' => 35, 'cover' => 30] as $word => $pts) {
            if (str_contains($name, $word)) {
                $score += $pts;
                break;
            }
        }
        if (preg_match('/back|full|inside|disc|cd\d|label/', $name)) {
            $score -= 25;
        }
        if (is_video_still($img, $stem)) {
            $score -= 1000; // a frame from the video only when there's no other picture
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = ['path' => $full($img), 'rev' => (string) $img['rev'], 'still' => is_video_still($img, $stem)];
        }
    }
    return $best;
}

// ---- Reading the catalogue ---------------------------------------------------

final class Library
{
    private static ?Library $instance = null;

    private function __construct(public array $data)
    {
    }

    public static function open(): ?Library
    {
        if (self::$instance === null) {
            $d = read_json(LIBRARY_FILE, null);
            if (!is_array($d) || !isset($d['titles'])) {
                return null;
            }
            self::$instance = new Library(apply_chosen_names(apply_hidden($d)));
        }
        return self::$instance;
    }

    public function sections(): array
    {
        return $this->data['sections'];
    }

    public function section(string $key): ?array
    {
        return $this->data['sections'][$key] ?? null;
    }

    public function title(string $id): ?array
    {
        return $this->data['titles'][$id] ?? null;
    }

    public function video(string $id): ?array
    {
        return $this->data['videos'][$id] ?? null;
    }

    /** @return list<array> */
    public function videosOf(array $title): array
    {
        return array_values(array_filter(array_map(fn($id) => $this->data['videos'][$id] ?? null, $title['videos'])));
    }

    /** @return list<array> titles in a section, A to Z or newest first */
    public function titlesIn(string $section, string $sort = 'name'): array
    {
        $ts = array_map(fn($id) => $this->data['titles'][$id], $this->data['sections'][$section]['titles'] ?? []);
        if ($sort === 'added') {
            usort($ts, fn($a, $b) => strcmp($b['added'], $a['added']));
        }
        return $ts;
    }

    public function recent(int $limit, ?string $section = null): array
    {
        $ts = array_values($this->data['titles']);
        if ($section !== null) {
            $ts = array_values(array_filter($ts, fn($t) => $t['section'] === $section));
        }
        usort($ts, fn($a, $b) => strcmp($b['added'], $a['added']));
        return array_slice($ts, 0, $limit);
    }

    /**
     * Titles whose name matches every word, and episodes whose name does.
     * @return array{titles:list<array>, episodes:list<array>}
     */
    public function search(string $q): array
    {
        $words = array_filter(preg_split('/\s+/u', mb_strtolower(trim($q))) ?: []);
        if (!$words) {
            return ['titles' => [], 'episodes' => []];
        }
        $match = function (string $hay) use ($words): bool {
            $hay = mb_strtolower($hay);
            foreach ($words as $w) {
                if (!str_contains($hay, $w)) {
                    return false;
                }
            }
            return true;
        };
        // Titles match on their name, or on the director, creators and cast from TVmaze / TMDB.
        $titles = array_values(array_filter($this->data['titles'], function ($t) use ($match) {
            if ($match($t['name'])) {
                return true;
            }
            $i = title_info($t);
            return $match(implode(' | ', array_merge($i['directors'], $i['creators'], array_column($i['cast'], 'name'))));
        }));
        usort($titles, fn($a, $b) => strnatcasecmp($a['sort'], $b['sort']));
        $episodes = [];
        foreach ($this->data['videos'] as $v) {
            $t = $this->data['titles'][$v['title']] ?? null;
            if ($t && count($t['videos']) > 1 && $match($v['name'] . ' ' . $t['name']) && !$match($t['name'])) {
                $episodes[] = $v;
            }
        }
        return ['titles' => $titles, 'episodes' => array_slice($episodes, 0, 100)];
    }

    /** The video after this one in its title, or null. */
    public function next(array $video): ?array
    {
        $t = $this->title($video['title']);
        if (!$t) {
            return null;
        }
        $ids = $t['videos'];
        $i = array_search($video['id'], $ids, true);
        for ($j = $i + 1; $j < count($ids); $j++) {
            $v = $this->video($ids[$j]);
            if ($v && $v['playable']) {
                return $v;
            }
        }
        return null;
    }

    public function stats(): array
    {
        $playable = 0;
        $bytes = 0;
        $needs = 0;
        foreach ($this->data['videos'] as $v) {
            $v['playable'] ? $playable++ : $needs++;
            $bytes += $v['size'];
        }
        return ['titles' => count($this->data['titles']), 'videos' => count($this->data['videos']), 'playable' => $playable, 'needs_conversion' => $needs, 'bytes' => $bytes];
    }

    /** Titles with videos still waiting for conversion, most waiting first. */
    public function needingConversion(): array
    {
        $out = [];
        foreach ($this->data['titles'] as $t) {
            $n = 0;
            foreach ($t['videos'] as $id) {
                if (empty($this->data['videos'][$id]['playable'])) {
                    $n++;
                }
            }
            if ($n) {
                $out[] = ['title' => $t, 'count' => $n, 'of' => count($t['videos'])];
            }
        }
        usort($out, fn($a, $b) => $b['count'] <=> $a['count'] ?: strnatcasecmp($a['title']['sort'], $b['title']['sort']));
        return $out;
    }
}
