<?php
declare(strict_types=1);

function cfg(string $key, $default = null)
{
    return $GLOBALS['CONFIG'][$key] ?? $default;
}

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Relative link with a query string, dropping empty values. */
function link_to(string $page, array $params = []): string
{
    $params = array_filter($params, fn($v) => $v !== null && $v !== '' && $v !== false);
    return $page . ($params ? '?' . http_build_query($params) : '');
}

// ---- Files ----------------------------------------------------------------

function ensure_data_dir(): void
{
    if (!is_dir(DATA_DIR) && !@mkdir(DATA_DIR, 0755, true) && !is_dir(DATA_DIR)) {
        throw new RuntimeException('Cannot create the data folder: ' . DATA_DIR);
    }
    $ht = DATA_DIR . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
}

function read_json(string $file, $default = [])
{
    if (!is_file($file)) {
        return $default;
    }
    $j = json_decode((string) file_get_contents($file), true);
    return is_array($j) ? $j : $default;
}

/** Write JSON through a temporary file, so readers never see half a file. */
function write_json(string $file, $data): void
{
    ensure_data_dir();
    $tmp = $file . '.tmp' . getmypid();
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false || file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException("Could not save $file");
    }
}

function log_line(string $msg): void
{
    if (!is_dir(DATA_DIR)) {
        return;
    }
    $f = DATA_DIR . '/sync.log';
    if (is_file($f) && filesize($f) > 100_000) {
        $lines = file($f) ?: [];
        file_put_contents($f, implode('', array_slice($lines, -300)));
    }
    @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

function recent_log(int $n = 20): array
{
    $f = DATA_DIR . '/sync.log';
    return is_file($f) ? array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: [], -$n) : [];
}

// ---- Who is watching --------------------------------------------------------

