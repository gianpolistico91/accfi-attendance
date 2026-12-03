<?php

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

function icon(string $name): string
{
    $paths = [
        'dashboard' => '<rect x="3" y="3" width="7.5" height="7.5" rx="1.5"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="1.5"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="1.5"/><rect x="13.5" y="13.5" width="7.5" height="7.5" rx="1.5"/>',
        'attendance' => '<path d="M9 11l2 2 4-4"/><circle cx="12" cy="12" r="8"/>',
        'weekly' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'frequent' => '<path d="M12 8v5"/><path d="M12 16h.01"/><circle cx="12" cy="12" r="8"/>',
        'members' => '<path d="M16 20v-1.2A3.8 3.8 0 0 0 12.2 15H7.8A3.8 3.8 0 0 0 4 18.8V20"/><circle cx="10" cy="8" r="3"/><path d="M20 20v-1.2A3.8 3.8 0 0 0 17.5 15.2"/><path d="M16 5.2a3 3 0 0 1 0 5.6"/>',
        'reports' => '<path d="M6 3h8l4 4v14H6z"/><path d="M14 3v5h5M8 13h8M8 17h6"/>',
        'activity' => '<path d="M8 6h12M8 12h12M8 18h12"/><path d="M4 6h.01M4 12h.01M4 18h.01"/>',
        'users' => '<path d="M12 3l7 3v6c0 4.2-2.8 7.2-7 9-4.2-1.8-7-4.8-7-9V6z"/><path d="M9 12l2 2 4-4"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
    ];
    $body = $paths[$name] ?? '';
    return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $body . '</svg>';
}

function nav_items(): array
{
    $items = [
        ['id' => 'dashboard', 'href' => 'index.php', 'label' => 'Dashboard', 'icon' => 'dashboard'],
        ['id' => 'attendance', 'href' => 'attendance.php', 'label' => 'Attendance', 'icon' => 'attendance'],
        ['id' => 'weekly', 'href' => 'weekly.php', 'label' => 'Weekly monitor', 'icon' => 'weekly'],
        ['id' => 'frequent', 'href' => 'frequent.php', 'label' => 'Frequent absences', 'icon' => 'frequent'],
        ['id' => 'members', 'href' => 'members.php', 'label' => 'Members', 'icon' => 'members'],
        ['id' => 'reports', 'href' => 'reports.php', 'label' => 'Reports', 'icon' => 'reports'],
        ['id' => 'activity', 'href' => 'activity.php', 'label' => 'Activity log', 'icon' => 'activity'],
    ];
    if (is_admin()) {
        $items[] = ['id' => 'users', 'href' => 'users.php', 'label' => 'Users', 'icon' => 'users'];
    }
    return $items;
}

function state_pill(string $state): string
{
    if ($state === 'finalized') {
        return '<span class="pill final">Finalized</span>';
    }
    if ($state === 'open') {
        return '<span class="pill open">Open</span>';
    }
    return '<span class="pill idle">Not started</span>';
}

function presence_pill(string $status): string
{
    if (counted_present($status)) {
        return '<span class="pill present">Present</span>';
    }
    if (counted_absent($status)) {
        return '<span class="pill absent">Absent</span>';
    }
    return '<span class="pill idle">' . e($status) . '</span>';
}

function meter(?float $percent): string
{
    if ($percent === null) {
        return '';
    }
    $width = max(0, min(100, $percent));
    return '<span class="meter" aria-hidden="true"><span style="width:' . e(rtrim(rtrim(number_format($width, 1, '.', ''), '0'), '.')) . '%"></span></span>';
}

function render_month_calendar(string $selectedDate, array $sessionsByDate): void
{
    $month = new DateTimeImmutable(substr($selectedDate, 0, 7) . '-01');
    $pad = (int) $month->format('w');
    $today = date('Y-m-d');
    echo '<div class="month-cal no-print">';
    foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $label) {
        echo '<span class="cal-dow">' . e($label) . '</span>';
    }
    for ($i = 0; $i < $pad; $i++) {
        echo '<span class="cal-pad"></span>';
    }
    foreach (days_in_month($selectedDate) as $day) {
        $summary = $sessionsByDate[$day] ?? null;
        $classes = 'cal-day';
        if ($day === $selectedDate) {
            $classes .= ' active';
        }
        if ($day === $today) {
            $classes .= ' today';
        }
        if ($summary) {
            $classes .= ($summary['status'] ?? '') === 'finalized' ? ' is-final' : ' is-open';
        }
        $state = '';
        if ($summary) {
            $state = ($summary['status'] ?? '') === 'finalized' ? 'Final' : 'Open';
        }
        $dt = new DateTimeImmutable($day);
        echo '<a class="' . $classes . '" href="attendance.php?date=' . e($day) . '" aria-label="' . e($dt->format('l, F j')) . ($state !== '' ? ', ' . e($state) : '') . '">';
        echo '<strong>' . e($dt->format('j')) . '</strong>';
        if ($state !== '') {
            echo '<span>' . e($state) . '</span>';
        }
        echo '</a>';
    }
    echo '</div>';
}

