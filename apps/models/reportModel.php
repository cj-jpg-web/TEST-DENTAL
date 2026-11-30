<?php
require_once __DIR__ . '/../helpers/reportPeriod.php';
require_once __DIR__ . '/billingModel.php';

class ReportModel
{
    public const TYPES = ['appointments' => 'Appointment Summary', 'collections' => 'Collections & Settlement Summary',
        'treatments' => 'Treatment Summary', 'utilization' => 'Clinic Utilization'];
    public const STATUSES = ['Pending Review', 'Awaiting Deposit', 'Payment Under Review', 'Confirmed', 'Checked In',
        'In Progress', 'Completed', 'Cancelled', 'No-show', 'Rejected', 'Treatment Postponed'];
    private $conn;

    public function __construct($conn)
    {
        $this->conn = $conn;
    }

    public static function defaultFilters()
    {
        return [
            'report_type' => 'appointments',
            'period' => 'month',
            'reference_date' => date('Y-m-d'),
            'date_from'   => date('Y-m-01'),
            'date_to'     => date('Y-m-t'),
            'clinic_id'   => null,
            'service_id'  => null,
            'status'      => '',
        ];
    }

    public static function normalizeFilters($input)
    {
        $filters = self::defaultFilters();
        $types = array_keys(self::TYPES);
        $statuses = self::STATUSES;

        $type = $input['report_type'] ?? $filters['report_type'];
        $filters['report_type'] = in_array($type, $types, true) ? $type : 'appointments';

        $filters = array_replace($filters, ReportPeriod::normalize($input));

        foreach (['clinic_id', 'service_id'] as $field) {
            $value = filter_var($input[$field] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $filters[$field] = $value ?: null;
        }

        $status = trim($input['status'] ?? '');
        $filters['status'] = in_array($status, $statuses, true) ? $status : '';

        if (in_array($filters['report_type'], ['utilization', 'collections'], true)) {
            $filters['service_id'] = null;
        }
        if ($filters['report_type'] !== 'appointments') {
            $filters['status'] = '';
        }

        return $filters;
    }

    public function getClinics()
    {
        $stmt = $this->conn->query('SELECT clinic_id, clinic_name FROM clinics ORDER BY clinic_name');
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getServices()
    {
        $stmt = $this->conn->query(
            'SELECT service_id, service_name FROM services ORDER BY display_order, service_name'
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getAppointmentReport($filters)
    {
        $conditions = ['a.date BETWEEN :date_from AND :date_to'];
        $params = [
            ':date_from' => $filters['date_from'],
            ':date_to'   => $filters['date_to'],
        ];

        if ($filters['clinic_id']) {
            $conditions[] = 'a.clinic_id = :clinic_id';
            $params[':clinic_id'] = $filters['clinic_id'];
        }
        if ($filters['status'] !== '') {
            $conditions[] = 'a.status = :status';
            $params[':status'] = $filters['status'];
        }
        if ($filters['service_id']) {
            $conditions[] = 'EXISTS (
                SELECT 1 FROM appointment_services service_filter
                WHERE service_filter.appointment_id = a.appointment_id
                  AND service_filter.service_id = :service_id
            )';
            $params[':service_id'] = $filters['service_id'];
        }

        $sql = "
            SELECT
                a.appointment_id,
                a.patient_name,
                COALESCE(a.clinic_name, 'Unassigned') AS clinic_name,
                COALESCE(a.service_name, 'No service') AS service_name,
                a.date,
                a.start_time,
                a.end_time,
                a.status
            FROM vw_appointment_overview a
            WHERE " . implode(' AND ', $conditions) . "
            ORDER BY a.date DESC, a.appointment_id DESC
        ";

        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getCollectionsReport(array $filters): array
    {
        $clinic = $filters['clinic_id'] ? ' AND a.clinic_id = :clinic_id' : '';
        $params = [':from' => $filters['date_from'], ':to' => $filters['date_to']];
        if ($filters['clinic_id']) $params[':clinic_id'] = $filters['clinic_id'];
        $stmt = $this->conn->prepare("SELECT a.appointment_id, a.patient_name, a.clinic_name,
                COALESCE(payment.paid_at, payment.billing_recorded_at) AS event_at,
                payment.actual_service_amount AS charge, GREATEST(COALESCE(payment.deposit_applied, 0), 0) AS deposit,
                LEAST(GREATEST(COALESCE(payment.cash_received, 0), 0), GREATEST(COALESCE(payment.remaining_balance, 0), 0)) AS balance
            FROM vw_appointment_overview a
            JOIN vw_appointment_payment_summary payment ON payment.appointment_id = a.appointment_id
            WHERE payment.billing_id IS NOT NULL AND payment.payment_status = 'Paid'
                AND DATE(COALESCE(payment.paid_at, payment.billing_recorded_at)) BETWEEN :from AND :to {$clinic}");
        $stmt->execute($params);
        $rows = array_map(static function ($row) {
            $row['event'] = 'Settlement';
            $row['refund'] = 0;
            $row['net'] = (float) $row['deposit'] + (float) $row['balance'];
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        $stmt = $this->conn->prepare("SELECT a.appointment_id, a.patient_name, a.clinic_name,
                deposit.refunded_at AS event_at, GREATEST(COALESCE(deposit.amount, 0), 0) AS refund
            FROM appointment_deposits deposit JOIN vw_appointment_overview a ON a.appointment_id = deposit.appointment_id
            WHERE deposit.status = 'Refunded' AND DATE(deposit.refunded_at) BETWEEN :from AND :to {$clinic}");
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = $row + ['event' => 'Refund', 'charge' => 0, 'deposit' => 0, 'balance' => 0, 'net' => -(float) $row['refund']];
        }
        usort($rows, static fn($a, $b) => strcmp($b['event_at'], $a['event_at']) ?: ($b['appointment_id'] <=> $a['appointment_id']));
        return $rows;
    }

    public function getTreatmentReport(array $filters): array
    {
        [$where, $params] = $this->treatmentWhere($filters);
        $stmt = $this->conn->prepare("SELECT item.service_name_snapshot AS treatment, item.billing_unit AS unit,
                COUNT(DISTINCT a.appointment_id) AS visits, SUM(item.quantity) AS quantity,
                SUM(item.line_total) AS treatment_value, SUM(item.unit_price IS NULL) AS missing_prices
            FROM appointment_billing_items item
            JOIN appointment_billings billing ON billing.billing_id = item.billing_id
            JOIN appointments a ON a.appointment_id = billing.appointment_id
            WHERE {$where}
            GROUP BY item.service_name_snapshot, item.billing_unit ORDER BY visits DESC, treatment");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function treatmentWhere(array $filters): array
    {
        $where = "a.status = 'Completed' AND billing.payment_status = 'Paid'
            AND DATE(COALESCE(a.completed_at, billing.paid_at, billing.recorded_at)) BETWEEN :from AND :to";
        $params = [':from' => $filters['date_from'], ':to' => $filters['date_to']];
        if ($filters['clinic_id']) { $where .= ' AND a.clinic_id = :clinic'; $params[':clinic'] = $filters['clinic_id']; }
        if ($filters['service_id']) { $where .= ' AND item.service_id = :service'; $params[':service'] = $filters['service_id']; }
        return [$where, $params];
    }

    public function getReport(array $filters, bool $csv = false): array
    {
        $type = $filters['report_type'];
        $money = static fn($value) => $csv ? number_format((float) $value, 2, '.', '') : 'PHP ' . number_format((float) $value, 2);
        if ($type === 'collections') {
            $rows = $this->getCollectionsReport($filters);
            $totals = (new BillingModel($this->conn))->getCollectionTotals($filters);
            $metrics = ['Settled visits' => $totals['settled_visits'], 'Treatment charges' => $money(array_sum(array_column($rows, 'charge'))),
                'Deposits applied' => $money($totals['deposits']), 'Balance collected' => $money($totals['balances']),
                'Refunds' => $money($totals['refunds']), 'Net collections' => $money($totals['net_collected'])];
            $columns = ['Date / Event', 'Patient / Appt. no.', 'Clinic', 'Treatment charge', 'Deposit applied', 'Balance collected', 'Refund', 'Net collections'];
            $table = array_map(static fn($r) => [date('M j, Y', strtotime($r['event_at'])) . ' / ' . $r['event'],
                $r['patient_name'] . ' / #' . $r['appointment_id'], $r['clinic_name'], $money($r['charge']), $money($r['deposit']),
                $money($r['balance']), $money($r['refund']), $money($r['net'])], $rows);
            $definition = 'Settlements use the paid/recorded date; refunds use the refund date. Net collections = deposits applied + balances collected - refunds. Deposits are counted at settlement, not their original receipt date. Transfers and cash returned as change are not new collections.';
        } elseif ($type === 'treatments') {
            $rows = $this->getTreatmentReport($filters);
            [$where, $params] = $this->treatmentWhere($filters);
            $stmt = $this->conn->prepare("SELECT COUNT(DISTINCT a.appointment_id) FROM appointment_billing_items item
                JOIN appointment_billings billing ON billing.billing_id = item.billing_id
                JOIN appointments a ON a.appointment_id = billing.appointment_id WHERE {$where}");
            $stmt->execute($params);
            $missing = array_sum(array_column($rows, 'missing_prices'));
            $metrics = ['Completed visits' => (int) $stmt->fetchColumn(), 'Procedure / unit groups' => count($rows),
                'Treatment value' => $missing ? 'Unavailable: legacy prices missing' : $money(array_sum(array_column($rows, 'treatment_value')))];
            $columns = ['Performed treatment', 'Billing unit', 'Completed visits', 'Quantity', 'Treatment value'];
            $table = array_map(static fn($r) => [$r['treatment'], $r['unit'] === 'tooth' ? 'Tooth' : 'Service', $r['visits'],
                rtrim(rtrim(number_format((float) $r['quantity'], 2, '.', ''), '0'), '.'),
                $r['missing_prices'] ? 'Unavailable: legacy prices missing' : $money($r['treatment_value'])], $rows);
            $definition = 'Actual finalized billing items from paid, completed visits, by completion date (settlement date if completion date is missing). Each visit counts once per procedure/unit group; quantities retain their billing unit. Multi-procedure visits appear in more than one group.';
        } elseif ($type === 'utilization') {
            $rows = $this->getClinicUtilizationReport($filters);
            $capacity = array_sum(array_column($rows, 'capacity'));
            $booked = array_sum(array_column($rows, 'booked'));
            $metrics = ['Schedule windows' => array_sum(array_column($rows, 'scheduled_days')), 'Capacity' => $capacity,
                'Booked' => $booked, 'Open slots' => array_sum(array_column($rows, 'available_slots')),
                'Utilization' => ($capacity ? round($booked * 100 / $capacity, 1) : 0) . '%'];
            $columns = ['Clinic', 'Schedule windows', 'Capacity', 'Booked', 'Open slots', 'Completed', 'Cancelled', 'Rejected', 'Utilization'];
            $table = array_map(static fn($r) => [$r['clinic_name'], $r['scheduled_days'], $r['capacity'], $r['booked'], $r['available_slots'],
                $r['completed'], $r['cancelled'], $r['rejected'], $r['utilization_rate'] . '%'], $rows);
            $definition = 'Configured schedule capacity and current active bookings by scheduled date. Schedule windows are counted, not distinct calendar days.';
        } else {
            $rows = $this->getAppointmentReport($filters);
            $counts = array_count_values(array_column($rows, 'status'));
            $metrics = ['Appointments' => count($rows), 'Completed' => $counts['Completed'] ?? 0,
                'Pending review' => $counts['Pending Review'] ?? 0, 'Cancelled' => $counts['Cancelled'] ?? 0,
                'Rejected' => $counts['Rejected'] ?? 0, 'No-shows' => $counts['No-show'] ?? 0, 'Postponed' => $counts['Treatment Postponed'] ?? 0];
            $columns = ['Appt. no.', 'Schedule', 'Patient', 'Service', 'Clinic', 'Status'];
            $table = array_map(static fn($r) => [$r['appointment_id'], date('M j, Y', strtotime($r['date'])) . ' ' .
                ($r['start_time'] ? date('g:i A', strtotime($r['start_time'])) : '') . ' - ' .
                ($r['end_time'] ? date('g:i A', strtotime($r['end_time'])) : ''), $r['patient_name'], $r['service_name'], $r['clinic_name'], $r['status']], $rows);
            $definition = 'Counts use scheduled appointment dates and current statuses. Cancellations, rejections, and treatment postponements are reported separately.';
        }
        return ['title' => self::TYPES[$type], 'columns' => $columns, 'table' => $table, 'metrics' => $metrics, 'definition' => $definition];
    }

    public function getClinicUtilizationReport($filters)
    {
        $params = [
            ':date_from' => $filters['date_from'],
            ':date_to'   => $filters['date_to'],
        ];
        $clinicCondition = '';
        if ($filters['clinic_id']) {
            $clinicCondition = 'WHERE c.clinic_id = :clinic_id';
            $params[':clinic_id'] = $filters['clinic_id'];
        }

        $sql = "
            SELECT
                c.clinic_id,
                c.clinic_name,
                COUNT(schedule_totals.schedule_id) AS scheduled_days,
                COALESCE(SUM(schedule_totals.capacity), 0) AS capacity,
                COALESCE(SUM(schedule_totals.booked), 0) AS booked,
                COALESCE(SUM(schedule_totals.completed), 0) AS completed,
                COALESCE(SUM(outcomes.cancelled), 0) AS cancelled,
                COALESCE(SUM(outcomes.rejected), 0) AS rejected,
                GREATEST(
                    COALESCE(SUM(schedule_totals.capacity), 0) - COALESCE(SUM(schedule_totals.booked), 0),
                    0
                ) AS available_slots,
                CASE
                    WHEN COALESCE(SUM(schedule_totals.capacity), 0) = 0 THEN 0
                    ELSE ROUND(
                        COALESCE(SUM(schedule_totals.booked), 0) * 100 /
                        SUM(schedule_totals.capacity), 1
                    )
                END AS utilization_rate
            FROM clinics c
            LEFT JOIN vw_schedule_utilization schedule_totals
                ON schedule_totals.clinic_id = c.clinic_id
                AND schedule_totals.sched_date BETWEEN :date_from AND :date_to
            LEFT JOIN (
                SELECT schedule_id, SUM(status = 'Cancelled') AS cancelled, SUM(status = 'Rejected') AS rejected
                FROM appointments GROUP BY schedule_id
            ) outcomes ON outcomes.schedule_id = schedule_totals.schedule_id
            {$clinicCondition}
            GROUP BY c.clinic_id, c.clinic_name
            ORDER BY utilization_rate DESC, c.clinic_name
        ";

        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
