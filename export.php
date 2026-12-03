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

$slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($report['branch_label'])) ?: 'attendance';
$filename = 'accfi-attendance-' . $scope['from'] . '-to-' . $scope['to'] . '-' . trim($slug, '-') . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");

$csv = static function ($value) {
    $value = (string) ($value ?? '');
    if ($value !== '' && preg_match('/^[=+\-@]/', $value)) {
        return "'" . $value;
    }
    return $value;
};
$put = static function (array $row) use ($out, $csv) {
    fputcsv($out, array_map($csv, $row));
};

$put(['ACCFI Attendance report']);
$put(['Period', $report['range_label']]);
$put(['Churches', $report['branch_label']]);
$put(['Prepared', format_datetime($report['generated']), $report['generated_by']]);
$put(['Present', $report['totals']['present']]);
$put(['Absent', $report['totals']['absent']]);
$put(['Attendance percentage', format_percent($report['totals']['percent'])]);
$put(['Finalized services', $report['totals']['finalized_sessions']]);
$put(['Open services', $report['totals']['open_sessions']]);
if ($scope['period'] === 'month') {
    $put([]);
    $put(['Calculated attendee update']);
    foreach ($report['attendee_updates'] as $update) {
        if (!$update['ready']) {
            $put(['Prepared on', $update['closes_on'], $update['branch_name']]);
            continue;
        }
        $put([
            $update['branch_name'],
            'Calculated attendees',
            $update['calculated_attendees'] === null ? '' : $update['calculated_attendees'],
            'People who attended',
            $update['unique_attendees'],
            'Finalized services',
            $update['finalized_sessions'],
            'Average present',
            $update['average_present'] === null ? '' : format_decimal((float) $update['average_present']),
        ]);
    }
}
if ($scope['period'] === 'year' && $report['months']) {
    $put([]);
    $put(['Monthly calculated attendees']);
    $put(['Month', 'Branch', 'Calculated attendees', 'Present', 'Absent']);
    foreach ($report['months'] as $month) {
        foreach ($month['branches'] as $branch) {
            $value = empty($branch['month_ended'])
                ? 'At month end'
                : ($branch['calculated_attendees'] === null ? '' : $branch['calculated_attendees']);
            $put([$month['label'], $branch['branch_name'], $value, $branch['present'], $branch['absent']]);
        }
    }
}
$put([]);

$put(['Branch comparison']);
$put(['Branch', 'Present', 'Absent', 'Attendance percentage', 'Finalized services']);
foreach ($report['branches'] as $branch) {
    $put([$branch['branch_name'], $branch['present'], $branch['absent'], format_percent($branch['percent']), $branch['sessions']]);
}
$put([]);

$put(['Services']);
$put(['Date', 'Branch', 'Status', 'Present', 'Absent', 'Attendance percentage']);
foreach ($report['sessions'] as $session) {
    $put([
        $session['service_date'],
        $session['branch_name'],
        $session['status'] === 'finalized' ? 'Finalized' : 'Open',
        $session['present'],
        $session['absent'] === null ? '' : $session['absent'],
        format_percent($session['percent']),
    ]);
}
$put([]);

$put(['Member summary']);
$put(['Member', 'Branch', 'Present', 'Absent', 'Attendance percentage', 'Current consecutive absences']);
foreach ($report['members'] as $member) {
    $put([$member['full_name'], $member['branch_name'], $member['present'], $member['absent'], format_percent($member['percent']), $member['consecutive']]);
}
$put([]);

$put(['Attendance lines']);
$put(['Date', 'Branch', 'Member', 'Status', 'Time', 'Recorded by']);
foreach ($report['sessions'] as $session) {
    foreach ($session['present_names'] as $person) {
        $put([$session['service_date'], $session['branch_name'], $person['full_name'], 'Present', format_time($person['time_in'] ?? null), $person['recorded_by_name'] ?? '']);
    }
    if ($session['status'] === 'finalized') {
        foreach ($session['absent_names'] as $person) {
            $put([$session['service_date'], $session['branch_name'], $person['full_name'], 'Absent', '', 'Marked when finalized']);
        }
    }
}

fclose($out);
exit;
