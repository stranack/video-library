<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

require_family();
header('Cache-Control: private, no-cache');
$lib = Library::open();
if (!$lib) {
    not_ready_page();
    exit;
}
$v = $lib->video((string) ($_GET['v'] ?? ''));
$t = $v ? $lib->title($v['title']) : null;
if (!$v || !$t || !$v['playable']) {
    http_response_code(404);
    page_top('Not available');
    echo '<section class="empty"><h1>That video can’t be played here</h1><p>It may have been moved in Dropbox, or not converted for the web yet. <a href="index.php">Back to the library</a></p></section>';
    page_bottom();
    exit;
}
$next = $lib->next($v);
$single = count($t['videos']) === 1;
$heading = $single ? $t['name'] : $v['name'];
$sub = $single ? '' : $t['name'] . ($v['group'] !== '' ? ' · ' . $v['group'] : '') . ($v['episode'] !== null ? ' · Episode ' . $v['episode'] : '');
$posterUrl = poster_url($t);

page_top($single ? $t['name'] : $v['name'] . ' – ' . $t['name'], ['active' => $t['section'], 'class' => 'watching']);
?>
  <section class="player-wrap">
    <div class="player" data-player
         data-video="<?= h($v['id']) ?>"
         data-title="<?= h($t['id']) ?>"
         data-name="<?= h($heading) ?>"
         data-sub="<?= h($sub) ?>"
         data-poster="<?= h((string) $posterUrl) ?>"
         <?php if ($next): ?>data-next="<?= h(link_to('watch.php', ['v' => $next['id']])) ?>" data-next-name="<?= h($next['name']) ?>"<?php endif; ?>
         <?php if (is_owner()): ?>data-owner="1" data-dropbox="<?= h(dropbox_web_url($v['path'], true)) ?>"<?php endif; ?>>
      <video controls playsinline preload="metadata">
        <?php foreach ($v['subs'] as $i => $s): ?>
        <track kind="subtitles" src="<?= h(link_to('subs.php', ['v' => $v['id'], 'i' => (string) $i])) ?>" srclang="<?= h(strtolower(substr($s['lang'] ?: 'en', 0, 2))) ?>" label="<?= h($s['lang'] ?: 'Subtitles') ?>"<?= $i === 0 ? ' default' : '' ?>>
        <?php endforeach; ?>
      </video>
      <div class="player-msg" data-msg hidden></div>
      <div class="next-up" data-next-up hidden>
        <p>Up next: <strong data-next-label></strong></p>
        <p class="btn-row"><a class="btn" data-next-go href="#">Play now</a> <button class="btn btn-quiet" type="button" data-next-cancel>Cancel</button></p>
      </div>
    </div>
    <div class="player-info">
      <div>
        <h1 class="watch-title"><?= h($heading) ?></h1>
        <?php if ($sub !== ''): ?><p class="watch-sub"><a href="<?= h(link_to('title.php', ['t' => $t['id']])) ?>"><?= h($t['name']) ?></a><?= h(substr($sub, strlen($t['name']))) ?></p><?php endif; ?>
      </div>
      <div class="btn-row">
        <a class="btn btn-quiet" href="<?= h(link_to('title.php', ['t' => $t['id']])) ?>"><?= $single ? 'Details' : 'All episodes' ?></a>
        <?php if ($next): ?><a class="btn btn-quiet" href="<?= h(link_to('watch.php', ['v' => $next['id']])) ?>">Next: <?= h(mb_strimwidth($next['name'], 0, 40, '…')) ?></a><?php endif; ?>
      </div>
    </div>
  </section>
<?php
page_bottom(['player.js']);
