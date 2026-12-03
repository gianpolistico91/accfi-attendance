<?php
require __DIR__ . '/includes/bootstrap.php';
boot_page();

$filters = [
    'q' => trim((string) ($_GET['q'] ?? '')),
    'status' => (string) ($_GET['status'] ?? 'active'),
    'branch_id' => is_admin() ? (int) ($_GET['branch'] ?? selected_branch_id()) : selected_branch_id(),
];
if ($filters['branch_id'] && !can_access_branch($filters['branch_id'])) {
    $filters['branch_id'] = selected_branch_id();
}
if (!in_array($filters['status'], ['active', 'inactive', 'all'], true)) {
    $filters['status'] = 'active';
}

$formError = null;
$form = null;
$editing = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'delete') {
        try {
            $name = delete_member((int) $_POST['member_id']);
            flash('success', $name . ' was deleted.');
        } catch (Throwable $e) {
            flash('error', client_error($e));
        }
        $back = $_GET;
        unset($back['delete']);
        redirect('members.php' . ($back ? '?' . http_build_query($back) : ''));
    }
    if ($action === 'status') {
        try {
            set_member_status((int) $_POST['member_id'], (string) $_POST['status']);
            flash('success', 'Member status updated.');
        } catch (Throwable $e) {
            flash('error', client_error($e));
        }
        $back = $_GET;
        redirect('members.php' . ($back ? '?' . http_build_query($back) : ''));
    }
    if ($action === 'save') {
        $editId = (int) ($_POST['member_id'] ?? 0);
        try {
            $saved = save_member($_POST, $editId > 0 ? $editId : null);
            flash('success', $editId > 0 ? 'Member details were updated.' : 'The member was added.');
            redirect('member.php?id=' . $saved);
        } catch (Throwable $e) {
            $formError = client_error($e);
            $form = $_POST;
            if ($editId > 0) {
                try {
                    $editing = assert_member($editId);
                } catch (Throwable $ignored) {
                    $editing = null;
                }
            }
        }
    }
}

if (!$form && isset($_GET['edit'])) {
    try {
        $editing = assert_member((int) $_GET['edit']);
    } catch (Throwable $e) {
        flash('error', client_error($e));
        redirect('members.php');
    }
}
$deleting = null;
if (!$form && isset($_GET['delete'])) {
    try {
        $deleting = assert_member((int) $_GET['delete']);
    } catch (Throwable $e) {
        flash('error', client_error($e));
        redirect('members.php');
    }
}
$showForm = $form || $editing || isset($_GET['new']);
$values = [
    'member_id' => $editing['member_id'] ?? ($form['member_id'] ?? ''),
    'full_name' => $form['full_name'] ?? ($editing['full_name'] ?? ''),
    'gender' => $form['gender'] ?? ($editing['gender'] ?? ''),
    'age_group' => $form['age_group'] ?? ($editing['age_group'] ?? ''),
    'phone' => $form['phone'] ?? ($editing['phone'] ?? ''),
    'email' => $form['email'] ?? ($editing['email'] ?? ''),
    'address' => $form['address'] ?? ($editing['address'] ?? ''),
    'branch_id' => $form['branch_id'] ?? ($editing['branch_id'] ?? selected_branch_id()),
    'registration_date' => $form['registration_date'] ?? ($editing['registration_date'] ?? date('Y-m-d')),
    'ministry_id' => $form['ministry_id'] ?? ($editing['ministry_id'] ?? ''),
];
$listFilters = $filters;
if ($listFilters['status'] === 'all') {
    $listFilters['status'] = '';
}
$members = search_members($listFilters);
$absenceAlerts = [];
foreach (members_with_absences($filters['branch_id'] ?: null, 2) as $row) {
    $absenceAlerts[(int) $row['member_id']] = $row;
}
$ministries = ministries();

render_header('Members', 'members');
?>
<div class="page-head">
  <div>
    <h1>Members</h1>
    <p class="lede">Each member belongs to one church. Attendance recorded for Calauan stays with Calauan, and Bay stays with Bay.</p>
  </div>
  <a class="btn primary no-print" href="members.php?new=1">Add member</a>
</div>

<?php if ($deleting): ?>
  <section class="panel section-gap">
    <h2>Delete <?= e($deleting['full_name']) ?></h2>
    <p>This removes the member from <?= e($deleting['branch_name']) ?> and deletes their attendance records. It cannot be undone.</p>
    <form method="post" class="actions" data-once>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="member_id" value="<?= (int) $deleting['member_id'] ?>">
      <a class="btn ghost" href="members.php">Cancel</a>
      <button class="btn danger" type="submit">Delete member</button>
    </form>
  </section>
<?php endif; ?>

