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
// Genres from the TVmaze / TMDB matches, for the filter.
$genreCount = [];
foreach ($titles as $t) {
    foreach (title_info($t)['genres'] as $g) {
        $genreCount[$g] = ($genreCount[$g] ?? 0) + 1;
    }
}
ksort($genreCount, SORT_NATURAL | SORT_FLAG_CASE);
$watchedFilter = is_owner() && in_array($_GET['w'] ?? '', ['yes', 'no'], true) ? (string) $_GET['w'] : '';
if ($watchedFilter !== '') {
    $titles = array_values(array_filter($titles, fn($t) => is_watched($t['id']) === ($watchedFilter === 'yes')));
}
$genre = (string) ($_GET['g'] ?? '');
if ($genre !== '') {
    $titles = array_values(array_filter($titles, fn($t) => in_array($genre, title_info($t)['genres'], true)));
}

page_top($sec['label'], ['active' => $key]);
?>
  <div class="results-head">
    <h1><?= h($sec['label']) ?><?= $genre !== '' ? ': ' . h($genre) : '' ?></h1>
    <p class="count"><?= count($titles) ?> <?= count($titles) === 1 ? 'title' : 'titles' ?></p>
  </div>
  <?php if ($titles || $genre !== '' || $watchedFilter !== ''): ?>
  <div class="toolbar">
    <div></div>
    <form class="sort" method="get">
      <input type="hidden" name="s" value="<?= h($key) ?>">
      <?php if ($genreCount): ?>
      <label for="g">Genre</label>
      <select id="g" name="g" data-autosubmit>
        <option value="">All</option>
        <?php foreach ($genreCount as $g => $n): ?>
        <option value="<?= h($g) ?>"<?= $g === $genre ? ' selected' : '' ?>><?= h($g) ?> (<?= (int) $n ?>)</option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>
      <?php if (is_owner()): ?>
      <label for="w">Watched</label>
      <select id="w" name="w" data-autosubmit>
        <option value="">All</option>
        <option value="yes"<?= $watchedFilter === 'yes' ? ' selected' : '' ?>>Watched</option>
        <option value="no"<?= $watchedFilter === 'no' ? ' selected' : '' ?>>Not watched</option>
      </select>
      <?php endif; ?>
      <label for="sort">Sort</label>
      <select id="sort" name="sort" data-autosubmit>
        <option value="name"<?= $sort === 'name' ? ' selected' : '' ?>>A to Z</option>
        <option value="added"<?= $sort === 'added' ? ' selected' : '' ?>>Recently added</option>
      </select>
      <noscript><button class="btn btn-quiet" type="submit">Sort</button></noscript>
    </form>
  </div>
  <?php if ($titles): ?>
  <ul class="grid"><?php foreach ($titles as $t) { echo title_card($t); } ?></ul>
  <?php else: ?>
  <section class="empty"><p>No titles match. <a href="<?= h(link_to('section.php', ['s' => $key])) ?>">Show all</a></p></section>
  <?php endif; ?>
  <?php else: ?>
  <section class="empty"><p><?= $sec['found'] ? 'No videos here yet.' : 'Coming soon: the ' . h($sec['path']) . ' folder isn’t in Dropbox yet.' ?></p></section>
  <?php endif; ?>
<?php
page_bottom(['progress.js']);
