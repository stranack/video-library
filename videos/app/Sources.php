<?php
declare(strict_types=1);

/**
 * Where the videos come from. Every path is a full Dropbox-style path
 * starting with a slash, such as "/TV/Yes Minister/S2E7 A question of loyalty.mp4".
 */
interface VideoSource
{
    /**
     * Every file under a folder, at any depth, or null when the folder
     * doesn't exist.
     * @return null|list<array{path:string,size:int,modified:string,rev:string}>
     *         path is relative to $folder, e.g. "Yes Minister/Season 2/S2E7.mp4"
     */
    public function listFiles(string $folder): ?array;

    /**
     * Poster images, made into JPEG thumbnails of about 640 pixels.
     * @param string[] $paths up to 25 full paths
     * @return array<string, string|null> path => JPEG bytes, or null when that file failed
     */
    public function fetchImages(array $paths): array;

    /**
     * An address the viewer's player can stream the file from directly.
     * @return array{url:string,expires:int}
     */
    public function streamUrl(string $path): array;

    /** A small file's contents (subtitles). */
    public function download(string $path, int $maxBytes): string;

    /** Human-readable description for the admin page. */
    public function describe(): string;
}

const POSTER_MAX_W = 480;
const POSTER_MAX_H = 720;
const IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'tif', 'tiff'];

/** Reads folders on this server. Used for testing, or if you upload videos by SFTP. */
final class LocalSource implements VideoSource
{
    public function __construct(private string $root)
    {
        $this->root = rtrim($root, '/');
    }

    public function describe(): string
    {
        return 'Folder on this server: ' . $this->root;
    }

    public function file(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        if (str_contains($path, '/../') || str_ends_with($path, '/..')) {
            throw new RuntimeException('Bad path');
        }
        return $this->root . $path;
    }

    public function listFiles(string $folder): ?array
    {
        $dir = $this->file($folder);
        if (!is_dir($dir)) {
            return null;
        }
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $rel = substr($f->getPathname(), strlen($dir) + 1);
            $out[] = [
                'path'     => str_replace('\\', '/', $rel),
                'size'     => (int) $f->getSize(),
                'modified' => date('c', $f->getMTime()),
                'rev'      => $f->getMTime() . '-' . $f->getSize(),
            ];
        }
        return $out;
    }

    public function fetchImages(array $paths): array
    {
        $out = [];
        foreach ($paths as $p) {
            $f = $this->file($p);
            $out[$p] = is_file($f) ? (string) file_get_contents($f) : null;
        }
        return $out;
    }

    public function streamUrl(string $path): array
    {
        // local.php serves the file with byte ranges, so seeking works.
        return ['url' => 'local.php?p=' . rawurlencode($path), 'expires' => time() + 86400];
    }

    public function download(string $path, int $maxBytes): string
    {
        $f = $this->file($path);
        if (!is_file($f) || filesize($f) > $maxBytes) {
            throw new RuntimeException('File missing or too large: ' . $path);
        }
        return (string) file_get_contents($f);
    }
}

