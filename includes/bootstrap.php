<?php

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

date_default_timezone_set('Asia/Manila');

$config = require __DIR__ . '/config.php';

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('ACCFIATTEND');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (PHP_SAPI !== 'cli') {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

try {
    $pdo = new PDO(
        'mysql:host=' . $config['db_host'] . ';dbname=' . $config['db_name'] . ';charset=utf8mb4',
        $config['db_user'],
        $config['db_pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $pdo->exec("SET NAMES utf8mb4");
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    error_log($e->getMessage());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Database connection failed.\n");
        exit(1);
    }
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Database unavailable</title></head><body style="font-family:Segoe UI,sans-serif;padding:40px"><h1>Database unavailable</h1><p>Start MySQL in XAMPP, then reload this page.</p></body></html>';
    exit;
}

function db(): PDO
{
    global $pdo;
    return $pdo;
}

function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

function flash(string $type, string $message): void
{
    $_SESSION['flashes'][] = ['type' => $type, 'message' => $message];
}

function flashes(): array
{
    $items = $_SESSION['flashes'] ?? [];
    unset($_SESSION['flashes']);
    return $items;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function check_csrf(): void
{
    $sent = (string) ($_POST['csrf'] ?? '');
    $token = csrf_token();
    if ($sent === '' || !hash_equals($token, $sent)) {
        flash('error', 'Your session expired. Please try again.');
        redirect(basename($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    }
}

function client_error(Throwable $e): string
{
    if ($e instanceof PDOException) {
        error_log($e->getMessage());
        return 'Something went wrong while saving. Please try again.';
    }
    if ($e instanceof RuntimeException) {
        return $e->getMessage();
    }
    error_log($e->getMessage());
    return 'Something went wrong while saving. Please try again.';
}

function app_installed(bool $refresh = false): bool
{
    static $ok = null;
    if ($refresh) {
        $ok = null;
    }
    if ($ok !== null) {
        return $ok;
    }
    try {
        $stmt = db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'");
        $ok = (int) $stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

function app_ready(): bool
{
    if (!app_installed()) {
        return false;
    }
    try {
        db()->query('SELECT session_id FROM attendance_sessions LIMIT 1');
        db()->query('SELECT branch_id, status FROM members LIMIT 1');
        db()->query('SELECT source FROM attendance LIMIT 1');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function current_user(bool $refresh = false): ?array
{
    static $loaded = false;
    static $user = null;
    if ($refresh) {
        $loaded = false;
        $user = null;
    }
    if ($loaded) {
        return $user;
    }
    $loaded = true;
    $id = (int) ($_SESSION['user_id'] ?? 0);
    if ($id <= 0 || !app_installed()) {
        return $user = null;
    }
    $stmt = db()->prepare(
        "SELECT u.user_id, u.full_name, u.username, u.role, u.branch_id, u.is_active, b.branch_name
         FROM users u
         LEFT JOIN branches b ON b.branch_id = u.branch_id
         WHERE u.user_id = ?
         LIMIT 1"
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row || (int) $row['is_active'] !== 1) {
        return $user = null;
    }
    return $user = $row;
}

function is_admin(): bool
{
    $user = current_user();
    return $user && $user['role'] === 'admin';
}

function require_login(): void
{
    if (!current_user()) {
        $script = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
        $query = $_SERVER['QUERY_STRING'] ?? '';
        $target = $script . ($query !== '' ? '?' . $query : '');
        $_SESSION['after_login'] = $target;
        redirect('login.php');
    }
    header('Cache-Control: no-store');
}

function require_admin(): void
{
    require_login();
    if (!is_admin()) {
        flash('error', 'Only an administrator can open that page.');
        redirect('index.php');
    }
}

function safe_next(?string $target): string
{
    $target = (string) $target;
    if (preg_match('/^[a-z0-9_]+\.php(\?[A-Za-z0-9_.=&%+\-]*)?$/i', $target) && !str_starts_with($target, 'login.php')) {
        return $target;
    }
    return 'index.php';
}

function branches(): array
{
    static $rows = null;
    if ($rows === null) {
        $rows = db()->query('SELECT branch_id, branch_name, branch_code FROM branches ORDER BY branch_id')->fetchAll();
    }
    return $rows;
}

function branch_by_id(int $id): ?array
{
    foreach (branches() as $branch) {
        if ((int) $branch['branch_id'] === $id) {
            return $branch;
        }
    }
    return null;
}

function branch_by_code(string $code): ?array
{
    foreach (branches() as $branch) {
        if ($branch['branch_code'] === $code) {
            return $branch;
        }
    }
    return null;
}

function visible_branch_ids(): array
{
    if (!is_admin()) {
        return [(int) current_user()['branch_id']];
    }
    return array_map(static fn ($branch) => (int) $branch['branch_id'], branches());
}

function can_access_branch(int $branchId): bool
{
    return in_array($branchId, visible_branch_ids(), true);
}

function selected_branch_id(): int
{
    $visible = visible_branch_ids();
    if (!$visible) {
        throw new RuntimeException('No church branch is available.');
    }
    if (!is_admin()) {
        return (int) current_user()['branch_id'];
    }
    $selected = (int) ($_SESSION['branch_id'] ?? 0);
    if (!in_array($selected, $visible, true)) {
        $selected = $visible[0];
        $_SESSION['branch_id'] = $selected;
    }
    return $selected;
}

function assert_branch(int $branchId): array
{
    $branch = branch_by_id($branchId);
    if (!$branch || !can_access_branch($branchId)) {
        throw new RuntimeException('You do not have access to that church branch.');
    }
    return $branch;
}

function handle_branch_switch(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || !isset($_GET['switch_branch'])) {
        return;
    }
    $id = (int) $_GET['switch_branch'];
    if (can_access_branch($id) && branch_by_id($id)) {
        $_SESSION['branch_id'] = $id;
    }
    $params = $_GET;
    unset($params['switch_branch'], $params['review'], $params['reopen']);
    $script = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
    if ($script === 'members.php') {
        unset($params['edit'], $params['new']);
    }
    if ($script === 'member.php') {
        unset($params['id']);
    }
    $url = $script . ($params ? '?' . http_build_query($params) : '');
    redirect($url);
}

function boot_page(): void
{
    require_login();
    handle_branch_switch();
}

function valid_date(string $value): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $value);
    if (!$dt || $dt->format('Y-m-d') !== $value) {
        return false;
    }
    if ($value < '1990-01-01') {
        return false;
    }
    $max = (new DateTimeImmutable('today'))->modify('+1 year')->format('Y-m-d');
    return $value <= $max;
}

function week_bounds(string $date): array
{
    $day = new DateTimeImmutable($date);
    $sunday = $day->modify('-' . $day->format('w') . ' days');
    $saturday = $sunday->modify('+6 days');
    return [$sunday->format('Y-m-d'), $saturday->format('Y-m-d')];
}

function is_sunday(string $date): bool
{
    return (new DateTimeImmutable($date))->format('w') === '0';
}

function sundays_in_month(string $date): array
{
    $month = new DateTimeImmutable(substr($date, 0, 7) . '-01');
    $cursor = $month->format('w') === '0' ? $month : $month->modify('next sunday');
    $end = $month->modify('last day of this month');
    $sundays = [];
    while ($cursor <= $end) {
        $sundays[] = $cursor->format('Y-m-d');
        $cursor = $cursor->modify('+7 days');
    }
    return $sundays;
}

function days_in_month(string $date): array
{
    $month = new DateTimeImmutable(substr($date, 0, 7) . '-01');
    $end = (int) $month->format('t');
    $days = [];
    for ($n = 1; $n <= $end; $n++) {
        $days[] = $month->format('Y-m-') . str_pad((string) $n, 2, '0', STR_PAD_LEFT);
    }
    return $days;
}

function month_bounds(string $date): array
{
    $day = new DateTimeImmutable($date);
    return [$day->format('Y-m-01'), $day->format('Y-m-t')];
}

function year_bounds(string $date): array
{
    $year = (new DateTimeImmutable($date))->format('Y');
    return [$year . '-01-01', $year . '-12-31'];
}

function format_date(?string $date): string
{
    if (!$date) {
        return '—';
    }
    try {
        return (new DateTimeImmutable(substr($date, 0, 10)))->format('M j, Y');
    } catch (Exception $e) {
        return $date;
    }
}

function format_datetime(?string $value): string
{
    if (!$value) {
        return '—';
    }
    try {
        return (new DateTimeImmutable($value))->format('M j, Y g:i A');
    } catch (Exception $e) {
        return $value;
    }
}

function format_time(?string $time): string
{
    if (!$time) {
        return '—';
    }
    $dt = DateTime::createFromFormat('H:i:s', substr($time, 0, 8));
    return $dt ? $dt->format('g:i A') : $time;
}

function format_week(string $date): string
{
    [$start, $end] = week_bounds($date);
    $a = new DateTimeImmutable($start);
    $b = new DateTimeImmutable($end);
    if ($a->format('Y') !== $b->format('Y')) {
        return $a->format('M j, Y') . ' – ' . $b->format('M j, Y');
    }
    if ($a->format('M') === $b->format('M')) {
        return $a->format('M j') . '–' . $b->format('j, Y');
    }
    return $a->format('M j') . ' – ' . $b->format('M j, Y');
}

function percent(int $present, int $absent): ?float
{
    $total = $present + $absent;
    if ($total === 0) {
        return null;
    }
    return round($present / $total * 100, 1);
}

function format_percent(?float $value): string
{
    if ($value === null) {
        return '—';
    }
    $formatted = number_format($value, 1, '.', '');
    $formatted = rtrim(rtrim($formatted, '0'), '.');
    return $formatted . '%';
}

function format_count($value): string
{
    if ($value === null) {
        return '—';
    }
    return number_format((int) $value);
}

function format_decimal(?float $value, int $decimals = 1): string
{
    if ($value === null) {
        return '—';
    }
    $formatted = number_format($value, $decimals, '.', '');
    return rtrim(rtrim($formatted, '0'), '.');
}

function role_label(string $role): string
{
    return $role === 'admin' ? 'Administrator' : 'Attendance officer';
}

function log_activity(string $action, array $data = []): void
{
    $user = current_user();
    $stmt = db()->prepare(
        'INSERT INTO activity_log (user_id, action, branch_id, member_id, session_id, old_value, new_value, reason, details)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $user['user_id'] ?? ($data['user_id'] ?? null),
        $action,
        $data['branch_id'] ?? null,
        $data['member_id'] ?? null,
        $data['session_id'] ?? null,
        $data['old_value'] ?? null,
        $data['new_value'] ?? null,
        $data['reason'] ?? null,
        $data['details'] ?? null,
    ]);
}

function transaction(callable $callback)
{
    $pdo = db();
    if ($pdo->inTransaction()) {
        return $callback($pdo);
    }
    $pdo->beginTransaction();
    try {
        $result = $callback($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function action_label(string $action): string
{
    $labels = [
        'login' => 'Signed in',
        'member_created' => 'Added a member',
        'member_updated' => 'Updated a member',
        'member_deleted' => 'Deleted a member',
        'member_status' => 'Changed member status',
        'attendance_present' => 'Recorded present',
        'attendance_absent' => 'Recorded absent',
        'attendance_undo' => 'Removed an attendance mark',
        'session_opened' => 'Opened an attendance session',
        'session_finalized' => 'Finalized attendance',
        'session_reopened' => 'Reopened attendance',
        'followup_note' => 'Added a follow-up note',
        'followup_dismissed' => 'Dismissed a follow-up note',
        'user_created' => 'Added a user',
        'user_updated' => 'Updated a user',
        'password_changed' => 'Changed a password',
    ];
    return $labels[$action] ?? $action;
}

if (PHP_SAPI !== 'cli') {
    $self = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($self !== 'setup.php' && !app_ready()) {
        header('Location: setup.php');
        exit;
    }
}

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/layout.php';
