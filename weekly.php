<?php
require __DIR__ . '/includes/bootstrap.php';
boot_page();

$anchor = (string) ($_GET['date'] ?? date('Y-m-d'));
if (!valid_date($anchor)) {
    $anchor = date('Y-m-d');
}
[$start, $end] = week_bounds($anchor);
$prev = (new DateTimeImmutable($start))->modify('-7 days')->format('Y-m-d');
$next = (new DateTimeImmutable($start))->modify('+7 days')->format('Y-m-d');
$nextAllowed = $next <= (new DateTimeImmutable('today'))->modify('+7 days')->format('Y-m-d');
$visible = visible_branch_ids();
$summaries = session_summaries($start, $end, $visible);
$selected = selected_branch_id();

$byBranch = [];
foreach (branches() as $branch) {
    $id = (int) $branch['branch_id'];
    if (!in_array($id, $visible, true)) {
        continue;
    }
    $sessions = array_values(array_filter($summaries, static fn ($row) => (int) $row['branch_id'] === $id));
    $primary = choose_primary($sessions);
    $byBranch[$id] = ['branch' => $branch, 'session' => $primary];
}

$detail = $byBranch[$selected] ?? reset($byBranch);
$detailSession = $detail['session'] ?? null;
$present = [];
$absent = [];
$profiles = [];
if ($detailSession) {
    foreach (session_attendance((int) $detailSession['session_id']) as $row) {
        if (counted_present($row['status'])) {
            $present[] = $row;
        } elseif ($detailSession['status'] === 'finalized' && counted_absent($row['status'])) {
            $absent[] = $row;
        }
    }
    foreach (absence_board((int) $detail['branch']['branch_id'], false) as $row) {
        $profiles[(int) $row['member_id']] = $row;
    }
}

render_header('Weekly monitor', 'weekly');
?>
<div class="page-head">
  <div>
    <h1><?= e(format_week($start)) ?></h1>
    <p class="lede">Present and absent lists stay separated by church. Absences are shown only after that branch finalizes the service.</p>
  </div>
  <div class="actions no-print">
    <a class="btn ghost" href="weekly.php?date=<?= e($prev) ?>">Previous week</a>
    <?php if ($nextAllowed): ?><a class="btn ghost" href="weekly.php?date=<?= e($next) ?>">Next week</a><?php endif; ?>
  </div>
</div>

<form method="get" class="filters no-print">
  <label>Any date in the week
    <input type="date" name="date" value="<?= e($anchor) ?>">
  </label>
  <button class="btn ghost" type="submit">Show week</button>
</form>

<section class="grid-branches">
  <?php foreach ($byBranch as $id => $card): ?>
    <?php
      $session = $card['session'];
      $state = $session ? ($session['status'] === 'finalized' ? 'finalized' : 'open') : 'not_started';
      $presentN = $session ? (int) $session['present_count'] : null;
      $absentN = $state === 'finalized' ? (int) $session['absent_count'] : null;
      $pct = $state === 'finalized' ? percent((int) $presentN, (int) $absentN) : null;
    ?>
    <article class="panel branch-card <?= e($card['branch']['branch_code']) ?>">
      <div class="spread">
        <h2><?= e($card['branch']['branch_name']) ?></h2>
        <?= state_pill($state) ?>
      </div>
      <div class="branch-metrics">
        <div><span>Present</span><strong><?= e(format_count($presentN)) ?></strong></div>
        <div><span>Absent</span><strong><?= e(format_count($absentN)) ?></strong></div>
        <div><span>Attendance</span><strong><?= e(format_percent($pct)) ?></strong></div>
      </div>
      <?= meter($pct) ?>
      <?php if ((int) $id !== $selected && is_admin()): ?>
        <p><a href="weekly.php?date=<?= e($anchor) ?>&switch_branch=<?= (int) $id ?>">Show this branch's member lists</a></p>
      <?php elseif ((int) $id === $selected): ?>
        <p class="muted">Member lists below are for this branch only.</p>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
</section>

<section class="grid-2 section-gap">
  <article class="panel">
    <h2>Present · <?= e($detail['branch']['branch_name']) ?></h2>
    <?php if (!$detailSession): ?>
      <p class="muted">No attendance session for this week.</p>
    <?php elseif (!$present): ?>
      <p class="muted">No present marks yet.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Member</th><th>Time</th><th>Recorded by</th></tr></thead>
          <tbody>
            <?php foreach ($present as $row): ?>
              <tr>
                <td><a href="member.php?id=<?= (int) $row['member_id'] ?>"><?= e($row['full_name']) ?></a></td>
                <td><?= e(format_time($row['time_in'])) ?></td>
                <td><?= e($row['recorded_by_name'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </article>
  <article class="panel">
    <h2>Absent · <?= e($detail['branch']['branch_name']) ?></h2>
    <?php if (!$detailSession || $detailSession['status'] !== 'finalized'): ?>
      <p class="muted">Absences are identified when attendance is finalized. This session is still <?= $detailSession ? 'open' : 'not started' ?>.</p>
    <?php elseif (!$absent): ?>
      <p class="muted">No absences for this finalized service.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Member</th><th>Total absences</th><th>In a row</th><th>Attendance</th></tr></thead>
          <tbody>
            <?php foreach ($absent as $row): ?>
              <?php $profile = $profiles[(int) $row['member_id']] ?? null; ?>
              <tr>
                <td><a href="member.php?id=<?= (int) $row['member_id'] ?>"><?= e($row['full_name']) ?></a></td>
                <td><?= (int) ($profile['absent'] ?? 0) ?></td>
                <td><?= (int) ($profile['consecutive'] ?? 0) ?></td>
                <td><?= e(format_percent($profile['percent'] ?? null)) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </article>
</section>
<?php render_footer(); ?>
