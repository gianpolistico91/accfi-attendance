<?php
require __DIR__ . '/includes/bootstrap.php';
boot_page();

$branchId = null;
if (is_admin() && isset($_GET['branch']) && $_GET['branch'] !== '' && $_GET['branch'] !== 'all') {
    $branchId = (int) $_GET['branch'];
}
$page = max(1, (int) ($_GET['page'] ?? 1));
$limit = 40;
$offset = ($page - 1) * $limit;
try {
    $rows = activity_list($branchId, $limit, $offset);
} catch (Throwable $e) {
    flash('error', client_error($e));
    redirect('activity.php');
}

render_header('Activity log', 'activity');
?>
<div class="page-head">
  <div>
    <h1>Activity log</h1>
    <p class="lede">Who recorded attendance, who finalized or reopened a session, and what changed.</p>
  </div>
</div>

<?php if (is_admin()): ?>
  <form method="get" class="filters">
    <label>Branch
      <select name="branch">
        <option value="all">All</option>
        <?php foreach (branches() as $branch): ?>
          <option value="<?= (int) $branch['branch_id'] ?>" <?= $branchId === (int) $branch['branch_id'] ? 'selected' : '' ?>><?= e($branch['branch_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="btn ghost" type="submit">Filter</button>
  </form>
<?php endif; ?>

<section class="panel">
  <?php if (!$rows): ?>
    <?php render_empty('No activity yet', 'Sign-ins, member changes, and attendance actions will appear here.'); ?>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Branch</th><th>Details</th></tr></thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td><?= e(format_datetime($row['created_at'])) ?></td>
              <td><?= e($row['user_name'] ?: '—') ?></td>
              <td><?= e(action_label($row['action'])) ?></td>
              <td><?= e($row['branch_name'] ?: '—') ?></td>
              <td>
                <?= e($row['details'] ?: '') ?>
                <?php if ($row['member_name']): ?>
                  <span class="record-meta"><a href="member.php?id=<?= (int) $row['member_id'] ?>"><?= e($row['member_name']) ?></a></span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="actions section-gap">
      <?php if ($page > 1): ?>
        <a class="btn ghost" href="activity.php?page=<?= $page - 1 ?><?= $branchId ? '&branch=' . (int) $branchId : '' ?>">Newer</a>
      <?php endif; ?>
      <?php if (count($rows) === $limit): ?>
        <a class="btn ghost" href="activity.php?page=<?= $page + 1 ?><?= $branchId ? '&branch=' . (int) $branchId : '' ?>">Older</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