function is_https(): bool
{
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

function cookie_path(): string
{
    return rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
}

function set_cookie(string $name, string $value, int $days): void
{
    setcookie($name, $value, [
        'expires'  => $days > 0 ? time() + $days * 86400 : time() - 3600,
        'path'     => cookie_path(),
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function admin_password_usable(): bool
{
    $p = (string) cfg('admin_password', '');
    return CONFIG_LOADED && strlen($p) >= 8 && $p !== 'change-me-to-something-long';
}

function family_password_usable(): bool
{
    $p = (string) cfg('family_password', '');
    return CONFIG_LOADED && strlen($p) >= 4 && $p !== 'change-me';
}

/** Derived from the admin password, so changing it signs out every browser. */
function owner_token(): string
{
    return admin_password_usable() ? hash_hmac('sha256', 'videos-owner-v1', (string) cfg('admin_password')) : '';
}

/**
 * Derived from the family password, so changing it signs out every browser
 * and the Roku channel. The Roku channel sends it as its key.
 */
function family_token(): string
{
    return family_password_usable() ? hash_hmac('sha256', 'videos-family-v1', (string) cfg('family_password')) : '';
}

/**
 * Signed in as admin: in a browser (cookie), or a Roku channel that signed in
 * with the admin password (its X-Video-Key header is then the owner token).
 */
function is_owner(): bool
{
    $t = owner_token();
    if ($t === '') {
        return false;
    }
    return hash_equals($t, (string) ($_COOKIE['videos_owner'] ?? ''))
        || hash_equals($t, (string) ($_SERVER['HTTP_X_VIDEO_KEY'] ?? ''));
}

/** Signed in with the family password (in a browser or the Roku channel), or as the owner. */
function is_family(): bool
{
    if (is_owner()) {
        return true;
    }
    $t = family_token();
    if ($t === '') {
        return false;
    }
    $given = (string) ($_COOKIE['videos_access'] ?? $_SERVER['HTTP_X_VIDEO_KEY'] ?? $_GET['key'] ?? '');
    return $given !== '' && hash_equals($t, $given);
}

function set_owner_cookie(bool $on): void
{
    set_cookie('videos_owner', $on ? owner_token() : '', $on ? 365 : 0);
}

function set_family_cookie(bool $on): void
{
    set_cookie('videos_access', $on ? family_token() : '', $on ? max(1, (int) cfg('remember_days', 365)) : 0);
}

/** Slow down password guessing a little. */
function failed_attempt_pause(): void
{
    usleep(random_int(800000, 1500000));
}

/** Send a visitor who hasn't signed in to the password page, and stop. */
function require_family(): void
{
    if (is_family()) {
        return;
    }
    header('Cache-Control: no-store');
    header('Location: ' . link_to('signin.php', ['next' => current_return_path()]));
    exit;
}

/** For the JSON and media endpoints: a plain 403 instead of a redirect. */
function require_family_api(): void
{
    if (!is_family()) {
        http_response_code(403);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(['error' => 'Sign in with the family password first.']);
        exit;
    }
}

/**
 * A page on this site to come back to after signing in, or null. Only plain
 * pages are accepted, so the sign-in can't be used to send someone elsewhere.
 */
function safe_return_path($p): ?string
{
    $p = (string) $p;
    return preg_match('~^(index|section|title|watch|admin)\.php(\?[^\s<>"\'\\\\]*)?$~D', $p) ? $p : null;
}

function current_return_path(): ?string
{
    $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
    return safe_return_path($page . ($qs !== '' ? '?' . $qs : ''));
}

// ---- Bits of pages ------------------------------------------------------------

/** Address of a file or folder on the Dropbox website (works only for the account owner). */
function dropbox_web_url(string $path, bool $preview = false): string
{
    $parts = array_map('rawurlencode', array_values(array_filter(explode('/', $path), fn($x) => $x !== '')));
    if ($preview && $parts) {
        $file = array_pop($parts);
        return 'https://www.dropbox.com/home/' . implode('/', $parts) . '?preview=' . $file;
    }
    return 'https://www.dropbox.com/home/' . implode('/', $parts);
}

function poster_url(array $t): ?string
{
    $dropbox = !empty($t['poster']) && is_file(poster_file($t['id']))
        ? 'poster.php?t=' . rawurlencode($t['id']) . '&v=' . substr(md5($t['poster']['rev']), 0, 8) : null;
    $e = art_entries()[$t['id']] ?? null;
    $art = $e && ($e['status'] ?? '') === 'found' && is_file(art_image_file($t['id']))
        ? 'poster.php?t=' . rawurlencode($t['id']) . '&a=1&v=' . substr(md5((string) $e['img']), 0, 8) : null;
    // A real picture in the Dropbox folder comes first, then cover art from
    // TVmaze or TMDB, and a frame grabbed from the video only as a last resort.
    if ($dropbox && empty($t['poster']['still'])) {
        return $dropbox;
    }
    return $art ?? $dropbox;
}

/** The poster, or a plain coloured card with the name when there isn't one. */
function poster_html(array $t, bool $detail = false): string
{
    $url = poster_url($t);
    if ($url) {
        $alt = $detail ? 'Poster for ' . $t['name'] : '';
        return '<img src="' . h($url) . '" alt="' . h($alt) . '" loading="' . ($detail ? 'eager' : 'lazy') . '" decoding="async">';
    }
    $tone = hexdec(substr($t['id'], 0, 2)) % 6;
    return '<span class="blank tone-' . $tone . '"' . ($detail ? '' : ' aria-hidden="true"') . '>'
        . '<span class="blank-title">' . h(mb_strimwidth((string) $t['name'], 0, 70, '…')) . '</span>'
        . '<span class="blank-kind">' . h(section_label($t['section'])) . '</span>'
        . '</span>';
}

function section_label(string $key): string
{
    return (string) (cfg('sections')[$key]['label'] ?? ucfirst($key));
}

/** "12 episodes" or "1 h 32 min"-style line under a card. */
function title_meta(array $t): string
{
    $n = count($t['videos']);
    $bits = [];
    if ($t['year']) {
        $bits[] = (string) $t['year'];
    }
    if ($n > 1) {
        $bits[] = $n . ' videos';
    }
    return implode(' · ', $bits);
}

function title_card(array $t): string
{
    $meta = title_meta($t);
    $done = is_watched($t['id']);
    return '<li class="card' . ($done ? ' is-watched' : '') . '" data-title="' . h($t['id']) . '"><a href="' . h(link_to('title.php', ['t' => $t['id']])) . '">'
        . '<span class="cover">' . poster_html($t) . '</span>'
        . '<span class="card-title">' . h($t['name']) . '</span>'
        . ($meta !== '' ? '<span class="card-author">' . h($meta) . '</span>' : '')
        . ($done ? '<span class="card-progress card-done">' . check_icon() . 'Watched</span>' : '')
        . '</a></li>';
}

function nice_size(int $bytes): string
{
    if ($bytes >= 1_000_000_000) {
        return number_format($bytes / 1_000_000_000, 1) . ' GB';
    }
    return number_format(max(1, $bytes / 1_000_000)) . ' MB';
}

function nice_date(?string $d): ?string
{
    $t = $d ? strtotime($d) : false;
    return $t ? date('F j, Y', $t) : null;
}

function play_icon(): string
{
    return '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M8 5.5v13l10.5-6.5z" fill="currentColor"/></svg>';
}

function search_icon(): string
{
    return '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5" fill="none" stroke="currentColor" stroke-width="2"/><path d="M15.5 15.5 21 21" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';
}

function asset_version(string $file): string
{
    return h((string) @filemtime(APP_ROOT . '/assets/' . $file));
}

function page_top(string $title, array $opts = []): void
{
    $site = (string) cfg('site_title', 'Video Library');
    $full = $title === '' ? $site : "$title – $site";
    $q = (string) ($opts['q'] ?? '');
    $active = $opts['active'] ?? '';
    $showNav = $opts['nav'] ?? true;
    $bodyClass = $opts['class'] ?? '';
    $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    ?>
<!doctype html>
<html lang="en" data-owner="<?= is_owner() ? '1' : '0' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($full) ?></title>
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#1f6a58">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Literata:opsz,wght@7..72,400;7..72,500;7..72,600&family=Public+Sans:wght@400;500;600&display=swap">
<link rel="stylesheet" href="assets/style.css?v=<?= asset_version('style.css') ?>">
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
</head>
<body class="<?= h($bodyClass) ?>">
<a class="skip" href="#main">Skip to content</a>
<header class="masthead">
  <div class="masthead-inner">
    <a class="brand" href="index.php"><span class="brand-mark" aria-hidden="true"></span><?= h($site) ?></a>
    <?php if ($showNav): ?>
    <form class="search search-compact" action="index.php" method="get" role="search">
      <label class="visually-hidden" for="q-top">Search the videos</label>
      <input id="q-top" name="q" type="search" value="<?= h($q) ?>" placeholder="Search titles and episodes" autocomplete="off">
      <button type="submit" aria-label="Search"><?= search_icon() ?></button>
    </form>
    <nav class="mainnav" aria-label="Sections">
      <?php foreach ((array) cfg('sections', []) as $key => $sec): ?>
      <a href="<?= h(link_to('section.php', ['s' => $key])) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>><?= h($sec['label'] ?? $key) ?></a>
      <?php endforeach; ?>
      <?php if ($page !== 'admin.php'): ?>
      <?php if (is_owner()): ?><a class="nav-account" href="admin.php">Admin</a><?php else: ?><a class="nav-account" href="signin.php?out=1">Sign out</a><?php endif; ?>
      <?php endif; ?>
    </nav>
    <?php endif; ?>
  </div>
</header>
<main id="main">
<?php
}

function page_bottom(array $scripts = []): void
{
    $state = read_json(STATE_FILE);
    $when = nice_date($state['last_change'] ?? null);
    ?>
</main>
<footer class="foot">
  <p><?= h(cfg('site_title')) ?>.<?php if ($when): ?> Catalogue last updated <?= h($when) ?>.<?php endif; ?></p>
  <?php if (cfg('cover_art_lookup', true)): ?>
  <p class="credits">
    <?php if (tmdb_enabled() && is_file(APP_ROOT . '/assets/tmdb-logo.svg')): ?><a href="https://www.themoviedb.org/" rel="noopener"><img class="tmdb-logo" src="assets/tmdb-logo.svg" alt="TMDB" width="90" height="12"></a><?php endif; ?>
    <?php if (tmdb_enabled()): ?>Descriptions, genres and some cover art come from <a href="https://www.themoviedb.org/" rel="noopener">TMDB</a> and <a href="https://www.tvmaze.com/" rel="noopener">TVmaze</a>. <?= h(TMDB_NOTICE) ?><?php else: ?>Descriptions, genres and some cover art come from <a href="https://www.tvmaze.com/" rel="noopener">TVmaze</a>.<?php endif; ?>
    <?php if (omdb_enabled()): ?>Rotten Tomatoes scores come from <a href="https://www.omdbapi.com/" rel="noopener">OMDb</a> (<a href="https://creativecommons.org/licenses/by-nc/4.0/" rel="noopener">CC BY-NC 4.0</a>).<?php endif; ?>
  </p>
  <?php endif; ?>
</footer>
<script src="assets/site.js?v=<?= asset_version('site.js') ?>" defer></script>
<?php foreach ($scripts as $s): ?>
<script src="assets/<?= h($s) ?>?v=<?= asset_version($s) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

function not_ready_page(): void
{
    page_top('Not set up yet', ['nav' => false]);
    echo '<section class="empty"><h1>The library hasn\'t been loaded yet</h1>';
    if (!CONFIG_LOADED) {
        echo '<p>Copy <code>app/config.sample.php</code> to <code>app/config.php</code> and fill in your settings.</p>';
    } else {
        echo '<p>Sign in to the <a href="admin.php">admin page</a>, connect Dropbox and run the first sync.</p>';
    }
    echo '</section>';
    page_bottom();
}

/** One video in an episode list. Videos browsers can't play are listed but not linked. */
function episode_row(array $v, ?array $t, bool $withTitle = false, ?array $info = null): string
{
    $num = $v['episode'] !== null ? (string) $v['episode'] : '';
    // "Episode 3" gives way to the real name when the TV listings have it.
    $name = $info && $info['name'] !== '' && is_generic_episode_name((string) $v['name']) ? $info['name'] : $v['name'];
    $label = h($name);
    if ($info && $info['summary'] !== '') {
        $label .= '<span class="ep-sum">' . h($info['summary']) . '</span>';
    }
    if ($withTitle && $t) {
        $label = '<span class="ep-show">' . h($t['name']) . ($v['group'] !== '' ? ' · ' . h($v['group']) : '') . '</span>' . $label;
    }
    $inner = '<span class="ep-n">' . h($num) . '</span><span class="ep-name">' . $label . '</span>';
    if ($v['playable']) {
        return '<a class="ep" href="' . h(link_to('watch.php', ['v' => $v['id']])) . '" data-video="' . h($v['id']) . '">'
            . $inner . '<span class="ep-state" data-state></span>'
            . '<span class="ep-play" aria-hidden="true">' . play_icon() . '</span></a>';
    }
    $note = '<span class="ep-note">Not converted yet</span>';
    if (is_owner()) {
        $note .= ' <a class="ep-dbx" href="' . h(dropbox_web_url($v['path'], true)) . '" target="_blank" rel="noopener">Open in Dropbox</a>';
    }
    return '<div class="ep ep-off">' . $inner . '<span class="ep-state">' . $note . '</span></div>';
}

/**
 * Where the player streams a video from. Dropbox links last four hours, so
 * one is kept for three and a half and shared by everyone watching.
 * @return array{url:string,expires:int}
 */
function stream_link(array $video, bool $fresh = false): array
{
    $file = DATA_DIR . '/links.json';
    $links = read_json($file);
    $now = time();
    $hit = $links[$video['id']] ?? null;
    if (!$fresh && $hit && ($hit['path'] ?? '') === $video['path'] && $hit['expires'] > $now + 1800) {
        return ['url' => $hit['url'], 'expires' => (int) $hit['expires']];
    }
    $got = make_source()->streamUrl($video['path']);
    foreach ($links as $id => $l) {
        if (($l['expires'] ?? 0) < $now + 1800) {
            unset($links[$id]);
        }
    }
    $links[$video['id']] = ['url' => $got['url'], 'expires' => $got['expires'], 'path' => $video['path']];
    write_json($file, $links);
    @chmod($file, 0600);
    return $got;
}

/** This site's address, for links the Roku channel follows. */
function site_base_url(): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host) ?? 'localhost';
    return (is_https() ? 'https' : 'http') . '://' . $host . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
}

function json_out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** SubRip (.srt) subtitles turned into WebVTT, which browsers and Roku read. */
function srt_to_vtt(string $srt): string
{
    if (str_starts_with($srt, "\xEF\xBB\xBF")) {
        $srt = substr($srt, 3);
    }
    if (!mb_check_encoding($srt, 'UTF-8')) {
        $srt = mb_convert_encoding($srt, 'UTF-8', 'Windows-1252');
    }
    $srt = str_replace(["\r\n", "\r"], "\n", $srt);
    if (str_starts_with(ltrim($srt), 'WEBVTT')) {
        return $srt;
    }
    $srt = preg_replace('/(\d{2}:\d{2}:\d{2}),(\d{3})/', '$1.$2', $srt) ?? $srt;
    return "WEBVTT\n\n" . trim($srt) . "\n";
}

/** A person's name, linking to every title in the library with them. */
function person_link(string $name): string
{
    return '<a href="' . h(link_to('person.php', ['n' => $name])) . '">' . h($name) . '</a>';
}
