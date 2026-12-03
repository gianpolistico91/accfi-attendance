<?php
require dirname(__DIR__) . '/includes/bootstrap.php';

$failed = 0;
$checks = 0;

function check(bool $condition, string $message): void
{
    global $failed, $checks;
    $checks++;
    if ($condition) {
        echo "OK  {$message}\n";
        return;
    }
    $failed++;
    echo "FAIL {$message}\n";
}

$bay = branch_by_code('bay');
$calauan = branch_by_code('calauan');
if (!$bay || !$calauan) {
    fwrite(STDERR, "Branches are missing.\n");
    exit(1);
}
$bayId = (int) $bay['branch_id'];
$admin = db()->query("SELECT user_id FROM users WHERE username = 'admin'")->fetch();
$officer = db()->query("SELECT user_id FROM users WHERE username = 'bay'")->fetch();
$_SESSION['user_id'] = (int) $admin['user_id'];
current_user(true);

$dates = ['2026-01-04', '2026-01-11'];
$memberIds = [];

$cleanup = static function () use ($bayId, $dates, &$memberIds): void {
    $ids = $memberIds;
    $found = db()->query("SELECT member_id FROM members WHERE full_name LIKE 'SELFTEST %'")->fetchAll();
    foreach ($found as $row) {
        $ids[] = (int) $row['member_id'];
    }
    $ids = array_values(array_unique($ids));
    $sessionStmt = db()->prepare('SELECT session_id FROM attendance_sessions WHERE branch_id = ? AND service_date IN (?, ?)');
    $sessionStmt->execute([$bayId, $dates[0], $dates[1]]);
    $sessionIds = array_map('intval', $sessionStmt->fetchAll(PDO::FETCH_COLUMN));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = "DELETE FROM attendance WHERE member_id IN ($in)";
        $params = $ids;
        if ($sessionIds) {
            $sql .= ' OR session_id IN (' . implode(',', array_fill(0, count($sessionIds), '?')) . ')';
            $params = array_merge($params, $sessionIds);
        }
        db()->prepare($sql)->execute($params);
        db()->prepare("DELETE FROM activity_log WHERE member_id IN ($in)")->execute($ids);
    }
    if ($sessionIds) {
        $in = implode(',', array_fill(0, count($sessionIds), '?'));
        db()->prepare("DELETE FROM activity_log WHERE session_id IN ($in)")->execute($sessionIds);
        db()->prepare("DELETE FROM session_events WHERE session_id IN ($in)")->execute($sessionIds);
        db()->prepare("DELETE FROM attendance WHERE session_id IN ($in)")->execute($sessionIds);
        db()->prepare("DELETE FROM attendance_sessions WHERE session_id IN ($in)")->execute($sessionIds);
    }
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        db()->prepare("DELETE FROM members WHERE member_id IN ($in)")->execute($ids);
    }
};

