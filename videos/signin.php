<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

header('Cache-Control: no-store');
$error = null;
$next = safe_return_path($_POST['next'] ?? $_GET['next'] ?? '') ?? 'index.php';

if (isset($_GET['out'])) {
    set_family_cookie(false);
    set_owner_cookie(false);
    header('Location: signin.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $typed = (string) ($_POST['password'] ?? '');
    if (family_password_usable() && hash_equals((string) cfg('family_password'), $typed)) {
        set_family_cookie(true);
        header('Location: ' . $next);
        exit;
    }
    // The owner can use the admin password here too.
    if (admin_password_usable() && hash_equals((string) cfg('admin_password'), $typed)) {
        set_owner_cookie(true);
        if (family_password_usable()) {
            set_family_cookie(true);
        }
        header('Location: ' . $next);
        exit;
    }
    failed_attempt_pause();
    $error = 'That password isn’t right. Try again.';
} elseif (is_family()) {
    header('Location: ' . $next);
    exit;
}

page_top('Sign in', ['nav' => false, 'class' => 'gate']);
?>
  <section class="gate-box">
    <h1><?= h(cfg('site_title')) ?></h1>
    <?php if (!family_password_usable()): ?>
      <p class="gate-note">The library isn’t open yet. (Owner: set <code>family_password</code> in <code>app/config.php</code>.)</p>
    <?php else: ?>
    <p class="gate-note">Type the family password to watch.</p>
    <form method="post" class="gate-form">
      <input type="hidden" name="next" value="<?= h($next) ?>">
      <label for="pw" class="visually-hidden">Family password</label>
      <input id="pw" type="password" name="password" placeholder="Password" autocomplete="current-password" required autofocus>
      <button type="submit" class="btn">Sign in</button>
    </form>
    <?php if ($error): ?><p class="flash flash-err" role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php endif; ?>
  </section>
<?php
page_bottom();