/** Shrink an image to fit POSTER_MAX_W x POSTER_MAX_H as a JPEG. */
function resize_poster(string $bytes): ?string
{
    if ($bytes === '' || !function_exists('imagecreatefromstring')) {
        return $bytes === '' ? null : $bytes;
    }
    $src = @imagecreatefromstring($bytes);
    if (!$src) {
        return null;
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $scale = min(POSTER_MAX_W / $w, POSTER_MAX_H / $h, 1);
    $nw = max(1, (int) round($w * $scale));
    $nh = max(1, (int) round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    ob_start();
    imagejpeg($dst, null, 82);
    $out = (string) ob_get_clean();
    imagedestroy($src);
    imagedestroy($dst);
    return $out;
}

/** Reads the videos from Dropbox using the HTTP API and a long-lived refresh token. */
final class DropboxSource implements VideoSource
{
    private string $apiHost;
    private string $contentHost;
    private ?string $accessToken = null;
    private int $accessExpires = 0;

    public function __construct(
        private string $appKey,
        private string $appSecret,
        private string $refreshToken,
        private string $cacheFile,
        array $hosts = []
    ) {
        $this->apiHost = $hosts['api'] ?? 'https://api.dropboxapi.com';
        $this->contentHost = $hosts['content'] ?? 'https://content.dropboxapi.com';
    }

    public function describe(): string
    {
        return 'Dropbox';
    }

    public function listFiles(string $folder): ?array
    {
        $folder = '/' . trim($folder, '/');
        $prefix = mb_strtolower($folder) . '/';
        $out = [];
        try {
            $res = $this->rpc('/2/files/list_folder', ['path' => $folder, 'recursive' => true, 'limit' => 2000]);
        } catch (DropboxApiError $e) {
            if (str_starts_with($e->summary, 'path/not_found')) {
                return null;
            }
            throw $e;
        }
        while (true) {
            foreach ($res['entries'] ?? [] as $e) {
                if (($e['.tag'] ?? '') !== 'file') {
                    continue;
                }
                $lower = (string) ($e['path_lower'] ?? '');
                $display = (string) ($e['path_display'] ?? '');
                if (!str_starts_with($lower, $prefix)) {
                    continue;
                }
                // path_display keeps the real capitals of the file's own name.
                $out[] = [
                    'path'     => substr($display, strlen($prefix)),
                    'size'     => (int) ($e['size'] ?? 0),
                    'modified' => (string) ($e['server_modified'] ?? ''),
                    'rev'      => (string) ($e['content_hash'] ?? $e['rev'] ?? ''),
                ];
            }
            if (empty($res['has_more'])) {
                break;
            }
            $res = $this->rpc('/2/files/list_folder/continue', ['cursor' => $res['cursor']]);
        }
        return $out;
    }

    public function fetchImages(array $paths): array
    {
        $paths = array_values($paths);
        $entries = [];
        foreach ($paths as $p) {
            $entries[] = ['path' => $p, 'format' => 'jpeg', 'size' => 'w960h640', 'mode' => 'bestfit'];
        }
        $res = $this->rpc('/2/files/get_thumbnail_batch', ['entries' => $entries], $this->contentHost);
        $out = array_fill_keys($paths, null);
        foreach (($res['entries'] ?? []) as $i => $entry) {
            if (isset($paths[$i]) && ($entry['.tag'] ?? '') === 'success' && !empty($entry['thumbnail'])) {
                $bytes = base64_decode($entry['thumbnail'], true);
                $out[$paths[$i]] = $bytes === false ? null : $bytes;
            }
        }
        return $out;
    }

    /**
     * Dropbox's temporary link: valid for four hours, and it answers byte
     * range requests, so the player can seek without the file passing
     * through this server.
     */
    public function streamUrl(string $path): array
    {
        $r = $this->rpc('/2/files/get_temporary_link', ['path' => $path]);
        if (empty($r['link'])) {
            throw new RuntimeException('Dropbox did not return a link for ' . $path);
        }
        return ['url' => (string) $r['link'], 'expires' => time() + 4 * 3600];
    }

    public function download(string $path, int $maxBytes): string
    {
        [$status, $body] = $this->request(
            $this->contentHost . '/2/files/download',
            ['Dropbox-API-Arg: ' . json_encode(['path' => $path], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)],
            ''
        );
        if ($status !== 200) {
            throw new RuntimeException("Downloading $path failed (HTTP $status)");
        }
        if (strlen((string) $body) > $maxBytes) {
            throw new RuntimeException("$path is too large");
        }
        return (string) $body;
    }

    /** Account name, used by the admin page to confirm the connection works. */
    public function accountName(): string
    {
        $r = $this->rpc('/2/users/get_current_account', null);
        return (string) ($r['name']['display_name'] ?? 'unknown');
    }

    // ---- OAuth -----------------------------------------------------------

    public static function authorizeUrl(string $appKey): string
    {
        return 'https://www.dropbox.com/oauth2/authorize?' . http_build_query([
            'client_id'         => $appKey,
            'response_type'     => 'code',
            'token_access_type' => 'offline',
        ]);
    }

    /** Swap the one-time code from Dropbox for a refresh token. */
    public static function exchangeCode(string $appKey, string $appSecret, string $code, array $hosts = []): string
    {
        $api = $hosts['api'] ?? 'https://api.dropboxapi.com';
        [$status, $body] = http_post($api . '/oauth2/token', [], http_build_query([
            'code'          => trim($code),
            'grant_type'    => 'authorization_code',
            'client_id'     => $appKey,
            'client_secret' => $appSecret,
        ]), 'application/x-www-form-urlencoded');
        $json = json_decode((string) $body, true);
        if ($status !== 200 || empty($json['refresh_token'])) {
            $msg = $json['error_description'] ?? $json['error'] ?? substr((string) $body, 0, 200);
            throw new RuntimeException("Dropbox rejected the code: $msg");
        }
        return $json['refresh_token'];
    }

    private function token(): string
    {
        if ($this->accessToken && time() < $this->accessExpires - 60) {
            return $this->accessToken;
        }
        if (is_file($this->cacheFile)) {
            $c = json_decode((string) file_get_contents($this->cacheFile), true);
            if (!empty($c['token']) && ($c['expires'] ?? 0) > time() + 60) {
                $this->accessToken = $c['token'];
                $this->accessExpires = (int) $c['expires'];
                return $this->accessToken;
            }
        }
        [$status, $body] = http_post($this->apiHost . '/oauth2/token', [], http_build_query([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $this->refreshToken,
            'client_id'     => $this->appKey,
            'client_secret' => $this->appSecret,
        ]), 'application/x-www-form-urlencoded');
        $json = json_decode((string) $body, true);
        if ($status !== 200 || empty($json['access_token'])) {
            $msg = $json['error_description'] ?? $json['error'] ?? substr((string) $body, 0, 200);
            throw new RuntimeException("Could not refresh the Dropbox token: $msg. Reconnect Dropbox on the admin page.");
        }
        $this->accessToken = $json['access_token'];
        $this->accessExpires = time() + (int) ($json['expires_in'] ?? 14400);
        @file_put_contents($this->cacheFile, json_encode(['token' => $this->accessToken, 'expires' => $this->accessExpires]), LOCK_EX);
        @chmod($this->cacheFile, 0600);
        return $this->accessToken;
    }

    private function rpc(string $endpoint, ?array $args, ?string $host = null): array
    {
        $url = ($host ?? $this->apiHost) . $endpoint;
        $payload = $args === null ? 'null' : (string) json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            [$status, $body, $headers] = $this->request($url, ['Content-Type: application/json'], $payload);
            if ($status === 429 || $status >= 500) {
                $wait = (int) ($headers['retry-after'] ?? 0) ?: 2 * $attempt;
                sleep(min($wait, 30));
                continue;
            }
            break;
        }
        $json = json_decode((string) $body, true);
        if ($status !== 200 || !is_array($json)) {
            $summary = is_array($json) ? (string) ($json['error_summary'] ?? '') : substr((string) $body, 0, 300);
            throw new DropboxApiError("Dropbox $endpoint failed (HTTP $status): $summary", $summary);
        }
        return $json;
    }

    /** @return array{0:int,1:string|bool,2:array} */
    private function request(string $url, array $headers, string $body): array
    {
        $headers[] = 'Authorization: Bearer ' . $this->token();
        return http_post($url, $headers, $body);
    }
}

final class DropboxApiError extends RuntimeException
{
    public function __construct(string $message, public string $summary)
    {
        parent::__construct($message);
    }
}

/**
 * Minimal POST helper built on curl.
 * @return array{0:int,1:string|bool,2:array<string,string>} status, body, lower-cased response headers
 */
function http_post(string $url, array $headers, string $body, ?string $contentType = null): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP curl extension is not available on this server.');
    }
    $respHeaders = [];
    if ($contentType) {
        $headers[] = 'Content-Type: ' . $contentType;
    }
    $hasType = false;
    foreach ($headers as $h) {
        if (stripos($h, 'content-type:') === 0) {
            $hasType = true;
        }
    }
    if (!$hasType) {
        // Dropbox content endpoints want an empty body with this type.
        $headers[] = 'Content-Type: application/octet-stream';
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ]);
    $result = curl_exec($ch);
    if ($result === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("Network error contacting $url: $err");
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, $result, $respHeaders];
}

