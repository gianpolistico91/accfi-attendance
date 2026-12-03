<?php
require __DIR__ . '/includes/bootstrap.php';
boot_page();

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    redirect('members.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'followup') {
            add_follow_up($id, (string) ($_POST['content'] ?? ''));
            flash('success', 'Follow-up note saved.');
        } elseif ($action === 'dismiss') {
            dismiss_follow_up((int) $_POST['note_id']);
            flash('success', 'Follow-up note dismissed.');
        } else {
            throw new RuntimeException('That action is not available.');
        }
    } catch (Throwable $e) {
        flash('error', client_error($e));
    }
    $period = $_GET['period'] ?? 'all';
    $date = $_GET['date'] ?? date('Y-m-d');
    redirect('member.php?id=' . $id . '&period=' . urlencode((string) $period) . '&date=' . urlencode((string) $date) . '#follow-up');
}

try {
    $profile = member_absence_profile($id);
} catch (Throwable $e) {
    flash('error', client_error($e));
    redirect('members.php');
}

$period = (string) ($_GET['period'] ?? 'all');
if (!in_array($period, ['all', 'week', 'month', 'year'], true)) {
    $period = 'all';
}
$anchor = (string) ($_GET['date'] ?? date('Y-m-d'));
if (!valid_date($anchor)) {
    $anchor = date('Y-m-d');
}
$history = member_history($id, $period, $anchor);
$notes = member_notes($id);
$activity = member_activity($id);

render_header($profile['full_name'], 'members');
?>
<div class="profile-head">
  <div>
    <p class="eyebrow"><?= e($profile['branch_name']) ?></p>
    <h1><?= e($profile['full_name']) ?></h1>
    <p class="lede">
      <?= e(member_age_group($profile) === 'Not set' ? 'Group not set' : member_age_group($profile)) ?>
      · <?= member_meta_html($profile) ?: 'No contact number' ?>
      · Registered <?= e(format_date($profile['registration_date'])) ?>
      · <?= e(ucfirst($profile['status'])) ?>
      <?php if (!empty($profile['ministry_name'])): ?> · <?= e($profile['ministry_name']) ?><?php endif; ?>
    </p>
    <?php if ($profile['status'] !== 'active'): ?>
      <p class="banner warn">This member is inactive and is left off new attendance sessions. Past records stay as they were.</p>
    <?php endif; ?>
  </div>
  <div class="actions no-print">
    <a class="btn ghost" href="members.php?edit=<?= (int) $profile['member_id'] ?>">Edit</a>
    <a class="btn danger" href="members.php?delete=<?= (int) $profile['member_id'] ?>">Delete</a>
    <a class="btn ghost" href="attendance.php">Record attendance</a>
  </div>
</div>

<section class="stats">
  <article class="stat"><span>Total attendance</span><strong><?= (int) $profile['present'] ?></strong><em>Finalized services</em></article>
  <article class="stat"><span>Total absences</span><strong><?= (int) $profile['absent'] ?></strong><em><?= (int) $profile['consecutive'] ?> consecutive</em></article>
  <article class="stat"><span>Attendance</span><strong><?= e(format_percent($profile['percent'])) ?></strong><?= meter($profile['percent']) ?></article>
  <article class="stat"><span>Open sessions</span><strong><?= (int) $profile['open_present'] ?></strong><em>Present marks not finalized yet</em></article>
</section>

<?php
  $closedUpdate = month_attendee_update((int) $profile['branch_id'], closed_month_anchor());
  $monthRow = null;
  foreach ($closedUpdate['members'] as $row) {
      if ((int) $row['member_id'] === (int) $profile['member_id']) {
          $monthRow = $row;
          break;
      }
  }
?>
<section class="panel section-gap">
  <div class="spread">
    <h2><?= e($closedUpdate['label']) ?> attendee update</h2>
    <a class="btn ghost small no-print" href="attendance.php?date=<?= e($closedUpdate['to']) ?>&switch_branch=<?= (int) $profile['branch_id'] ?>#attendee-update">Open month</a>
  </div>
  <?php if ($monthRow): ?>
    <p><?= (int) $monthRow['present'] ?> present · <?= (int) $monthRow['absent'] ?> absent · <?= e(format_percent($monthRow['percent'])) ?>.</p>
    <p class="muted">
      <?php if ($closedUpdate['calculated_attendees'] === null): ?>
        <?= e($closedUpdate['branch_name']) ?> has no finalized services in this month.
      <?php else: ?>
        <?= e($closedUpdate['branch_name']) ?> calculated attendees: <?= e(format_count($closedUpdate['calculated_attendees'])) ?>.
      <?php endif; ?>
    </p>
  <?php else: ?>
    <p class="muted">No finalized attendance for <?= e($profile['full_name']) ?> in <?= e($closedUpdate['label']) ?>.</p>
  <?php endif; ?>
