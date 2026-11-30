<?php
if (session_status() === PHP_SESSION_NONE) session_start();

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'Admin') {
    http_response_code(403);
    echo '<div class="vd-empty-state">Reports are available to administrators only.</div>';
    exit;
}

require_once __DIR__ . '/../../../../config/conn.php';
require_once __DIR__ . '/../../../models/reportModel.php';
require_once __DIR__ . '/../../../helpers/siteBranding.php';

function reportEscape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$error = '';
try {
    $filters = ReportModel::normalizeFilters($_GET);
} catch (InvalidArgumentException $e) {
    $filters = ReportModel::defaultFilters();
    $error = $e->getMessage();
}

$db = new Database();
$conn = $db->connect();
if (!$conn) {
    echo '<div class="vd-empty-state">The report database is unavailable.</div>';
    exit;
}
$branding = vdLoadSiteBranding($conn);

$reportModel = new ReportModel($conn);
$clinics = $reportModel->getClinics();
$services = $reportModel->getServices();
$report = $reportModel->getReport($filters);
$rows = $report['table'];
$hasService = in_array($filters['report_type'], ['appointments', 'treatments'], true);
$hasStatus = $filters['report_type'] === 'appointments';

$clinicLabel = 'All clinics';
foreach ($clinics as $clinic) {
    if ((int) $clinic['clinic_id'] === (int) $filters['clinic_id']) {
        $clinicLabel = $clinic['clinic_name'];
        break;
    }
}

$reportTitle = $report['title'];
$periodLabel = date('M j, Y', strtotime($filters['date_from'])) . ' - ' . date('M j, Y', strtotime($filters['date_to']));

$summary = $report['metrics'];

$exportQuery = http_build_query(array_merge($filters, ['action' => 'export_csv']));
$serviceLabel = 'All services';
foreach ($services as $service) {
    if ((int) $service['service_id'] === (int) $filters['service_id']) {
        $serviceLabel = $service['service_name'];
        break;
    }
}
$generatedAt = date('M j, Y g:i A');
?>