/** Build the configured source, or explain why it can't be built. */
function make_source(): VideoSource
{
    $c = $GLOBALS['CONFIG'];
    if (!empty($c['local_library_path'])) {
        return new LocalSource($c['local_library_path']);
    }
    if (empty($c['dropbox_app_key']) || empty($c['dropbox_app_secret'])) {
        throw new RuntimeException('Add your Dropbox app key and secret to app/config.php.');
    }
    $refresh = dropbox_refresh_token();
    if ($refresh === null) {
        throw new RuntimeException('Dropbox is not connected yet. Open admin.php and follow the "Connect Dropbox" steps.');
    }
    return new DropboxSource($c['dropbox_app_key'], $c['dropbox_app_secret'], $refresh, DATA_DIR . '/dropbox-access.json', $c['_dropbox_hosts'] ?? []);
}

function dropbox_refresh_token(): ?string
{
    $j = read_json(DATA_DIR . '/dropbox-token.json');
    return $j['refresh_token'] ?? null;
}

function save_dropbox_refresh_token(?string $token): void
{
    ensure_data_dir();
    $f = DATA_DIR . '/dropbox-token.json';
    @unlink(DATA_DIR . '/dropbox-access.json');
    @unlink(DATA_DIR . '/links.json');
    if ($token === null) {
        @unlink($f);
        return;
    }
    write_json($f, ['refresh_token' => $token, 'saved' => date('c')]);
    @chmod($f, 0600);
}
