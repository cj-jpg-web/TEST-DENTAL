<?php
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../../config/conn.php';
require_once __DIR__ . '/../models/reportModel.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'Admin') {
    http_response_code(403);
    exit('Forbidden.');
}

if (($_GET['action'] ?? '') !== 'export_csv') {
    http_response_code(404);
    exit('Unknown report action.');
}

try {
    $filters = ReportModel::normalizeFilters($_GET);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    exit($e->getMessage());
}

$db = new Database();
$conn = $db->connect();
if (!$conn) {
    http_response_code(500);
    exit('The report database is unavailable.');
}

$model = new ReportModel($conn);
$report = $model->getReport($filters, true);
$rows = $report['table'];

$filename = $filters['report_type']
    . '-' . $filters['date_from'] . '-to-' . $filters['date_to'] . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

$output = fopen('php://output', 'w');
fwrite($output, "\xEF\xBB\xBF");

function safeCsvCell($value)
{
    $value = (string) $value;
    if ($value !== '' && !preg_match('/^-?\d+(?:\.\d+)?$/D', $value) && preg_match('/^[=+\-@\t\r]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

function writeCsvRow($output, $values)
{
    fputcsv($output, array_map('safeCsvCell', $values));
}

writeCsvRow($output, ['Report', $report['title']]);
writeCsvRow($output, ['Date range', $filters['date_from'] . ' to ' . $filters['date_to']]);
writeCsvRow($output, ['Generated', date('Y-m-d H:i:s')]);
if (in_array($filters['report_type'], ['collections', 'treatments'], true)) writeCsvRow($output, ['Currency', 'PHP']);
writeCsvRow($output, ['Definition', $report['definition']]);
writeCsvRow($output, ['Clinic ID', $filters['clinic_id'] ?: 'All clinics']);
if ($filters['service_id']) writeCsvRow($output, ['Service ID', $filters['service_id']]);
if ($filters['status']) writeCsvRow($output, ['Status', $filters['status']]);
writeCsvRow($output, []);

writeCsvRow($output, $report['columns']);
foreach ($rows as $row) writeCsvRow($output, $row);
writeCsvRow($output, []);
writeCsvRow($output, ['Summary metric', 'Value']);
foreach ($report['metrics'] as $label => $value) writeCsvRow($output, [$label, $value]);

fclose($output);
exit;