function render_attendee_update(array $update, array $options = []): void
{
    $members = $options['members'] ?? true;
    $links = $options['links'] ?? ['print', 'open'];
    $title = array_key_exists('title', $options) ? (string) $options['title'] : 'Calculated attendee update';
    $class = $options['class'] ?? 'panel section-gap';
    $id = (string) ($options['id'] ?? '');
    echo '<section class="' . e($class) . '"' . ($id !== '' ? ' id="' . e($id) . '"' : '') . '>';
    if ($title !== '') {
        echo '<div class="spread">';
        echo '<h2>' . e($title) . '</h2>';
        if ($links) {
            echo '<div class="actions no-print">';
            if (in_array('open', $links, true)) {
                $open = 'attendance.php?' . http_build_query([
                    'date' => $update['to'],
                    'switch_branch' => $update['branch_id'],
                ]);
                echo '<a class="btn ghost small" href="' . e($open) . '">Open month</a>';
            }
            if (in_array('print', $links, true) && $update['ready']) {
                $print = 'attendance.php?' . http_build_query([
                    'date' => $update['to'],
                    'print' => 1,
                    'update' => 1,
                    'switch_branch' => $update['branch_id'],
                ]);
                echo '<a class="btn ghost small" href="' . e($print) . '" target="_blank">Print update</a>';
            }
            echo '</div>';
        }
        echo '</div>';
    }
    if (!$update['ready']) {
        echo '<p class="muted">The calculated attendee update for ' . e($update['label']) . ' is prepared on ' . e(format_date($update['closes_on'])) . '.</p>';
        echo '</section>';
        return;
    }
    echo '<p class="muted">' . e($update['label']) . ' · ' . e($update['branch_name']) . '. Calculated from finalized services, rounded to the nearest whole number.</p>';
    if ((int) $update['open_sessions'] > 0) {
        $openCount = (int) $update['open_sessions'];
        $openLabel = $openCount === 1 ? '1 service is still open' : $openCount . ' services are still open';
        echo '<p class="muted">' . e($openLabel) . ' and will join this update after finalizing.</p>';
    }
    if ($update['calculated_attendees'] === null) {
        echo '<p>This month has ended. Finalize a service to calculate attendees.</p>';
        echo '</section>';
        return;
    }
    $services = (int) $update['finalized_sessions'];
    $serviceWord = $services === 1 ? 'finalized service' : 'finalized services';
    $averageNote = 'Rounded from an average of ' . format_decimal((float) $update['average_present']) . ' present across ' . $services . ' ' . $serviceWord . '.';
    if ($members) {
        echo '<div class="stats">';
        echo '<article class="stat"><span>Calculated attendees</span><strong>' . e(format_count($update['calculated_attendees'])) . '</strong><em>' . e($averageNote) . '</em></article>';
        echo '<article class="stat"><span>People who attended</span><strong>' . e(format_count($update['unique_attendees'])) . '</strong><em>Present at least once</em></article>';
        echo '<article class="stat"><span>Present marks</span><strong>' . e(format_count($update['present'])) . '</strong><em>' . e(format_count($update['absent'])) . ' absences</em></article>';
        echo '<article class="stat"><span>Attendance</span><strong>' . e(format_percent($update['percent'])) . '</strong>' . meter($update['percent']) . '</article>';
        echo '</div>';
    } else {
        echo '<div class="branch-metrics">';
        echo '<div><span>Calculated</span><strong>' . e(format_count($update['calculated_attendees'])) . '</strong></div>';
        echo '<div><span>Attended</span><strong>' . e(format_count($update['unique_attendees'])) . '</strong></div>';
        echo '<div><span>Attendance</span><strong>' . e(format_percent($update['percent'])) . '</strong></div>';
        echo '</div>';
        echo meter($update['percent']);
        echo '<p class="muted">' . e($averageNote) . '</p>';
    }
    if ($members) {
        echo '<h3>Attendee update</h3>';
        if (!$update['members']) {
            echo '<p class="muted">No finalized attendance in this month.</p>';
        } else {
            echo '<div class="table-wrap"><table><thead><tr><th>Member</th><th>Present</th><th>Absent</th><th>Attendance</th></tr></thead><tbody>';
            foreach ($update['members'] as $member) {
                echo '<tr><td><a href="member.php?id=' . (int) $member['member_id'] . '">' . e($member['full_name']) . '</a>';
                if ((int) $member['absent'] >= 2) {
                    echo ' <span class="pill care">' . (int) $member['absent'] . ' absences this month</span>';
                }
                echo '</td><td>' . (int) $member['present'] . '</td><td>' . (int) $member['absent'] . '</td><td>' . e(format_percent($member['percent'])) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
    }
    echo '</section>';
}

function render_empty(string $title, string $text, ?string $href = null, ?string $label = null): void
{
    echo '<div class="empty"><h3>' . e($title) . '</h3><p>' . e($text) . '</p>';
    if ($href && $label) {
        echo '<a class="btn primary" href="' . e($href) . '">' . e($label) . '</a>';
    }
    echo '</div>';
}

function render_header(string $title, string $active = '', array $opts = []): void
{
    $user = current_user();
    $print = !empty($opts['print']);
    header('Content-Type: text/html; charset=UTF-8');
    $bodyClass = $print ? 'print-mode' : '';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex, nofollow">';
    echo '<title>' . e($title) . ' · ACCFI Attendance</title>';
    echo '<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">';
    echo '<link rel="preconnect" href="https://fonts.googleapis.com">';
    echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
    echo '<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700&family=Source+Serif+4:opsz,wght@8..60,560;8..60,650&display=swap" rel="stylesheet">';
    echo '<link rel="stylesheet" href="assets/css/app.css?v=12">';
    echo '</head><body class="' . e($bodyClass) . '"' . ($print ? ' data-print="auto"' : '') . '>';
    echo '<a class="skip" href="#content">Skip to content</a>';
    echo '<div class="shell">';
    echo '<aside class="sidebar">';
    echo '<a class="brand" href="index.php"><span class="brand-mark">A</span><span><strong>ACCFI</strong><small>Attendance</small></span></a>';
    if ($user) {
        $working = branch_by_id(selected_branch_id());
        echo '<div class="working">';
        echo '<span class="eyebrow">Working branch</span>';
        echo '<strong>' . e($working['branch_name'] ?? '') . '</strong>';
        if (is_admin()) {
            $params = $_GET;
            unset($params['switch_branch'], $params['review'], $params['reopen']);
            $script = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
            if ($script === 'members.php') {
                unset($params['edit'], $params['new']);
            }
            if ($script === 'member.php') {
                unset($params['id']);
            }
            echo '<div class="branch-switch">';
            foreach (branches() as $branch) {
                $query = $params;
                $query['switch_branch'] = (int) $branch['branch_id'];
                $href = $script . '?' . http_build_query($query);
                $on = (int) $branch['branch_id'] === (int) ($working['branch_id'] ?? 0);
                echo '<a class="' . ($on ? 'on' : '') . '" href="' . e($href) . '">' . e($branch['branch_code'] === 'bay' ? 'Bay' : 'Calauan') . '</a>';
            }
            echo '</div>';
        } else {
            echo '<p class="branch-lock">Attendance for this church only.</p>';
        }
        echo '</div>';
        echo '<nav class="nav" aria-label="Main">';
        foreach (nav_items() as $item) {
            $class = $item['id'] === $active ? ' class="active"' : '';
            echo '<a' . $class . ' href="' . e($item['href']) . '">' . icon($item['icon']) . '<span>' . e($item['label']) . '</span></a>';
        }
        echo '</nav>';
        echo '<p class="sidebar-note">Present marks are recorded during the service. Absences are identified only after attendance is finalized.</p>';
    }
    echo '</aside>';
    echo '<div class="backdrop" data-nav-close></div>';
    echo '<div class="main">';
    echo '<header class="topbar">';
    echo '<button class="icon-btn" type="button" data-nav-toggle aria-label="Open menu">' . icon('menu') . '</button>';
    echo '<p class="topbar-title">' . e($title) . '</p>';
    if ($user) {
        echo '<details class="user-menu"><summary><span>' . e($user['full_name']) . '</span><small>' . e(role_label($user['role'])) . '</small></summary>';
        echo '<a href="account.php">Password</a><a href="logout.php">Log out</a></details>';
    }
    echo '</header>';
    echo '<div class="content" id="content">';
    foreach (flashes() as $flash) {
        echo '<div class="flash ' . e($flash['type']) . '" role="status">' . e($flash['message']) . '</div>';
    }
}

function render_footer(): void
{
    echo '</div></div></div>';
    echo '<script src="assets/js/app.js?v=6"></script>';
    echo '</body></html>';
}
