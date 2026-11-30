<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'Dental Assistant') {
    echo '<div class="vd-empty-state">Unauthorized.</div>';
    exit;
}

require_once __DIR__ . '/../../../../config/conn.php';
require_once __DIR__ . '/../../../models/depositModel.php';

$db = new Database();
$depositModel = new DepositModel($db->connect());
$depositModel->expireUnpaidAppointments();
$records = $depositModel->getAllRecords();
$depositStatuses = array_values(array_unique(array_filter(array_column($records, 'deposit_status'))));
sort($depositStatuses);
?>

<div class="d-flex flex-column gap-4">
    <div class="vd-dash-card">
        <div class="vd-dash-card-header">
            <div>
                <span class="vd-dash-card-title">Payment history</span>
                <p class="text-muted small mb-0 mt-1">Read-only appointment deposits; review and approval actions remain in Appointments.</p>
            </div>
            <span class="vd-topbar-date" id="depositRecordCount"><?= count($records) ?> record<?= count($records) === 1 ? '' : 's' ?></span>
        </div>
        <div class="vd-filter-bar">
            <div class="vd-filter-group">
                <label class="vd-label form-label" for="depositStatusFilter">Deposit status</label>
                <select id="depositStatusFilter" class="form-select vd-input vd-filter-select" data-live-region="deposit-statuses">
                    <option value="">All statuses</option>
                    <?php foreach ($depositStatuses as $status): ?>
                        <option value="<?= htmlspecialchars($status) ?>"><?= htmlspecialchars($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="vd-filter-group">
                <label class="vd-label form-label" for="depositDateFrom">Appointment from</label>
                <input type="date" id="depositDateFrom" class="form-control vd-input vd-filter-select">
            </div>
            <div class="vd-filter-group">
                <label class="vd-label form-label" for="depositDateTo">Appointment to</label>
                <input type="date" id="depositDateTo" class="form-control vd-input vd-filter-select">
            </div>
            <div class="vd-filter-group vd-filter-clear">
                <button type="button" class="btn vd-btn-outline" id="clearDepositFilters">Clear</button>
            </div>
        </div>
        <div class="vd-dash-card-body vd-flush-table-body" data-live-region="deposit-records">
        <?php if (!$records): ?>
            <div class="vd-empty-state">No deposit records found.</div>
        <?php else: ?>
            <div class="vd-appt-table-wrap">
                <table class="vd-appt-table vd-deposit-records-table w-100" id="depositRecordsTable">
                    <thead><tr><th>Patient</th><th>Appointment</th><th>Deposit</th><th>Status</th><th>Reviewed</th><th>Receipt</th></tr></thead>
                    <tbody>
                    <?php foreach ($records as $record): ?>
                        <tr data-live-key="deposit-<?= (int)$record['deposit_id'] ?>" data-status="<?= htmlspecialchars($record['deposit_status']) ?>" data-date="<?= htmlspecialchars($record['date']) ?>">
                            <td>
                                <div class="vd-appt-name"><?= htmlspecialchars($record['lastname'] . ', ' . $record['firstname']) ?></div>
                                <div class="vd-appt-meta"><?= htmlspecialchars($record['email']) ?></div>
                            </td>
                            <td>
                                <div class="vd-appt-name">#<?= (int)$record['appointment_id'] ?> · <?= date('M d, Y', strtotime($record['date'])) ?></div>
                                <div class="vd-appt-meta"><?= htmlspecialchars($record['clinic_name']) ?> · <?= htmlspecialchars($record['service_name'] ?: 'No service') ?></div>
                                <?php if (!empty($record['appointment_code'])): ?><div class="vd-appt-meta">Code: <?= htmlspecialchars($record['appointment_code']) ?></div><?php endif; ?>
                            </td>
                            <td>
                                <div class="vd-appt-name">₱<?= number_format((float)$record['amount'], 2) ?></div>
                                <?php if ($record['receipt_amount'] !== null): ?>
                                    <div class="vd-appt-meta">Receipt: ₱<?= number_format((float)$record['receipt_amount'], 2) ?></div>
                                <?php endif; ?>
                                <div class="vd-appt-meta">Ref: <?= htmlspecialchars($record['gcash_reference'] ?: 'Not submitted') ?></div>
                                <?php if ($record['gcash_transaction_at']): ?>
                                    <div class="vd-appt-meta">Paid <?= date('M d, Y g:i A', strtotime($record['gcash_transaction_at'])) ?></div>
                                <?php endif; ?>
                                <div class="vd-appt-meta"><?= $record['submitted_at'] ? date('M d, Y g:i A', strtotime($record['submitted_at'])) : 'No submission' ?></div>
                            </td>
                            <td>
                                <span class="<?= htmlspecialchars('vd-status vd-status-' . strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $record['deposit_status']))) ?>"><?= htmlspecialchars($record['deposit_status']) ?></span>
                                <div class="vd-appt-meta mt-1">Appointment: <?= htmlspecialchars($record['appointment_status']) ?></div>
                                <?php if (!empty($record['rejection_reason'])): ?><div class="vd-appt-meta mt-1"><?= htmlspecialchars($record['rejection_reason']) ?></div><?php endif; ?>
                            </td>
                            <td>
                                <?php if ($record['verified_at']): ?>
                                    <div class="vd-appt-name"><?= htmlspecialchars($record['verified_by'] ?: 'Staff') ?></div>
                                    <div class="vd-appt-meta"><?= date('M d, Y g:i A', strtotime($record['verified_at'])) ?></div>
                                <?php else: ?><span class="vd-appt-meta">Not reviewed</span><?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($record['has_receipt'])): ?>
                                    <button type="button" class="btn vd-btn-outline btn-sm" data-view-receipt
                                        data-receipt-url="<?= htmlspecialchars(vdAppUrl('apps/controllers/depositController.php?action=receipt&deposit_id=' . (int) $record['deposit_id']), ENT_QUOTES, 'UTF-8') ?>"
                                        data-receipt-label="Receipt for appointment #<?= (int)$record['appointment_id'] ?>">View Receipt</button>
                                <?php else: ?><span class="vd-appt-meta">No receipt</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal fade" id="receiptPreviewModal" tabindex="-1" aria-labelledby="receiptPreviewTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered vd-receipt-preview-dialog">
        <div class="modal-content vd-modal-content vd-receipt-preview-modal">
            <div class="modal-header"><div><div class="vd-action-modal-kicker">Payment proof</div><h5 class="modal-title vd-modal-title mb-0" id="receiptPreviewTitle">Receipt Preview</h5></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body p-0"><div class="vd-receipt-preview-loading" id="receiptPreviewLoading"><span class="vd-spinner" aria-hidden="true"></span><span>Loading receipt...</span></div><img id="receiptPreviewImage" class="vd-receipt-preview-image" alt="Submitted GCash receipt"></div>
            <div class="modal-footer"><button type="button" class="btn vd-btn-outline" data-bs-dismiss="modal">Close Preview</button></div>
        </div>
    </div>
