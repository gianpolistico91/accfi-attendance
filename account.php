<?php
require __DIR__ . '/includes/bootstrap.php';
boot_page();

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        change_own_password(
            (string) ($_POST['current_password'] ?? ''),
            (string) ($_POST['new_password'] ?? ''),
            (string) ($_POST['confirm_password'] ?? '')
        );
        flash('success', 'Your password was changed.');
        redirect('account.php');
    } catch (Throwable $e) {
        $error = client_error($e);
    }
}

$user = current_user();
render_header('Password', 'account');
?>
<div class="page-head">
  <div>
    <h1>Password</h1>
    <p class="lede"><?= e($user['full_name']) ?> · <?= e(role_label($user['role'])) ?><?= $user['branch_name'] ? ' · ' . e($user['branch_name']) : ' · Both churches' ?></p>
  </div>
</div>
<section class="panel" style="max-width:520px">
  <?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <label>Current password
      <input type="password" name="current_password" autocomplete="current-password" required>
    </label>
    <label>New password
      <input type="password" name="new_password" autocomplete="new-password" required minlength="8">
    </label>
    <label>Confirm new password
      <input type="password" name="confirm_password" autocomplete="new-password" required minlength="8">
    </label>
    <button class="btn primary" type="submit">Update password</button>
  </form>
</section>
<?php render_footer(); ?>
