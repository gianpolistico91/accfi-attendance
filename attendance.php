<?php
require __DIR__ . '/includes/bootstrap.php';
boot_page();

$branchId = (int) ($_POST['branch_id'] ?? selected_branch_id());
if (!can_access_branch($branchId)) {
    $branchId = selected_branch_id();
}
$branch = assert_branch($branchId);
$incoming = (string) ($_POST['date'] ?? $_GET['date'] ?? '');
if ($incoming === '' && isset($_GET['month'])) {
    $monthStart = (string) $_GET['month'] . '-01';
    if (!preg_match('/^\d{4}-\d{2}$/', (string) $_GET['month']) || !valid_date($monthStart)) {
        flash('error', 'Choose a valid month.');
        redirect('attendance.php');
    }
    $today = date('Y-m-d');
    $date = strncmp($today, (string) $_GET['month'], 7) === 0 ? $today : $monthStart;
} else {
    $date = $incoming !== '' ? $incoming : date('Y-m-d');
    if (!valid_date($date)) {
        flash('error', 'Choose a valid date.');
        redirect('attendance.php');
    }
}
$monthDays = days_in_month($date);

$showReview = isset($_GET['review']);
$showReopen = isset($_GET['reopen']);
$panelError = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if (is_admin()) {
            $_SESSION['branch_id'] = $branchId;
        }
        if ($action === 'create') {
            create_week_attendance($branchId, $date);
            flash('success', 'Attendance for ' . format_date($date) . ' is ready. Use Present or Absent for each person.');
            redirect(attendance_return($date));
        }
        if ($action === 'present') {
            $name = record_present($branchId, $date, (int) $_POST['member_id']);
            flash('success', $name . ' was recorded as present.');
            redirect(attendance_return($date));
        }
        if ($action === 'absent') {
            $name = record_absent($branchId, $date, (int) $_POST['member_id']);
            flash('success', $name . ' was recorded as absent.');
            redirect(attendance_return($date));
        }
        if ($action === 'undo') {
            $name = undo_present($branchId, $date, (int) $_POST['member_id']);
            flash('success', 'The attendance mark for ' . $name . ' was removed.');
            redirect(attendance_return($date));
        }
        if ($action === 'finalize') {
            $preview = finalize_session($branchId, $date, (int) $_POST['present_count'], (int) $_POST['absent_count']);
            flash('success', 'Attendance is finalized. ' . $preview['present'] . ' present and ' . $preview['will_absent'] . ' marked absent.');
            redirect(attendance_return($date));
        }
        if ($action === 'reopen') {
            reopen_session($branchId, $date, (string) ($_POST['reason'] ?? ''));
            flash('success', 'Attendance is open again. Automatic absences were cleared so you can correct the present list.');
            redirect(attendance_return($date));
        }
        throw new RuntimeException('That action is not available.');
    } catch (Throwable $e) {
        $panelError = client_error($e);
        if ($action === 'finalize') {
            $showReview = true;
        } elseif ($action === 'reopen') {
            $showReopen = true;
        } else {
            flash('error', $panelError);
            redirect(attendance_return($date));
        }
    }
}

if (is_admin()) {
    $_SESSION['branch_id'] = $branchId;
}
$session = find_session($branchId, $date);
$state = session_state($session);
if ($state === 'finalized') {
    $showReview = false;
}
if ($showReopen && !is_admin()) {
    flash('error', 'Only an administrator can reopen finalized attendance.');
    redirect(attendance_return($date));
}
if ($showReopen && $state !== 'finalized') {
    $showReopen = false;
}

$roll = roll_members($branchId, $date);
$attendance = $session ? session_attendance((int) $session['session_id']) : [];
$byMember = [];
foreach ($attendance as $row) {
    $byMember[(int) $row['member_id']] = $row;
}
$items = [];
$seen = [];
foreach ($roll as $member) {
    $id = (int) $member['member_id'];
    $seen[$id] = true;
    $items[] = ['member' => $member, 'attendance' => $byMember[$id] ?? null];
}
foreach ($attendance as $row) {
    $id = (int) $row['member_id'];
    if (!isset($seen[$id])) {
        $items[] = ['member' => $row, 'attendance' => $row, 'extra' => true];
    }
}
$groupRank = array_flip(age_groups());
usort($items, static function ($a, $b) use ($groupRank) {
    $left = $groupRank[$a['member']['age_group'] ?? ''] ?? 99;
    $right = $groupRank[$b['member']['age_group'] ?? ''] ?? 99;
    if ($left !== $right) {
        return $left <=> $right;
    }
    return strcasecmp($a['member']['full_name'], $b['member']['full_name']);
});