try {
    $make = static function (string $name, string $registered) use ($bayId): int {
        return save_member([
            'full_name' => $name,
            'gender' => 'Female',
            'age_group' => 'Adult',
            'phone' => '',
            'email' => '',
            'address' => '',
            'branch_id' => $bayId,
            'registration_date' => $registered,
            'ministry_id' => '',
        ]);
    };
    $memberIds[] = $ana = $make('SELFTEST Ana Reyes', '2026-01-01');
    $memberIds[] = $ben = $make('SELFTEST Ben Cruz', '2026-01-01');
    $memberIds[] = $cara = $make('SELFTEST Cara Diaz', '2026-01-01');
    $memberIds[] = $future = $make('SELFTEST Future Member', '2026-02-01');
    $monthBefore = month_attendee_update($bayId, '2026-01-04', '2026-01-31');

    record_present($bayId, $dates[0], $ana);
    $open = find_session($bayId, $dates[0]);
    check($open && $open['status'] === 'open', 'Recording present opens the session');
    $rows = session_attendance((int) $open['session_id']);
    check(count($rows) === 1 && $rows[0]['status'] === 'Present', 'Only the present mark exists while the session is open');
    $anaProfile = member_absence_profile($ana);
    check((int) $anaProfile['absent'] === 0 && (int) $anaProfile['consecutive'] === 0, 'Open attendance does not count as an absence');

    $duplicateBlocked = false;
    try {
        record_present($bayId, $dates[0], $ana);
    } catch (RuntimeException $e) {
        $duplicateBlocked = true;
    }
    check($duplicateBlocked, 'A member cannot be recorded twice for the same service');

    $staleBlocked = false;
    try {
        finalize_session($bayId, $dates[0], 9, 9);
    } catch (RuntimeException $e) {
        $staleBlocked = str_contains($e->getMessage(), 'changed');
    }
    $stillOpen = find_session($bayId, $dates[0]);
    check($staleBlocked && $stillOpen['status'] === 'open', 'Finalize stops when the reviewed totals are out of date');
    $absentNow = db()->prepare("SELECT COUNT(*) FROM attendance WHERE session_id = ? AND status = 'Absent'");
    $absentNow->execute([(int) $stillOpen['session_id']]);
    check((int) $absentNow->fetchColumn() === 0, 'A rejected finalize does not mark anyone absent');

    $preview = finalize_session($bayId, $dates[0], 1, 2);
    check($preview['present'] === 1 && $preview['will_absent'] === 2, 'Finalize marks only the two members without a present record');
    $futureRows = db()->prepare('SELECT COUNT(*) FROM attendance WHERE member_id = ?');
    $futureRows->execute([$future]);
    check((int) $futureRows->fetchColumn() === 0, 'A member registered after the service is not marked absent');
    $benProfile = member_absence_profile($ben);
    check((int) $benProfile['consecutive'] === 1 && (int) $benProfile['absent'] === 1, 'One finalized absence starts the absence count');

    record_present($bayId, $dates[1], $ana);
    finalize_session($bayId, $dates[1], 1, 2);
    $benProfile = member_absence_profile($ben);
    $anaProfile = member_absence_profile($ana);
    check((int) $benProfile['consecutive'] === 2 && (int) $benProfile['absent'] === 2, 'Two finalized absences in a row are consecutive');
    check((int) $anaProfile['present'] === 2 && (int) $anaProfile['consecutive'] === 0, 'A present member is not counted absent');
    $note = db()->prepare("SELECT COUNT(*) FROM absence_notes WHERE member_id = ? AND note_type = 'Two_Week_Absence' AND is_active = 1");
    $note->execute([$ben]);
    check((int) $note->fetchColumn() === 1, 'Two consecutive absences create a follow-up flag');

    $locked = false;
    try {
        record_present($bayId, $dates[1], $ben);
    } catch (RuntimeException $e) {
        $locked = str_contains($e->getMessage(), 'finalized');
    }
    check($locked, 'Finalized attendance cannot be changed directly');

    $_SESSION['user_id'] = (int) $officer['user_id'];
    current_user(true);
    $staffBlocked = false;
    try {
        reopen_session($bayId, $dates[1], 'Officer attempted a correction');
    } catch (RuntimeException $e) {
        $staffBlocked = str_contains($e->getMessage(), 'administrator');
    }
    check($staffBlocked, 'An attendance officer cannot reopen finalized attendance');
    check(!can_access_branch((int) $calauan['branch_id']), 'A Bay officer cannot open Calauan records');

    $_SESSION['user_id'] = (int) $admin['user_id'];
    current_user(true);
    $reasonBlocked = false;
    try {
        reopen_session($bayId, $dates[1], 'no');
    } catch (RuntimeException $e) {
        $reasonBlocked = true;
    }
    check($reasonBlocked, 'Reopening requires a reason');

    reopen_session($bayId, $dates[1], 'Ana was present and needs to be corrected.');
    $reopened = find_session($bayId, $dates[1]);
    $absentNow->execute([(int) $reopened['session_id']]);
    check($reopened['status'] === 'open' && (int) $absentNow->fetchColumn() === 0, 'Reopening clears automatic absences and returns the session to open');
    $benProfile = member_absence_profile($ben);
    check((int) $benProfile['consecutive'] === 1, 'Absence totals are recalculated after reopening');

    $during = month_attendee_update($bayId, '2026-01-11', '2026-01-31');
    $anaDuring = null;
    foreach ($during['members'] as $row) {
        if ((int) $row['member_id'] === $ana) {
            $anaDuring = $row;
        }
    }
    check($during['finalized_sessions'] === $monthBefore['finalized_sessions'] + 1, 'The month-end update counts only finalized services');
    check($during['open_sessions'] === $monthBefore['open_sessions'] + 1, 'An open service stays out of the month-end update');
    check($during['present'] === $monthBefore['present'] + 1 && $during['absent'] === $monthBefore['absent'] + 2, 'Open attendance is left out of the calculated attendee update');
    check($anaDuring && (int) $anaDuring['present'] === 1 && (int) $anaDuring['absent'] === 0, 'A present mark on an open service does not change that member’s month-end update');

    undo_present($bayId, $dates[1], $ana);
    $anaProfile = member_absence_profile($ana);
    check((int) $anaProfile['consecutive'] === 0, 'Removing a present mark on an open session does not create an absence');
    finalize_session($bayId, $dates[1], 0, 3);
    $anaProfile = member_absence_profile($ana);
    $benProfile = member_absence_profile($ben);
    check((int) $anaProfile['consecutive'] === 1 && (int) $anaProfile['absent'] === 1, 'Refinalizing recalculates the corrected absence');
    check((int) $benProfile['consecutive'] === 2, 'The earlier absence remains part of the consecutive count');

    $waiting = month_attendee_update($bayId, '2026-01-04', '2026-01-30');
    check($waiting['ready'] === false && $waiting['members'] === [] && $waiting['calculated_attendees'] === null, 'The calculated attendee update waits until the end of the month');
    check(closed_month_anchor('2026-01-31') === '2026-01-01', 'The last day of the month uses that month for the attendee update');
    check(closed_month_anchor('2026-02-01') === '2026-01-01', 'A new month keeps the previous month-end attendee update');
    check(closed_month_anchor('2026-01-30') === '2025-12-01', 'Before month end, the attendee update stays on the previous month');

    $closed = month_attendee_update($bayId, '2026-01-04', '2026-01-31');
    $byUpdate = [];
    foreach ($closed['members'] as $row) {
        $byUpdate[(int) $row['member_id']] = $row;
    }
    $expectedCalculated = (int) round(($monthBefore['present'] + 1) / ($monthBefore['finalized_sessions'] + 2));
    check($closed['ready'] === true, 'The calculated attendee update is available on the last day of the month');
    check($closed['finalized_sessions'] === $monthBefore['finalized_sessions'] + 2, 'The update includes every finalized service in the month');
    check($closed['present'] === $monthBefore['present'] + 1 && $closed['absent'] === $monthBefore['absent'] + 5, 'The update totals finalized present and absent marks');
    check($closed['calculated_attendees'] === $expectedCalculated, 'Calculated attendees are the average present count, rounded');
    check($closed['unique_attendees'] === $monthBefore['unique_attendees'] + 1, 'Unique attendees count people present at least once');
    check(isset($byUpdate[$ana]) && (int) $byUpdate[$ana]['present'] === 1 && (int) $byUpdate[$ana]['absent'] === 1, 'Ana’s month-end update is 1 present and 1 absent');
    check(isset($byUpdate[$ben]) && (int) $byUpdate[$ben]['present'] === 0 && (int) $byUpdate[$ben]['absent'] === 2, 'Ben’s month-end update counts both absences');
    check(!isset($byUpdate[$future]), 'A member registered after the month is left out of the update');

    $monthReport = report_dataset(resolve_report_query(['period' => 'month', 'date' => '2026-01-04', 'branch' => (string) $bayId]));
    check(isset($monthReport['attendee_updates'][0]['ready']), 'A monthly report includes the attendee update');

    $real = db()->prepare(
        "SELECT COUNT(*) FROM attendance a
         JOIN members m ON m.member_id = a.member_id
         WHERE m.full_name NOT LIKE 'SELFTEST %' AND a.date IN (?, ?)"
    );
    $real->execute($dates);
    check((int) $real->fetchColumn() === 0, 'Existing Calauan members were not given test attendance');

    dashboard_payload();
    report_dataset(resolve_report_query(['period' => 'week', 'date' => '2026-01-04', 'branch' => (string) $bayId]));
    check(true, 'Dashboard and report queries run');
} catch (Throwable $e) {
    $failed++;
    echo 'ERROR ' . $e->getMessage() . "\n";
    echo $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    try {
        $_SESSION['user_id'] = (int) $admin['user_id'];
        current_user(true);
        $cleanup();
    } catch (Throwable $e) {
        $failed++;
        echo 'CLEANUP ' . $e->getMessage() . "\n";
    }
}

echo $failed === 0 ? "All {$checks} checks passed.\n" : "{$failed} check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
