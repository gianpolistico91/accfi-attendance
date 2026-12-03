<?php

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

function counted_present(string $status): bool
{
    return $status === 'Present' || $status === 'Late';
}

function counted_absent(string $status): bool
{
    return $status === 'Absent';
}

function weekly_service(): array
{
    static $service = null;
    if ($service !== null) {
        return $service;
    }
    $stmt = db()->query("SELECT service_id, service_name, service_time, day_of_week FROM church_services WHERE service_name = 'Sunday Morning Service' ORDER BY service_id DESC LIMIT 1");
    $service = $stmt->fetch();
    if (!$service) {
        throw new RuntimeException('The weekly service is missing from the database.');
    }
    return $service;
}

function ministries(): array
{
    return db()->query('SELECT ministry_id, ministry_name FROM ministries ORDER BY ministry_name')->fetchAll();
}

function member_by_id(int $id): ?array
{
    $stmt = db()->prepare(
        'SELECT m.*, b.branch_name, b.branch_code, min.ministry_name
         FROM members m
         JOIN branches b ON b.branch_id = m.branch_id
         LEFT JOIN ministries min ON min.ministry_id = m.ministry_id
         WHERE m.member_id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function assert_member(int $id): array
{
    $member = member_by_id($id);
    if (!$member || !can_access_branch((int) $member['branch_id'])) {
        throw new RuntimeException('That member was not found.');
    }
    return $member;
}

function age_groups(): array
{
    return ['Children', 'Youth', 'Adult'];
}

function member_age_group(array $member): string
{
    $group = (string) ($member['age_group'] ?? '');
    return in_array($group, age_groups(), true) ? $group : 'Not set';
}

function member_meta_html(array $member): string
{
    $parts = [];
    if (!empty($member['gender'])) {
        $parts[] = e($member['gender']);
    }
    if (!empty($member['phone'])) {
        $parts[] = e($member['phone']);
    }
    return implode(' · ', $parts);
}

function clean_person_name(string $name): string
{
    $name = preg_replace('/\s+/', ' ', trim($name)) ?? '';
    $length = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
    if ($length < 2 || $length > 100) {
        throw new RuntimeException('Enter the member\'s full name.');
    }
    return $name;
}

function clean_phone(?string $phone): ?string
{
    $phone = trim((string) $phone);
    if ($phone === '') {
        return null;
    }
    $length = function_exists('mb_strlen') ? mb_strlen($phone) : strlen($phone);
    if ($length > 50 || !preg_match('/^[0-9+()\/\s.-]+$/', $phone)) {
        throw new RuntimeException('Enter a valid contact number, or leave it blank.');
    }
    return $phone;
}

function save_member(array $input, ?int $id = null): int
{
    $name = clean_person_name((string) ($input['full_name'] ?? ''));
    $gender = (string) ($input['gender'] ?? '');
    if (!in_array($gender, ['Male', 'Female'], true)) {
        $gender = null;
    }
    if ($id === null && $gender === null) {
        throw new RuntimeException('Select a gender.');
    }
    $ageGroup = (string) ($input['age_group'] ?? '');
    if (!in_array($ageGroup, age_groups(), true)) {
        throw new RuntimeException('Choose Children, Youth, or Adult.');
    }
    $phone = clean_phone($input['phone'] ?? '');
    $email = trim((string) ($input['email'] ?? ''));
    if ($email === '') {
        $email = null;
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
        throw new RuntimeException('Enter a valid email address, or leave it blank.');
    }
    $address = trim((string) ($input['address'] ?? ''));
    if ($address === '') {
        $address = null;
    } elseif (strlen($address) > 1000) {
        throw new RuntimeException('The address is too long.');
    }
    $registration = (string) ($input['registration_date'] ?? '');
    if (!valid_date($registration) || $registration > date('Y-m-d')) {
        throw new RuntimeException('Enter a registration date that is today or earlier.');
    }
    $ministryId = (int) ($input['ministry_id'] ?? 0);
    if ($ministryId > 0) {
        $check = db()->prepare('SELECT ministry_id FROM ministries WHERE ministry_id = ?');
        $check->execute([$ministryId]);
        if (!$check->fetchColumn()) {
            throw new RuntimeException('Choose a ministry from the list, or leave it blank.');
        }
    } else {
        $ministryId = null;
    }

    if ($id === null) {
        $branchId = is_admin() ? (int) ($input['branch_id'] ?? 0) : (int) current_user()['branch_id'];
        assert_branch($branchId);
        $stmt = db()->prepare(
            "INSERT INTO members (full_name, gender, age_group, phone, email, address, member_type, ministry_id, branch_id, registration_date, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, 'Regular', ?, ?, ?, 'active', ?)"
        );
        $stmt->execute([$name, $gender, $ageGroup, $phone, $email, $address, $ministryId, $branchId, $registration, (int) current_user()['user_id']]);
        $newId = (int) db()->lastInsertId();
        log_activity('member_created', [
            'branch_id' => $branchId,
            'member_id' => $newId,
            'new_value' => 'active',
            'details' => 'Added ' . $name . ' to ' . branch_by_id($branchId)['branch_name'] . '.',
        ]);
        return $newId;
    }

    $existing = assert_member($id);
    if ($gender === null) {
        $gender = $existing['gender'];
    }
    $branchId = is_admin() ? (int) ($input['branch_id'] ?? 0) : (int) $existing['branch_id'];
    assert_branch($branchId);
    $stmt = db()->prepare(
        'UPDATE members
         SET full_name = ?, gender = ?, age_group = ?, phone = ?, email = ?, address = ?, ministry_id = ?, branch_id = ?, registration_date = ?
         WHERE member_id = ?'
    );
    $stmt->execute([$name, $gender, $ageGroup, $phone, $email, $address, $ministryId, $branchId, $registration, $id]);
    $detail = 'Updated ' . $name . '.';
    if ((int) $existing['branch_id'] !== $branchId) {
        $detail = 'Moved ' . $name . ' from ' . $existing['branch_name'] . ' to ' . branch_by_id($branchId)['branch_name'] . '. Past attendance stays on the original branch.';
    }
    log_activity('member_updated', [
        'branch_id' => $branchId,
        'member_id' => $id,
        'old_value' => $existing['branch_name'],
        'new_value' => branch_by_id($branchId)['branch_name'],
        'details' => $detail,
    ]);
    return $id;
}

function delete_member(int $id): string
{
    $member = assert_member($id);
    transaction(function (PDO $pdo) use ($member, $id) {
        $pdo->prepare('DELETE FROM attendance WHERE member_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM members WHERE member_id = ?')->execute([$id]);
        log_activity('member_deleted', [
            'branch_id' => (int) $member['branch_id'],
            'details' => 'Deleted ' . $member['full_name'] . ' from ' . $member['branch_name'] . ', including that member\'s attendance records.',
        ]);
    });
    return $member['full_name'];
}

function this_week_service_date(): string
{
    return week_bounds(date('Y-m-d'))[0];
}

function assert_service_date(string $date): void
{
    if (!valid_date($date)) {
        throw new RuntimeException('Choose a valid date.');
    }
}

function create_week_attendance(int $branchId, ?string $date = null): array
{
    assert_branch($branchId);
    $date = $date ?: this_week_service_date();
    assert_service_date($date);
    $existing = find_session($branchId, $date);
    if ($existing) {
        return $existing;
    }
    transaction(function (PDO $pdo) use ($branchId, $date) {
        lock_session($pdo, $branchId, $date, true);
    });
    $session = find_session($branchId, $date);
    if (!$session) {
        throw new RuntimeException('Attendance for this week could not be created.');
    }
    return $session;
}

function create_month_attendance(int $branchId, string $date): int
{
    assert_branch($branchId);
    if (!valid_date($date)) {
        throw new RuntimeException('Choose a valid month.');
    }
    $created = 0;
    foreach (sundays_in_month($date) as $sunday) {
        if (find_session($branchId, $sunday)) {
            continue;
        }
        create_week_attendance($branchId, $sunday);
        $created++;
    }
    return $created;
}

function set_member_status(int $id, string $status): void
{
    if (!in_array($status, ['active', 'inactive'], true)) {
        throw new RuntimeException('Choose a valid member status.');
    }
    $member = assert_member($id);
    if ($member['status'] === $status) {
        return;
    }
    $stmt = db()->prepare('UPDATE members SET status = ? WHERE member_id = ?');
    $stmt->execute([$status, $id]);
    log_activity('member_status', [
        'branch_id' => (int) $member['branch_id'],
        'member_id' => $id,
        'old_value' => $member['status'],
        'new_value' => $status,
        'details' => ($status === 'active' ? 'Activated ' : 'Deactivated ') . $member['full_name'] . '.',
    ]);
}

function search_members(array $filters): array
{
    $sql = 'SELECT m.*, b.branch_name, b.branch_code, min.ministry_name
            FROM members m
            JOIN branches b ON b.branch_id = m.branch_id
            LEFT JOIN ministries min ON min.ministry_id = m.ministry_id
            WHERE 1 = 1';
    $params = [];
    $visible = visible_branch_ids();
    $placeholders = implode(',', array_fill(0, count($visible), '?'));
    $sql .= " AND m.branch_id IN ($placeholders)";
    $params = array_merge($params, $visible);

    $branchId = (int) ($filters['branch_id'] ?? 0);
    if ($branchId > 0) {
        if (!can_access_branch($branchId)) {
            throw new RuntimeException('You do not have access to that church branch.');
        }
        $sql .= ' AND m.branch_id = ?';
        $params[] = $branchId;
    }
    $status = (string) ($filters['status'] ?? '');
    if (in_array($status, ['active', 'inactive'], true)) {
        $sql .= ' AND m.status = ?';
        $params[] = $status;
    }
    $q = trim((string) ($filters['q'] ?? ''));
    if ($q !== '') {
        $sql .= ' AND (m.full_name LIKE ? OR m.phone LIKE ?)';
        $like = '%' . $q . '%';
        $params[] = $like;
        $params[] = $like;
    }
    $sql .= ' ORDER BY m.full_name';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function roll_members(int $branchId, string $date): array
{
    $stmt = db()->prepare(
        "SELECT m.*, b.branch_name
         FROM members m
         JOIN branches b ON b.branch_id = m.branch_id
         WHERE m.branch_id = ? AND m.status = 'active' AND m.registration_date <= ?
         ORDER BY m.full_name"
    );
    $stmt->execute([$branchId, $date]);
    return $stmt->fetchAll();
}

function find_session(int $branchId, string $date): ?array
{
    $serviceId = (int) weekly_service()['service_id'];
    $stmt = db()->prepare(
        'SELECT s.*, b.branch_name, b.branch_code,
                fu.full_name AS finalized_by_name,
                ru.full_name AS reopened_by_name,
                cu.full_name AS created_by_name
         FROM attendance_sessions s
         JOIN branches b ON b.branch_id = s.branch_id
         LEFT JOIN users fu ON fu.user_id = s.finalized_by
         LEFT JOIN users ru ON ru.user_id = s.reopened_by
         LEFT JOIN users cu ON cu.user_id = s.created_by
         WHERE s.branch_id = ? AND s.service_date = ? AND s.service_id = ?'
    );
    $stmt->execute([$branchId, $date, $serviceId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function session_events(int $sessionId): array
{
    $stmt = db()->prepare(
        'SELECT e.*, u.full_name
         FROM session_events e
         LEFT JOIN users u ON u.user_id = e.user_id
         WHERE e.session_id = ?
         ORDER BY e.event_id ASC'
    );
    $stmt->execute([$sessionId]);
    return $stmt->fetchAll();
}

function session_attendance(int $sessionId): array
{
    $stmt = db()->prepare(
        'SELECT a.*, u.full_name AS recorded_by_name, m.full_name, m.gender, m.age_group, m.phone, m.status AS member_status
         FROM attendance a
         JOIN members m ON m.member_id = a.member_id
         LEFT JOIN users u ON u.user_id = a.recorded_by
         WHERE a.session_id = ?
         ORDER BY m.full_name'
    );
    $stmt->execute([$sessionId]);
    return $stmt->fetchAll();
}

function session_state(?array $session): string
{
    if (!$session) {
        return 'not_started';
    }
    return $session['status'] === 'finalized' ? 'finalized' : 'open';
}

function preview_for_session(?array $session, int $branchId, string $date): array
{
    $roll = roll_members($branchId, $date);
    $rows = $session ? session_attendance((int) $session['session_id']) : [];
    $have = [];
    $presentMembers = [];
    foreach ($rows as $row) {
        $have[(int) $row['member_id']] = true;
        if (counted_present($row['status'])) {
            $presentMembers[] = $row;
        }
    }
    $absentMembers = [];
    foreach ($roll as $member) {
        if (!isset($have[(int) $member['member_id']])) {
            $absentMembers[] = $member;
        }
    }
    return [
        'present' => count($presentMembers),
        'will_absent' => count($absentMembers),
        'present_members' => $presentMembers,
        'absent_members' => $absentMembers,
    ];
}

function lock_session(PDO $pdo, int $branchId, string $date, bool $create): array
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('Attendance changes must run inside a transaction.');
    }
    $serviceId = (int) weekly_service()['service_id'];
    $select = $pdo->prepare(
        'SELECT * FROM attendance_sessions WHERE branch_id = ? AND service_date = ? AND service_id = ? FOR UPDATE'
    );
    $select->execute([$branchId, $date, $serviceId]);
    $row = $select->fetch();
    if (!$row && $create) {
        $userId = (int) current_user()['user_id'];
        try {
            $insert = $pdo->prepare(
                "INSERT INTO attendance_sessions (branch_id, service_id, service_date, status, created_by)
                 VALUES (?, ?, ?, 'open', ?)"
            );
            $insert->execute([$branchId, $serviceId, $date, $userId]);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
        }
        $select->execute([$branchId, $date, $serviceId]);
        $row = $select->fetch();
    }
    if (!$row) {
        throw new RuntimeException('There is no attendance session for that date.');
    }
    $count = $pdo->prepare('SELECT COUNT(*) FROM session_events WHERE session_id = ?');
    $count->execute([(int) $row['session_id']]);
    if ((int) $count->fetchColumn() === 0) {
        $event = $pdo->prepare(
            "INSERT INTO session_events (session_id, event_type, user_id) VALUES (?, 'created', ?)"
        );
        $event->execute([(int) $row['session_id'], (int) current_user()['user_id']]);
        $branch = branch_by_id($branchId);
        log_activity('session_opened', [
            'branch_id' => $branchId,
            'session_id' => (int) $row['session_id'],
            'details' => 'Opened attendance for ' . ($branch['branch_name'] ?? 'the branch') . ' on ' . format_date($date) . '.',
        ]);
    }
    return $row;
}

function record_present(int $branchId, string $date, int $memberId): string
{
    assert_branch($branchId);
    assert_service_date($date);
    return transaction(function (PDO $pdo) use ($branchId, $date, $memberId) {
        $session = lock_session($pdo, $branchId, $date, true);
        if ($session['status'] !== 'open') {
            throw new RuntimeException('This attendance session is finalized. An administrator must reopen it before any change.');
        }
        $memberStmt = $pdo->prepare(
            "SELECT * FROM members WHERE member_id = ? AND branch_id = ? AND status = 'active' AND registration_date <= ?"
        );
        $memberStmt->execute([$memberId, $branchId, $date]);
        $member = $memberStmt->fetch();
        if (!$member) {
            throw new RuntimeException('That member is not on the active list for this day.');
        }
        $exists = $pdo->prepare('SELECT attendance_id, status, source FROM attendance WHERE session_id = ? AND member_id = ?');
        $exists->execute([(int) $session['session_id'], $memberId]);
        $existing = $exists->fetch();
        if ($existing) {
            if (counted_present($existing['status'])) {
                throw new RuntimeException($member['full_name'] . ' is already recorded as present for this service.');
            }
            if ($existing['source'] !== 'manual') {
                throw new RuntimeException('That attendance mark cannot be changed.');
            }
            $update = $pdo->prepare(
                "UPDATE attendance
                 SET status = 'Present', time_in = ?, recorded_by = ?, recorded_at = ?
                 WHERE attendance_id = ? AND session_id = ?"
            );
            $update->execute([
                date('H:i:s'),
                (int) current_user()['user_id'],
                date('Y-m-d H:i:s'),
                (int) $existing['attendance_id'],
                (int) $session['session_id'],
            ]);
            log_activity('attendance_present', [
                'branch_id' => $branchId,
                'member_id' => $memberId,
                'session_id' => (int) $session['session_id'],
                'old_value' => $existing['status'],
                'new_value' => 'Present',
                'details' => 'Recorded ' . $member['full_name'] . ' as present for ' . format_date($date) . '.',
            ]);
            return $member['full_name'];
        }
        $insert = $pdo->prepare(
            "INSERT INTO attendance (member_id, service_id, session_id, branch_id, date, time_in, status, source, recorded_by, recorded_at)
             VALUES (?, ?, ?, ?, ?, ?, 'Present', 'manual', ?, ?)"
        );
        $insert->execute([
            $memberId,
            (int) $session['service_id'],
            (int) $session['session_id'],
            $branchId,
            $date,
            date('H:i:s'),
            (int) current_user()['user_id'],
            date('Y-m-d H:i:s'),
        ]);
        log_activity('attendance_present', [
            'branch_id' => $branchId,
            'member_id' => $memberId,
            'session_id' => (int) $session['session_id'],
            'new_value' => 'Present',
            'details' => 'Recorded ' . $member['full_name'] . ' as present for ' . format_date($date) . '.',
        ]);
        return $member['full_name'];
    });
}

function record_absent(int $branchId, string $date, int $memberId): string
{
    assert_branch($branchId);
    assert_service_date($date);
    return transaction(function (PDO $pdo) use ($branchId, $date, $memberId) {
        $session = lock_session($pdo, $branchId, $date, true);
        if ($session['status'] !== 'open') {
            throw new RuntimeException('This attendance session is finalized. An administrator must reopen it before any change.');
        }
        $memberStmt = $pdo->prepare(
            "SELECT * FROM members WHERE member_id = ? AND branch_id = ? AND status = 'active' AND registration_date <= ?"
        );
        $memberStmt->execute([$memberId, $branchId, $date]);
        $member = $memberStmt->fetch();
        if (!$member) {
            throw new RuntimeException('That member is not on the active list for this day.');
        }
        $exists = $pdo->prepare('SELECT attendance_id, status, source FROM attendance WHERE session_id = ? AND member_id = ?');
        $exists->execute([(int) $session['session_id'], $memberId]);
        $existing = $exists->fetch();
        $now = date('Y-m-d H:i:s');
        $userId = (int) current_user()['user_id'];
        if ($existing) {
            if (counted_absent($existing['status'])) {
                throw new RuntimeException($member['full_name'] . ' is already recorded as absent for this service.');
            }
            if ($existing['source'] !== 'manual') {
                throw new RuntimeException('That attendance mark cannot be changed.');
            }
            $update = $pdo->prepare(
                "UPDATE attendance
                 SET status = 'Absent', time_in = NULL, recorded_by = ?, recorded_at = ?
                 WHERE attendance_id = ? AND session_id = ?"
            );
            $update->execute([$userId, $now, (int) $existing['attendance_id'], (int) $session['session_id']]);
        } else {
            $insert = $pdo->prepare(
                "INSERT INTO attendance (member_id, service_id, session_id, branch_id, date, time_in, status, source, recorded_by, recorded_at)
                 VALUES (?, ?, ?, ?, ?, NULL, 'Absent', 'manual', ?, ?)"
            );
            $insert->execute([
                $memberId,
                (int) $session['service_id'],
                (int) $session['session_id'],
                $branchId,
                $date,
                $userId,
                $now,
            ]);
        }
        log_activity('attendance_absent', [
            'branch_id' => $branchId,
            'member_id' => $memberId,
            'session_id' => (int) $session['session_id'],
            'old_value' => $existing['status'] ?? null,
            'new_value' => 'Absent',
            'details' => 'Recorded ' . $member['full_name'] . ' as absent for ' . format_date($date) . '.',
        ]);
        return $member['full_name'];
    });
}

function undo_present(int $branchId, string $date, int $memberId): string
{
    assert_branch($branchId);
    assert_service_date($date);
    return transaction(function (PDO $pdo) use ($branchId, $date, $memberId) {
        $session = lock_session($pdo, $branchId, $date, false);
        if ($session['status'] !== 'open') {
            throw new RuntimeException('Finalized attendance cannot be changed until an administrator reopens it.');
        }
        $stmt = $pdo->prepare(
            'SELECT a.*, m.full_name
             FROM attendance a
             JOIN members m ON m.member_id = a.member_id
             WHERE a.session_id = ? AND a.member_id = ?'
        );
        $stmt->execute([(int) $session['session_id'], $memberId]);
        $row = $stmt->fetch();
        if (!$row || ($row['source'] ?? '') !== 'manual') {
            throw new RuntimeException('There is no attendance mark to correct.');
        }
        $delete = $pdo->prepare('DELETE FROM attendance WHERE attendance_id = ? AND session_id = ? AND source = \'manual\'');
        $delete->execute([(int) $row['attendance_id'], (int) $session['session_id']]);
        if ($delete->rowCount() !== 1) {
            throw new RuntimeException('That attendance mark could not be removed.');
        }
        log_activity('attendance_undo', [
            'branch_id' => $branchId,
            'member_id' => $memberId,
            'session_id' => (int) $session['session_id'],
            'old_value' => $row['status'],
            'new_value' => 'removed',
            'details' => 'Removed the ' . strtolower($row['status']) . ' mark for ' . $row['full_name'] . ' on ' . format_date($date) . '.',
        ]);
        return $row['full_name'];
    });
}

function finalize_session(int $branchId, string $date, int $expectPresent, int $expectAbsent): array
{
    assert_branch($branchId);
    assert_service_date($date);
    return transaction(function (PDO $pdo) use ($branchId, $date, $expectPresent, $expectAbsent) {
        $session = lock_session($pdo, $branchId, $date, true);
        if ($session['status'] !== 'open') {
            throw new RuntimeException('This attendance session is already finalized.');
        }
        $full = find_session($branchId, $date);
        $preview = preview_for_session($full, $branchId, $date);
        if ($preview['present'] !== $expectPresent || $preview['will_absent'] !== $expectAbsent) {
            throw new RuntimeException('Attendance changed while you were reviewing it. Check the updated totals, then finalize again.');
        }
        $now = date('Y-m-d H:i:s');
        $userId = (int) current_user()['user_id'];
        $insert = $pdo->prepare(
            "INSERT INTO attendance (member_id, service_id, session_id, branch_id, date, time_in, status, source, recorded_by, recorded_at)
             VALUES (?, ?, ?, ?, ?, NULL, 'Absent', 'finalize', ?, ?)"
        );
        foreach ($preview['absent_members'] as $member) {
            $insert->execute([
                (int) $member['member_id'],
                (int) $session['service_id'],
                (int) $session['session_id'],
                $branchId,
                $date,
                $userId,
                $now,
            ]);
        }
        $update = $pdo->prepare(
            "UPDATE attendance_sessions
             SET status = 'finalized', finalized_by = ?, finalized_at = ?
             WHERE session_id = ?"
        );
        $update->execute([$userId, $now, (int) $session['session_id']]);
        $event = $pdo->prepare(
            "INSERT INTO session_events (session_id, event_type, user_id, present_count, absent_count)
             VALUES (?, 'finalized', ?, ?, ?)"
        );
        $event->execute([(int) $session['session_id'], $userId, $preview['present'], $preview['will_absent']]);
        $names = array_map(static fn ($member) => $member['full_name'], $preview['absent_members']);
        $branch = branch_by_id($branchId);
        $detail = 'Finalized ' . $branch['branch_name'] . ' on ' . format_date($date) . '. '
            . $preview['present'] . ' present, ' . $preview['will_absent'] . ' marked absent.';
        if ($names) {
            $detail .= ' Marked absent: ' . implode(', ', $names) . '.';
        }
        log_activity('session_finalized', [
            'branch_id' => $branchId,
            'session_id' => (int) $session['session_id'],
            'new_value' => 'finalized',
            'details' => $detail,
        ]);
        sync_branch_absences($branchId);
        return $preview;
    });
}

function reopen_session(int $branchId, string $date, string $reason): void
{
    if (!is_admin()) {
        throw new RuntimeException('Only an administrator can reopen finalized attendance.');
    }
    assert_branch($branchId);
    assert_service_date($date);
    $reason = trim($reason);
    $length = function_exists('mb_strlen') ? mb_strlen($reason) : strlen($reason);
    if ($reason === '' || $length < 5) {
        throw new RuntimeException('Enter a reason for reopening this attendance session.');
    }
    if ($length > 500) {
        throw new RuntimeException('Keep the reopen reason under 500 characters.');
    }
    transaction(function (PDO $pdo) use ($branchId, $date, $reason) {
        $session = lock_session($pdo, $branchId, $date, false);
        if ($session['status'] !== 'finalized') {
            throw new RuntimeException('Only a finalized session can be reopened.');
        }
        $rows = $pdo->prepare(
            "SELECT a.member_id, m.full_name
             FROM attendance a
             JOIN members m ON m.member_id = a.member_id
             WHERE a.session_id = ? AND a.source = 'finalize' AND a.status = 'Absent'"
        );
        $rows->execute([(int) $session['session_id']]);
        $absent = $rows->fetchAll();
        $delete = $pdo->prepare(
            "DELETE FROM attendance WHERE session_id = ? AND source = 'finalize' AND status = 'Absent'"
        );
        $delete->execute([(int) $session['session_id']]);
        $userId = (int) current_user()['user_id'];
        $now = date('Y-m-d H:i:s');
        $update = $pdo->prepare(
            "UPDATE attendance_sessions
             SET status = 'open', reopened_by = ?, reopened_at = ?, reopen_reason = ?
             WHERE session_id = ?"
        );
        $update->execute([$userId, $now, $reason, (int) $session['session_id']]);
        $event = $pdo->prepare(
            "INSERT INTO session_events (session_id, event_type, user_id, reason, absent_count)
             VALUES (?, 'reopened', ?, ?, ?)"
        );
        $event->execute([(int) $session['session_id'], $userId, $reason, count($absent)]);
        $names = array_map(static fn ($row) => $row['full_name'], $absent);
        $branch = branch_by_id($branchId);
        $detail = 'Reopened ' . $branch['branch_name'] . ' on ' . format_date($date) . '. Reason: ' . $reason . '.';
        if ($names) {
            $detail .= ' Cleared automatic absences for: ' . implode(', ', $names) . '.';
        }
        log_activity('session_reopened', [
            'branch_id' => $branchId,
            'session_id' => (int) $session['session_id'],
            'old_value' => 'finalized',
            'new_value' => 'open',
            'reason' => $reason,
            'details' => $detail,
        ]);
        sync_branch_absences($branchId);
    });
}

function load_finalized_index(?int $branchId): array
{
    $sessionSql = "SELECT session_id, branch_id, service_date FROM attendance_sessions WHERE status = 'finalized'";
    $params = [];
    if ($branchId) {
        $sessionSql .= ' AND branch_id = ?';
        $params[] = $branchId;
    }
    $sessionSql .= ' ORDER BY service_date ASC, session_id ASC';
    $stmt = db()->prepare($sessionSql);
    $stmt->execute($params);
    $sessions = [];
    foreach ($stmt->fetchAll() as $row) {
        $sessions[(int) $row['branch_id']][] = $row;
    }

    $attSql = "SELECT a.member_id, a.session_id, a.status
               FROM attendance a
               JOIN attendance_sessions s ON s.session_id = a.session_id
               WHERE s.status = 'finalized'";
    $attParams = [];
    if ($branchId) {
        $attSql .= ' AND s.branch_id = ?';
        $attParams[] = $branchId;
    }
    $att = db()->prepare($attSql);
    $att->execute($attParams);
    $byMember = [];
    foreach ($att->fetchAll() as $row) {
        $byMember[(int) $row['member_id']][(int) $row['session_id']] = $row['status'];
    }
    return ['sessions' => $sessions, 'attendance' => $byMember];
}

function compute_absence(array $member, array $index): array
{
    $branchSessions = $index['sessions'][(int) $member['branch_id']] ?? [];
    $records = $index['attendance'][(int) $member['member_id']] ?? [];
    $eligible = [];
    foreach ($branchSessions as $session) {
        if ($session['service_date'] >= $member['registration_date']) {
            $eligible[] = $session;
        }
    }
    $present = 0;
    $absent = 0;
    $lastAbsence = null;
    foreach ($eligible as $session) {
        $status = $records[(int) $session['session_id']] ?? null;
        if ($status === null) {
            continue;
        }
        if (counted_present($status)) {
            $present++;
        } elseif (counted_absent($status)) {
            $absent++;
            $lastAbsence = $session['service_date'];
        }
    }
    $consecutive = 0;
    $streakStart = null;
    for ($i = count($eligible) - 1; $i >= 0; $i--) {
        $status = $records[(int) $eligible[$i]['session_id']] ?? null;
        if ($status !== null && counted_absent($status)) {
            $consecutive++;
            $streakStart = $eligible[$i]['service_date'];
            continue;
        }
        break;
    }
    return [
        'present' => $present,
        'absent' => $absent,
        'percent' => percent($present, $absent),
        'consecutive' => $consecutive,
        'last_absence' => $lastAbsence,
        'streak_start' => $consecutive > 0 ? $streakStart : null,
    ];
}

function absence_board(?int $branchId = null, bool $activeOnly = true): array
{
    $sql = 'SELECT m.*, b.branch_name, b.branch_code
            FROM members m
            JOIN branches b ON b.branch_id = m.branch_id
            WHERE 1 = 1';
    $params = [];
    $visible = visible_branch_ids();
    $sql .= ' AND m.branch_id IN (' . implode(',', array_fill(0, count($visible), '?')) . ')';
    $params = array_merge($params, $visible);
    if ($branchId) {
        if (!can_access_branch($branchId)) {
            throw new RuntimeException('You do not have access to that church branch.');
        }
        $sql .= ' AND m.branch_id = ?';
        $params[] = $branchId;
    }
    if ($activeOnly) {
        $sql .= " AND m.status = 'active'";
    }
    $sql .= ' ORDER BY m.full_name';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $members = $stmt->fetchAll();
    $index = load_finalized_index($branchId);
    $notes = [];
    if ($members) {
        $noteSql = "SELECT n.member_id, n.content, n.created_at
                    FROM absence_notes n
                    INNER JOIN (
                        SELECT member_id, MAX(note_id) AS max_id
                        FROM absence_notes
                        WHERE is_active = 1 AND note_type = 'Follow_Up'
                        GROUP BY member_id
                    ) latest ON latest.max_id = n.note_id";
        foreach (db()->query($noteSql) as $note) {
            $notes[(int) $note['member_id']] = $note;
        }
    }
    $rows = [];
    foreach ($members as $member) {
        $stats = compute_absence($member, $index);
        $note = $notes[(int) $member['member_id']] ?? null;
        $rows[] = array_merge($member, $stats, [
            'follow_up' => $note['content'] ?? null,
            'follow_up_at' => $note['created_at'] ?? null,
        ]);
    }
    return $rows;
}

function members_with_absences(?int $branchId = null, int $minimum = 2): array
{
    if ($minimum < 1) {
        $minimum = 2;
    }
    $rows = array_values(array_filter(
        absence_board($branchId, true),
        static function ($row) use ($minimum) {
            return (int) $row['absent'] >= $minimum;
        }
    ));
    usort($rows, static function ($a, $b) {
        if ((int) $a['absent'] !== (int) $b['absent']) {
            return (int) $b['absent'] <=> (int) $a['absent'];
        }
        return strcasecmp($a['full_name'], $b['full_name']);
    });
    return $rows;
}

function member_absence_profile(int $memberId): array
{
    $member = assert_member($memberId);
    $index = load_finalized_index((int) $member['branch_id']);
    $stats = compute_absence($member, $index);
    $open = db()->prepare(
        "SELECT COUNT(*)
         FROM attendance a
         JOIN attendance_sessions s ON s.session_id = a.session_id
         WHERE a.member_id = ? AND s.status = 'open' AND a.status IN ('Present','Late')"
    );
    $open->execute([$memberId]);
    $stats['open_present'] = (int) $open->fetchColumn();
    return array_merge($member, $stats);
}

function sync_branch_absences(int $branchId): void
{
    $board = absence_board($branchId, false);
    $pdo = db();
    $find = $pdo->prepare('SELECT tracking_id FROM absence_tracking WHERE member_id = ?');
    $insert = $pdo->prepare(
        'INSERT INTO absence_tracking (member_id, consecutive_absences, last_absence_date, first_absence_date, status)
         VALUES (?, ?, ?, ?, ?)'
    );
    $update = $pdo->prepare(
        'UPDATE absence_tracking
         SET consecutive_absences = ?, last_absence_date = ?, first_absence_date = ?, status = ?
         WHERE tracking_id = ?'
    );
    $noteFind = $pdo->prepare(
        "SELECT note_id FROM absence_notes
         WHERE member_id = ? AND note_type = 'Two_Week_Absence' AND is_active = 1
         ORDER BY note_id DESC LIMIT 1"
    );
    $noteInsert = $pdo->prepare(
        "INSERT INTO absence_notes (member_id, tracking_id, note_type, title, content, consecutive_weeks, is_active)
         VALUES (?, ?, 'Two_Week_Absence', ?, ?, ?, 1)"
    );
    $noteUpdate = $pdo->prepare('UPDATE absence_notes SET title = ?, content = ?, consecutive_weeks = ? WHERE note_id = ?');
    $noteOff = $pdo->prepare(
        "UPDATE absence_notes SET is_active = 0
         WHERE member_id = ? AND note_type = 'Two_Week_Absence' AND is_active = 1"
    );
    $follow = $pdo->prepare(
        "SELECT COUNT(*) FROM absence_notes WHERE member_id = ? AND note_type = 'Follow_Up' AND is_active = 1"
    );

    foreach ($board as $row) {
        $memberId = (int) $row['member_id'];
        $consecutive = (int) $row['consecutive'];
        $follow->execute([$memberId]);
        $hasFollow = (int) $follow->fetchColumn() > 0;
        $status = 'Resolved';
        if ($consecutive >= 2) {
            $status = $hasFollow ? 'Notified' : 'Active';
        }
        $find->execute([$memberId]);
        $existing = $find->fetch();
        $last = $row['last_absence'];
        $first = $consecutive > 0 ? $row['streak_start'] : null;
        if ($existing) {
            $trackingId = (int) $existing['tracking_id'];
            $update->execute([$consecutive, $last, $first, $status, $trackingId]);
        } else {
            $insert->execute([$memberId, $consecutive, $last, $first, $status]);
            $trackingId = (int) $pdo->lastInsertId();
        }
        if ($consecutive >= 2 && $row['last_absence']) {
            $title = 'Absent ' . $consecutive . ' consecutive weeks';
            $content = $row['full_name'] . ' has been absent for ' . $consecutive
                . ' consecutive weekly services, through ' . format_date($row['last_absence']) . '.';
            $noteFind->execute([$memberId]);
            $note = $noteFind->fetch();
            if ($note) {
                $noteUpdate->execute([$title, $content, $consecutive, (int) $note['note_id']]);
            } else {
                $noteInsert->execute([$memberId, $trackingId, $title, $content, $consecutive]);
            }
        } else {
            $noteOff->execute([$memberId]);
        }
    }
}

function ensure_tracking(int $memberId): int
{
    $stmt = db()->prepare('SELECT tracking_id FROM absence_tracking WHERE member_id = ?');
    $stmt->execute([$memberId]);
    $id = $stmt->fetchColumn();
    if ($id) {
        return (int) $id;
    }
    $insert = db()->prepare(
        "INSERT INTO absence_tracking (member_id, consecutive_absences, status) VALUES (?, 0, 'Resolved')"
    );
    $insert->execute([$memberId]);
    return (int) db()->lastInsertId();
}

function add_follow_up(int $memberId, string $content): void
{
    $member = assert_member($memberId);
    $content = trim($content);
    $length = function_exists('mb_strlen') ? mb_strlen($content) : strlen($content);
    if ($length < 5) {
        throw new RuntimeException('Write a short follow-up note.');
    }
    if ($length > 2000) {
        throw new RuntimeException('That note is too long.');
    }
    $profile = member_absence_profile($memberId);
    $trackingId = ensure_tracking($memberId);
    $stmt = db()->prepare(
        "INSERT INTO absence_notes (member_id, tracking_id, note_type, title, content, consecutive_weeks, is_active)
         VALUES (?, ?, 'Follow_Up', ?, ?, ?, 1)"
    );
    $stmt->execute([
        $memberId,
        $trackingId,
        'Follow-up',
        $content,
        (int) $profile['consecutive'],
    ]);
    if ((int) $profile['consecutive'] >= 2) {
        $status = db()->prepare("UPDATE absence_tracking SET status = 'Notified' WHERE tracking_id = ?");
        $status->execute([$trackingId]);
    }
    log_activity('followup_note', [
        'branch_id' => (int) $member['branch_id'],
        'member_id' => $memberId,
        'details' => 'Added a follow-up note for ' . $member['full_name'] . '.',
    ]);
}

function dismiss_follow_up(int $noteId): void
{
    $stmt = db()->prepare(
        'SELECT n.note_id, n.note_type, n.member_id, m.branch_id, m.full_name
         FROM absence_notes n
         JOIN members m ON m.member_id = n.member_id
         WHERE n.note_id = ?'
    );
    $stmt->execute([$noteId]);
    $note = $stmt->fetch();
    if (!$note || $note['note_type'] !== 'Follow_Up' || !can_access_branch((int) $note['branch_id'])) {
        throw new RuntimeException('That note was not found.');
    }
    $off = db()->prepare('UPDATE absence_notes SET is_active = 0 WHERE note_id = ?');
    $off->execute([$noteId]);
    sync_branch_absences((int) $note['branch_id']);
    log_activity('followup_dismissed', [
        'branch_id' => (int) $note['branch_id'],
        'member_id' => (int) $note['member_id'],
        'details' => 'Dismissed a follow-up note for ' . $note['full_name'] . '.',
    ]);
}

function member_notes(int $memberId): array
{
    $stmt = db()->prepare(
        "SELECT * FROM absence_notes WHERE member_id = ? AND is_active = 1 ORDER BY note_id DESC"
    );
    $stmt->execute([$memberId]);
    return $stmt->fetchAll();
}

function member_history(int $memberId, string $period, string $anchor): array
{
    assert_member($memberId);
    $sql = 'SELECT a.*, s.service_date, s.status AS session_status, b.branch_name, cs.service_name, u.full_name AS recorded_by_name
            FROM attendance a
            JOIN attendance_sessions s ON s.session_id = a.session_id
            JOIN branches b ON b.branch_id = a.branch_id
            JOIN church_services cs ON cs.service_id = a.service_id
            LEFT JOIN users u ON u.user_id = a.recorded_by
            WHERE a.member_id = ?';
    $params = [$memberId];
    if ($period === 'week') {
        [$from, $to] = week_bounds($anchor);
        $sql .= ' AND s.service_date BETWEEN ? AND ?';
        $params[] = $from;
        $params[] = $to;
    } elseif ($period === 'month') {
        [$from, $to] = month_bounds($anchor);
        $sql .= ' AND s.service_date BETWEEN ? AND ?';
        $params[] = $from;
        $params[] = $to;
    } elseif ($period === 'year') {
        [$from, $to] = year_bounds($anchor);
        $sql .= ' AND s.service_date BETWEEN ? AND ?';
        $params[] = $from;
        $params[] = $to;
    }
    $sql .= ' ORDER BY s.service_date DESC, a.attendance_id DESC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function member_activity(int $memberId, int $limit = 12): array
{
    $limit = max(1, min(50, $limit));
    $stmt = db()->prepare(
        "SELECT l.*, u.full_name AS user_name
         FROM activity_log l
         LEFT JOIN users u ON u.user_id = l.user_id
         WHERE l.member_id = ?
         ORDER BY l.log_id DESC
         LIMIT $limit"
    );
    $stmt->execute([$memberId]);
    return $stmt->fetchAll();
}

function session_summaries(string $from, string $to, array $branchIds): array
{
    if (!$branchIds) {
        return [];
    }
    $in = implode(',', array_fill(0, count($branchIds), '?'));
    $sql = "SELECT s.session_id, s.branch_id, s.service_date, s.status, s.finalized_at, s.reopened_at,
                   b.branch_name, b.branch_code, fu.full_name AS finalized_by_name,
                   COALESCE(SUM(CASE WHEN a.status IN ('Present','Late') THEN 1 ELSE 0 END), 0) AS present_count,
                   COALESCE(SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END), 0) AS absent_count
            FROM attendance_sessions s
            JOIN branches b ON b.branch_id = s.branch_id
            LEFT JOIN users fu ON fu.user_id = s.finalized_by
            LEFT JOIN attendance a ON a.session_id = s.session_id
            WHERE s.service_date BETWEEN ? AND ?
              AND s.branch_id IN ($in)
            GROUP BY s.session_id, s.branch_id, s.service_date, s.status, s.finalized_at, s.reopened_at,
                     b.branch_name, b.branch_code, fu.full_name
            ORDER BY s.service_date ASC, b.branch_name ASC";
    $stmt = db()->prepare($sql);
    $stmt->execute(array_merge([$from, $to], $branchIds));
    return $stmt->fetchAll();
}

function choose_primary(array $sessions): ?array
{
    $first = null;
    foreach ($sessions as $session) {
        if ($first === null) {
            $first = $session;
        }
        if (date('w', strtotime($session['service_date'])) === '0') {
            return $session;
        }
    }
    return $first;
}

function calculated_attendee_count(int $presentMarks, int $finalizedSessions): ?int
{
    if ($finalizedSessions <= 0) {
        return null;
    }
    return (int) round($presentMarks / $finalizedSessions);
}

function month_has_ended(string $date, ?string $today = null): bool
{
    $today = $today ?? date('Y-m-d');
    if (!valid_date($date) || !valid_date($today)) {
        return false;
    }
    $end = (new DateTimeImmutable(substr($date, 0, 7) . '-01'))->format('Y-m-t');
    return $today >= $end;
}

function closed_month_anchor(?string $today = null): string
{
    $today = $today ?? date('Y-m-d');
    if (!valid_date($today)) {
        $today = date('Y-m-d');
    }
    $day = new DateTimeImmutable($today);
    if ($today >= $day->format('Y-m-t')) {
        return $day->format('Y-m-01');
    }
    return $day->modify('first day of last month')->format('Y-m-d');
}

function month_attendee_update(int $branchId, string $date, ?string $today = null): array
{
    $branch = assert_branch($branchId);
    if (!valid_date($date)) {
        throw new RuntimeException('Choose a valid month.');
    }
    [$from, $to] = month_bounds($date);
    $label = (new DateTimeImmutable($from))->format('F Y');
    $ready = month_has_ended($date, $today);
    $update = [
        'ready' => $ready,
        'label' => $label,
        'closes_on' => $to,
        'from' => $from,
        'to' => $to,
        'branch_id' => $branchId,
        'branch_name' => $branch['branch_name'],
        'branch_code' => $branch['branch_code'],
        'finalized_sessions' => 0,
        'open_sessions' => 0,
        'present' => 0,
        'absent' => 0,
        'percent' => null,
        'calculated_attendees' => null,
        'average_present' => null,
        'unique_attendees' => 0,
        'members' => [],
    ];
    if (!$ready) {
        return $update;
    }

    $stmt = db()->prepare(
        'SELECT s.session_id, s.status AS session_status, a.member_id, a.status AS mark_status, m.full_name
         FROM attendance_sessions s
         LEFT JOIN attendance a ON a.session_id = s.session_id
         LEFT JOIN members m ON m.member_id = a.member_id
         WHERE s.branch_id = ? AND s.service_date BETWEEN ? AND ?'
    );
    $stmt->execute([$branchId, $from, $to]);

    $sessions = [];
    $members = [];
    foreach ($stmt->fetchAll() as $row) {
        $sid = (int) $row['session_id'];
        if (!isset($sessions[$sid])) {
            $sessions[$sid] = [
                'status' => $row['session_status'],
                'present' => 0,
            ];
        }
        if ($row['session_status'] !== 'finalized' || $row['member_id'] === null) {
            continue;
        }
        $mid = (int) $row['member_id'];
        if (!isset($members[$mid])) {
            $members[$mid] = [
                'member_id' => $mid,
                'full_name' => (string) $row['full_name'],
                'present' => 0,
                'absent' => 0,
            ];
        }
        if (counted_present((string) $row['mark_status'])) {
            $members[$mid]['present']++;
            $sessions[$sid]['present']++;
        } elseif (counted_absent((string) $row['mark_status'])) {
            $members[$mid]['absent']++;
        }
    }

    $finalized = 0;
    $open = 0;
    $presentSum = 0;
    foreach ($sessions as $session) {
        if ($session['status'] === 'finalized') {
            $finalized++;
            $presentSum += $session['present'];
        } else {
            $open++;
        }
    }

    $absentSum = 0;
    $unique = 0;
    foreach ($members as &$member) {
        $absentSum += $member['absent'];
        $member['percent'] = percent($member['present'], $member['absent']);
        if ($member['present'] > 0) {
            $unique++;
        }
    }
    unset($member);
    usort($members, static fn ($a, $b) => strcasecmp($a['full_name'], $b['full_name']));

    $update['finalized_sessions'] = $finalized;
    $update['open_sessions'] = $open;
    $update['present'] = $presentSum;
    $update['absent'] = $absentSum;
    $update['percent'] = percent($presentSum, $absentSum);
    $update['calculated_attendees'] = calculated_attendee_count($presentSum, $finalized);
    $update['average_present'] = $finalized > 0 ? $presentSum / $finalized : null;
    $update['unique_attendees'] = $unique;
    $update['members'] = array_values($members);
    return $update;
}

function dashboard_payload(): array
{
    $visible = visible_branch_ids();
    [$weekStart, $weekEnd] = week_bounds(date('Y-m-d'));
    $origin = new DateTimeImmutable($weekStart);
    $overviewStart = $origin->modify('-7 weeks')->format('Y-m-d');
    $sessions = session_summaries($overviewStart, $weekEnd, $visible);

    $counts = [];
    $countStmt = db()->prepare(
        'SELECT branch_id, status, COUNT(*) AS total
         FROM members
         WHERE branch_id IN (' . implode(',', array_fill(0, count($visible), '?')) . ')
         GROUP BY branch_id, status'
    );
    $countStmt->execute($visible);
    foreach ($countStmt->fetchAll() as $row) {
        $counts[(int) $row['branch_id']][$row['status']] = (int) $row['total'];
    }

    $byBranch = [];
    $presentSum = 0;
    $absentSum = 0;
    $activity = false;
    $allFinal = true;
    $branchCount = 0;
    foreach (branches() as $branch) {
        $id = (int) $branch['branch_id'];
        if (!in_array($id, $visible, true)) {
            continue;
        }
        $branchCount++;
        $inWeek = array_values(array_filter(
            $sessions,
            static fn ($session) => (int) $session['branch_id'] === $id && $session['service_date'] >= $weekStart && $session['service_date'] <= $weekEnd
        ));
        $primary = choose_primary($inWeek);
        $active = $counts[$id]['active'] ?? 0;
        $inactive = $counts[$id]['inactive'] ?? 0;
        $card = [
            'branch' => $branch,
            'active' => $active,
            'registered' => $active + $inactive,
            'session' => $primary,
            'present' => null,
            'absent' => null,
            'percent' => null,
            'state' => 'not_started',
        ];
        if ($primary) {
            $activity = true;
            $card['present'] = (int) $primary['present_count'];
            $presentSum += $card['present'];
            if ($primary['status'] === 'finalized') {
                $card['state'] = 'finalized';
                $card['absent'] = (int) $primary['absent_count'];
                $card['percent'] = percent($card['present'], $card['absent']);
                $absentSum += $card['absent'];
            } else {
                $card['state'] = 'open';
                $allFinal = false;
            }
        } else {
            $allFinal = false;
        }
        $byBranch[$id] = $card;
    }

    $weeks = [];
    for ($i = 0; $i < 8; $i++) {
        $start = $origin->modify('-' . $i . ' weeks')->format('Y-m-d');
        $end = (new DateTimeImmutable($start))->modify('+6 days')->format('Y-m-d');
        $cells = [];
        foreach ($byBranch as $id => $card) {
            $inWeek = array_values(array_filter(
                $sessions,
                static fn ($session) => (int) $session['branch_id'] === $id && $session['service_date'] >= $start && $session['service_date'] <= $end
            ));
            $cells[$id] = choose_primary($inWeek);
        }
        $weeks[] = ['start' => $start, 'end' => $end, 'cells' => $cells];
    }

    $watchBranch = is_admin() ? null : selected_branch_id();
    $frequent = members_with_absences($watchBranch, 2);

    $registered = 0;
    $active = 0;
    foreach ($byBranch as $card) {
        $registered += $card['registered'];
        $active += $card['active'];
    }

    return [
        'week_start' => $weekStart,
        'week_end' => $weekEnd,
        'registered' => $registered,
        'active' => $active,
        'by_branch' => $byBranch,
        'present' => $activity ? $presentSum : null,
        'absent' => ($activity && $allFinal && $branchCount > 0) ? $absentSum : null,
        'percent' => ($activity && $allFinal && $branchCount > 0) ? percent($presentSum, $absentSum) : null,
        'all_final' => $activity && $allFinal && $branchCount > 0,
        'weeks' => $weeks,
        'absence_alerts' => $frequent,
        'frequent' => array_slice($frequent, 0, 5),
        'month_updates' => array_map(
            static fn ($id) => month_attendee_update((int) $id, closed_month_anchor()),
            array_keys($byBranch)
        ),
    ];
}

function resolve_report_query(array $query): array
{
    $period = (string) ($query['period'] ?? 'week');
    if (!in_array($period, ['week', 'month', 'year'], true)) {
        $period = 'week';
    }
    $anchor = (string) ($query['date'] ?? date('Y-m-d'));
    if (!valid_date($anchor)) {
        $anchor = date('Y-m-d');
    }
    if ($period === 'month') {
        [$from, $to] = month_bounds($anchor);
    } elseif ($period === 'year') {
        [$from, $to] = year_bounds($anchor);
    } else {
        [$from, $to] = week_bounds($anchor);
    }
    $branchId = null;
    if (!is_admin()) {
        $branchId = selected_branch_id();
    } else {
        $raw = (string) ($query['branch'] ?? 'all');
        if ($raw !== 'all') {
            $branchId = (int) $raw;
            assert_branch($branchId);
        }
    }
    return [
        'period' => $period,
        'anchor' => $anchor,
        'from' => $from,
        'to' => $to,
        'branch_id' => $branchId,
    ];
}

function report_dataset(array $scope): array
{
    $branchId = $scope['branch_id'];
    $branchIds = $branchId ? [$branchId] : visible_branch_ids();
    $summaries = session_summaries($scope['from'], $scope['to'], $branchIds);
    $lines = [];
    if ($summaries) {
        $ids = array_map(static fn ($session) => (int) $session['session_id'], $summaries);
        $stmt = db()->prepare(
            'SELECT a.session_id, a.status, a.time_in, a.source, a.recorded_at, m.member_id, m.full_name, u.full_name AS recorded_by_name
             FROM attendance a
             JOIN members m ON m.member_id = a.member_id
             LEFT JOIN users u ON u.user_id = a.recorded_by
             WHERE a.session_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
             ORDER BY m.full_name'
        );
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $line) {
            $lines[(int) $line['session_id']][] = $line;
        }
    }

    $sessions = [];
    $memberMap = [];
    $branchTotals = [];
    $monthMap = [];
    $totalPresent = 0;
    $totalAbsent = 0;
    $openSessions = 0;
    $finalSessions = 0;
    foreach ($summaries as $summary) {
        $sid = (int) $summary['session_id'];
        $presentNames = [];
        $absentNames = [];
        $present = 0;
        $absent = 0;
        foreach ($lines[$sid] ?? [] as $line) {
            if (counted_present($line['status'])) {
                $present++;
                $presentNames[] = $line;
            } elseif (counted_absent($line['status'])) {
                $absent++;
                $absentNames[] = $line;
            }
        }
        $finalized = $summary['status'] === 'finalized';
        if ($finalized) {
            $finalSessions++;
            $totalPresent += $present;
            $totalAbsent += $absent;
            $bid = (int) $summary['branch_id'];
            if (!isset($branchTotals[$bid])) {
                $branchTotals[$bid] = [
                    'branch_name' => $summary['branch_name'],
                    'branch_code' => $summary['branch_code'],
                    'present' => 0,
                    'absent' => 0,
                    'sessions' => 0,
                ];
            }
            $branchTotals[$bid]['present'] += $present;
            $branchTotals[$bid]['absent'] += $absent;
            $branchTotals[$bid]['sessions']++;
            $monthKey = substr($summary['service_date'], 0, 7);
            if (!isset($monthMap[$monthKey][$bid])) {
                $monthMap[$monthKey][$bid] = [
                    'branch_name' => $summary['branch_name'],
                    'present' => 0,
                    'absent' => 0,
                    'sessions' => 0,
                ];
            }
            $monthMap[$monthKey][$bid]['present'] += $present;
            $monthMap[$monthKey][$bid]['absent'] += $absent;
            $monthMap[$monthKey][$bid]['sessions']++;
            foreach (array_merge($presentNames, $absentNames) as $line) {
                $mid = (int) $line['member_id'];
                if (!isset($memberMap[$mid])) {
                    $memberMap[$mid] = [
                        'member_id' => $mid,
                        'full_name' => $line['full_name'],
                        'branch_name' => $summary['branch_name'],
                        'present' => 0,
                        'absent' => 0,
                    ];
                }
                if (counted_present($line['status'])) {
                    $memberMap[$mid]['present']++;
                } else {
                    $memberMap[$mid]['absent']++;
                }
            }
        } else {
            $openSessions++;
            $absent = null;
            $absentNames = [];
        }
        $sessions[] = [
            'session_id' => $sid,
            'service_date' => $summary['service_date'],
            'branch_id' => (int) $summary['branch_id'],
            'branch_name' => $summary['branch_name'],
            'branch_code' => $summary['branch_code'],
            'status' => $summary['status'],
            'finalized_by_name' => $summary['finalized_by_name'],
            'finalized_at' => $summary['finalized_at'],
            'present' => $present,
            'absent' => $absent,
            'percent' => $finalized ? percent($present, (int) $absent) : null,
            'present_names' => $presentNames,
            'absent_names' => $absentNames,
        ];
    }

    $profiles = [];
    foreach (absence_board($branchId, false) as $row) {
        $profiles[(int) $row['member_id']] = $row;
    }
    $members = array_values($memberMap);
    foreach ($members as &$member) {
        $profile = $profiles[(int) $member['member_id']] ?? null;
        $member['percent'] = percent((int) $member['present'], (int) $member['absent']);
        $member['consecutive'] = $profile ? (int) $profile['consecutive'] : 0;
    }
    unset($member);
    usort($members, static function ($a, $b) {
        $branch = strcasecmp($a['branch_name'], $b['branch_name']);
        return $branch !== 0 ? $branch : strcasecmp($a['full_name'], $b['full_name']);
    });
    $frequent = array_values(array_filter($members, static fn ($member) => (int) $member['absent'] >= 2));
    usort($frequent, static function ($a, $b) {
        if ((int) $a['consecutive'] !== (int) $b['consecutive']) {
            return (int) $b['consecutive'] <=> (int) $a['consecutive'];
        }
        return (int) $b['absent'] <=> (int) $a['absent'];
    });

    foreach ($branchTotals as &$total) {
        $total['percent'] = percent((int) $total['present'], (int) $total['absent']);
    }
    unset($total);

    $months = [];
    ksort($monthMap);
    foreach ($monthMap as $key => $branchRows) {
        $labelDate = DateTimeImmutable::createFromFormat('Y-m-d', $key . '-01');
        $ended = month_has_ended($key . '-01');
        foreach ($branchRows as &$branchRow) {
            $branchRow['month_ended'] = $ended;
            $branchRow['calculated_attendees'] = $ended
                ? calculated_attendee_count((int) $branchRow['present'], (int) $branchRow['sessions'])
                : null;
        }
        unset($branchRow);
        $months[] = [
            'label' => $labelDate ? $labelDate->format('F Y') : $key,
            'ended' => $ended,
            'branches' => $branchRows,
        ];
    }

    $attendeeUpdates = [];
    if ($scope['period'] === 'month') {
        foreach ($branchIds as $id) {
            $attendeeUpdates[] = month_attendee_update((int) $id, $scope['anchor']);
        }
    }

    if ($scope['period'] === 'month') {
        $rangeLabel = (new DateTimeImmutable($scope['anchor']))->format('F Y');
    } elseif ($scope['period'] === 'year') {
        $rangeLabel = (new DateTimeImmutable($scope['anchor']))->format('Y');
    } else {
        $rangeLabel = format_week($scope['anchor']);
    }
    $branchLabel = 'Calauan Church and Bay Church';
    if ($branchId) {
        $branch = branch_by_id($branchId);
        $branchLabel = $branch['branch_name'] ?? $branchLabel;
    }

    return [
        'period' => $scope['period'],
        'from' => $scope['from'],
        'to' => $scope['to'],
        'range_label' => $rangeLabel,
        'branch_label' => $branchLabel,
        'generated' => date('Y-m-d H:i:s'),
        'generated_by' => current_user()['full_name'] ?? '',
        'sessions' => $sessions,
        'branches' => array_values($branchTotals),
        'members' => $members,
        'frequent' => $frequent,
        'months' => $months,
        'attendee_updates' => $attendeeUpdates,
        'totals' => [
            'present' => $totalPresent,
            'absent' => $totalAbsent,
            'percent' => percent($totalPresent, $totalAbsent),
            'finalized_sessions' => $finalSessions,
            'open_sessions' => $openSessions,
        ],
    ];
}

function activity_list(?int $branchId, int $limit, int $offset): array
{
    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);
    $sql = 'SELECT l.*, u.full_name AS user_name, b.branch_name, m.full_name AS member_name
            FROM activity_log l
            LEFT JOIN users u ON u.user_id = l.user_id
            LEFT JOIN branches b ON b.branch_id = l.branch_id
            LEFT JOIN members m ON m.member_id = l.member_id
            WHERE 1 = 1';
    $params = [];
    $visible = visible_branch_ids();
    if (!is_admin()) {
        $sql .= ' AND (l.branch_id = ? OR l.user_id = ?)';
        $params[] = (int) current_user()['branch_id'];
        $params[] = (int) current_user()['user_id'];
    } elseif ($branchId) {
        assert_branch($branchId);
        $sql .= ' AND l.branch_id = ?';
        $params[] = $branchId;
    } else {
        $sql .= ' AND (l.branch_id IS NULL OR l.branch_id IN (' . implode(',', array_fill(0, count($visible), '?')) . '))';
        $params = array_merge($params, $visible);
    }
    $sql .= " ORDER BY l.log_id DESC LIMIT $limit OFFSET $offset";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function users_list(): array
{
    return db()->query(
        'SELECT u.user_id, u.full_name, u.username, u.role, u.branch_id, u.is_active, b.branch_name
         FROM users u
         LEFT JOIN branches b ON b.branch_id = u.branch_id
         ORDER BY u.full_name'
    )->fetchAll();
}

function active_admin_count(int $exceptId = 0): int
{
    $stmt = db()->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND user_id <> ?");
    $stmt->execute([$exceptId]);
    return (int) $stmt->fetchColumn();
}

function save_user(array $input, ?int $id = null): int
{
    if (!is_admin()) {
        throw new RuntimeException('Only an administrator can manage users.');
    }
    $name = clean_person_name((string) ($input['full_name'] ?? ''));
    $role = (string) ($input['role'] ?? 'staff');
    if (!in_array($role, ['admin', 'staff'], true)) {
        throw new RuntimeException('Choose a valid role.');
    }
    $branchId = null;
    if ($role === 'staff') {
        $branchId = (int) ($input['branch_id'] ?? 0);
        assert_branch($branchId);
    }
    $active = (string) ($input['is_active'] ?? '0') === '1' ? 1 : 0;
    $password = (string) ($input['password'] ?? '');

    if ($id === null) {
        $username = strtolower(trim((string) ($input['username'] ?? '')));
        if (!preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
            throw new RuntimeException('Usernames use 3 to 50 letters, numbers, dots, or dashes.');
        }
        if (strlen($password) < 8) {
            throw new RuntimeException('Use a password of at least 8 characters.');
        }
        $taken = db()->prepare('SELECT user_id FROM users WHERE username = ?');
        $taken->execute([$username]);
        if ($taken->fetchColumn()) {
            throw new RuntimeException('That username is already in use.');
        }
        $stmt = db()->prepare(
            'INSERT INTO users (full_name, username, password_hash, role, branch_id, is_active)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT), $role, $branchId, $active]);
        $newId = (int) db()->lastInsertId();
        log_activity('user_created', [
            'branch_id' => $branchId,
            'details' => 'Added user ' . $username . ' as ' . role_label($role) . '.',
        ]);
        return $newId;
    }

    $existingStmt = db()->prepare('SELECT * FROM users WHERE user_id = ?');
    $existingStmt->execute([$id]);
    $existing = $existingStmt->fetch();
    if (!$existing) {
        throw new RuntimeException('That user was not found.');
    }
    $removingAdmin = $existing['role'] === 'admin' && (int) $existing['is_active'] === 1 && ($role !== 'admin' || $active !== 1);
    if ($removingAdmin && active_admin_count($id) === 0) {
        throw new RuntimeException('Keep at least one active administrator.');
    }
    if ((int) current_user()['user_id'] === $id && $active !== 1) {
        throw new RuntimeException('You cannot deactivate your own account.');
    }
    if ($password !== '' && strlen($password) < 8) {
        throw new RuntimeException('Use a password of at least 8 characters.');
    }
    $stmt = db()->prepare('UPDATE users SET full_name = ?, role = ?, branch_id = ?, is_active = ? WHERE user_id = ?');
    $stmt->execute([$name, $role, $branchId, $active, $id]);
    if ($password !== '') {
        $pass = db()->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
        $pass->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
        log_activity('password_changed', [
            'branch_id' => $branchId,
            'details' => 'Reset the password for ' . $existing['username'] . '.',
        ]);
    }
    log_activity('user_updated', [
        'branch_id' => $branchId,
        'details' => 'Updated user ' . $existing['username'] . '.',
    ]);
    if ((int) current_user()['user_id'] === $id) {
        current_user(true);
    }
    return $id;
}

function change_own_password(string $current, string $next, string $confirm): void
{
    $user = current_user();
    if (!$user) {
        throw new RuntimeException('Sign in again before changing your password.');
    }
    if ($next !== $confirm) {
        throw new RuntimeException('The new passwords do not match.');
    }
    if (strlen($next) < 8) {
        throw new RuntimeException('Use a password of at least 8 characters.');
    }
    $stmt = db()->prepare('SELECT password_hash FROM users WHERE user_id = ?');
    $stmt->execute([(int) $user['user_id']]);
    $hash = $stmt->fetchColumn();
    if (!$hash || !password_verify($current, $hash)) {
        throw new RuntimeException('The current password is not correct.');
    }
    $update = db()->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
    $update->execute([password_hash($next, PASSWORD_DEFAULT), (int) $user['user_id']]);
    log_activity('password_changed', [
        'branch_id' => $user['branch_id'] ? (int) $user['branch_id'] : null,
        'details' => $user['full_name'] . ' changed their password.',
    ]);
}

function default_login_hints(): array
{
    $hints = [
        ['admin', 'admin123', 'Administrator for both churches'],
        ['calauan', 'calauan123', 'Calauan attendance officer'],
        ['bay', 'bay12345', 'Bay attendance officer'],
    ];
    $stmt = db()->prepare('SELECT password_hash FROM users WHERE username = ?');
    $open = [];
    foreach ($hints as [$username, $password, $label]) {
        $stmt->execute([$username]);
        $hash = $stmt->fetchColumn();
        if ($hash && password_verify($password, $hash)) {
            $open[] = ['username' => $username, 'password' => $password, 'label' => $label];
        }
    }
    return $open;
}

function attendance_return(string $date): string
{
    return 'attendance.php?date=' . urlencode($date);
}