</div>

<script>
(function () {
    const root = document.getElementById('depositStatusFilter').closest('.vd-dash-card');
    const status = document.getElementById('depositStatusFilter');
    const from = document.getElementById('depositDateFrom');
    const to = document.getElementById('depositDateTo');
    const count = document.getElementById('depositRecordCount');
    const applyFilters = () => {
        const table = root.querySelector('#depositRecordsTable');
        if (!table) { count.textContent = '0 records'; return; }
        let visible = 0;
        table.querySelectorAll('tbody tr').forEach(row => {
            const show = (!status.value || row.dataset.status === status.value)
                && (!from.value || row.dataset.date >= from.value)
                && (!to.value || row.dataset.date <= to.value);
            row.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        count.textContent = `${visible} record${visible === 1 ? '' : 's'}`;
        table.dispatchEvent(new CustomEvent('ventura:table-updated'));
    };
    [status, from, to].forEach(control => control?.addEventListener('change', applyFilters));
    root.addEventListener('ventura:live-updated', applyFilters);
    document.getElementById('clearDepositFilters')?.addEventListener('click', () => { status.value = ''; from.value = ''; to.value = ''; applyFilters(); });

    const modalElement = document.getElementById('receiptPreviewModal');
    const modal = modalElement ? bootstrap.Modal.getOrCreateInstance(modalElement) : null;
    const image = document.getElementById('receiptPreviewImage');
    const loading = document.getElementById('receiptPreviewLoading');
    root.addEventListener('click', event => {
        const button = event.target.closest('[data-view-receipt]');
        if (!button || !root.contains(button)) return;
        document.getElementById('receiptPreviewTitle').textContent = button.dataset.receiptLabel || 'Receipt Preview';
        loading.classList.remove('d-none'); image.classList.remove('is-ready'); image.src = button.dataset.receiptUrl; modal.show();
    });
    image?.addEventListener('load', () => { loading.classList.add('d-none'); image.classList.add('is-ready'); });
    image?.addEventListener('error', () => { loading.querySelector('span:last-child').textContent = 'Receipt preview unavailable.'; });
    modalElement?.addEventListener('hidden.bs.modal', () => {
        image.removeAttribute('src');
        image.classList.remove('is-ready');
        loading.querySelector('span:last-child').textContent = 'Loading receipt...';
        loading.classList.remove('d-none');
    });
})();
</script>
