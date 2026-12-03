<?php
require __DIR__ . '/includes/bootstrap.php';
boot_page();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_week') {
    check_csrf();
    try {
        $branchId = (int) ($_POST['branch_id'] ?? selected_branch_id());
        $session = create_week_attendance($branchId);
        if (is_admin()) {
            $_SESSION['branch_id'] = $branchId;
        }
        $branch = branch_by_id($branchId);
        flash('success', 'This week\'s attendance is ready for ' . $branch['branch_name'] . '.');
        redirect('attendance.php?date=' . urlencode($session['service_date']));
    } catch (Throwable $e) {
        flash('error', client_error($e));
        redirect('index.php');
    }
}

$data = dashboard_payload();
$sunday = $data['week_start'];
render_header('Dashboard', 'dashboard');
?>
<div class="page-head">
  <div>
    <h1>This week</h1>
    <p class="lede"><?= e(format_week($sunday)) ?>. Sunday service stays the weekly session. A Friday meeting, or any other day, is taken inside the attendance calendar. Absences appear after that day is finalized.</p>
  </div>
  <?php $workingCard = $data['by_branch'][selected_branch_id()] ?? null; ?>
  <?php if ($workingCard && $workingCard['state'] === 'not_started'): ?>
    <form method="post" class="no-print" data-once>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_week">
      <input type="hidden" name="branch_id" value="<?= (int) selected_branch_id() ?>">
      <button class="btn primary" type="submit">Create this Sunday's attendance</button>
    </form>
  <?php else: ?>
    <a class="btn primary no-print" href="attendance.php?date=<?= e($workingCard['session']['service_date'] ?? $sunday) ?>">Record attendance</a>
  <?php endif; ?>
</div>

<?php if ($data['absence_alerts']): ?>
  <?php $alertCount = count($data['absence_alerts']); ?>
  <section class="banner warn">
    <h2><?= $alertCount === 1 ? '1 member has' : $alertCount . ' members have' ?> 2 or more absences</h2>
    <ul class="alert-names">
      <?php foreach (array_slice($data['absence_alerts'], 0, 8) as $row): ?>
        <li>
          <a href="member.php?id=<?= (int) $row['member_id'] ?>"><?= e($row['full_name']) ?></a>
          — <?= (int) $row['absent'] ?> absences<?php if ((int) $row['consecutive'] >= 2): ?>, <?= (int) $row['consecutive'] ?> weeks in a row<?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($alertCount > 8): ?><p><?= $alertCount - 8 ?> more are on the absence list.</p><?php endif; ?>
    <p><a href="frequent.php">Review these absences</a></p>
  </section>
<?php endif; ?>

<section class="stats">
  <article class="stat">
    <span>Registered members</span>
    <strong><?= e(format_count($data['registered'])) ?></strong>
    <em><?= e(format_count($data['active'])) ?> active</em>
  </article>
  <article class="stat">
    <span>Present this week</span>
    <strong><?= e(format_count($data['present'])) ?></strong>
    <em><?= $data['present'] === null ? 'No session recorded yet' : 'Recorded so far' ?></em>
  </article>
  <article class="stat">
    <span>Absent this week</span>
    <strong><?= e(format_count($data['absent'])) ?></strong>
    <em><?= $data['all_final'] ? 'Marked after finalizing' : 'Waiting for every branch to finalize' ?></em>
  </article>
  <article class="stat">
    <span>Weekly attendance</span>
    <strong><?= e(format_percent($data['percent'])) ?></strong>
    <em><?= $data['all_final'] ? 'Finalized sessions only' : 'Percentage is ready after finalizing' ?></em>
  </article>
</section>

