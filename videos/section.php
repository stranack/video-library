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
$key = (string) ($_GET['s'] ?? '');
$sec = $lib->section($key);
if (!$sec) {
    http_response_code(404);
    page_top('Not found');
    echo '<section class="empty"><h1>There’s no section by that name</h1><p><a href="index.php">Back to the library</a></p></section>';
    page_bottom();
    exit;
}
$sort = ($_GET['sort'] ?? '') === 'added' ? 'added' : 'name';
$titles = $lib->titlesIn($key, $sort);

page_top($sec['label'], ['active' => $key]);
?>
  <div class="results-head">
    <h1><?= h($sec['label']) ?></h1>
    <p class="count"><?= count($titles) ?> <?= count($titles) === 1 ? 'title' : 'titles' ?></p>
  </div>
  <?php if ($titles): ?>
  <div class="toolbar">
    <div></div>
    <form class="sort" method="get">
      <input type="hidden" name="s" value="<?= h($key) ?>">
      <label for="sort">Sort</label>
      <select id="sort" name="sort" data-autosubmit>
        <option value="name"<?= $sort === 'name' ? ' selected' : '' ?>>A to Z</option>
        <option value="added"<?= $sort === 'added' ? ' selected' : '' ?>>Recently added</option>
      </select>
      <noscript><button class="btn btn-quiet" type="submit">Sort</button></noscript>
    </form>
  </div>
  <ul class="grid"><?php foreach ($titles as $t) { echo title_card($t); } ?></ul>
  <?php else: ?>
  <section class="empty"><p><?= $sec['found'] ? 'No videos here yet.' : 'Coming soon: the ' . h($sec['path']) . ' folder isn’t in Dropbox yet.' ?></p></section>
  <?php endif; ?>
<?php
page_bottom(['progress.js']);
