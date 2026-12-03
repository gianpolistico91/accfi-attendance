<?php

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

function column_exists(string $table, string $column): bool
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function index_exists(string $table, string $index): bool
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
    );
    $stmt->execute([$table, $index]);
    return (int) $stmt->fetchColumn() > 0;
}

function constraint_exists(string $name): bool
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?'
    );
    $stmt->execute([$name]);
    return (int) $stmt->fetchColumn() > 0;
}

function table_exists(string $table): bool
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function run_migration(): array
{
    $log = [];
    $pdo = db();

    if (!table_exists('branches')) {
        $pdo->exec(
            "CREATE TABLE branches (
                branch_id INT NOT NULL AUTO_INCREMENT,
                branch_name VARCHAR(100) NOT NULL,
                branch_code VARCHAR(20) NOT NULL,
                PRIMARY KEY (branch_id),
                UNIQUE KEY uniq_branch_code (branch_code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
        $log[] = 'Created branches.';
    }

    $pdo->exec(
        "INSERT INTO branches (branch_name, branch_code)
         SELECT 'Calauan Church', 'calauan' FROM DUAL
         WHERE NOT EXISTS (SELECT 1 FROM branches WHERE branch_code = 'calauan')"
    );
    $pdo->exec(
        "INSERT INTO branches (branch_name, branch_code)
         SELECT 'Bay Church', 'bay' FROM DUAL
         WHERE NOT EXISTS (SELECT 1 FROM branches WHERE branch_code = 'bay')"
    );
    $log[] = 'Calauan Church and Bay Church are ready.';

    if (!table_exists('users')) {
        $pdo->exec(
            "CREATE TABLE users (
                user_id INT NOT NULL AUTO_INCREMENT,
                full_name VARCHAR(100) NOT NULL,
                username VARCHAR(50) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                role ENUM('admin','staff') NOT NULL DEFAULT 'staff',
                branch_id INT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id),
                UNIQUE KEY uniq_username (username),
                CONSTRAINT fk_user_branch FOREIGN KEY (branch_id) REFERENCES branches (branch_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
        $log[] = 'Created users.';
    }

    $calauanId = (int) $pdo->query("SELECT branch_id FROM branches WHERE branch_code = 'calauan'")->fetchColumn();
    $bayId = (int) $pdo->query("SELECT branch_id FROM branches WHERE branch_code = 'bay'")->fetchColumn();
    $defaults = [
        ['System Administrator', 'admin', 'admin123', 'admin', null],
        ['Calauan Officer', 'calauan', 'calauan123', 'staff', $calauanId],
        ['Bay Officer', 'bay', 'bay12345', 'staff', $bayId],
    ];
    $findUser = $pdo->prepare('SELECT user_id FROM users WHERE username = ?');
    $insertUser = $pdo->prepare(
        'INSERT INTO users (full_name, username, password_hash, role, branch_id) VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($defaults as [$name, $username, $password, $role, $branchId]) {
        $findUser->execute([$username]);
        if (!$findUser->fetchColumn()) {
            $insertUser->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT), $role, $branchId]);
            $log[] = 'Created sign-in for ' . $username . '.';
        }
    }

    if (!column_exists('members', 'gender')) {
        $pdo->exec("ALTER TABLE members ADD COLUMN gender ENUM('Male','Female') NULL AFTER full_name");
        $log[] = 'Added member gender.';
    }
    if (!column_exists('members', 'age_group')) {
        $pdo->exec("ALTER TABLE members ADD COLUMN age_group ENUM('Children','Youth','Adult') NULL AFTER gender");
        $log[] = 'Added Children, Youth, and Adult groups.';
    }
    if (!column_exists('members', 'branch_id')) {
        $pdo->exec('ALTER TABLE members ADD COLUMN branch_id INT NULL AFTER ministry_id');
        $log[] = 'Added member branch.';
    }
    if (!column_exists('members', 'status')) {
        $pdo->exec("ALTER TABLE members ADD COLUMN status ENUM('active','inactive') NOT NULL DEFAULT 'active' AFTER registration_date");
        $log[] = 'Added member status.';
    }
    if (!column_exists('members', 'created_by')) {
        $pdo->exec('ALTER TABLE members ADD COLUMN created_by INT NULL AFTER status');
        $log[] = 'Added member created-by.';
    }

    $pdo->exec('ALTER TABLE members MODIFY phone VARCHAR(50) NULL');
    $pdo->exec(
        "UPDATE members SET branch_id = {$calauanId} WHERE branch_id IS NULL"
    );
    $unassigned = (int) $pdo->query('SELECT COUNT(*) FROM members WHERE branch_id IS NULL')->fetchColumn();
    if ($unassigned > 0) {
        throw new RuntimeException('Some members still have no church branch.');
    }
    $pdo->exec('ALTER TABLE members MODIFY branch_id INT NOT NULL');
    if (!index_exists('members', 'idx_members_branch')) {
        $pdo->exec('ALTER TABLE members ADD KEY idx_members_branch (branch_id)');
    }
    if (!index_exists('members', 'idx_members_status')) {
        $pdo->exec('ALTER TABLE members ADD KEY idx_members_status (status)');
    }
    if (!constraint_exists('fk_member_branch')) {
        $pdo->exec('ALTER TABLE members ADD CONSTRAINT fk_member_branch FOREIGN KEY (branch_id) REFERENCES branches (branch_id)');
    }
    if (!constraint_exists('fk_member_created_by')) {
        $pdo->exec('ALTER TABLE members ADD CONSTRAINT fk_member_created_by FOREIGN KEY (created_by) REFERENCES users (user_id)');
    }

    $serviceId = $pdo->query("SELECT service_id FROM church_services WHERE service_name = 'Sunday Morning Service' LIMIT 1")->fetchColumn();
    if (!$serviceId) {
        $pdo->exec("INSERT INTO church_services (service_name, service_time, day_of_week) VALUES ('Sunday Morning Service', '08:00:00', 'Sunday')");
        $log[] = 'Added the Sunday Morning Service record.';
    }

    if (!table_exists('attendance_sessions')) {
        $pdo->exec(
            "CREATE TABLE attendance_sessions (
                session_id INT NOT NULL AUTO_INCREMENT,
                branch_id INT NOT NULL,
                service_id INT NOT NULL,
                service_date DATE NOT NULL,
                status ENUM('open','finalized') NOT NULL DEFAULT 'open',
                created_by INT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                finalized_by INT NULL,
                finalized_at DATETIME NULL,
                reopened_by INT NULL,
                reopened_at DATETIME NULL,
                reopen_reason TEXT NULL,
                PRIMARY KEY (session_id),
                UNIQUE KEY uniq_branch_service_date (branch_id, service_date, service_id),
                KEY idx_session_date (service_date),
                CONSTRAINT fk_session_branch FOREIGN KEY (branch_id) REFERENCES branches (branch_id),
                CONSTRAINT fk_session_service FOREIGN KEY (service_id) REFERENCES church_services (service_id),
                CONSTRAINT fk_session_created_by FOREIGN KEY (created_by) REFERENCES users (user_id),
                CONSTRAINT fk_session_finalized_by FOREIGN KEY (finalized_by) REFERENCES users (user_id),
                CONSTRAINT fk_session_reopened_by FOREIGN KEY (reopened_by) REFERENCES users (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
        $log[] = 'Created attendance sessions.';
    }

    if (!table_exists('session_events')) {
        $pdo->exec(
            "CREATE TABLE session_events (
                event_id INT NOT NULL AUTO_INCREMENT,
                session_id INT NOT NULL,
                event_type ENUM('created','finalized','reopened') NOT NULL,
                user_id INT NULL,
                reason TEXT NULL,
                present_count INT NULL,
                absent_count INT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (event_id),
                KEY idx_event_session (session_id),
                CONSTRAINT fk_event_session FOREIGN KEY (session_id) REFERENCES attendance_sessions (session_id),
                CONSTRAINT fk_event_user FOREIGN KEY (user_id) REFERENCES users (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
        $log[] = 'Created session history.';
    }

    if (!column_exists('attendance', 'session_id')) {
        $pdo->exec('ALTER TABLE attendance ADD COLUMN session_id INT NULL AFTER service_id');
    }
    if (!column_exists('attendance', 'branch_id')) {
        $pdo->exec('ALTER TABLE attendance ADD COLUMN branch_id INT NULL AFTER session_id');
    }
    if (!column_exists('attendance', 'recorded_by')) {
        $pdo->exec('ALTER TABLE attendance ADD COLUMN recorded_by INT NULL AFTER notes');
    }
    if (!column_exists('attendance', 'recorded_at')) {
        $pdo->exec('ALTER TABLE attendance ADD COLUMN recorded_at DATETIME NULL AFTER recorded_by');
    }
    if (!column_exists('attendance', 'source')) {
        $pdo->exec("ALTER TABLE attendance ADD COLUMN source ENUM('manual','finalize') NOT NULL DEFAULT 'manual' AFTER recorded_at");
    }
    if (!index_exists('attendance', 'uniq_member_session')) {
        $pdo->exec('ALTER TABLE attendance ADD UNIQUE KEY uniq_member_session (member_id, session_id)');
    }
    if (!index_exists('attendance', 'uniq_member_branch_date')) {
        $pdo->exec('ALTER TABLE attendance ADD UNIQUE KEY uniq_member_branch_date (member_id, branch_id, date)');
    }
    if (!constraint_exists('fk_attendance_session')) {
        $pdo->exec('ALTER TABLE attendance ADD CONSTRAINT fk_attendance_session FOREIGN KEY (session_id) REFERENCES attendance_sessions (session_id)');
    }
    if (!constraint_exists('fk_attendance_branch')) {
        $pdo->exec('ALTER TABLE attendance ADD CONSTRAINT fk_attendance_branch FOREIGN KEY (branch_id) REFERENCES branches (branch_id)');
    }
    if (!constraint_exists('fk_attendance_recorded_by')) {
        $pdo->exec('ALTER TABLE attendance ADD CONSTRAINT fk_attendance_recorded_by FOREIGN KEY (recorded_by) REFERENCES users (user_id)');
    }
    $log[] = 'Attendance records now keep branch, session, and the user who recorded them.';

    if (!table_exists('activity_log')) {
        $pdo->exec(
            "CREATE TABLE activity_log (
                log_id INT NOT NULL AUTO_INCREMENT,
                user_id INT NULL,
                action VARCHAR(50) NOT NULL,
                branch_id INT NULL,
                member_id INT NULL,
                session_id INT NULL,
                old_value VARCHAR(255) NULL,
                new_value VARCHAR(255) NULL,
                reason TEXT NULL,
                details TEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (log_id),
                KEY idx_activity_created (created_at),
                KEY idx_activity_branch (branch_id),
                KEY idx_activity_member (member_id),
                KEY idx_activity_session (session_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
        $log[] = 'Created the activity log.';
    }

    app_installed(true);
    return $log;
}
