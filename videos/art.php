<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/*
 * Cover art review, for the owner: see which titles have looked-up art, fix a
 * wrong match by searching TVmaze and TMDB, or turn the art off for a title.
 */

header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

if (!is_owner()) {
    header('Location: ' . link_to('admin.php', ['next' => current_return_path() ?? 'art.php']));
    exit;
}
$lib = Library::open();
if (!$lib) {
    not_ready_page();
    exit;
}
$csrf = hash_hmac('sha256', 'videos-art-form', owner_token());
$notice = null;
$error = null;

$tid = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$t = $tid !== '' ? $lib->title($tid) : null;
if ($tid !== '' && !$t) {
    http_response_code(404);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'restore') {
    if (hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $h = hidden_titles();
        $rid = (string) ($_POST['t'] ?? '');
        if (isset($h[$rid])) {
            set_title_hidden(['id' => $rid, 'name' => '', 'section' => ''], false);
            header('Location: ' . link_to('art.php', ['show' => 'hidden', 'restored' => $h[$rid]['name']]));
            exit;
        }
    }
    $error = 'The form expired. Try again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $t) {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $error = 'The form expired. Try again.';
    } else {
        @set_time_limit(60);
        try {
            switch ((string) ($_POST['action'] ?? '')) {
                case 'use':
                    $choice = [
                        'source' => ($_POST['source'] ?? '') === 'tmdb' ? 'tmdb' : 'tvmaze',
                        'kind'   => ($_POST['kind'] ?? '') === 'movie' ? 'movie' : 'tv',
                        'ext_id' => preg_replace('/\D/', '', (string) ($_POST['ext_id'] ?? '')),
                        'name'   => mb_substr((string) ($_POST['name'] ?? ''), 0, 200),
                        'year'   => preg_match('/^\d{4}$/', (string) ($_POST['year'] ?? '')) ? (int) $_POST['year'] : null,
                        'img'    => (string) ($_POST['img'] ?? ''),
                        'link'   => (string) ($_POST['link'] ?? ''),
                    ];
                    $linkHost = strtolower((string) parse_url($choice['link'], PHP_URL_HOST));
                    if (!in_array($linkHost, ['www.themoviedb.org', 'www.tvmaze.com'], true)) {
                        $choice['link'] = '';
                    }
                    if (art_apply($t, $choice, true, art_query($t))) {
                        header('Location: ' . link_to('art.php', ['t' => $t['id'], 'saved' => 1]));
                        exit;
                    } else {
                        $error = 'That picture couldn’t be downloaded. Try another one.';
                    }
                    break;
                case 'hide':
                    set_title_hidden($t, true);
                    header('Location: ' . link_to('art.php', ['show' => 'hidden', 'hid' => $t['name']]));
                    exit;
                case 'none':
                    art_clear($t['id'], 'off', art_query($t), true);
                    $notice = 'Cover art turned off for this title. It shows a plain card unless Dropbox has a picture.';
                    break;
                case 'auto':
                    $all = art_entries(true);
                    unset($all[$t['id']]);
                    save_art_entries($all);
                    $r = art_lookup_title($t);
                    $notice = $r === 'found' ? 'Looked up again and found a match.' : 'Looked up again; no close match. Search below to pick one by hand.';
                    break;
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$entries = art_entries(true);
if (!empty($_GET['saved']) && $t && !$notice && !$error) {
    $notice = 'Saved. The title now shows as “' . $t['name'] . '”, with this match’s description and genres. It stays until you change it here.';
}

function art_source_text(?array $e): string
{
    if (!$e) {
        return 'Not looked up yet';
    }
    $how = !empty($e['pinned']) ? 'chosen by you' : 'automatic';
    return match ($e['status'] ?? '') {
        'found' => sprintf('%s: %s%s (%s)', $e['source'] === 'tmdb' ? 'TMDB' : 'TVmaze', $e['name'], $e['year'] ? ' (' . $e['year'] . ')' : '', $how),
        'off'   => 'Turned off by you',
        default => 'No match found',
    };
}

function art_thumb(array $t): string
{
    return '<span class="thumb">' . poster_html($t) . '</span>';
}

page_top($t ? 'Details: ' . $t['name'] : 'Details and cover art', ['class' => 'admin']);
?>
  <section class="admin-wrap">
    <?php if ($notice): ?><p class="flash flash-ok" role="status"><?= h($notice) ?></p><?php endif; ?>
    <?php if ($error): ?><p class="flash flash-err" role="alert"><?= h($error) ?></p><?php endif; ?>

<?php if ($t):
    $e = $entries[$t['id']] ?? null;
    $fromDropbox = !empty($t['poster']) && empty($t['poster']['still']) && is_file(poster_file($t['id']));
    $q = trim((string) ($_GET['q'] ?? '')) ?: art_query($t);
    $year = isset($_GET['q']) ? (preg_match('/^\d{4}$/', (string) ($_GET['y'] ?? '')) ? (int) $_GET['y'] : null) : ($t['year'] ?? null);
    $results = [];
    $searchError = null;
    try {
        $results = art_search($q, $year, art_kind($t));
    } catch (Throwable $ex) {
        $searchError = $ex->getMessage();
    }
?>
    <p class="kicker"><a href="art.php">All titles</a> · <a href="<?= h(link_to('title.php', ['t' => $t['id']])) ?>">Back to the title</a></p>
    <h1><?= h($t['name']) ?></h1>
    <?php if (!empty($t['orig_name']) && $t['orig_name'] !== $t['name']): ?><p class="hint">Dropbox folder name: <?= h($t['orig_name']) ?></p><?php endif; ?>
    <div class="panel art-current">
      <?= art_thumb($t) ?>
      <div>
        <?php if ($fromDropbox): ?>
          <p><?= h(art_source_text($e)) ?></p>
          <p class="hint">The cover comes from the picture in the Dropbox folder, which always comes first. The match below still gives the description and genres.</p>
        <?php else: ?>
          <p><?= h(art_source_text($e)) ?></p>
        <?php endif; ?>
        <?php $info = title_info($t); if ($info['genres'] || $info['summary'] !== ''): ?>
          <?php if ($info['genres']): ?><p class="genres"><?php foreach ($info['genres'] as $g): ?><span class="genre"><?= h($g) ?></span><?php endforeach; ?></p><?php endif; ?>
          <?php if ($info['summary'] !== ''): ?><p class="hint"><?= h(mb_strimwidth($info['summary'], 0, 300, '…')) ?></p><?php endif; ?>
        <?php endif; ?>
        <div class="btn-row">
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="t" value="<?= h($t['id']) ?>"><input type="hidden" name="action" value="auto"><button class="btn btn-quiet">Look up automatically</button></form>
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="t" value="<?= h($t['id']) ?>"><input type="hidden" name="action" value="none"><button class="btn btn-quiet">No cover art</button></form>
          <form method="post" onsubmit="return confirm('Hide “<?= h(addslashes($t['name'])) ?>” from the library? Nothing is deleted from Dropbox, and you can restore it from the Hidden list.');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="t" value="<?= h($t['id']) ?>"><input type="hidden" name="action" value="hide"><button class="btn btn-quiet">Remove from library</button></form>
        </div>
      </div>
    </div>

    <div class="panel">
      <h2>Pick the right match</h2>
      <form method="get" class="inline-form">
        <input type="hidden" name="t" value="<?= h($t['id']) ?>">
        <label class="visually-hidden" for="q">Search for</label>
        <input id="q" name="q" value="<?= h($q) ?>" placeholder="Title">
        <label class="visually-hidden" for="y">Year</label>
        <input id="y" name="y" value="<?= $year ? (int) $year : '' ?>" placeholder="Year" inputmode="numeric" size="5">
        <button class="btn" type="submit">Search</button>
      </form>
      <p class="hint">Searches TVmaze<?= tmdb_enabled() ? ' and TMDB' : ' (add <code>tmdb_token</code> to config.php to search TMDB too)' ?>. If nothing fits, try a shorter name or leave the year empty.</p>
      <?php if ($searchError): ?>
        <p class="flash flash-err"><?= h($searchError) ?></p>
      <?php elseif (!$results): ?>
        <p>No pictures found for “<?= h($q) ?>”.</p>
      <?php else: ?>
      <ul class="art-pick">
        <?php foreach (array_slice($results, 0, 24) as $c): ?>
        <li>
          <figure>
            <img src="<?= h($c['thumb']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer">
            <figcaption><?= h($c['name']) ?><?= $c['year'] ? ' (' . (int) $c['year'] . ')' : '' ?><br><span class="hint"><?= $c['source'] === 'tmdb' ? 'TMDB ' . ($c['kind'] === 'tv' ? 'TV' : 'film') : 'TVmaze' ?></span></figcaption>
          </figure>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="t" value="<?= h($t['id']) ?>">
            <input type="hidden" name="action" value="use">
            <?php foreach (['source', 'kind', 'ext_id', 'name', 'year', 'img', 'link'] as $k): ?>
            <input type="hidden" name="<?= $k ?>" value="<?= h((string) $c[$k]) ?>">
            <?php endforeach; ?>
            <button class="btn btn-quiet">Use this</button>
          </form>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div>

<?php else:
    $filter = (string) ($_GET['show'] ?? 'missing');
    $rows = [];
    foreach ($lib->data['titles'] as $title) {
        $e = $entries[$title['id']] ?? null;
        $fromDropbox = !empty($title['poster']) && empty($title['poster']['still']);
        $hasArt = $e && ($e['status'] ?? '') === 'found';
        $keep = match ($filter) {
            'auto'  => $hasArt && empty($e['pinned']),
            'all'   => true,
            default => !$hasArt,
        };
        if ($keep) {
            $rows[] = [$title, $e, $fromDropbox];
        }
    }
    usort($rows, fn($a, $b) => [$a[0]['section'], $a[0]['sort']] <=> [$b[0]['section'], $b[0]['sort']]);
?>
    <p class="kicker"><a href="admin.php">Admin</a></p>
    <h1>Details and cover art</h1>
    <p>Each sync looks titles up on TVmaze<?= tmdb_enabled() ? ' and TMDB' : '' ?> and keeps a close match, which gives the title its description, genres and episode summaries, and its cover art when the Dropbox folder has no picture. Check the automatic matches, because a few may be wrong.</p>
    <p class="filter-row">
      <?php foreach (['missing' => 'No match found', 'auto' => 'Automatic matches to check', 'all' => 'Everything', 'hidden' => 'Removed from library'] as $k => $label): ?>
        <?php if ($k === $filter): ?><strong><?= h($label) ?></strong><?php else: ?><a href="<?= h(link_to('art.php', ['show' => $k])) ?>"><?= h($label) ?></a><?php endif; ?>
      <?php endforeach; ?>
    </p>
    <?php if (!empty($_GET['hid'])): ?><p class="flash flash-ok" role="status">“<?= h((string) $_GET['hid']) ?>” is removed from the library. Nothing was deleted from Dropbox. Restore it below if you change your mind.</p><?php endif; ?>
    <?php if (!empty($_GET['restored'])): ?><p class="flash flash-ok" role="status">“<?= h((string) $_GET['restored']) ?>” is back in the library.</p><?php endif; ?>
    <?php if ($filter === 'hidden'): $hiddenList = hidden_titles(); ?>
      <?php if (!$hiddenList): ?>
        <p>Nothing has been removed.</p>
      <?php else: ?>
      <p class="hint">These stay off the site and the Roku, even after syncs. Their files are still in Dropbox.</p>
      <ul class="art-list">
        <?php foreach ($hiddenList as $hid => $row): ?>
        <li>
          <div class="info"><?= h($row['name']) ?> <span class="hint">(<?= h(section_label((string) $row['section'])) ?>)</span></div>
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="t" value="<?= h((string) $hid) ?>"><input type="hidden" name="action" value="restore"><button class="btn btn-quiet">Restore</button></form>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    <?php elseif (!$rows): ?>
      <p>Nothing here.</p>
    <?php else: ?>
    <ul class="art-list">
      <?php foreach ($rows as [$title, $e, $fromDropbox]): ?>
      <li>
        <?= art_thumb($title) ?>
        <div class="info">
          <a href="<?= h(link_to('art.php', ['t' => $title['id']])) ?>"><?= h($title['name']) ?></a><?php if (!empty($title['orig_name']) && $title['orig_name'] !== $title['name']): ?> <span class="hint">(folder: <?= h($title['orig_name']) ?>)</span><?php endif; ?>
          <div class="hint"><?= h(section_label($title['section'])) ?> · <?= h(art_source_text($e)) ?><?= $fromDropbox ? ' · picture from Dropbox' : '' ?><?php if ($e && ($e['status'] ?? '') === 'found'): ?> · <?= ($e['summary'] ?? '') !== '' ? 'description' : 'no description' ?>, <?= !empty($e['genres']) ? h(implode(', ', $e['genres'])) : 'no genres' ?><?php endif; ?><?php if (!empty($e['error'])): ?> · <span class="err">failed: <?= h($e['error']) ?></span><?php endif; ?></div>
        </div>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
<?php endif; ?>
  </section>
<?php
page_bottom();
