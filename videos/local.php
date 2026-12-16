<?php
/*
 * Only used when 'local_library_path' is set: serves a video from this
 * server with byte ranges, so the player can seek. With Dropbox, the player
 * streams from Dropbox instead and this file does nothing.
 */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

require_family_api();
$lib = Library::open();
$path = (string) ($_GET['p'] ?? '');
$known = false;
foreach ($lib ? $lib->data['videos'] : [] as $v) {
    if ($v['path'] === $path && $v['playable']) {
        $known = true;
        break;
    }
}
if (!$known || empty(cfg('local_library_path'))) {
    http_response_code(404);
    exit;
}
$file = (new LocalSource((string) cfg('local_library_path')))->file($path);
$size = (int) filesize($file);
$start = 0;
$end = $size - 1;
$types = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime'];
header('Content-Type: ' . ($types[ext_of($file)] ?? 'application/octet-stream'));
header('Accept-Ranges: bytes');
if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $m)) {
    if ($m[1] === '' && $m[2] !== '') {
        $start = max(0, $size - (int) $m[2]);
    } else {
        $start = (int) $m[1];
        $end = $m[2] !== '' ? min((int) $m[2], $size - 1) : $end;
    }
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header("Content-Range: bytes */$size");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
header('Content-Length: ' . ($end - $start + 1));
$fh = fopen($file, 'rb');
fseek($fh, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fh)) {
    $chunk = fread($fh, (int) min(1 << 20, $left));
    echo $chunk;
    $left -= strlen((string) $chunk);
    flush();
}
fclose($fh);