$presentCount = 0;
$absentCount = 0;
$waitingCount = 0;
foreach ($items as $item) {
    $status = $item['attendance']['status'] ?? '';
    if (counted_present($status)) {
        $presentCount++;
    } elseif (counted_absent($status)) {
        $absentCount++;
    } else {
        $waitingCount++;
    }
}
$preview = preview_for_session($session, $branchId, $date);
$events = $session ? session_events((int) $session['session_id']) : [];
$absenceById = [];
foreach (members_with_absences($branchId, 2) as $row) {
    $absenceById[(int) $row['member_id']] = $row;
}
$print = isset($_GET['print']);
$printHref = 'attendance.php?' . http_build_query(['date' => $date, 'print' => 1]);
$daySessions = [];
foreach (session_summaries($monthDays[0], $monthDays[count($monthDays) - 1], [$branchId]) as $summary) {
    $daySessions[$summary['service_date']] = $summary;
}
$monthCursor = new DateTimeImmutable($date);
$monthLabel = $monthCursor->format('F Y');
$dayLabel = $monthCursor->format('l, M j, Y');
$prevMonthDate = $monthCursor->modify('first day of last month')->format('Y-m-d');
$nextMonthDate = $monthCursor->modify('first day of next month')->format('Y-m-d');
if (strncmp($nextMonthDate, date('Y-m-d'), 7) === 0) {
    $nextMonthDate = date('Y-m-d');
}
$monthUpdate = month_attendee_update($branchId, $date);
$printUpdate = $print && isset($_GET['update']);
if ($printUpdate && !$monthUpdate['ready']) {
    flash('error', 'The calculated attendee update for ' . $monthUpdate['label'] . ' is prepared on ' . format_date($monthUpdate['closes_on']) . '.');
    redirect(attendance_return($date));
}

render_header($printUpdate ? 'Attendee update ' . $monthUpdate['label'] : ($print ? 'Attendance ' . format_date($date) : 'Attendance'), 'attendance', ['print' => $print]);

if ($printUpdate): ?>
<article class="sheet">
  <header class="sheet-banner">
    <div class="sheet-brand">
      <span class="brand-mark" aria-hidden="true">A</span>
      <div>
        <p>ACCFI</p>
        <strong>Attendance</strong>
      </div>
    </div>
    <div class="sheet-identity">
      <p class="sheet-kicker"><?= e($branch['branch_name']) ?></p>
      <h1>Attendee update</h1>
      <p><?= e($monthUpdate['label']) ?></p>
    </div>
    <p class="sheet-state finalized">Month end</p>
  </header>
  <?php render_attendee_update($monthUpdate, ['title' => '', 'class' => 'update-print', 'links' => [], 'id' => 'attendee-update']); ?>
  <footer class="sheet-foot">
    <div class="sheet-sign">
      <p><span>Prepared by</span></p>
      <p><span>Reviewed by</span></p>
    </div>
    <p class="sheet-printed">Printed <?= e(format_datetime(date('Y-m-d H:i:s'))) ?> · <?= e(current_user()['full_name'] ?? '') ?></p>
  </footer>
</article>
<?php
render_footer();
return;
endif;

if ($print):
  $sheetStats = [
      ['label' => 'Present', 'value' => (string) $presentCount],
  ];
  if ($state === 'finalized' || $absentCount > 0) {
      $sheetStats[] = ['label' => 'Absent', 'value' => (string) $absentCount];
  }
  if ($state !== 'finalized') {
      $sheetStats[] = ['label' => 'Not recorded', 'value' => (string) $waitingCount];
  }
  $sheetStats[] = ['label' => 'On the list', 'value' => (string) count($items)];
  if ($state === 'finalized') {
      $sheetStats[] = ['label' => 'Attendance', 'value' => format_percent(percent($presentCount, $absentCount))];
  }
  $stateLabel = $state === 'not_started' ? 'Not started' : ucfirst($state);
