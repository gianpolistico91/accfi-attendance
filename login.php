<?php
require __DIR__ . '/includes/bootstrap.php';

if (current_user()) {
    redirect('index.php');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $lockedUntil = (int) ($_SESSION['login_lock_until'] ?? 0);
    if ($lockedUntil > time()) {
        $error = 'Please wait ' . ($lockedUntil - time()) . ' seconds, then try again.';
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $stmt = db()->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        if (!$user || !(int) $user['is_active'] || !password_verify($password, $user['password_hash'])) {
            $_SESSION['login_fails'] = (int) ($_SESSION['login_fails'] ?? 0) + 1;
            if ($_SESSION['login_fails'] >= 5) {
                $_SESSION['login_lock_until'] = time() + 60;
                $_SESSION['login_fails'] = 0;
            }
            $error = 'Those sign-in details are not correct.';
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $user['user_id'];
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            unset($_SESSION['login_fails'], $_SESSION['login_lock_until']);
            if ($user['branch_id']) {
                $_SESSION['branch_id'] = (int) $user['branch_id'];
            }
            current_user(true);
            log_activity('login', [
                'branch_id' => $user['branch_id'] ? (int) $user['branch_id'] : null,
                'details' => $user['full_name'] . ' signed in.',
            ]);
            $next = safe_next($_SESSION['after_login'] ?? 'index.php');
            unset($_SESSION['after_login']);
            redirect($next);
        }
    }
}

$hints = default_login_hints();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Sign in · ACCFI Attendance</title>
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700&family=Source+Serif+4:opsz,wght@8..60,650&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/app.css?v=2">
</head>
<body>
  <main class="login-wrap">
    <section class="login-panel">
      <div>
        <span class="brand-mark">A</span>
        <h1>Weekly attendance for Calauan and Bay.</h1>
        <p>Record who is present during the service. Absences are identified only after you finalize the week.</p>
      </div>
      <p>Calauan Church · Bay Church</p>
    </section>
    <section class="login-form">
      <div class="login-card">
        <p class="eyebrow">ACCFI Attendance</p>
        <h2>Sign in</h2>
        <p class="lede">Use the account assigned to your church.</p>
        <?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
        <form method="post" class="stack">
          <?= csrf_field() ?>
          <label>Username
            <input name="username" autocomplete="username" required autofocus>
          </label>
          <label>Password
            <input type="password" name="password" autocomplete="current-password" required>
          </label>
          <button class="btn primary" type="submit">Sign in</button>
        </form>
        <?php if ($hints): ?>
          <details class="hint">
            <summary>First-time sign in</summary>
            <p>These local accounts still use the starting password. Change them after you sign in.</p>
            <dl>
              <?php foreach ($hints as $hint): ?>
                <dt><?= e($hint['username']) ?> / <?= e($hint['password']) ?></dt>
                <dd><?= e($hint['label']) ?></dd>
              <?php endforeach; ?>
            </dl>
          </details>
        <?php endif; ?>
      </div>
    </section>
  </main>
</body>
</html>
