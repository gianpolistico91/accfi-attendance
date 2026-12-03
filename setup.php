<?php
require __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/migrate.php';

$log = [];
$error = null;
if (!app_ready()) {
    try {
        $log = run_migration();
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $error = 'The database update did not finish. Check that MySQL is running in XAMPP.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Setup · ACCFI Attendance</title>
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="assets/css/app.css?v=2">
</head>
<body>
  <main class="setup">
    <section class="panel">
      <p class="eyebrow">ACCFI Attendance</p>
      <h1>Church attendance setup</h1>
      <?php if ($error): ?>
        <div class="flash error"><?= e($error) ?></div>
      <?php elseif ($log): ?>
        <div class="flash success">The system is connected to the church database and ready to use.</div>
        <ul>
          <?php foreach ($log as $line): ?>
            <li><?= e($line) ?></li>
          <?php endforeach; ?>
        </ul>
        <p><a class="btn primary" href="login.php">Continue to sign in</a></p>
      <?php else: ?>
        <p>The attendance system is already set up.</p>
        <p><a class="btn primary" href="login.php">Go to sign in</a></p>
      <?php endif; ?>
    </section>
  </main>
</body>
</html>
