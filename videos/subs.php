<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

require_family_api();
$lib = Library::open();
$v = $lib ? $lib->video((string) ($_GET['v'] ?? '')) : null;
$s = $v['subs'][(int) ($_GET['i'] ?? 0)] ?? null;
if (!$v || !$s) {
    http_response_code(404);
    exit;
}
// Browsers want WebVTT; the Roku takes the .srt itself (?fmt=srt).
$srt = ($_GET['fmt'] ?? '') === 'srt' && ext_of($s['path']) === 'srt';
$cache = DATA_DIR . '/subs/' . sha1($s['path'] . '|' . $v['modified']) . ($srt ? '.srt' : '.vtt');
if (!is_file($cache)) {
    try {
        $raw = make_source()->download($s['path'], 4 * 1024 * 1024);
    } catch (Throwable $e) {
        http_response_code(502);
        exit;
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }
    $out = $srt ? $raw : srt_to_vtt($raw);
    @mkdir(dirname($cache), 0755, true);
    @file_put_contents($cache, $out);
} else {
    $out = (string) file_get_contents($cache);
}
header('Content-Type: ' . ($srt ? 'application/x-subrip' : 'text/vtt') . '; charset=utf-8');
header('Cache-Control: private, max-age=86400');
echo $out;
