<?php
/*
 * Hands the player an address to stream one video from. The video itself
 * goes straight from Dropbox to the viewer, never through this server.
 */
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

require_family_api();
$lib = Library::open();
$v = $lib ? $lib->video((string) ($_GET['v'] ?? '')) : null;
if (!$v || !$v['playable']) {
    json_out(['error' => 'No such video.'], 404);
}
try {
    $link = stream_link($v, isset($_GET['fresh']));
} catch (Throwable $e) {
    log_line('Stream link failed for ' . $v['path'] . ': ' . $e->getMessage());
    json_out(['error' => 'Dropbox didn’t give a link for this video. Try again in a minute.'], 502);
}
json_out(['url' => $link['url'], 'expires_in' => max(0, $link['expires'] - time())]);
