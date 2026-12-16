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
$cache = DATA_DIR . '/subs/' . sha1($s['path'] . '|' . $v['modified']) . '.vtt';
if (!is_file($cache)) {
    try {
        $vtt = srt_to_vtt(make_source()->download($s['path'], 4 * 1024 * 1024));
    } catch (Throwable $e) {
        http_response_code(502);
        exit;
    }
    @mkdir(dirname($cache), 0755, true);
    @file_put_contents($cache, $vtt);
} else {
    $vtt = (string) file_get_contents($cache);
}
header('Content-Type: text/vtt; charset=utf-8');
header('Cache-Control: private, max-age=86400');
echo $vtt;