<section class="grid-branches">
  <?php foreach ($data['by_branch'] as $card): ?>
    <?php $branch = $card['branch']; ?>
    <article class="panel branch-card <?= e($branch['branch_code']) ?>">
      <div class="spread">
        <h2><?= e($branch['branch_name']) ?></h2>
        <?= state_pill($card['state']) ?>
      </div>
      <p class="muted"><?= e(format_count($card['registered'])) ?> registered · <?= e(format_count($card['active'])) ?> active</p>
      <div class="branch-metrics">
        <div><span>Present</span><strong><?= e(format_count($card['present'])) ?></strong></div>
        <div><span>Absent</span><strong><?= e(format_count($card['absent'])) ?></strong></div>
        <div><span>Attendance</span><strong><?= e(format_percent($card['percent'])) ?></strong></div>
      </div>
      <?php if ($card['percent'] !== null): ?><?= meter($card['percent']) ?><?php endif; ?>
      <p class="muted">
        <?php if ($card['state'] === 'not_started'): ?>
          No attendance session for this week yet.
        <?php elseif ($card['state'] === 'open'): ?>
          Session is open. Members without a present mark are not absent yet.
        <?php else: ?>
          Finalized<?= $card['session']['finalized_by_name'] ? ' by ' . e($card['session']['finalized_by_name']) : '' ?>.
        <?php endif; ?>
      </p>
      <?php if (can_access_branch((int) $branch['branch_id'])): ?>
        <?php if ($card['state'] === 'not_started'): ?>
          <form method="post" class="no-print" data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_week">
            <input type="hidden" name="branch_id" value="<?= (int) $branch['branch_id'] ?>">
            <button class="btn primary small" type="submit">Create this Sunday's attendance</button>
          </form>
        <?php else: ?>
          <a class="btn ghost small no-print" href="attendance.php?date=<?= e($card['session']['service_date'] ?? $sunday) ?>&switch_branch=<?= (int) $branch['branch_id'] ?>">Open this Sunday</a>
        <?php endif; ?>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
</section>

<section class="section-gap" id="attendee-update">
  <h2>Month-end attendee update</h2>
  <?php $closedLabel = $data['month_updates'][0]['label'] ?? ''; ?>
  <p class="muted"><?= e($closedLabel) ?>. Calculated attendees for each church are the average present count across finalized services, rounded to the nearest whole number.</p>
  <div class="grid-branches">
    <?php foreach ($data['month_updates'] as $update): ?>
      <?php render_attendee_update($update, [
          'members' => false,
          'title' => $update['branch_name'],
          'class' => 'panel branch-card ' . $update['branch_code'],
          'links' => ['print', 'open'],
      ]); ?>
    <?php endforeach; ?>
  </div>
</section>

<section class="grid-2">
  <article class="panel">
    <div class="spread">
      <h2>Frequently absent</h2>
      <a href="frequent.php">View all</a>
    </div>
    <?php if (!$data['frequent']): ?>
      <?php render_empty('No repeated absences yet', 'Members appear here after finalized weeks show two or more absences, or two weeks in a row.'); ?>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Member</th><th>Branch</th><th>Absences</th><th>In a row</th><th>Attendance</th></tr>
          </thead>
          <tbody>
            <?php foreach ($data['frequent'] as $row): ?>
              <tr>
                <td><a href="member.php?id=<?= (int) $row['member_id'] ?>"><?= e($row['full_name']) ?></a></td>
                <td><?= e($row['branch_name']) ?></td>
                <td><?= (int) $row['absent'] ?></td>
                <td><?= (int) $row['consecutive'] ?></td>
                <td><?= e(format_percent($row['percent'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </article>

  <article class="panel">
    <h2>Weekly overview</h2>
    <p class="muted">The last eight weeks. An open week counts presents only.</p>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Week</th>
            <?php foreach ($data['by_branch'] as $card): ?>
              <th><?= e($card['branch']['branch_code'] === 'bay' ? 'Bay' : 'Calauan') ?></th>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($data['weeks'] as $week): ?>
            <tr>
              <td><?= e(format_week($week['start'])) ?></td>
              <?php foreach ($week['cells'] as $cell): ?>
                <td>
                  <?php if (!$cell): ?>
                    <span class="muted">Not started</span>
                  <?php elseif ($cell['status'] !== 'finalized'): ?>
                    <span class="pill open">Open</span>
                    <span class="record-meta"><?= (int) $cell['present_count'] ?> present</span>
                  <?php else: ?>
                    <?php $pct = percent((int) $cell['present_count'], (int) $cell['absent_count']); ?>
                    <strong><?= e(format_percent($pct)) ?></strong>
                    <span class="record-meta"><?= (int) $cell['present_count'] ?> present · <?= (int) $cell['absent_count'] ?> absent</span>
                    <?= meter($pct) ?>
                  <?php endif; ?>
                </td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </article>
</section>
<?php render_footer(); ?>
