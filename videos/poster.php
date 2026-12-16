<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

require_family_api();
$f = poster_file((string) ($_GET['t'] ?? ''));
if (!is_file($f)) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($f));
// The address carries the poster's version, so browsers can keep it.
header('Cache-Control: private, max-age=31536000, immutable');
readfile($f);
