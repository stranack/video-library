<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

session_name('videos_admin');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

$signedIn = !empty($_SESSION['admin']);
$notice = null;
$error = null;
$syncResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $csrfOk = hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''));

    if ($action === 'login') {
        if (admin_password_usable() && hash_equals((string) cfg('admin_password'), (string) ($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            set_owner_cookie(true);
            header('Location: ' . (safe_return_path($_POST['next'] ?? '') ?? 'admin.php'));
            exit;
        }
        failed_attempt_pause();
        $error = 'That password is not correct.';
    } elseif (!$csrfOk) {
        $error = 'The form expired. Try again.';
    } elseif ($signedIn) {
        try {
            switch ($action) {
                case 'logout':
                    set_owner_cookie(false);
                    $_SESSION = [];
                    session_destroy();
                    header('Location: admin.php');
                    exit;
                case 'connect':
                    $token = DropboxSource::exchangeCode(cfg('dropbox_app_key'), cfg('dropbox_app_secret'), (string) ($_POST['code'] ?? ''), cfg('_dropbox_hosts', []));
                    save_dropbox_refresh_token($token);
                    $who = '';
                    try {
                        $src = make_source();
                        $who = $src instanceof DropboxSource ? ' as ' . $src->accountName() : '';
                    } catch (Throwable $e) {
                        // The account name is only a courtesy.
                    }
                    $notice = 'Dropbox connected' . $who . '. Run a sync to load the library.';
                    break;
                case 'disconnect':
                    save_dropbox_refresh_token(null);
                    $notice = 'Dropbox disconnected. The catalogue on the site stays, but videos won’t play until you reconnect.';
                    break;
                case 'sync':
                case 'sync-force':
                    @set_time_limit(60);
                    $syncResult = (new Sync(make_source()))->run(20.0, $action === 'sync-force');
                    if (($syncResult['status'] ?? '') === 'error') {
                        $error = $syncResult['error'];
                    }
                    break;
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$signedIn = !empty($_SESSION['admin']);
page_top('Admin', ['nav' => $signedIn, 'class' => 'admin']);
?>
  <section class="admin-wrap">
    <h1>Video library admin</h1>

    <?php if ($notice): ?><p class="flash flash-ok" role="status"><?= h($notice) ?></p><?php endif; ?>
    <?php if ($error): ?><p class="flash flash-err" role="alert"><?= h($error) ?></p><?php endif; ?>

<?php if (!$signedIn): ?>
    <?php if (!CONFIG_LOADED): ?>
      <p>Copy <code>app/config.sample.php</code> to <code>app/config.php</code> and set an admin password first.</p>
    <?php elseif (!admin_password_usable()): ?>
      <p>Set <code>admin_password</code> in <code>app/config.php</code> to something at least 8 characters long (not the sample value), then reload this page.</p>
    <?php else: ?>
      <form method="post" class="panel login">
        <input type="hidden" name="action" value="login">
        <?php if ($next = safe_return_path($_GET['next'] ?? $_POST['next'] ?? '')): ?><input type="hidden" name="next" value="<?= h($next) ?>"><?php endif; ?>
        <label for="pw">Admin password</label>
        <input id="pw" type="password" name="password" autocomplete="current-password" required autofocus>
        <button type="submit" class="btn">Sign in</button>
      </form>
    <?php endif; ?>
<?php else:
    $state = read_json(STATE_FILE);
    $lib = Library::open();
    $stats = $lib ? $lib->stats() : null;
    $connected = dropbox_refresh_token() !== null;
    $usingLocal = !empty(cfg('local_library_path'));
    $haveKeys = cfg('dropbox_app_key') && cfg('dropbox_app_secret');
    $posterCount = is_dir(POSTER_DIR) ? count(glob(POSTER_DIR . '/*.jpg') ?: []) : 0;
    $missing = array_filter(['curl', 'gd', 'json', 'mbstring'], fn($e) => !extension_loaded($e));
    $base = site_base_url();
    $csrf = h($_SESSION['csrf']);
?>
    <div class="panel">
      <h2>Status</h2>
      <dl class="status">
        <div><dt>Source</dt><dd><?= $usingLocal ? h('Folder on this server: ' . cfg('local_library_path')) : ($connected ? 'Dropbox' : 'Dropbox not connected') ?></dd></div>
        <div><dt>Folders</dt><dd><?php foreach ((array) cfg('sections', []) as $k => $s): $found = $lib ? ($lib->section((string) $k)['found'] ?? null) : null; ?><?= h($s['label']) ?>: <code><?= h($s['path']) ?></code><?= $found === false ? ' (not in Dropbox yet)' : '' ?><br><?php endforeach; ?></dd></div>
        <div><dt>Library</dt><dd><?= $stats ? h(sprintf('%s titles, %s videos (%s)', number_format($stats['titles']), number_format($stats['videos']), nice_size($stats['bytes']))) : 'Not synced yet' ?></dd></div>
        <?php if ($stats): ?>
        <div><dt>Plays in a browser</dt><dd><?= number_format($stats['playable']) ?> videos<?php if ($stats['needs_conversion']): ?>; <?= number_format($stats['needs_conversion']) ?> still need converting (see below)<?php endif; ?></dd></div>
        <?php endif; ?>
        <div><dt>Posters</dt><dd><?= number_format($posterCount) ?><?php if (!empty($state['pending'])): ?> (<?= (int) $state['pending'] ?> still to fetch)<?php endif; ?><?php if (!empty($state['failed'])): ?>, <?= count($state['failed']) ?> unavailable<?php endif; ?></dd></div>
        <?php if (cfg('cover_art_lookup', true)):
            $artAll = art_entries();
            $artFound = array_filter($artAll, fn($e) => ($e['status'] ?? '') === 'found');
            $withDesc = count(array_filter($artFound, fn($e) => ($e['summary'] ?? '') !== ''));
            $withGenres = count(array_filter($artFound, fn($e) => !empty($e['genres'])));
            $withPeople = count(array_filter($artFound, fn($e) => !empty($e['cast']) || !empty($e['directors']) || !empty($e['creators'])));
            $noDetails = count(array_filter($artFound, fn($e) => ($e['meta_v'] ?? 0) < META_VERSION));
            $artNone = count(array_filter($artAll, fn($e) => in_array($e['status'] ?? '', ['none', 'off'], true)));
            $artErr = array_filter($artAll, fn($e) => !empty($e['error']));
        ?>
        <div><dt>Details and cover art</dt><dd>
          <?= number_format(count($artFound)) ?> titles matched: <?= $withDesc ?> with a description, <?= $withGenres ?> with genres, <?= $withPeople ?> with director or cast<?php if ($noDetails): ?>, <?= $noDetails ?> waiting for details<?php endif; ?>.
          <?php if ($artNone): ?><?= $artNone ?> with no match.<?php endif; ?>
          <?php if (!empty($state['art_pending'])): ?><?= (int) $state['art_pending'] ?> still to look up.<?php endif; ?>
          TVmaze is on<?= tmdb_enabled() ? ', TMDB is on' : '; TMDB is off until you add <code>tmdb_token</code> to config.php' ?>.
          <a href="art.php">Review matches</a>
          <?php if ($artErr): $first = reset($artErr); ?><br><span class="err"><?= count($artErr) ?> failed lookups, retried after a day. Latest: <?= h((string) $first['error']) ?></span><?php endif; ?>
        </dd></div>
        <?php
            $rtFound = array_filter($artFound, fn($e) => isset($e['rt']));
            $rtChecked = array_filter($artFound, fn($e) => !empty($e['rt_at']));
            $rtErr = array_filter($artFound, fn($e) => !empty($e['rt_error']));
            $rtUse = omdb_usage();
        ?>
        <div><dt>Rotten Tomatoes</dt><dd>
          <?php if (omdb_enabled()): ?>
          <?= count($rtFound) ?> <?= count($rtFound) === 1 ? 'title has' : 'titles have' ?> a score, <?= count($rtChecked) - count($rtFound) ?> checked with none<?php if (!empty($state['rt_pending'])): ?>; <?= (int) $state['rt_pending'] ?> still to check<?php endif; ?>.
          OMDb requests today: <?= (int) $rtUse['count'] ?> of <?= RT_PER_DAY ?><?= $rtUse['full'] ? ' (OMDb says the daily limit is reached)' : '' ?>.
          <?php if ($rtErr): $first = reset($rtErr); ?><br><span class="err"><?= count($rtErr) ?> failed, retried after a day. Latest: <?= h((string) $first['rt_error']) ?></span><?php endif; ?>
          <?php else: ?>
          Off until you add <code>omdb_key</code> to config.php.
          <?php endif; ?>
        </dd></div>
        <?php endif; ?>
        <div><dt>Last checked</dt><dd><?= !empty($state['last_check']) ? h(date('M j, Y g:i a', strtotime($state['last_check']))) : 'Never' ?></dd></div>
        <div><dt>Library changed</dt><dd><?= !empty($state['last_change']) ? h(date('M j, Y g:i a', strtotime($state['last_change']))) : 'Never' ?></dd></div>
        <?php if (!empty($state['last_error'])): ?><div><dt>Last error</dt><dd class="err"><?= h($state['last_error']) ?></dd></div><?php endif; ?>
        <div><dt>Family password</dt><dd><?= family_password_usable() ? 'Set' : '<span class="err">Not set: nobody but you can watch</span>' ?></dd></div>
        <div><dt>PHP</dt><dd><?= h(PHP_VERSION) ?><?= $missing ? ', missing: ' . h(implode(', ', $missing)) : ', all needed extensions present' ?></dd></div>
      </dl>
    </div>

    <?php if (!$usingLocal): ?>
    <div class="panel">
      <h2>Dropbox</h2>
      <?php if (!$haveKeys): ?>
        <p>Add <code>dropbox_app_key</code> and <code>dropbox_app_secret</code> to <code>app/config.php</code>, then reload this page. The README explains how to create the Dropbox app.</p>
      <?php elseif (!$connected): ?>
        <ol class="steps">
          <li><a href="<?= h(DropboxSource::authorizeUrl(cfg('dropbox_app_key'))) ?>" target="_blank" rel="noopener">Open Dropbox’s permission page</a> in a new tab and click <strong>Allow</strong>.</li>
          <li>Dropbox shows an access code. Copy it.</li>
          <li>Paste it here:</li>
        </ol>
        <form method="post" class="inline-form">
          <input type="hidden" name="csrf" value="<?= $csrf ?>">
          <input type="hidden" name="action" value="connect">
          <label class="visually-hidden" for="code">Access code from Dropbox</label>
          <input id="code" name="code" required autocomplete="off" placeholder="Access code">
          <button type="submit" class="btn">Connect Dropbox</button>
        </form>
      <?php else: ?>
        <p>Connected, with read-only access.</p>
        <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="disconnect"><button class="btn btn-quiet">Disconnect</button></form>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($connected || $usingLocal): ?>
    <div class="panel">
      <h2>Sync</h2>
      <?php if ($syncResult && ($syncResult['status'] ?? '') !== 'error'): ?>
        <p class="flash flash-ok" role="status">
          <?= $syncResult['status'] === 'busy' ? 'A sync is already running. Wait a minute and try again.' : h(sprintf(
              '%s%d posters fetched, %d unavailable.%s %d still to do.',
              !empty($syncResult['updated']) ? 'Library updated. ' : 'No changes in the folders. ',
              $syncResult['posters_fetched'] ?? 0, $syncResult['posters_failed'] ?? 0,
              isset($syncResult['art_found']) ? sprintf(' Details: %d matched, %d not found, %d failed.', $syncResult['art_found'], $syncResult['art_none'], $syncResult['art_errors'] ?? 0) : '',
              $syncResult['pending'] ?? 0
          )) ?>
        </p>
      <?php endif; ?>
      <?php $more = $syncResult && !empty($syncResult['pending']) && ($syncResult['status'] ?? '') === 'ok'; ?>
      <p>A sync reads the video folders, fetches new posters, and looks up descriptions, genres and missing cover art. Each click runs for up to 20 seconds<?= $more ? ', and this page keeps going on its own until every poster is in' : '' ?>.</p>
      <div class="btn-row">
        <form method="post" <?= $more ? 'data-autocontinue' : '' ?>><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="sync"><button class="btn"><?= $more ? 'Continue sync' : 'Sync now' ?></button></form>
        <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="sync-force"><button class="btn btn-quiet">Full refresh</button></form>
      </div>
      <p class="hint">Full refresh rebuilds the library and retries posters that failed before.</p>
    </div>
    <?php endif; ?>

    <?php $todo = $lib ? $lib->needingConversion() : []; if ($todo): ?>
    <div class="panel">
      <h2>Waiting for conversion</h2>
      <p class="hint">These videos are .avi, .mkv, DVD (.vob) or another type browsers can’t play. Run <code>tools/convert_videos.py</code> on your computer to make .mp4 copies; once Dropbox has uploaded them, the next sync swaps them in.</p>
      <ul class="series-flags">
        <?php foreach (array_slice($todo, 0, 40) as $row): ?>
        <li><a href="<?= h(link_to('title.php', ['t' => $row['title']['id']])) ?>"><?= h($row['title']['name']) ?></a> <span class="hint">(<?= h(section_label($row['title']['section'])) ?>): <?= (int) $row['count'] ?> of <?= (int) $row['of'] ?></span></li>
        <?php endforeach; ?>
      </ul>
      <?php if (count($todo) > 40): ?><p class="hint"><?= count($todo) - 40 ?> more titles not shown.</p><?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="panel">
      <h2>Hourly updates</h2>
      <p>In cPanel, open <strong>Cron Jobs</strong>, choose <strong>Once Per Hour</strong>, and use this command:</p>
      <pre class="cmd"><code>php -q <?= h(APP_DIR . '/sync.php') ?> --quiet</code></pre>
      <?php if (cfg('cron_key')): ?>
      <p>Or have a web cron service visit this address every hour:</p>
      <pre class="cmd"><code><?= h($base . '/cron.php?key=' . cfg('cron_key')) ?></code></pre>
      <?php endif; ?>
    </div>

    <div class="panel">
      <h2>Roku</h2>
      <p>The Roku channel asks for this address and the family password:</p>
      <pre class="cmd"><code><?= h($base) ?></code></pre>
    </div>

    <?php $log = recent_log(15); if ($log): ?>
    <div class="panel">
      <h2>Recent activity</h2>
      <pre class="log"><?= h(implode("\n", array_reverse($log))) ?></pre>
    </div>
    <?php endif; ?>

    <form method="post" class="signout"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="logout"><button class="link-btn">Sign out</button></form>
<?php endif; ?>
  </section>
<?php
page_bottom();