?>
<article class="sheet">
  <header class="sheet-banner">
    <div class="sheet-brand">
      <span class="brand-mark" aria-hidden="true">A</span>
      <div>
        <p>ACCFI</p>
        <strong>Attendance</strong>
      </div>
    </div>
    <div class="sheet-identity">
      <p class="sheet-kicker"><?= e($branch['branch_name']) ?></p>
      <h1>Attendance sheet</h1>
      <p><?= e($dayLabel) ?></p>
    </div>
    <p class="sheet-state <?= e($state) ?>"><?= e($stateLabel) ?></p>
  </header>
  <dl class="sheet-counts">
    <?php foreach ($sheetStats as $stat): ?>
      <div>
        <dt><?= e($stat['label']) ?></dt>
        <dd><?= e($stat['value']) ?></dd>
      </div>
    <?php endforeach; ?>
  </dl>
  <?php if ($absenceById): ?>
    <aside class="sheet-alert">
      <strong>Absence alert</strong>
      <p>These members already have 2 or more finalized absences.</p>
      <ul>
        <?php foreach ($absenceById as $row): ?>
          <li><?= e($row['full_name']) ?> — <?= (int) $row['absent'] ?> absences<?php if ((int) $row['consecutive'] >= 2): ?>, <?= (int) $row['consecutive'] ?> in a row<?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </aside>
  <?php endif; ?>
  <?php if (!$items): ?>
    <p class="sheet-empty">No active members on this list.</p>
  <?php else: ?>
    <table class="sheet-roll">
      <thead>
        <tr><th class="num">No.</th><th>Member</th><th>Contact</th><th>Attendance</th><th>Recorded</th></tr>
      </thead>
      <tbody>
        <?php $printGroup = null; ?>
        <?php $printNumber = 0; ?>
        <?php foreach ($items as $item): ?>
          <?php
            $member = $item['member'];
            $row = $item['attendance'];
            $status = $row['status'] ?? '';
            $group = member_age_group($member);
            $printNumber++;
          ?>
          <?php if ($group !== $printGroup): ?>
            <?php $printGroup = $group; ?>
            <tr class="sheet-group"><th colspan="5"><?= e($group) ?></th></tr>
          <?php endif; ?>
          <tr class="<?= $absenceById[(int) $member['member_id']] ?? null ? 'is-alert' : '' ?>">
            <td class="num"><?= $printNumber ?></td>
            <td>
              <strong><?= e($member['full_name']) ?></strong>
              <?php if ($absenceById[(int) $member['member_id']] ?? null): ?>
                <span class="sheet-flag">Absence alert</span>
              <?php endif; ?>
            </td>
            <td><?= e($member['phone'] ?? '') ?: '—' ?></td>
            <td>
              <?php if (counted_present($status)): ?><span class="mark present">Present</span>
              <?php elseif (counted_absent($status)): ?><span class="mark absent">Absent</span>
              <?php else: ?><span class="sheet-blank" aria-label="Not recorded"></span>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($row && counted_present($status)): ?>
                <?= e(format_time($row['time_in'])) ?><?= !empty($row['recorded_by_name']) ? ' · ' . e($row['recorded_by_name']) : '' ?>
              <?php elseif ($row && ($row['source'] ?? '') === 'finalize'): ?>
                Marked when finalized
              <?php elseif ($row && counted_absent($status)): ?>
                Marked absent<?= !empty($row['recorded_by_name']) ? ' · ' . e($row['recorded_by_name']) : '' ?>
              <?php else: ?>
                —
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <footer class="sheet-foot">
    <?php if ($state === 'finalized' && !empty($session['finalized_by_name'])): ?>
      <p class="sheet-note">Finalized by <?= e($session['finalized_by_name']) ?> on <?= e(format_datetime($session['finalized_at'])) ?>.</p>
    <?php elseif ($state !== 'finalized'): ?>
      <p class="sheet-note">Names without a mark are not absent yet. Absent is recorded when this day is finalized.</p>
    <?php endif; ?>
    <div class="sheet-sign">
      <p><span>Prepared by</span></p>
      <p><span>Reviewed by</span></p>
    </div>
    <p class="sheet-printed">Printed <?= e(format_datetime(date('Y-m-d H:i:s'))) ?> · <?= e(current_user()['full_name'] ?? '') ?></p>
  </footer>
</article>
<?php
render_footer();
return;
endif;
?>
<div class="page-head">
  <div>
    <h1><?= e($branch['branch_name']) ?></h1>
    <p class="lede">Pick a day in the calendar. Sunday service and a Friday meeting each stay on their own day. Use Present or Absent inside that day. Anyone left unmarked is not absent until the day is finalized.</p>
  </div>
  <div class="actions no-print">
    <a class="btn ghost" href="<?= e($printHref) ?>" target="_blank">Print attendance</a>
    <?= state_pill($state) ?>
  </div>
