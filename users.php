<?php
require __DIR__ . '/includes/bootstrap.php';
require_admin();
handle_branch_switch();

$formError = null;
$form = null;
$editing = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $editId = (int) ($_POST['user_id'] ?? 0);
    try {
        save_user($_POST, $editId > 0 ? $editId : null);
        flash('success', $editId > 0 ? 'User updated.' : 'User added.');
        redirect('users.php');
    } catch (Throwable $e) {
        $formError = client_error($e);
        $form = $_POST;
    }
}

if ($form && !empty($form['user_id'])) {
    $stmt = db()->prepare('SELECT u.*, b.branch_name FROM users u LEFT JOIN branches b ON b.branch_id = u.branch_id WHERE u.user_id = ?');
    $stmt->execute([(int) $form['user_id']]);
    $editing = $stmt->fetch() ?: null;
} elseif (isset($_GET['edit'])) {
    $stmt = db()->prepare('SELECT u.*, b.branch_name FROM users u LEFT JOIN branches b ON b.branch_id = u.branch_id WHERE u.user_id = ?');
    $stmt->execute([(int) $_GET['edit']]);
    $editing = $stmt->fetch() ?: null;
    if (!$editing) {
        flash('error', 'That user was not found.');
        redirect('users.php');
    }
}

$showForm = $form || $editing || isset($_GET['new']);
$values = [
    'user_id' => $editing['user_id'] ?? ($form['user_id'] ?? ''),
    'full_name' => $form['full_name'] ?? ($editing['full_name'] ?? ''),
    'username' => $editing['username'] ?? ($form['username'] ?? ''),
    'role' => $form['role'] ?? ($editing['role'] ?? 'staff'),
    'branch_id' => $form['branch_id'] ?? ($editing['branch_id'] ?? selected_branch_id()),
    'is_active' => $form ? ((string) ($form['is_active'] ?? '0') === '1') : (($editing['is_active'] ?? 1) == 1),
];
$users = users_list();

render_header('Users', 'users');
?>
<div class="page-head">
  <div>
    <h1>Users</h1>
    <p class="lede">Administrators can work in both churches and reopen finalized attendance. Attendance officers stay with one church.</p>
  </div>
  <a class="btn primary" href="users.php?new=1">Add user</a>
</div>

<?php if ($showForm): ?>
  <section class="panel">
    <h2><?= $values['user_id'] ? 'Edit user' : 'New user' ?></h2>
    <?php if ($formError): ?><div class="flash error"><?= e($formError) ?></div><?php endif; ?>
    <form method="post" class="form-grid">
      <?= csrf_field() ?>
      <input type="hidden" name="user_id" value="<?= e((string) $values['user_id']) ?>">
      <label>Full name
        <input name="full_name" required maxlength="100" value="<?= e($values['full_name']) ?>">
      </label>
      <label>Username
        <input name="username" <?= $values['user_id'] ? 'disabled' : 'required' ?> maxlength="50" value="<?= e($values['username']) ?>" pattern="[A-Za-z0-9._\-]{3,50}">
      </label>
      <label>Role
        <select name="role">
          <option value="staff" <?= $values['role'] === 'staff' ? 'selected' : '' ?>>Attendance officer</option>
          <option value="admin" <?= $values['role'] === 'admin' ? 'selected' : '' ?>>Administrator</option>
        </select>
      </label>
      <label>Church for an officer
        <select name="branch_id">
          <?php foreach (branches() as $branch): ?>
            <option value="<?= (int) $branch['branch_id'] ?>" <?= (int) $values['branch_id'] === (int) $branch['branch_id'] ? 'selected' : '' ?>><?= e($branch['branch_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Password
        <input type="password" name="password" autocomplete="new-password" <?= $values['user_id'] ? '' : 'required' ?> minlength="8" placeholder="<?= $values['user_id'] ? 'Leave blank to keep the current password' : '' ?>">
      </label>
      <label class="check">
        <input type="hidden" name="is_active" value="0">
        <input type="checkbox" name="is_active" value="1" <?= $values['is_active'] ? 'checked' : '' ?>>
        Active account
      </label>
      <div class="wide actions">
        <button class="btn primary" type="submit">Save user</button>
        <a class="btn ghost" href="users.php">Cancel</a>
      </div>
    </form>
  </section>
<?php endif; ?>

<section class="panel section-gap">
  <div class="table-wrap">
    <table>
      <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Church</th><th>Status</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($users as $user): ?>
          <tr>
            <td><?= e($user['full_name']) ?></td>
            <td><?= e($user['username']) ?></td>
            <td><?= e(role_label($user['role'])) ?></td>
            <td><?= e($user['branch_name'] ?: 'Both churches') ?></td>
            <td><span class="pill <?= (int) $user['is_active'] ? 'present' : 'idle' ?>"><?= (int) $user['is_active'] ? 'Active' : 'Inactive' ?></span></td>
            <td><a class="btn ghost small" href="users.php?edit=<?= (int) $user['user_id'] ?>">Edit</a></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php render_footer(); ?>
