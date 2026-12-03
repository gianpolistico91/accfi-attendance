<?php
require __DIR__ . '/includes/bootstrap.php';
boot_page();

try {
    $scope = resolve_report_query($_GET);
    $report = report_dataset($scope);
} catch (Throwable $e) {
    flash('error', client_error($e));
    redirect('reports.php');
}
$print = isset($_GET['print']);
$branchValue = $scope['branch_id'] ? (string) $scope['branch_id'] : 'all';
$query = [
    'period' => $scope['period'],
    'date' => $scope['anchor'],
    'branch' => $branchValue,
];

render_header('Reports', 'reports', ['print' => $print]);
?>
<div class="page-head">
  <div>
    <p class="eyebrow">ACCFI Attendance</p>
    <h1><?= e(ucfirst($report['period'])) ?> report</h1>
    <p class="lede"><?= e($report['branch_label']) ?> · <?= e($report['range_label']) ?></p>
  </div>
  <div class="actions no-print">
    <a class="btn ghost" href="reports.php?<?= e(http_build_query($query + ['print' => 1])) ?>" target="_blank">Print / PDF</a>
    <a class="btn primary" href="export.php?<?= e(http_build_query($query)) ?>">Export Excel</a>
  </div>
</div>

<form method="get" class="filters no-print">
  <label>Period
    <select name="period">
      <?php foreach (['week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly'] as $value => $label): ?>
        <option value="<?= e($value) ?>" <?= $scope['period'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Date
    <input type="date" name="date" value="<?= e($scope['anchor']) ?>">
  </label>
  <?php if (is_admin()): ?>
    <label>Branch
      <select name="branch">
        <option value="all" <?= $branchValue === 'all' ? 'selected' : '' ?>>Both churches</option>
        <?php foreach (branches() as $branch): ?>
          <option value="<?= (int) $branch['branch_id'] ?>" <?= $branchValue === (string) $branch['branch_id'] ? 'selected' : '' ?>><?= e($branch['branch_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  <?php endif; ?>
  <button class="btn ghost" type="submit">Show report</button>
</form>

<p class="muted">Prepared <?= e(format_datetime($report['generated'])) ?> by <?= e($report['generated_by']) ?>. Official totals use finalized sessions only.</p>

<section class="stats">
  <article class="stat"><span>Finalized services</span><strong><?= (int) $report['totals']['finalized_sessions'] ?></strong><em><?= (int) $report['totals']['open_sessions'] ?> still open</em></article>
  <article class="stat"><span>Present</span><strong><?= (int) $report['totals']['present'] ?></strong><em>Finalized marks</em></article>
  <article class="stat"><span>Absent</span><strong><?= (int) $report['totals']['absent'] ?></strong><em>After finalizing</em></article>
  <article class="stat"><span>Attendance</span><strong><?= e(format_percent($report['totals']['percent'])) ?></strong><?= meter($report['totals']['percent']) ?></article>
</section>

<?php if ($scope['period'] === 'month' && $report['attendee_updates']): ?>
  <section class="section-gap">
    <h2>Calculated attendee update</h2>
    <?php if (!$report['attendee_updates'][0]['ready']): ?>
      <p class="muted">The calculated attendee update for <?= e($report['attendee_updates'][0]['label']) ?> is prepared on <?= e(format_date($report['attendee_updates'][0]['closes_on'])) ?>.</p>
    <?php else: ?>
      <div class="grid-branches">
        <?php foreach ($report['attendee_updates'] as $update): ?>
          <?php render_attendee_update($update, [
              'members' => false,
              'title' => $update['branch_name'],
              'class' => 'panel branch-card ' . $update['branch_code'],
              'links' => ['print', 'open'],
          ]); ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if ($report['totals']['open_sessions'] > 0): ?>
  <p class="banner warn">Open sessions are listed below, but their missing names are not counted as absent.</p>
<?php endif; ?>

<?php if (count($report['branches']) > 1): ?>
  <section class="panel section-gap">
    <h2>Branch comparison</h2>
    <div class="grid-branches">
      <?php foreach ($report['branches'] as $branch): ?>
        <article class="branch-card">
          <h3><?= e($branch['branch_name']) ?></h3>
          <p><?= (int) $branch['present'] ?> present · <?= (int) $branch['absent'] ?> absent · <?= e(format_percent($branch['percent'])) ?></p>
          <?= meter($branch['percent']) ?>
        </article>
      <?php endforeach; ?>
    </div>
  </section>
<?php endif; ?>

<?php if ($report['months'] && $scope['period'] === 'year'): ?>
  <section class="panel section-gap">
    <h2>Monthly summary</h2>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Month</th><th>Branch</th><th>Present</th><th>Absent</th><th>Attendance</th><th>Calculated attendees</th></tr></thead>
        <tbody>
          <?php foreach ($report['months'] as $month): ?>
            <?php foreach ($month['branches'] as $branch): ?>
              <tr>
                <td><?= e($month['label']) ?></td>
                <td><?= e($branch['branch_name']) ?></td>
                <td><?= (int) $branch['present'] ?></td>
                <td><?= (int) $branch['absent'] ?></td>
                <td><?= e(format_percent(percent((int) $branch['present'], (int) $branch['absent']))) ?></td>
                <td><?= !empty($branch['month_ended']) ? e(format_count($branch['calculated_attendees'])) : 'At month end' ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
<?php endif; ?>

<section class="panel section-gap">
  <h2>Services</h2>
  <?php if (!$report['sessions']): ?>
    <p class="muted">No attendance sessions in this period.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Date</th><th>Branch</th><th>Status</th><th>Present</th><th>Absent</th><th>Attendance</th></tr></thead>
        <tbody>
          <?php foreach ($report['sessions'] as $session): ?>
            <tr>
              <td><?= e(format_date($session['service_date'])) ?></td>
              <td><?= e($session['branch_name']) ?></td>
              <td><?= state_pill($session['status'] === 'finalized' ? 'finalized' : 'open') ?></td>
              <td><?= (int) $session['present'] ?></td>
              <td><?= $session['absent'] === null ? '—' : (int) $session['absent'] ?></td>
              <td><?= e(format_percent($session['percent'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php if ($scope['period'] === 'week'): ?>
  <?php foreach ($report['sessions'] as $session): ?>
    <section class="grid-2 section-gap">
      <article class="panel">
        <h2>Present · <?= e($session['branch_name']) ?></h2>
        <p class="muted"><?= e(format_date($session['service_date'])) ?></p>
        <?php if (!$session['present_names']): ?>
          <p class="muted">No present marks.</p>
        <?php else: ?>
          <ul class="review-list">
            <?php foreach ($session['present_names'] as $person): ?>
              <li><?= e($person['full_name']) ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </article>
      <article class="panel">
        <h2>Absent · <?= e($session['branch_name']) ?></h2>
        <?php if ($session['status'] !== 'finalized'): ?>
          <p class="muted">This session is still open, so absences are not listed.</p>
        <?php elseif (!$session['absent_names']): ?>
          <p class="muted">No absences.</p>
        <?php else: ?>
          <ul class="review-list">
            <?php foreach ($session['absent_names'] as $person): ?>
              <li><?= e($person['full_name']) ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </article>
    </section>
  <?php endforeach; ?>
<?php endif; ?>

<section class="panel section-gap">
  <h2>Member summary</h2>
  <?php if (!$report['members']): ?>
    <p class="muted">No finalized attendance in this period.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Member</th><th>Branch</th><th>Present</th><th>Absent</th><th>Attendance</th><th>Current consecutive</th></tr></thead>
        <tbody>
          <?php foreach ($report['members'] as $member): ?>
            <tr>
              <td><?= e($member['full_name']) ?></td>
              <td><?= e($member['branch_name']) ?></td>
              <td><?= (int) $member['present'] ?></td>
              <td><?= (int) $member['absent'] ?></td>
              <td><?= e(format_percent($member['percent'])) ?></td>
              <td><?= (int) $member['consecutive'] ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<section class="panel section-gap">
  <h2>Frequently absent in this period</h2>
  <?php if (!$report['frequent']): ?>
    <p class="muted">No member has two or more finalized absences in this period.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Member</th><th>Branch</th><th>Absences in period</th><th>Current consecutive</th><th>Attendance in period</th></tr></thead>
        <tbody>
          <?php foreach ($report['frequent'] as $member): ?>
            <tr>
              <td><?= e($member['full_name']) ?></td>
              <td><?= e($member['branch_name']) ?></td>
              <td><?= (int) $member['absent'] ?></td>
              <td><?= (int) $member['consecutive'] ?></td>
              <td><?= e(format_percent($member['percent'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