</section>

<?php if ((int) $profile['absent'] >= 2): ?>
  <section class="banner warn">
    <h2>Absence alert: <?= (int) $profile['absent'] ?> absences</h2>
    <p>
      <?= e($profile['full_name']) ?> has <?= (int) $profile['absent'] ?> finalized absences.
      <?php if ((int) $profile['consecutive'] >= 2): ?>
        <?= (int) $profile['consecutive'] ?> of them are in a row, starting <?= e(format_date($profile['streak_start'])) ?>.
      <?php endif; ?>
      <?php if ($profile['last_absence']): ?>Last absence: <?= e(format_date($profile['last_absence'])) ?>.<?php endif; ?>
    </p>
  </section>
<?php endif; ?>

<section class="grid-2">
  <article class="panel">
    <h2>Attendance history</h2>
    <form method="get" class="filters no-print">
      <input type="hidden" name="id" value="<?= (int) $profile['member_id'] ?>">
      <label>Period
        <select name="period">
          <?php foreach (['all' => 'All', 'week' => 'Week', 'month' => 'Month', 'year' => 'Year'] as $value => $label): ?>
            <option value="<?= e($value) ?>" <?= $period === $value ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Date
        <input type="date" name="date" value="<?= e($anchor) ?>">
      </label>
      <button class="btn ghost" type="submit">Filter</button>
    </form>
    <?php if (!$history): ?>
      <p class="muted">No attendance records in this period.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Service date</th><th>Branch</th><th>Status</th><th>Recorded</th></tr></thead>
          <tbody>
            <?php foreach ($history as $row): ?>
              <tr>
                <td><?= e(format_date($row['service_date'])) ?></td>
                <td><?= e($row['branch_name']) ?></td>
                <td>
                  <?= presence_pill($row['status']) ?>
                  <?php if ($row['session_status'] !== 'finalized'): ?><span class="record-meta">Session still open</span><?php endif; ?>
                </td>
                <td>
                  <?php if ($row['source'] === 'finalize'): ?>
                    Marked when finalized
                  <?php else: ?>
                    <?= e(format_time($row['time_in'])) ?><?= $row['recorded_by_name'] ? ' · ' . e($row['recorded_by_name']) : '' ?>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </article>

  <div>
    <article class="panel" id="follow-up">
      <h2>Follow-up</h2>
      <?php if (!$notes): ?>
        <p class="muted">No active notes.</p>
      <?php else: ?>
        <?php foreach ($notes as $note): ?>
          <div class="note">
            <strong><?= e($note['title']) ?></strong>
            <span class="record-meta"><?= $note['note_type'] === 'Follow_Up' ? 'Follow-up' : 'System' ?> · <?= e(format_datetime($note['created_at'])) ?></span>
            <p><?= e($note['content']) ?></p>
            <?php if ($note['note_type'] === 'Follow_Up'): ?>
              <form method="post" class="no-print">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="dismiss">
                <input type="hidden" name="note_id" value="<?= (int) $note['note_id'] ?>">
                <button class="linkish" type="submit">Dismiss</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
      <form method="post" class="stack section-gap no-print">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="followup">
        <label>Add a follow-up note
          <textarea name="content" required minlength="5" maxlength="2000" placeholder="Who was contacted, and what was agreed?"></textarea>
        </label>
        <button class="btn primary" type="submit">Save note</button>
      </form>
    </article>

    <?php if ($profile['email'] || $profile['address']): ?>
      <article class="panel section-gap">
        <h2>Contact details</h2>
        <?php if ($profile['email']): ?><p><?= e($profile['email']) ?></p><?php endif; ?>
        <?php if ($profile['address']): ?><p><?= e($profile['address']) ?></p><?php endif; ?>
      </article>
    <?php endif; ?>

    <article class="panel section-gap">
      <h2>Changes</h2>
      <?php if (!$activity): ?>
        <p class="muted">No recorded changes yet.</p>
      <?php else: ?>
        <ul class="timeline">
          <?php foreach ($activity as $row): ?>
            <li>
              <strong><?= e(action_label($row['action'])) ?></strong>
              <span class="record-meta"><?= e($row['user_name'] ?: 'System') ?> · <?= e(format_datetime($row['created_at'])) ?></span>
              <?php if ($row['details']): ?><p><?= e($row['details']) ?></p><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </article>
  </div>
</section>
<?php render_footer(); ?>
