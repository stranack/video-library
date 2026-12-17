<?php
declare(strict_types=1);
/**
 * Marks a title watched or not, for the signed-in owner. Called by the title
 * page's button and by the player when the last video of a title ends:
 *   {"t": "TITLE_ID", "watched": true, "how": "manual" | "end"}
 */
require __DIR__ . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function reply(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405, ['error' => 'POST only']);
}
// Only this site's own pages can send the custom header, which stops other sites saving for you.
if (!is_owner() || ($_SERVER['HTTP_X_VIDEO_LIBRARY'] ?? '') !== '1') {
    reply(403, ['error' => 'Sign in on the admin page first']);
}
$in = json_decode((string) file_get_contents('php://input', false, null, 0, 2000), true);
$lib = Library::open();
$tid = is_array($in) ? (string) ($in['t'] ?? '') : '';
if (!$lib || $tid === '' || !$lib->title($tid)) {
    reply(400, ['error' => 'Unknown title']);
}
set_watched($tid, !empty($in['watched']), (string) ($in['how'] ?? 'manual'));
reply(200, ['ok' => true, 'watched' => isset(watched_titles()[$tid])]);