<?php if ($showForm): ?>
  <section class="panel section-gap">
    <h2><?= $values['member_id'] ? 'Edit member' : 'New member' ?></h2>
    <?php if ($formError): ?><div class="flash error"><?= e($formError) ?></div><?php endif; ?>
    <form method="post" class="form-grid">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="member_id" value="<?= e((string) $values['member_id']) ?>">
      <label>Full name
        <input name="full_name" required maxlength="100" value="<?= e($values['full_name']) ?>">
      </label>
      <label>Gender
        <select name="gender" <?= $values['member_id'] ? '' : 'required' ?>>
          <option value="">Select</option>
          <?php foreach (['Male', 'Female'] as $gender): ?>
            <option <?= $values['gender'] === $gender ? 'selected' : '' ?>><?= e($gender) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Group
        <select name="age_group" required>
          <option value="">Select</option>
          <?php foreach (age_groups() as $group): ?>
            <option value="<?= e($group) ?>" <?= $values['age_group'] === $group ? 'selected' : '' ?>><?= e($group) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Contact number
        <input name="phone" maxlength="50" value="<?= e($values['phone']) ?>" placeholder="Optional">
      </label>
      <label>Church branch
        <select name="branch_id" <?= is_admin() ? '' : 'disabled' ?>>
          <?php foreach (branches() as $branch): ?>
            <?php if (!can_access_branch((int) $branch['branch_id'])) continue; ?>
            <option value="<?= (int) $branch['branch_id'] ?>" <?= (int) $values['branch_id'] === (int) $branch['branch_id'] ? 'selected' : '' ?>><?= e($branch['branch_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <?php if (!is_admin()): ?>
        <input type="hidden" name="branch_id" value="<?= (int) selected_branch_id() ?>">
      <?php endif; ?>
      <label>Date registered
        <input type="date" name="registration_date" required value="<?= e(substr((string) $values['registration_date'], 0, 10)) ?>">
      </label>
      <label>Ministry
        <select name="ministry_id">
          <option value="">None</option>
          <?php foreach ($ministries as $ministry): ?>
            <option value="<?= (int) $ministry['ministry_id'] ?>" <?= (int) $values['ministry_id'] === (int) $ministry['ministry_id'] ? 'selected' : '' ?>><?= e($ministry['ministry_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Email
        <input type="email" name="email" maxlength="100" value="<?= e($values['email']) ?>">
      </label>
      <label class="wide">Address
        <input name="address" maxlength="1000" value="<?= e($values['address']) ?>">
      </label>
      <div class="wide actions">
        <button class="btn primary" type="submit"><?= $values['member_id'] ? 'Save changes' : 'Add member' ?></button>
        <a class="btn ghost" href="members.php">Cancel</a>
      </div>
    </form>
    <?php if ($editing): ?>
      <p class="muted">Past finalized attendance is kept. The registration date decides who is included the next time a session is finalized.</p>
    <?php endif; ?>
  </section>
<?php endif; ?>

<form method="get" class="filters">
  <label>Search
    <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Name or contact number">
  </label>
  <?php if (is_admin()): ?>
    <label>Branch
      <select name="branch">
        <option value="0" <?= $filters['branch_id'] === 0 ? 'selected' : '' ?>>All branches</option>
        <?php foreach (branches() as $branch): ?>
          <option value="<?= (int) $branch['branch_id'] ?>" <?= $filters['branch_id'] === (int) $branch['branch_id'] ? 'selected' : '' ?>><?= e($branch['branch_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  <?php endif; ?>
  <label>Status
    <select name="status">
      <?php foreach (['active' => 'Active', 'inactive' => 'Inactive', 'all' => 'All'] as $value => $label): ?>
        <option value="<?= e($value) ?>" <?= $filters['status'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <button class="btn ghost" type="submit">Apply</button>
</form>

<section class="panel">
  <?php if (!$members): ?>
    <?php render_empty('No members found', 'Try another search, or add a member to the selected church.'); ?>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr><th>Name</th><th>Group</th><th>Gender</th><th>Contact</th><th>Branch</th><th>Registered</th><th>Status</th><th></th></tr>
        </thead>
        <tbody>
          <?php foreach ($members as $member): ?>
            <tr>
              <td>
                <a href="member.php?id=<?= (int) $member['member_id'] ?>"><?= e($member['full_name']) ?></a>
                <?php if (isset($absenceAlerts[(int) $member['member_id']])): ?>
                  <span class="record-meta"><span class="pill care">Absence alert: <?= (int) $absenceAlerts[(int) $member['member_id']]['absent'] ?> absences</span></span>
                <?php endif; ?>
              </td>
              <td><?= e(member_age_group($member) === 'Not set' ? '—' : member_age_group($member)) ?></td>
              <td><?= e($member['gender'] ?: '—') ?></td>
              <td><?= e($member['phone'] ?: '—') ?></td>
              <td><?= e($member['branch_name']) ?></td>
              <td><?= e(format_date($member['registration_date'])) ?></td>
              <td><span class="pill <?= $member['status'] === 'active' ? 'present' : 'idle' ?>"><?= e(ucfirst($member['status'])) ?></span></td>
              <td class="actions">
                <a class="btn ghost small" href="members.php?edit=<?= (int) $member['member_id'] ?>">Edit</a>
                <a class="btn danger small" href="members.php?delete=<?= (int) $member['member_id'] ?>">Delete</a>
                <form method="post" onsubmit="return confirm('<?= $member['status'] === 'active' ? 'Deactivate this member? They stay in past attendance but are left out of future sessions.' : 'Activate this member?' ?>');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="status">
                  <input type="hidden" name="member_id" value="<?= (int) $member['member_id'] ?>">
                  <input type="hidden" name="status" value="<?= $member['status'] === 'active' ? 'inactive' : 'active' ?>">
                  <button class="btn ghost small" type="submit"><?= $member['status'] === 'active' ? 'Deactivate' : 'Activate' ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