</div>

<section class="panel calendar-board">
  <div class="cal-nav no-print">
    <?php if (valid_date($prevMonthDate)): ?>
      <a class="btn ghost small" href="attendance.php?date=<?= e($prevMonthDate) ?>">Previous</a>
    <?php else: ?>
      <span></span>
    <?php endif; ?>
    <h2><?= e($monthLabel) ?></h2>
    <?php if (valid_date($nextMonthDate)): ?>
      <a class="btn ghost small" href="attendance.php?date=<?= e($nextMonthDate) ?>">Next</a>
    <?php else: ?>
      <span></span>
    <?php endif; ?>
  </div>
  <?php render_month_calendar($date, $daySessions); ?>
  <?php if ($monthUpdate['ready']): ?>
    <p class="muted">
      <a href="#attendee-update">Month-end attendee update</a> for <?= e($monthUpdate['label']) ?>
      <?php if ($monthUpdate['calculated_attendees'] !== null): ?>
        · <?= e(format_count($monthUpdate['calculated_attendees'])) ?> calculated attendees
      <?php endif; ?>
    </p>
  <?php else: ?>
    <p class="muted">The calculated attendee update for <?= e($monthUpdate['label']) ?> is prepared on <?= e(format_date($monthUpdate['closes_on'])) ?>.</p>
  <?php endif; ?>
  <p class="day-picked"><?= e($dayLabel) ?></p>

<?php if ($panelError): ?><div class="flash error"><?= e($panelError) ?></div><?php endif; ?>

<?php if ($state === 'finalized'): ?>
  <section class="banner final">
    <h2>This session is finalized</h2>
    <p>
      <?= e($session['finalized_by_name'] ?: 'An authorized user') ?> finalized it on <?= e(format_datetime($session['finalized_at'])) ?>.
      Present marks and absences stay locked unless an administrator reopens the session and gives a reason.
    </p>
  </section>
<?php elseif ($session && $session['reopened_at']): ?>
  <section class="banner warn">
    <h2>This session was reopened</h2>
    <p><?= e($session['reopened_by_name'] ?: 'An administrator') ?> reopened it on <?= e(format_datetime($session['reopened_at'])) ?>. Reason: <?= e($session['reopen_reason']) ?></p>
  </section>
<?php else: ?>
  <section class="banner">
    <h2>Session is <?= $state === 'open' ? 'open' : 'not started' ?></h2>
    <p>Use Present or Absent for each person. Anyone still without a mark is not absent. Finalize only after the list has been reviewed.</p>
    <?php if ($state === 'not_started'): ?>
      <form method="post" class="actions section-gap" data-once>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <input type="hidden" name="branch_id" value="<?= (int) $branchId ?>">
        <input type="hidden" name="date" value="<?= e($date) ?>">
        <button class="btn primary" type="submit">Create attendance for <?= e($dayLabel) ?></button>
      </form>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if ($showReview): ?>
  <section class="panel section-gap">
    <h2>Finalize attendance</h2>
    <p>Finalizing closes <?= e($branch['branch_name']) ?> for <?= e(format_date($date)) ?>. Every active member registered on or before this date who has no attendance record will be marked <strong>absent</strong>.</p>
    <div class="branch-metrics">
      <div><span>Present</span><strong><?= (int) $preview['present'] ?></strong></div>
      <div><span>Will be marked absent</span><strong><?= (int) $preview['will_absent'] ?></strong></div>
    </div>
    <?php if ($preview['absent_members']): ?>
      <h3>These members will be marked absent</h3>
      <ul class="review-list">
        <?php foreach ($preview['absent_members'] as $member): ?>
          <?php $priorAbsences = (int) ($absenceById[(int) $member['member_id']]['absent'] ?? 0); ?>
          <li>
            <?= e($member['full_name']) ?>
            <?php if ($priorAbsences + 1 >= 2): ?>
              <span class="pill care">Absence alert: this will be absence <?= (int) ($priorAbsences + 1) ?></span>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php else: ?>
      <p>Everyone on the list already has a present mark. Finalizing will record no absences.</p>
    <?php endif; ?>
    <form method="post" class="actions section-gap" data-once>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="finalize">
      <input type="hidden" name="branch_id" value="<?= (int) $branchId ?>">
      <input type="hidden" name="date" value="<?= e($date) ?>">
      <input type="hidden" name="present_count" value="<?= (int) $preview['present'] ?>">
      <input type="hidden" name="absent_count" value="<?= (int) $preview['will_absent'] ?>">
      <a class="btn ghost" href="<?= e(attendance_return($date)) ?>">Go back</a>
      <button class="btn primary" type="submit">Confirm and mark absent</button>
    </form>
  </section>