<section class="vd-report-page" id="reportPage">
    <div class="vd-report-print-header">
        <div class="vd-report-print-heading">
            <?php if (vdSiteLogoFilename($branding) !== ''): ?>
                <?= vdRenderSiteBranding($branding, '../../../public/assets', 'report') ?>
            <?php endif; ?>
            <div><div class="vd-report-brand"><?= reportEscape(vdBrandFullName($branding)) ?></div><h1><?= reportEscape($reportTitle) ?></h1></div>
        </div>
        <div class="vd-report-print-details">
            <span>Period: <?= reportEscape($periodLabel) ?></span><span>Clinic: <?= reportEscape($clinicLabel) ?></span>
            <?php if ($hasStatus): ?>
                <span>Status: <?= reportEscape($filters['status'] ?: 'All statuses') ?></span>
            <?php endif; ?>
            <?php if ($hasService): ?>
                <span>Service: <?= reportEscape($serviceLabel) ?></span>
            <?php endif; ?>
            <span>Generated: <?= reportEscape($generatedAt) ?></span><span>Records: <?= count($rows) ?></span>
        </div>
    </div>

    <div class="vd-dash-card vd-report-controls">
        <div class="vd-dash-card-header">
            <div>
                <span class="vd-dash-card-title">Reports &amp; Export</span>
                <div class="vd-report-help">Report on appointments, settled collections, performed treatments, and clinic capacity.</div>
            </div>
            <div class="vd-report-actions">
                <a class="btn vd-btn-outline" href="<?= reportEscape(vdAppUrl('apps/controllers/reportController.php?' . $exportQuery)) ?>">
                    <i class="ti ti-file-spreadsheet me-1"></i> Export CSV
                </a>
                <button type="button" class="btn vd-btn-gold" id="printReportBtn">
                    <i class="ti ti-printer me-1"></i> Print / Save as PDF
                </button>
            </div>
        </div>

        <form class="vd-report-filter-grid" id="reportFilterForm">
            <div class="vd-filter-group">
                <label class="vd-label form-label" for="reportType">Report Type</label>
                <select class="form-select vd-input" id="reportType" name="report_type">
                    <?php foreach (ReportModel::TYPES as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $filters['report_type'] === $value ? 'selected' : '' ?>><?= reportEscape($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="vd-filter-group">
                <label class="vd-label form-label" for="reportPeriod">Period</label>
                <select class="form-select vd-input" id="reportPeriod" name="period">
                    <?php foreach (['day'=>'Daily', 'week'=>'Weekly', 'month'=>'Monthly', 'year'=>'Yearly', 'custom'=>'Custom range'] as $value=>$label): ?>
                        <option value="<?= $value ?>" <?= $filters['period'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="vd-filter-group">
                <label class="vd-label form-label" for="reportReferenceDate">Date within period</label>
                <input class="form-control vd-input" id="reportReferenceDate" name="reference_date" type="date" value="<?= reportEscape($filters['reference_date']) ?>" required>
            </div>
            <div class="vd-filter-group">
                <label class="vd-label form-label" for="reportDateFrom">From</label>
                <input class="form-control vd-input" id="reportDateFrom" type="date" name="date_from" value="<?= reportEscape($filters['date_from']) ?>" required>
            </div>
            <div class="vd-filter-group">
                <label class="vd-label form-label" for="reportDateTo">To</label>
                <input class="form-control vd-input" id="reportDateTo" type="date" name="date_to" value="<?= reportEscape($filters['date_to']) ?>" required>
            </div>
            <div class="vd-filter-group">
                <label class="vd-label form-label" for="reportClinic">Clinic</label>
                <select class="form-select vd-input" id="reportClinic" name="clinic_id">
                    <option value="">All clinics</option>
                    <?php foreach ($clinics as $clinic): ?>
                        <option value="<?= (int) $clinic['clinic_id'] ?>" <?= (int) $filters['clinic_id'] === (int) $clinic['clinic_id'] ? 'selected' : '' ?>>
                            <?= reportEscape($clinic['clinic_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="vd-filter-group vd-service-filter <?= !$hasService ? 'd-none' : '' ?>">
                <label class="vd-label form-label" for="reportService">Service</label>
                <select class="form-select vd-input" id="reportService" name="service_id" <?= !$hasService ? 'disabled' : '' ?>>
                    <option value="">All services</option>
                    <?php foreach ($services as $service): ?>
                        <option value="<?= (int) $service['service_id'] ?>" <?= (int) $filters['service_id'] === (int) $service['service_id'] ? 'selected' : '' ?>>
                            <?= reportEscape($service['service_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="vd-filter-group vd-status-filter <?= !$hasStatus ? 'd-none' : '' ?>">
                <label class="vd-label form-label" for="reportStatus">Status</label>
                <select class="form-select vd-input" id="reportStatus" name="status" <?= !$hasStatus ? 'disabled' : '' ?>>
                    <option value="">All statuses</option>
                    <?php foreach (ReportModel::STATUSES as $status): ?>
                        <option value="<?= $status ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>><?= $status ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="vd-report-filter-actions">
                <button type="submit" class="btn vd-btn-gold"><i class="ti ti-filter me-1"></i> Generate</button>
                <button type="button" class="btn vd-btn-outline vd-filter-reset" id="clearReportFilters">Reset</button>
            </div>
        </form>
        <?php if ($error): ?>
            <div class="vd-report-alert" role="alert"><?= reportEscape($error) ?></div>
        <?php endif; ?>
    </div>

    <p class="vd-report-definition"><?= reportEscape($report['definition']) ?></p>
    <div class="vd-report-meta">
        <div>
            <h2><?= reportEscape($reportTitle) ?></h2>
            <span><?= reportEscape($periodLabel) ?> &middot; <?= reportEscape($clinicLabel) ?></span>
        </div>
        <span>Generated <?= date('M j, Y g:i A') ?></span>
    </div>

    <div class="vd-stat-grid vd-report-summary">
        <?php foreach ($summary as $label => $value): ?>
            <div class="vd-stat-card"><div class="vd-stat-label"><?= reportEscape($label) ?></div><div class="vd-stat-value"><?= reportEscape($value) ?></div></div>
        <?php endforeach; ?>
    </div>

    <section class="vd-report-print-only vd-report-print-summary">
        <h2>Summary</h2>
        <table class="vd-report-totals">
            <thead><tr><th>Metric</th><th>Value</th></tr></thead>
            <tbody><?php foreach ($summary as $label => $value): ?><tr><th><?= reportEscape($label) ?></th><td><?= reportEscape($value) ?></td></tr><?php endforeach; ?></tbody>
        </table>
    </section>

    <div class="vd-dash-card vd-report-results">
        <div class="vd-dash-card-header">
            <span class="vd-dash-card-title">Report Preview</span>
            <span class="vd-topbar-date"><?= count($rows) ?> <?= count($rows) === 1 ? 'row' : 'rows' ?></span>
        </div>
        <div class="vd-dash-card-body">
            <?php if (empty($rows)): ?>
                <div class="vd-empty-state">No records match the selected filters.</div>
            <?php else: ?>
                <div class="vd-appt-table-wrap">
                    <table class="w-100 vd-report-table">
                        <thead><tr><?php foreach ($report['columns'] as $column): ?><th><?= reportEscape($column) ?></th><?php endforeach; ?></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr><?php foreach ($row as $cell): ?><td><?= reportEscape($cell) ?></td><?php endforeach; ?></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <nav class="vd-table-pagination vd-report-pagination" id="reportPagination" aria-label="Report table pagination">
                    <div class="vd-report-pagination-status">
                        <span class="vd-table-pagination-summary" id="reportPaginationSummary" aria-live="polite"></span>
                        <label class="vd-report-page-size" for="reportPageSize">
                            Rows per page
                            <select id="reportPageSize" aria-label="Rows per page">
                                <option value="10" selected>10</option>
                                <option value="25">25</option>
                                <option value="50">50</option>
                            </select>
                        </label>
                    </div>
                    <div class="vd-table-pagination-controls">
                        <button type="button" class="btn vd-table-page-btn" id="reportPreviousPage">
                            <i class="ti ti-chevron-left" aria-hidden="true"></i><span>Previous</span>
                        </button>
                        <span class="vd-table-page-label" id="reportPageLabel" aria-live="polite"></span>
                        <button type="button" class="btn vd-table-page-btn" id="reportNextPage">
                            <span>Next</span><i class="ti ti-chevron-right" aria-hidden="true"></i>
                        </button>
                    </div>
                </nav>
            <?php endif; ?>
        </div>
    </div>

    <div class="vd-report-print-footer">
        <span>Confidential: authorized clinic use only</span>
        <span>Generated by <?= reportEscape($_SESSION['display_name'] ?? $_SESSION['email'] ?? 'Administrator') ?> on <?= date('M j, Y g:i A') ?></span>
    </div>
</section>

<script>
(function () {
    const form = document.getElementById('reportFilterForm');
    const type = document.getElementById('reportType');
    const reportTable = document.querySelector('.vd-report-table');
    const reportPagination = document.getElementById('reportPagination');

    function updateFilterVisibility() {
        [['.vd-service-filter', !['appointments', 'treatments'].includes(type.value)],
            ['.vd-status-filter', type.value !== 'appointments']].forEach(([selector, hide]) => {
            const group = form.querySelector(selector);
            group.classList.toggle('d-none', hide);
            group.querySelectorAll('select, input').forEach(input => input.disabled = hide);
        });
    }

    type.addEventListener('change', updateFilterVisibility);
    updateFilterVisibility();
    window.ReportPeriods.init(form, 'report');

    if (reportTable && reportPagination) {
        const rows = Array.from(reportTable.querySelectorAll('tbody tr'));
        const tableWrap = reportTable.closest('.vd-appt-table-wrap');
        const pageSizeSelect = document.getElementById('reportPageSize');
        const summary = document.getElementById('reportPaginationSummary');
        const pageLabel = document.getElementById('reportPageLabel');
        const previous = document.getElementById('reportPreviousPage');
        const next = document.getElementById('reportNextPage');
        let currentPage = 1;

        function renderReportPage() {
            const pageSize = Number.parseInt(pageSizeSelect.value, 10);
            const totalRows = rows.length;
            const totalPages = Math.max(1, Math.ceil(totalRows / pageSize));
            currentPage = Math.min(currentPage, totalPages);

            const startIndex = (currentPage - 1) * pageSize;
            const endIndex = Math.min(startIndex + pageSize, totalRows);

            rows.forEach((row, index) => {
                row.classList.toggle('vd-report-row-hidden', index < startIndex || index >= endIndex);
            });

            summary.textContent = `Showing ${totalRows ? startIndex + 1 : 0}–${endIndex} of ${totalRows}`;
            pageLabel.textContent = `Page ${currentPage} of ${totalPages}`;
            previous.disabled = currentPage === 1;
            next.disabled = currentPage === totalPages;
        }

        previous.addEventListener('click', function () {
            if (currentPage === 1) return;
            currentPage--;
            renderReportPage();
            tableWrap?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });

        next.addEventListener('click', function () {
            const pageSize = Number.parseInt(pageSizeSelect.value, 10);
            const totalPages = Math.max(1, Math.ceil(rows.length / pageSize));
            if (currentPage === totalPages) return;
            currentPage++;
            renderReportPage();
            tableWrap?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });

        pageSizeSelect.addEventListener('change', function () {
            currentPage = 1;
            renderReportPage();
        });

        renderReportPage();
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        form.querySelector('[type="submit"]').disabled = true;
        form.querySelector('[type="submit"]').textContent = 'Generating...';
        const params = new URLSearchParams(new FormData(form));
        const target = document.getElementById('insightsPage')
            ? 'insights-content.php?tab=reports&' + params.toString()
            : 'reports-content.php?' + params.toString();
        loadpage(target);
    });

    document.getElementById('clearReportFilters').addEventListener('click', function () {
        loadpage(document.getElementById('insightsPage') ? 'insights-content.php?tab=reports' : 'reports-content.php');
    });

    document.getElementById('printReportBtn').addEventListener('click', function () {
        window.print();
    });
})();
</script>
