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
$q = trim((string) ($_GET['q'] ?? ''));

if ($q !== '') {
    $found = $lib->search($q);
    page_top('Search: ' . $q, ['q' => $q]);
    ?>
  <div class="results-head">
    <h1>Results for “<?= h($q) ?>”</h1>
    <p class="count"><?= count($found['titles']) ?> <?= count($found['titles']) === 1 ? 'title' : 'titles' ?><?php if ($found['episodes']): ?>, <?= count($found['episodes']) ?> <?= count($found['episodes']) === 1 ? 'episode' : 'episodes' ?><?php endif; ?></p>
  </div>
  <?php if ($found['titles']): ?>
  <ul class="grid"><?php foreach ($found['titles'] as $t) { echo title_card($t); } ?></ul>
  <?php endif; ?>
  <?php if ($found['episodes']): ?>
  <section class="results">
    <div class="section-head"><h2>Episodes</h2></div>
    <ol class="episodes">
      <?php foreach ($found['episodes'] as $v): $t = $lib->title($v['title']); ?>
      <li><?= episode_row($v, $t, true) ?></li>
      <?php endforeach; ?>
    </ol>
  </section>
  <?php endif; ?>
  <?php if (!$found['titles'] && !$found['episodes']): ?>
  <section class="empty"><h1>Nothing matched</h1><p>Try fewer words, or part of a name.</p></section>
  <?php endif; ?>
<?php
    page_bottom(['progress.js']);
    exit;
}

page_top('', ['class' => 'home']);
?>
  <section class="shelf" id="continue" hidden>
    <div class="section-head"><h2>Continue watching</h2></div>
    <div class="shelf-track"><ul class="shelf-row wide-row" data-continue></ul></div>
  </section>

  <?php $recent = $lib->recent(14); if ($recent): ?>
  <section class="shelf">
    <div class="section-head"><h2>Recently added</h2></div>
    <div class="shelf-track"><ul class="shelf-row"><?php foreach ($recent as $t) { echo title_card($t); } ?></ul></div>
  </section>
  <?php endif; ?>

  <?php foreach ($lib->sections() as $key => $sec): $ts = $lib->titlesIn($key); ?>
  <section class="shelf">
    <div class="section-head">
      <h2><?= h($sec['label']) ?><span class="head-count"><?= count($ts) ?> <?= count($ts) === 1 ? 'title' : 'titles' ?></span></h2>
      <?php if ($ts): ?><a href="<?= h(link_to('section.php', ['s' => $key])) ?>">See all</a><?php endif; ?>
    </div>
    <?php if ($ts): ?>
    <div class="shelf-track"><ul class="shelf-row"><?php foreach (array_slice($ts, 0, 20) as $t) { echo title_card($t); } ?></ul></div>
    <?php else: ?>
    <p class="shelf-empty"><?= $sec['found'] ? 'No videos here yet.' : 'Coming soon.' ?></p>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>
<?php
page_bottom(['progress.js']);
