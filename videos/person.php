<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/* Every title in the library with one person, as director, creator or cast. */

require_family();
header('Cache-Control: private, no-cache');
$lib = Library::open();
if (!$lib) {
    not_ready_page();
    exit;
}
$name = trim((string) ($_GET['n'] ?? ''));
$key = mb_strtolower($name);
$roles = ['directors' => 'Directed', 'creators' => 'Created', 'cast' => 'Appears in'];
$found = array_fill_keys(array_keys($roles), []);
if ($key !== '') {
    foreach ($lib->data['titles'] as $t) {
        $i = title_info($t);
        foreach (['directors', 'creators'] as $r) {
            foreach ($i[$r] as $n) {
                if (mb_strtolower($n) === $key) {
                    $found[$r][] = $t;
                    $name = $n; // as the listings spell it
                    break;
                }
            }
        }
        foreach ($i['cast'] as $c) {
            if (mb_strtolower($c['name']) === $key) {
                $found['cast'][] = $t;
                $name = $c['name'];
                break;
            }
        }
    }
}
$total = count(array_unique(array_merge(...array_map(fn($ts) => array_column($ts, 'id'), array_values($found)))));

page_top($name !== '' ? $name : 'Person');
?>
  <div class="results-head">
    <h1><?= h($name !== '' ? $name : 'Nobody chosen') ?></h1>
    <p class="count"><?= $total ?> <?= $total === 1 ? 'title' : 'titles' ?> in the library</p>
  </div>
  <?php if (!$total): ?>
  <section class="empty"><p>No titles in the library list this person. <a href="index.php">Back to the library</a></p></section>
  <?php endif; ?>
  <?php foreach ($roles as $r => $label): if (!$found[$r]) continue;
      usort($found[$r], fn($a, $b) => [$a['year'] ?? 9999, $a['sort']] <=> [$b['year'] ?? 9999, $b['sort']]); ?>
  <section class="person-group">
    <?php if (count(array_filter($found)) > 1): ?><h2><?= h($label) ?></h2><?php endif; ?>
    <ul class="grid"><?php foreach ($found[$r] as $t): ?><?= title_card($t) ?><?php endforeach; ?></ul>
  </section>
  <?php endforeach; ?>
<?php
page_bottom(['progress.js']);