<?php elseif ($showReopen): ?>
  <section class="panel section-gap">
    <h2>Reopen finalized attendance</h2>
    <p>Reopening returns this session to open. Automatic absent marks for this service are removed so the present list can be corrected. Members are not treated as absent again until the session is finalized. The earlier finalize and the reason for reopening stay in the session history.</p>
    <form method="post" class="stack" data-once>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reopen">
      <input type="hidden" name="branch_id" value="<?= (int) $branchId ?>">
      <input type="hidden" name="date" value="<?= e($date) ?>">
      <label>Reason
        <textarea name="reason" required minlength="5" maxlength="500" placeholder="What needs to be corrected?"></textarea>
      </label>
      <div class="actions">
        <a class="btn ghost" href="<?= e(attendance_return($date)) ?>">Cancel</a>
        <button class="btn danger" type="submit">Reopen attendance</button>
      </div>
    </form>
  </section>
<?php else: ?>
  <div class="finalize-bar no-print">
    <div>
      <strong><?= $presentCount ?> present</strong>
      <p>
        <?php if ($state === 'finalized'): ?>
          <?= $absentCount ?> absent
          <?php if ($waitingCount > 0): ?> · <?= $waitingCount ?> active member<?= $waitingCount === 1 ? '' : 's' ?> joined the list after finalizing<?php endif; ?>
        <?php else: ?>
          <?php if ($absentCount > 0): ?><?= $absentCount ?> absent · <?php endif; ?>
          <?= $waitingCount ?> not yet recorded
        <?php endif; ?>
      </p>
    </div>
    <div class="actions">
      <a class="btn light" href="<?= e($printHref) ?>" target="_blank">Print attendance</a>
      <?php if ($state === 'finalized' && is_admin()): ?>
        <a class="btn light" href="<?= e(attendance_return($date) . '&reopen=1') ?>">Reopen attendance</a>
      <?php elseif ($state !== 'finalized'): ?>
        <a class="btn primary" href="<?= e(attendance_return($date) . '&review=1') ?>">Finalize attendance</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!$items): ?>
    <?php render_empty('No active members on this list', 'Add members for ' . $branch['branch_name'] . ' before recording attendance.', 'members.php?new=1', 'Add a member'); ?>
  <?php else: ?>
    <div class="list-tools no-print">
      <label>Search this list
        <input type="search" data-roll-filter placeholder="Type a name">
      </label>
      <label>Group
        <select data-group-filter>
          <option value="all">All</option>
          <?php foreach (age_groups() as $groupName): ?>
            <?php
              $groupCount = 0;
              foreach ($items as $counted) {
                  if (member_age_group($counted['member']) === $groupName) {
                      $groupCount++;
                  }
              }
            ?>
            <option value="<?= e($groupName) ?>"><?= e($groupName) ?> · <?= $groupCount ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <p class="empty" data-filter-empty hidden>No member on this list matches that search.</p>
    <?php if ($absenceById): ?>
      <section class="banner warn">
        <h2><?= count($absenceById) === 1 ? '1 member has' : count($absenceById) . ' members have' ?> 2 or more absences</h2>
        <ul class="alert-names">
          <?php foreach ($absenceById as $row): ?>
            <li>
              <a href="member.php?id=<?= (int) $row['member_id'] ?>"><?= e($row['full_name']) ?></a>
              — <?= (int) $row['absent'] ?> absences<?php if ((int) $row['consecutive'] >= 2): ?>, <?= (int) $row['consecutive'] ?> in a row<?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
    <?php $currentGroup = null; ?>
    <?php foreach ($items as $item): ?>
        <?php
          $member = $item['member'];
          $row = $item['attendance'];
          $status = $row['status'] ?? '';
          $absenceAlert = $absenceById[(int) $member['member_id']] ?? null;
          $group = member_age_group($member);
          $openGroup = $group !== $currentGroup;
          if ($openGroup && $currentGroup !== null) {
              echo '</ul></section>';
          }
          $currentGroup = $group;
        ?>
        <?php if ($openGroup): ?>
          <section class="group-block" data-group-block="<?= e($group) ?>">
            <h2><?= e($group) ?></h2>
            <ul class="roll">
        <?php endif; ?>
        <li id="member-<?= (int) $member['member_id'] ?>" class="roll-item<?= $absenceAlert ? ' alert' : '' ?>" data-name="<?= e($member['full_name']) ?>" data-group="<?= e($group) ?>">
          <div>
            <strong><?= e($member['full_name']) ?></strong>
            <span class="record-meta"><?= member_meta_html($member) ?: 'No contact number' ?></span>
            <?php if ($absenceAlert): ?>
              <span class="pill care">Absence alert: <?= (int) $absenceAlert['absent'] ?> absences</span>
            <?php endif; ?>
            <?php if ($row && counted_present($status)): ?>
              <span class="record-meta">Recorded <?= e(format_time($row['time_in'])) ?><?= $row['recorded_by_name'] ? ' by ' . e($row['recorded_by_name']) : '' ?></span>
            <?php elseif ($row && $row['source'] === 'finalize'): ?>
              <span class="record-meta">Marked absent when attendance was finalized</span>
            <?php elseif ($row && counted_absent($status)): ?>
              <span class="record-meta">Marked absent<?= $row['recorded_by_name'] ? ' by ' . e($row['recorded_by_name']) : '' ?></span>
            <?php endif; ?>
          </div>
          <div class="roll-actions">
            <?php if ($state !== 'finalized'): ?>
              <?php if (counted_present($status)): ?>
                <button class="btn present small is-on" type="button" disabled>Present</button>
              <?php else: ?>
                <form method="post" data-once data-keep-scroll="<?= (int) $member['member_id'] ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="present">
                  <input type="hidden" name="branch_id" value="<?= (int) $branchId ?>">
                  <input type="hidden" name="date" value="<?= e($date) ?>">
                  <input type="hidden" name="member_id" value="<?= (int) $member['member_id'] ?>">
                  <button class="btn present small" type="submit">Present</button>
                </form>
              <?php endif; ?>
              <?php if (counted_absent($status)): ?>
                <button class="btn absent small is-on" type="button" disabled>Absent</button>
              <?php else: ?>
                <form method="post" data-once data-keep-scroll="<?= (int) $member['member_id'] ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="absent">
                  <input type="hidden" name="branch_id" value="<?= (int) $branchId ?>">
                  <input type="hidden" name="date" value="<?= e($date) ?>">
                  <input type="hidden" name="member_id" value="<?= (int) $member['member_id'] ?>">
                  <button class="btn absent small" type="submit">Absent</button>
                </form>
              <?php endif; ?>
              <?php if ($row && ($row['source'] ?? '') === 'manual'): ?>
                <form method="post" data-once data-keep-scroll="<?= (int) $member['member_id'] ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="undo">
                  <input type="hidden" name="branch_id" value="<?= (int) $branchId ?>">
                  <input type="hidden" name="date" value="<?= e($date) ?>">
                  <input type="hidden" name="member_id" value="<?= (int) $member['member_id'] ?>">
                  <button class="linkish" type="submit">Undo</button>
                </form>
              <?php endif; ?>
            <?php elseif ($row): ?>
              <?= presence_pill($status) ?>
            <?php else: ?>
              <span class="pill idle">Not on the finalized list</span>
            <?php endif; ?>
          </div>
        </li>
    <?php endforeach; ?>
    <?php if ($currentGroup !== null): ?></ul></section><?php endif; ?>
  <?php endif; ?>
<?php endif; ?>
</section>

<?php if ($events): ?>
  <section class="panel section-gap">
    <h2>Session history</h2>
    <ul class="timeline">
      <?php foreach ($events as $event): ?>
        <li>
          <strong>
            <?php if ($event['event_type'] === 'finalized'): ?>
              Finalized
            <?php elseif ($event['event_type'] === 'reopened'): ?>
              Reopened
            <?php else: ?>
              Opened
            <?php endif; ?>
          </strong>
          <span class="record-meta">
            <?= e($event['full_name'] ?: 'System') ?> · <?= e(format_datetime($event['created_at'])) ?>
            <?php if ($event['event_type'] === 'finalized'): ?>
              · <?= (int) $event['present_count'] ?> present, <?= (int) $event['absent_count'] ?> absent
            <?php endif; ?>
          </span>
          <?php if ($event['reason']): ?><p><?= e($event['reason']) ?></p><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>
<?php if ($monthUpdate['ready']): ?>
  <?php render_attendee_update($monthUpdate, ['links' => ['print'], 'id' => 'attendee-update']); ?>
<?php endif; ?>
<?php render_footer(); ?>
