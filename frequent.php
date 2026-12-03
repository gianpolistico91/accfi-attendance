<?php
require __DIR__ . '/includes/bootstrap.php';
boot_page();

$q = trim((string) ($_GET['q'] ?? ''));
$min = (int) ($_GET['min'] ?? 2);
if (!in_array($min, [1, 2, 3, 4], true)) {
    $min = 2;
}
$streakOnly = isset($_GET['streak']);
$branchFilter = is_admin() ? (int) ($_GET['branch'] ?? 0) : selected_branch_id();
if ($branchFilter && !can_access_branch($branchFilter)) {
    $branchFilter = selected_branch_id();
}

$rows = absence_board($branchFilter ?: null, true);
$rows = array_values(array_filter($rows, static function ($row) use ($q, $min, $streakOnly) {
    if ($q !== '' && stripos($row['full_name'], $q) === false) {
        return false;
    }
    if ($streakOnly) {
        return (int) $row['consecutive'] >= $min;
    }
    return (int) $row['absent'] >= $min || (int) $row['consecutive'] >= $min;
}));
usort($rows, static function ($a, $b) {
    if ((int) $a['consecutive'] !== (int) $b['consecutive']) {
        return (int) $b['consecutive'] <=> (int) $a['consecutive'];
    }
    if ((int) $a['absent'] !== (int) $b['absent']) {
        return (int) $b['absent'] <=> (int) $a['absent'];
    }
    return strcasecmp($a['full_name'], $b['full_name']);
});

render_header('Frequent absences', 'frequent');
?>
<div class="page-head">
  <div>
    <h1>Frequent absences</h1>
    <p class="lede">Members with repeated or consecutive absences after attendance has been finalized. Use this list for follow-up and pastoral care.</p>
  </div>
</div>

<form method="get" class="filters">
  <label>Search
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Name">
  </label>
  <?php if (is_admin()): ?>
    <label>Branch
      <select name="branch">
        <option value="0">Both churches</option>
        <?php foreach (branches() as $branch): ?>
          <option value="<?= (int) $branch['branch_id'] ?>" <?= $branchFilter === (int) $branch['branch_id'] ? 'selected' : '' ?>><?= e($branch['branch_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  <?php endif; ?>
  <label>Minimum
    <select name="min">
      <?php foreach ([1, 2, 3, 4] as $option): ?>
        <option value="<?= $option ?>" <?= $min === $option ? 'selected' : '' ?>><?= $option ?>+</option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="check"><input type="checkbox" name="streak" value="1" <?= $streakOnly ? 'checked' : '' ?>> Consecutive weeks only</label>
  <button class="btn ghost" type="submit">Filter</button>
</form>

<section class="panel">
  <?php if (!$rows): ?>
    <?php render_empty('No members match this filter', 'Finalized absences will collect here. A member needs at least two absences, or two weeks in a row, before they appear by default.'); ?>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Member</th>
            <th>Branch</th>
            <th>Absences</th>
            <th>Consecutive weeks</th>
            <th>Attendance</th>
            <th>Follow-up</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
            <tr>
              <td>
                <a href="member.php?id=<?= (int) $row['member_id'] ?>#follow-up"><?= e($row['full_name']) ?></a>
                <?php if ((int) $row['consecutive'] >= 3): ?>
                  <span class="pill care">Needs follow-up</span>
                <?php elseif ((int) $row['consecutive'] >= 2): ?>
                  <span class="pill watch">Consecutive</span>
                <?php endif; ?>
              </td>
              <td><?= e($row['branch_name']) ?></td>
              <td><?= (int) $row['absent'] ?></td>
              <td><?= (int) $row['consecutive'] ?><?php if ($row['streak_start']): ?><span class="record-meta">since <?= e(format_date($row['streak_start'])) ?></span><?php endif; ?></td>
              <td><?= e(format_percent($row['percent'])) ?><?= meter($row['percent']) ?></td>
              <td><?= $row['follow_up'] ? e($row['follow_up']) : '—' ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
