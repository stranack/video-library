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
$t = $lib->title((string) ($_GET['t'] ?? ''));
if (!$t) {
    http_response_code(404);
    page_top('Not found');
    echo '<section class="empty"><h1>That video isn’t in the library any more</h1><p>It may have been moved or renamed in Dropbox. <a href="index.php">Back to the library</a></p></section>';
    page_bottom();
    exit;
}
$videos = $lib->videosOf($t);
$playable = array_values(array_filter($videos, fn($v) => $v['playable']));
$groups = [];
foreach ($videos as $v) {
    $groups[$v['group']][] = $v;
}
$bytes = array_sum(array_column($videos, 'size'));
$info = title_info($t);
$epInfo = episode_info($t);

page_top($t['name'], ['active' => $t['section']]);
?>
  <article class="book title-page" data-title-page="<?= h($t['id']) ?>">
    <div class="book-cover"><?= poster_html($t, true) ?></div>
    <div class="book-main">
      <p class="kicker"><a href="<?= h(link_to('section.php', ['s' => $t['section']])) ?>"><?= h(section_label($t['section'])) ?></a></p>
      <h1 class="book-title"><?= h($t['name']) ?></h1>
      <p class="book-series">
        <?php if ($years = title_years($t)): ?><?= h($years) ?> · <?php endif; ?><?= count($videos) === 1 ? 'Single video' : count($videos) . ' videos' ?><?php if (count($groups) > 1): ?> in <?= count($groups) ?> groups<?php endif; ?>
        · <?= h(nice_size($bytes)) ?> · added <?= h(nice_date($t['added']) ?? '') ?>
      </p>
      <?php if (($rt = title_rt_score($t)) !== null): ?>
      <p class="rt-score"><a href="<?= h(title_rt_url($t)) ?>" target="_blank" rel="noopener noreferrer" title="Rotten Tomatoes critics score, from OMDb. Opens Rotten Tomatoes in a new tab."><span class="rt-badge <?= $rt >= 60 ? 'fresh' : 'rotten' ?>"><?= $rt ?>%</span> Rotten Tomatoes</a></p>
      <?php endif; ?>

      <?php if (is_owner()): $doneAt = watched_titles()[$t['id']] ?? null; ?>
      <p class="book-done" data-watch-toggle data-id="<?= h($t['id']) ?>" data-done="<?= $doneAt !== null ? '1' : '0' ?>">
        <?php if ($doneAt !== null): ?><span class="done-badge"><?= check_icon() ?> Watched</span><?php if ($doneAt !== '' && ($ts = strtotime($doneAt))): ?> <span class="done-when">Finished <?= h(date('j F Y', $ts)) ?></span><?php endif; ?><?php endif; ?>
        <button type="button" class="link-btn" hidden><?= $doneAt !== null ? 'Mark as unwatched' : 'Mark as watched' ?></button>
      </p>
      <?php endif; ?>
      <?php if ($info['genres']): ?>
      <p class="genres"><?php foreach ($info['genres'] as $g): ?><a class="genre" href="<?= h(link_to('section.php', ['s' => $t['section'], 'g' => $g])) ?>"><?= h($g) ?></a><?php endforeach; ?></p>
      <?php endif; ?>
      <?php if ($info['directors'] || $info['creators'] || $info['cast']): ?>
      <dl class="credits-list">
        <?php if ($info['directors']): ?><div><dt>Directed by</dt><dd><?= implode(', ', array_map('person_link', array_slice($info['directors'], 0, 4))) ?></dd></div><?php endif; ?>
        <?php if ($info['creators']): ?><div><dt>Created by</dt><dd><?= implode(', ', array_map('person_link', array_slice($info['creators'], 0, 4))) ?></dd></div><?php endif; ?>
        <?php if ($info['cast']): ?><div><dt>Starring</dt><dd><?= implode(', ', array_map(fn($c) => person_link($c['name']) . ($c['role'] !== '' ? ' <span class="role">(' . h($c['role']) . ')</span>' : ''), array_slice($info['cast'], 0, 6))) ?></dd></div><?php endif; ?>
      </dl>
      <?php endif; ?>
      <?php if ($info['summary'] !== ''): ?>
      <div class="summary"><?php foreach (explode("\n\n", $info['summary']) as $para): ?><p><?= nl2br(h($para)) ?></p><?php endforeach; ?></div>
      <?php endif; ?>

      <div class="play-row">
        <?php if ($playable): ?>
        <a class="btn btn-play" href="<?= h(link_to('watch.php', ['v' => $playable[0]['id']])) ?>" data-play-next><?= play_icon() ?><span>Play<?= count($videos) > 1 ? ' from the start' : '' ?></span></a>
        <?php else: ?>
        <p class="note">This title hasn’t been converted for the web yet, so it can’t play here. Once the conversion script has made .mp4 copies, it will.</p>
        <?php endif; ?>
        <?php if (is_owner()): ?>
        <a class="btn btn-quiet" href="<?= h(link_to('art.php', ['t' => $t['id']])) ?>">Change details</a>
        <form method="post" action="art.php" class="inline" onsubmit="return confirm('Remove “<?= h(addslashes($t['name'])) ?>” from the library? Nothing is deleted from Dropbox, and you can restore it from Admin → Review matches → Removed from library.');">
          <input type="hidden" name="csrf" value="<?= h(hash_hmac('sha256', 'videos-art-form', owner_token())) ?>">
          <input type="hidden" name="t" value="<?= h($t['id']) ?>">
          <input type="hidden" name="action" value="hide">
          <button class="btn btn-quiet">Remove</button>
        </form>
        <?php endif; ?>
        <?php if (is_owner() && $t['folder']): ?>
        <a class="btn btn-quiet" href="<?= h(dropbox_web_url($t['folder'])) ?>" target="_blank" rel="noopener">Open folder in Dropbox</a>
        <?php endif; ?>
      </div>

      <?php if ($credit = art_credit($t)): ?>
      <p class="art-credit"><?= h($credit['what']) ?>: <a href="<?= h($credit['link']) ?>" target="_blank" rel="noopener"><?= h($credit['label']) ?></a></p>
      <?php endif; ?>

      <?php if (count($videos) > 1 || !$videos[0]['playable']): ?>
      <?php foreach ($groups as $label => $vs): ?>
      <section class="ep-group">
        <?php if ($label !== '' || count($groups) > 1): ?><h2><?= h($label !== '' ? $label : 'Other videos') ?></h2><?php endif; ?>
        <ol class="episodes">
          <?php foreach ($vs as $v): ?><li><?= episode_row($v, $t, false, $epInfo[$v['id']] ?? null) ?></li><?php endforeach; ?>
        </ol>
      </section>
      <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </article>
<?php
page_bottom(['progress.js']);
