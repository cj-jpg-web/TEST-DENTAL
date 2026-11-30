<?php

require_once __DIR__ . '/auditLogModel.php';
require_once __DIR__ . '/depositModel.php';
require_once __DIR__ . '/emailNotificationModel.php';
require_once __DIR__ . '/../helpers/paymentSettings.php';
require_once __DIR__ . '/../helpers/bookingPolicy.php';
require_once __DIR__ . '/../helpers/cancellationPolicy.php';

class Appointment
{
    private const SAME_DAY_BLOCKING_STATUSES = "'Pending Review', 'Awaiting Deposit', 'Payment Under Review',
        'Confirmed', 'Checked In', 'In Progress', 'Completed', 'Pending', 'Awaiting Payment'";

    private $conn;
    private $auditLog;
    private $emailNotifications;
    private $maxServicesPerVisit;

    public function __construct($conn)
    {
        $this->conn = $conn;
        $this->auditLog = new AuditLog($conn);
        $this->emailNotifications = new EmailNotificationModel($conn);
        $appointmentRules = require __DIR__ . '/../../config/appointment.php';
        $this->maxServicesPerVisit = max(1, (int) ($appointmentRules['max_services_per_visit'] ?? 5));
    }

    public function getBookedDatesForPatient(int $patientId, string $fromDate): array
    {
        $stmt = $this->conn->prepare('SELECT DISTINCT date FROM appointments
            WHERE patient_id = :patient_id AND date >= :from_date
            AND status IN (' . self::SAME_DAY_BLOCKING_STATUSES . ')');
        $stmt->execute([':patient_id' => $patientId, ':from_date' => $fromDate]);
        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    // ===== BOOKING =====
    public function bookAppointment($patient_id, $clinic_id, $service_ids, $date, $schedule_id, $performedByUserId = null)
    {
        // Normalize and validate service IDs: cast to ints, remove falsy values,
        // deduplicate and reindex the array. If no services remain, abort.
        $service_ids = array_values(array_unique(array_filter(array_map('intval', (array) $service_ids))));
        if (empty($service_ids)) {
            return ['success' => false, 'message' => 'Please select at least one service.'];
        }
        if (count($service_ids) > $this->maxServicesPerVisit) {
            return [
                'success' => false,
                'message' => "You can select up to {$this->maxServicesPerVisit} services per visit.",
            ];
        }

        try {
            $this->conn->beginTransaction();

            // -----------------------------------------------------------------
            // Block bookings for this patient to serialize concurrent requests.
            // This uses SELECT ... FOR UPDATE to obtain a row lock on the
            // patient record. It prevents two simultaneous booking requests
            // from both passing the "one appointment per day" check.
            // -----------------------------------------------------------------
            $patientStmt = $this->conn->prepare("
                SELECT patient_id
                FROM patients
                WHERE patient_id = :patient_id
                FOR UPDATE
            ");
            $patientStmt->execute([':patient_id' => $patient_id]);
            if (!$patientStmt->fetchColumn()) {
                // If the patient doesn't exist, rollback and return an error.
                $this->conn->rollBack();
                return ['success' => false, 'message' => 'Patient profile not found.'];
            }

            // -----------------------------------------------------------------
            // Lock the schedule row to prevent two requests consuming the same
            // final slot simultaneously. Then validate the schedule belongs to
            // the requested clinic, matches the requested date, and is not in
            // the past.
            // -----------------------------------------------------------------
            $scheduleStmt = $this->conn->prepare("
                SELECT schedule_id, clinic_id, sched_date, start_time, end_time, max_appointments
                FROM schedules
                WHERE schedule_id = :schedule_id
                FOR UPDATE
            ");
            $scheduleStmt->execute([':schedule_id' => $schedule_id]);
            $schedule = $scheduleStmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$schedule
                || (int) $schedule['clinic_id'] !== (int) $clinic_id
                || $schedule['sched_date'] !== $date
                || $schedule['sched_date'] < date('Y-m-d')
            ) {
                // Invalid schedule (mismatch or past date) — rollback and abort.
                $this->conn->rollBack();
                return false;
            }

            $leadDays = BookingPolicy::minimumLeadDays($this->conn);
            $bookingPolicy = BookingPolicy::assessDate($schedule['sched_date'], $leadDays);
            if (!$bookingPolicy['eligible']) {
                $this->conn->rollBack();
                return [
                    'success' => false,
                    'message' => $bookingPolicy['message'],
                ];
            }

            // -----------------------------------------------------------------
            // Prevent the patient from having more than one active appointment
            // on the same date. The status filter covers all states that should
            // be considered a "conflicting" appointment.
            // -----------------------------------------------------------------
            $sameDayAppointment = $this->conn->prepare("
                SELECT appointment_id
                FROM appointments
                WHERE patient_id = :patient_id
                    AND date = :appointment_date
                    AND status IN (" . self::SAME_DAY_BLOCKING_STATUSES . ")
                LIMIT 1
            ");
            $sameDayAppointment->execute([
                ':patient_id' => $patient_id,
                ':appointment_date' => $date,
            ]);
            if ($sameDayAppointment->fetchColumn()) {
                // Found an existing appointment on the same date — rollback and
                // notify the caller so they can pick another date/schedule.
                $this->conn->rollBack();
                return [
                    'success' => false,
                    'message' => 'You already have an appointment on this date. Please choose a different schedule.',
                ];
            }

            // -----------------------------------------------------------------
            // Enforce schedule capacity: count active appointments for this
            // schedule and compare with max_appointments. If full, abort.
            // -----------------------------------------------------------------
            $capacityStmt = $this->conn->prepare("
                SELECT COUNT(*)
                FROM appointments
                WHERE schedule_id = :schedule_id
                    AND status IN ('Pending Review', 'Awaiting Deposit', 'Payment Under Review', 'Confirmed', 'Checked In', 'In Progress', 'Completed')
            ");
            $capacityStmt->execute([':schedule_id' => $schedule_id]);
            $holdStmt = $this->conn->prepare("SELECT COUNT(*) FROM appointment_reschedule_requests
                WHERE target_schedule_id = :schedule_id AND status = 'Pending' AND expires_at > NOW()");
            $holdStmt->execute([':schedule_id' => $schedule_id]);
            if ((int) $capacityStmt->fetchColumn() + (int) $holdStmt->fetchColumn() >= (int) $schedule['max_appointments']) {
                $this->conn->rollBack();
                return [
                    'success' => false,
                    'code' => 'schedule_full',
                    'message' => 'That schedule was just filled by another patient. Please choose another available schedule.',
                ];
            }

            // -----------------------------------------------------------------
            // Create the appointment record with initial status 'Pending Review'.
            // deposit_required is set to 1 by default here and payment_deadline
            // left NULL until a deposit workflow is triggered.
            // -----------------------------------------------------------------
            $stmt = $this->conn->prepare("
                INSERT INTO appointments
                (
                    patient_id,
                    clinic_id,
                    date,
                    schedule_id,
                    status,
                    deposit_required,
                    payment_deadline_at
                )
                VALUES
                (
                    :patient_id,
                    :clinic_id,
                    :date,
                    :schedule_id,
                    'Pending Review',
                    1,
                    NULL
                )
            ");
            $inserted = $stmt->execute([
                ':patient_id' => $patient_id,
                ':clinic_id' => $clinic_id,
                ':date' => $date,
                ':schedule_id' => $schedule_id,
            ]);

            if (!$inserted) {
                // Failed to insert appointment — rollback and return false.
                $this->conn->rollBack();
                return false;
            }

            // Attach each requested service to the newly created appointment.
            $appointment_id = (int) $this->conn->lastInsertId();
            $link = $this->conn->prepare("
                INSERT INTO appointment_services
                    (appointment_id, service_id, quantity, unit_price_snapshot, billing_unit_snapshot)
                SELECT :appointment_id, service_id, 1, default_price, billing_unit
                FROM services
                WHERE service_id = :service_id
            ");
            foreach ($service_ids as $service_id) {
                $link->execute([
                    ':appointment_id' => $appointment_id,
                    ':service_id' => $service_id,
                ]);
            }

            // Record an audit entry describing the submitted appointment.
            // If a staff user triggered the booking, include their actor info,
            // otherwise attribute it to the patient.
            $actor = $performedByUserId ? $this->auditLog->getUserActor($performedByUserId) : null;
            $this->auditLog->record(
                'appointment',
                $appointment_id,
                'appointment_requested',
                "Submitted appointment request #{$appointment_id} for staff review.",
                null,
                ['status' => 'Pending Review'],
                $actor ?: ['user_id' => null, 'name' => 'Patient', 'role' => 'Patient', 'source' => 'User']
            );

            // Commit the transaction and return success + created appointment id.
            $this->conn->commit();
            return [
                'success' => true,
                'appointment_id' => $appointment_id,
                'status' => 'Pending Review',
                'message' => 'Appointment request submitted for clinic review.',
            ];
        } catch (Throwable $e) {
            // Ensure the transaction is rolled back on any error and log it.
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            error_log("bookAppointment error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Booking failed. Please try again.'];
        }
    }

    // ===== PATIENT FUNCTIONS =====

    // Patient: view upcoming appointments
    public function getPatientUpcomingAppointments($patient_id)
    {
        try {
            // Keep cancelled bookings out of the patient's upcoming list.
            $stmt = $this->conn->prepare("
                SELECT a.*, EXISTS(SELECT 1 FROM appointment_checkins ac WHERE ac.appointment_id=a.appointment_id) AS has_checkin
                FROM vw_appointment_overview a
                WHERE a.patient_id = :patient_id
                AND a.date >= CURDATE()
                AND a.status NOT IN ('Completed', 'Cancelled', 'No-show', 'Rejected', 'Treatment Postponed')

                ORDER BY a.date ASC
            ");
            $stmt->execute([':patient_id' => $patient_id]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("getPatientUpcomingAppointments error: " . $e->getMessage());
            return [];
        }
    }

    // Patient: view past appointments
    public function getPatientPastAppointments($patient_id)
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT a.*,
                    (SELECT original.postponement_reason FROM appointments original WHERE original.appointment_id = a.appointment_id) AS postponement_reason,
                    payment.billing_id,
                    payment.actual_service_amount,
                    payment.deposit_applied,
                    payment.remaining_balance,
                    payment.cash_received,
                    payment.payment_status,
                    payment.billing_recorded_at,
                    payment.billing_notes
                FROM vw_appointment_overview a
                LEFT JOIN vw_appointment_payment_summary payment
                    ON payment.appointment_id = a.appointment_id
                WHERE a.patient_id = :patient_id
                AND (
                    a.date < CURDATE()
                    OR a.status IN ('Completed', 'Cancelled', 'No-show', 'Rejected', 'Treatment Postponed')
                )

                ORDER BY a.date DESC
            ");
            $stmt->execute([':patient_id' => $patient_id]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("getPatientPastAppointments error: " . $e->getMessage());
            return [];
        }
    }

    // Patient: view upcoming appointments with status
    public function getUpcomingWithStatus($email)
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT
                    a.lastname,
                    a.firstname,
                    a.email,
                    a.clinic_name,
                    a.service_name,
                    a.date, a.start_time, a.end_time,
                    a.status
                FROM vw_appointment_overview a
                WHERE a.email = :email
                AND a.date >= CURDATE()
                AND a.status NOT IN ('Completed', 'Cancelled', 'No-show', 'Rejected', 'Treatment Postponed')
                ORDER BY a.date ASC
            ");
            $stmt->execute([':email' => $email]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("getUpcomingWithStatus error: " . $e->getMessage());
            return [];
        }
    }

    // ===== ADMIN/DA FUNCTIONS =====

    // Admin/DA: view all past appointments
    public function getAdminPastAppointments()
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT EXISTS (SELECT 1 FROM appointment_checkins ac WHERE ac.appointment_id = a.appointment_id) AS has_checkin,
                    a.appointment_id, a.lastname, a.firstname, a.middlename, a.age, a.gender,
                    a.phone_number, a.email, a.clinic_name, a.service_name,
                    a.date, a.start_time, a.end_time, a.status, a.payment_deadline_at, a.appointment_code,
                    payment.deposit_id, payment.deposit_amount, payment.gcash_reference,
                    payment.deposit_status, payment.submitted_at, payment.verified_at,
                    payment.payment_rejection_reason,
                    payment.resubmission_deadline_at, payment.refund_reason, payment.refunded_at,
                    payment.has_receipt, payment.receipt_mime,
                    payment.payment_verified_by,
                    payment.payment_verified_by_role,
                    status_change.status_changed_by,
                    status_change.status_changed_by_role,
                    status_change.status_changed_at
                FROM vw_appointment_overview a
                LEFT JOIN vw_appointment_payment_summary payment
                    ON payment.appointment_id = a.appointment_id
                LEFT JOIN vw_appointment_latest_status_change status_change
                    ON status_change.appointment_id = a.appointment_id
                WHERE a.status IN ('Completed', 'Cancelled', 'No-show', 'Rejected', 'Treatment Postponed')
                    OR (
                        a.date < CURDATE()
                    )
                ORDER BY a.date DESC
            ");
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("getAdminPastAppointments error: " . $e->getMessage());
            return [];
        }
    }

    // Admin/DA: view past appointments per clinic
    public function getAdminPastAppointmentsByClinic($clinic)
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT a.*
                FROM vw_appointment_overview a
                WHERE a.date <= CURDATE()
                AND a.clinic_name = :clinic
                AND (
                    a.deposit_required = 0
                    OR EXISTS (
                        SELECT 1 FROM appointment_deposits ad
                        WHERE ad.appointment_id = a.appointment_id
                            AND ad.status IN ('Verified', 'Transferred', 'Retained for Rebooking')
                    )
                )
                ORDER BY a.date DESC
            ");
            $stmt->execute([':clinic' => $clinic]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("getAdminPastAppointmentsByClinic error: " . $e->getMessage());
            return [];
        }
    }

    // Admin/DA: view all upcoming appointments with status
    public function getAllUpcomingWithStatus()
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT a.appointment_id, a.lastname, a.firstname, a.middlename, a.age, a.gender,
                    a.phone_number, a.email, a.clinic_name, a.service_name,
                    a.date, a.start_time, a.end_time, a.status, a.payment_deadline_at, a.appointment_code,
                    payment.deposit_id, payment.deposit_amount, payment.gcash_reference,
                    payment.deposit_status, payment.submitted_at, payment.verified_at,
                    payment.payment_rejection_reason,
                    payment.resubmission_deadline_at, payment.refund_reason, payment.refunded_at,
                    payment.has_receipt, payment.receipt_mime,
                    payment.payment_verified_by,
                    payment.payment_verified_by_role,
                    status_change.status_changed_by,
                    status_change.status_changed_by_role,
                    status_change.status_changed_at
                FROM vw_appointment_overview a
                LEFT JOIN vw_appointment_payment_summary payment
                    ON payment.appointment_id = a.appointment_id
                LEFT JOIN vw_appointment_latest_status_change status_change
                    ON status_change.appointment_id = a.appointment_id
                WHERE a.status NOT IN ('Completed', 'Cancelled', 'No-show', 'Rejected', 'Treatment Postponed')
                    AND a.date >= CURDATE()
                ORDER BY 
                    CASE a.status
                        WHEN 'Pending Review' THEN 1
                        WHEN 'Awaiting Deposit' THEN 2
                        WHEN 'Payment Under Review' THEN 3
                        WHEN 'Confirmed' THEN 4
                        WHEN 'Checked In' THEN 5
                        WHEN 'In Progress' THEN 6
                    ELSE 7
                END,
                    a.date ASC, 
                    a.created_at ASC
            ");
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("getAllUpcomingWithStatus error: " . $e->getMessage());
            return [];
        }
    }

    // Admin/DA: update appointment status
    public function updateAppointmentStatus($appointment_id, $status, $performedByUserId, $reason = '', bool $patientCancellation = false)
    {
        $allowedTransitions = $this->getAllowedStatusTransitions();

        // Quick validation: ensure the requested target status is one of the
        // statuses known to the system (appears in allowedTransitions values).
        if (!in_array($status, array_merge(...array_values($allowedTransitions)), true)) {
            return ['success' => false, 'message' => 'Invalid appointment status.'];
        }

        try {
            // Start a DB transaction so the multi-step status update is atomic.
            $this->conn->beginTransaction();

            // Lock the appointment row to read the current state and prevent
            // concurrent status or check-in changes from racing with this update.
            $currentStmt = $this->conn->prepare("
                SELECT
                    a.status,
                    a.patient_id,
                    a.date,
                    s.start_time,
                    EXISTS (
                        SELECT 1
                        FROM appointment_checkins ac
                        WHERE ac.appointment_id = a.appointment_id
                    ) AS has_checkin
                FROM appointments a
                JOIN schedules s ON s.schedule_id = a.schedule_id
                WHERE a.appointment_id = :id
                FOR UPDATE
            ");
            $currentStmt->execute([':id' => $appointment_id]);
            $currentAppointment = $currentStmt->fetch(PDO::FETCH_ASSOC);

            // If appointment not found, rollback and return an error.
            if (!$currentAppointment) {
                $this->conn->rollBack();
                return ['success' => false, 'message' => 'Appointment not found.'];
            }
            $oldStatus = $currentAppointment['status'];
            if ($patientCancellation) {
                $owner = $this->conn->prepare("SELECT p.patient_id FROM patients p JOIN users u ON u.id=p.user_id WHERE p.patient_id=? AND u.id=? AND u.user_role='Patient'");
                $owner->execute([$currentAppointment['patient_id'], $performedByUserId]);
                if ($status !== 'Cancelled' || !$owner->fetchColumn()) {
                    $this->conn->rollBack();
                    return ['success' => false, 'message' => 'Appointment not found or access denied.'];
                }
                $eligibility = CancellationPolicy::eligibility($currentAppointment, CancellationPolicy::days($this->conn));
                if (!$eligibility['allowed']) {
                    $this->conn->rollBack();
                    return ['success' => false, 'message' => $eligibility['message']];
                }
            }

            // If no change is necessary, rollback the transaction and return
            // a success response indicating nothing changed.
            if ($oldStatus === $status) {
                $this->conn->rollBack();
                return ['success' => true, 'changed' => false, 'message' => 'The appointment already has this status.'];
            }

            // Validate that the transition from oldStatus -> status is allowed
            // according to the allowedTransitions map.
            if (!$patientCancellation && !in_array($status, $allowedTransitions[$oldStatus] ?? [], true)) {
                $this->conn->rollBack();
                return [
                    'success' => false,
                    'message' => "Status cannot be changed from {$oldStatus} to {$status}.",
                ];
            }

            if ($status === 'No-show') {
                $today = date('Y-m-d');
                if ($currentAppointment['date'] > $today) {
                    $this->conn->rollBack();
                    return ['success' => false, 'message' => 'A patient cannot be marked as no-show before the appointment date.'];
                }
                if ($currentAppointment['date'] === $today && date('H:i:s') < $currentAppointment['start_time']) {
                    $this->conn->rollBack();
                    return ['success' => false, 'message' => 'Wait until the clinic window begins before marking a patient as no-show.'];
                }
                if ((int) $currentAppointment['has_checkin'] === 1) {
                    $this->conn->rollBack();
                    return ['success' => false, 'message' => 'A checked-in patient cannot be marked as no-show.'];
                }
            }

            // Require a reason when rejecting or cancelling an appointment.
            if (in_array($status, ['Rejected', 'Cancelled'], true) && trim($reason) === '') {
                $this->conn->rollBack();
                $reasonType = $status === 'Cancelled' ? 'cancellation' : 'rejection';
                return ['success' => false, 'message' => "A {$reasonType} reason is required."];
            }
            // Keep the reason within the database field limit.
            if (strlen(trim($reason)) > 255) {
                $this->conn->rollBack();
                return ['success' => false, 'message' => 'The reason must not exceed 255 characters.'];
            }

            if ($status === 'In Progress') {
                $readinessError = $this->validateTreatmentStart($appointment_id);
                if ($readinessError !== null) {
                    $this->conn->rollBack();
                    return ['success' => false, 'message' => $readinessError];
                }
            }

            // Resolve the actor (the user performing the status change) for
            // audit logging. Throwing here causes the transaction to rollback
            // in the catch block below.
            $actor = $this->auditLog->getUserActor($performedByUserId);
            if (!$actor) {
                throw new RuntimeException('The authenticated user could not be found.');
            }
            if ($patientCancellation) {
                $this->conn->prepare("UPDATE appointment_reschedule_requests SET status='Withdrawn',resolved_at=NOW() WHERE appointment_id=? AND status='Pending'")->execute([$appointment_id]);
            }

            $paymentContext = $this->applyPaymentStatusChange($appointment_id, $oldStatus, $status, $reason);
            $amount = $paymentContext['amount'];
            $minutes = $paymentContext['minutes'];
            $this->saveAppointmentStatus($appointment_id, $status, $performedByUserId, $reason, $minutes);

            $sideEffects = $this->recordStatusChangeAndNotify(
                $appointment_id,
                $oldStatus,
                $status,
                $reason,
                $actor
            );
            $audit = $sideEffects['audit'];
            $notification = $sideEffects['notification'];

            // Commit the transaction now that all updates and side-effects are done.
            $this->conn->commit();

            // Return a contextual success message depending on the new status,
            // along with basic audit info for the caller to display.
            return [
                'success' => true,
                'changed' => true,
                'message' => $patientCancellation ? 'Appointment cancelled. Your slot has been released.' : ($status === 'Awaiting Deposit'
                    ? 'Appointment accepted. The patient now has ' . vdFormatDurationMinutes($minutes) . ' to submit the ' . vdFormatPesoAmount($amount) . ' deposit.'
                    : ($status === 'In Progress'
                        ? 'Treatment started for the next patient.'
                        : ($status === 'No-show' ? 'Patient marked as no-show.' : 'Status updated successfully.'))),
                'audit' => [
                    'performed_by_name' => $actor['name'],
                    'performed_by_role' => $actor['role'],
                    'performed_at' => $audit['performed_at'],
                ],
                'appointment' => [
                    'id' => (int) $appointment_id,
                    'status' => $status,
                ],
                'notification' => $notification,
            ];
        } catch (Throwable $e) {
            // On any error, roll back the transaction and log the exception.
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            error_log("updateAppointmentStatus error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to update status.'];
        }
    }

    // ===== SHARED APPOINTMENT QUERIES =====

    public function getServiceDetailsForAppointments(array $appointmentIds): array
    {
        $appointmentIds = array_values(array_unique(array_filter(array_map('intval', $appointmentIds))));
        if (!$appointmentIds) return [];

        try {
            $placeholders = implode(',', array_fill(0, count($appointmentIds), '?'));
            $stmt = $this->conn->prepare("
                SELECT
                    aps.appointment_id,
                    s.service_id,
                    s.service_name,
                    s.service_description,
                    s.service_image,
                    aps.quantity,
                    aps.unit_price_snapshot,
                    COALESCE(aps.billing_unit_snapshot, s.billing_unit) AS billing_unit,
                    s.default_price,
                    c.category_name
                FROM appointment_services aps
                JOIN services s ON s.service_id = aps.service_id
                LEFT JOIN service_categories c ON c.category_id = s.category_id
                WHERE aps.appointment_id IN ({$placeholders})
                ORDER BY aps.appointment_id, s.display_order, s.service_name
            ");
            $stmt->execute($appointmentIds);

            $grouped = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $service) {
                $grouped[(int) $service['appointment_id']][] = $service;
            }
            return $grouped;
        } catch (PDOException $e) {
            error_log('getServiceDetailsForAppointments error: ' . $e->getMessage());
            return [];
        }
    }

    public function countAppointmentsBySchedule($schedule_id)
    {
        $stmt = $this->conn->prepare("
            SELECT COUNT(*) AS total
            FROM appointments
            WHERE schedule_id = :schedule_id
                AND status IN ('Pending Review', 'Awaiting Deposit', 'Payment Under Review', 'Confirmed', 'Checked In', 'In Progress', 'Completed')
        ");

        $stmt->execute([':schedule_id' => $schedule_id]);
        $appointments = (int) $stmt->fetch(PDO::FETCH_ASSOC)['total'];
        $holds = $this->conn->prepare("SELECT COUNT(*) FROM appointment_reschedule_requests
            WHERE target_schedule_id = :schedule_id AND status = 'Pending' AND expires_at > NOW()");
        $holds->execute([':schedule_id' => $schedule_id]);
        return $appointments + (int) $holds->fetchColumn();
    }

    // ===== DASHBOARD FEED HELPERS =====

    public function getLatestAppointmentId(): int
    {
        try {
            return (int) $this->conn->query('SELECT COALESCE(MAX(appointment_id), 0) FROM appointments')->fetchColumn();
        } catch (PDOException $e) {
            error_log('getLatestAppointmentId error: ' . $e->getMessage());
            return 0;
        }
    }

    public function getDepositFeedVersion(): string
    {
        try {
            $sql = "
                SELECT CONCAT(
                    COUNT(*), ':',
                    COALESCE(MAX(deposit_id), 0), ':',
                    COALESCE(DATE_FORMAT(MAX(updated_at), '%Y%m%d%H%i%s'), '0')
                )
                FROM appointment_deposits
            ";
            return (string) $this->conn->query($sql)->fetchColumn();
        } catch (PDOException $e) {
            error_log('getDepositFeedVersion error: ' . $e->getMessage());
            return '0:0:0';
        }
    }

    public function getStaffOperationsFeedVersion(): string
    {
        try {
            $sql = "
                SELECT CONCAT(
                    COALESCE((
                        SELECT MAX(audit_log_id)
                        FROM audit_logs
                        WHERE entity_type = 'appointment'
                    ), 0), ':',
                    COALESCE((
                        SELECT CONCAT(COUNT(*), '-', COALESCE(MAX(ci.checkin_id), 0), '-',
                            COALESCE(DATE_FORMAT(MAX(ci.updated_at), '%Y%m%d%H%i%s'), '0'), '-',
                            COALESCE(SUM(CRC32(CONCAT_WS('|', ci.checkin_id, ci.checkin_status,
                                ci.queue_status, ci.queue_entered_at, ci.serve_next_at))), 0))
                        FROM appointment_checkins ci
                        JOIN appointments a ON a.appointment_id = ci.appointment_id
                        WHERE a.date = CURDATE()
                    ), '0-0-0'), ':',
                    COALESCE((
                        SELECT CONCAT(COUNT(*), '-', COALESCE(MAX(billing_id), 0), '-',
                            COALESCE(DATE_FORMAT(MAX(updated_at), '%Y%m%d%H%i%s'), '0'), '-',
                            COALESCE(SUM(CRC32(CONCAT_WS('|', billing_id, payment_status,
                                actual_service_amount, deposit_applied, remaining_balance, cash_received))), 0))
                        FROM appointment_billings
                    ), '0-0-0')
                )
            ";
            return (string) $this->conn->query($sql)->fetchColumn();
        } catch (PDOException $e) {
            error_log('getStaffOperationsFeedVersion error: ' . $e->getMessage());
            return '0:0-0-0-0:0-0-0-0';
        }
    }

    // ===== ADDITIONAL APPOINTMENT QUERIES =====

    public function getAppointmentsByStatus($status)
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT a.appointment_id, a.lastname, a.firstname, a.middlename, a.age, a.gender,
                    a.phone_number, a.email, a.clinic_name, a.service_name,
                    a.date, a.start_time, a.end_time, a.status
                FROM vw_appointment_overview a
                WHERE a.date >= CURDATE()
                AND a.status = :status
                ORDER BY a.date ASC
            ");
            $stmt->execute([':status' => $status]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("getAppointmentsByStatus error: " . $e->getMessage());
            return [];
        }
    }

    public function getPatientTransactionHistory($patient_id)
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT
                    a.appointment_id,
                    a.appointment_code,
                    a.service_name,
                    a.date, a.start_time, a.end_time,
                    a.status,
                    (SELECT original.postponement_reason FROM appointments original WHERE original.appointment_id = a.appointment_id) AS postponement_reason,
                    a.clinic_name,
                    payment.billing_id,
                    payment.actual_service_amount,
                    payment.deposit_applied,
                    payment.remaining_balance,
                    payment.cash_received,
                    payment.payment_status,
                    payment.billing_recorded_at,
                    payment.billing_recorded_by,
                    payment.billing_notes
                FROM vw_appointment_overview a
                LEFT JOIN vw_appointment_payment_summary payment
                    ON payment.appointment_id = a.appointment_id
                WHERE a.patient_id = :patient_id
                ORDER BY a.date DESC
            ");
            $stmt->execute([':patient_id' => $patient_id]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log("getPatientTransactionHistory error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Return the small appointment-state snapshot used by the patient bell.
     *
     * The browser compares these values with its last locally stored snapshot;
     * this deliberately avoids introducing a notification table in the first
     * release. Access is scoped by the signed-in user's id, not a browser-
     * supplied patient id.
     */
    public function getPatientNotificationSnapshot(int $userId): array
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT
                    a.appointment_id,
                    a.status,
                    a.date,
                    c.clinic_name,
                    d.status AS deposit_status,
                    d.amount AS deposit_amount,
                    COALESCE(d.resubmission_deadline_at, a.payment_deadline_at) AS payment_deadline_at,
                    CASE
                        WHEN d.status = 'Rejected' THEN d.rejection_reason
                        WHEN a.status = 'Rejected' THEN a.rejection_reason
                        WHEN a.status = 'Cancelled' THEN a.cancellation_reason
                        WHEN a.status = 'Treatment Postponed' THEN CASE
                            WHEN d.status = 'Transferred' OR EXISTS (SELECT 1 FROM audit_logs al WHERE al.entity_type='appointment' AND al.entity_id=a.appointment_id AND al.action='postponement_rescheduled')
                                THEN 'A replacement visit was arranged. Check your upcoming appointment and deposit status.'
                            ELSE 'Contact the clinic before rebooking. Any verified deposit is retained.' END
                        ELSE NULL
                    END AS patient_reason,
                    CASE
                        WHEN d.status = 'Rejected' THEN d.updated_at
                        WHEN a.status = 'Confirmed' THEN a.confirmed_at
                        WHEN a.status = 'Rejected' THEN a.rejected_at
                        WHEN a.status = 'Cancelled' THEN a.cancelled_at
                        WHEN a.status = 'Treatment Postponed' THEN a.postponed_at
                        WHEN a.status = 'Awaiting Deposit' THEN a.accepted_for_payment_at
                        ELSE a.created_at
                    END AS state_changed_at
                FROM appointments a
                JOIN patients p ON p.patient_id = a.patient_id
                LEFT JOIN clinics c ON c.clinic_id = a.clinic_id
                LEFT JOIN appointment_deposits d ON d.appointment_id = a.appointment_id
                WHERE p.user_id = :user_id
                ORDER BY a.appointment_id DESC
                LIMIT 50
            ");
            $stmt->execute([':user_id' => $userId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('getPatientNotificationSnapshot error: ' . $e->getMessage());
            return [];
        }
    }

    // ===== PERSISTENCE HELPERS =====

    public function getPostponementSchedules(int $appointmentId): array
    {
        $earliest = BookingPolicy::earliestBookableDate(BookingPolicy::minimumRescheduleLeadDays($this->conn));
        $stmt = $this->conn->prepare("SELECT s.schedule_id, c.clinic_name, s.sched_date,
            s.start_time, s.end_time, s.max_appointments,
            GREATEST(s.max_appointments -
                (SELECT COUNT(*) FROM appointments b WHERE b.schedule_id = s.schedule_id
                    AND b.status IN ('Pending Review','Awaiting Deposit','Payment Under Review','Confirmed','Checked In','In Progress','Completed')) -
                (SELECT COUNT(*) FROM appointment_reschedule_requests r WHERE r.target_schedule_id = s.schedule_id
                    AND r.status = 'Pending' AND r.expires_at > NOW()), 0) AS available_slots
            FROM schedules s JOIN clinics c ON c.clinic_id = s.clinic_id
            JOIN appointments a ON a.appointment_id = :id
            WHERE a.status = 'In Progress' AND a.date = CURDATE()
                AND s.sched_date >= :earliest AND TIMESTAMP(s.sched_date,s.start_time) > NOW()
                AND s.schedule_id <> a.schedule_id
                AND NOT EXISTS (SELECT 1 FROM appointments b WHERE b.patient_id = a.patient_id
                    AND b.date = s.sched_date AND b.status IN (" . self::SAME_DAY_BLOCKING_STATUSES . "))
            ORDER BY s.sched_date, s.start_time, c.clinic_name, s.schedule_id");
        $stmt->execute([':id' => $appointmentId, ':earliest' => $earliest]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Postponement and optional replacement/deposit transfer are one atomic operation.
    public function postponeTreatment(int $appointmentId, int $userId, string $reason, int $scheduleId = 0): array
    {
        $reason = trim($reason);
        if (strlen($reason) < 3 || strlen($reason) > 255) {
            return ['success' => false, 'message' => 'Enter a reason between 3 and 255 characters.'];
        }
        try {
            $this->conn->beginTransaction();
            $patient = $this->conn->prepare('SELECT patient_id FROM appointments WHERE appointment_id = ?');
            $patient->execute([$appointmentId]);
            $patientId = (int) $patient->fetchColumn();
            $lockPatient = $this->conn->prepare('SELECT patient_id FROM patients WHERE patient_id = ? FOR UPDATE');
            $lockPatient->execute([$patientId]);
            $stmt = $this->conn->prepare('SELECT status, date, patient_id, schedule_id FROM appointments WHERE appointment_id = ? FOR UPDATE');
            $stmt->execute([$appointmentId]);
            $appointment = $stmt->fetch(PDO::FETCH_ASSOC);
            $actor = $this->auditLog->getUserActor($userId);
            if (!$actor || $actor['role'] !== 'Admin') {
                throw new RuntimeException('Only the Admin / Dentist may postpone treatment.');
            }
            if (!$appointment || $appointment['status'] !== 'In Progress' || $appointment['date'] !== date('Y-m-d')) {
                throw new RuntimeException('Only a patient in treatment in today’s queue can be postponed.');
            }
            $billing = $this->conn->prepare('SELECT billing_id FROM appointment_billings WHERE appointment_id = ?');
            $billing->execute([$appointmentId]);
            if ($billing->fetchColumn()) throw new RuntimeException('This visit already has billing and cannot be postponed.');
            $schedule = null;
            if ($scheduleId > 0) {
                $lock = $this->conn->prepare('SELECT s.*, c.clinic_name FROM schedules s JOIN clinics c ON c.clinic_id=s.clinic_id WHERE s.schedule_id=? FOR UPDATE');
                $lock->execute([$scheduleId]);
                $schedule = $lock->fetch(PDO::FETCH_ASSOC);
                if (
                    !$schedule || $scheduleId === (int) $appointment['schedule_id']
                    || strtotime($schedule['sched_date'] . ' ' . $schedule['start_time']) <= time()
                    || !BookingPolicy::assessDate($schedule['sched_date'], BookingPolicy::minimumRescheduleLeadDays($this->conn))['eligible']
                ) {
                    throw new RuntimeException('Choose an available future schedule within the rescheduling policy.');
                }
                // Locking reads see the latest committed slot count, even after waiting.
                $used = $this->conn->prepare("SELECT appointment_id FROM appointments WHERE schedule_id=?
                    AND status IN ('Pending Review','Awaiting Deposit','Payment Under Review','Confirmed','Checked In','In Progress','Completed') FOR UPDATE");
                $used->execute([$scheduleId]);
                $holds = $this->conn->prepare("SELECT request_id FROM appointment_reschedule_requests WHERE target_schedule_id=? AND status='Pending' AND expires_at>NOW() FOR UPDATE");
                $holds->execute([$scheduleId]);
                if (count($used->fetchAll()) + count($holds->fetchAll()) >= (int) $schedule['max_appointments']) {
                    throw new RuntimeException('That schedule is full. Choose another date or Book later.', 409);
                }
                $conflict = $this->conn->prepare('SELECT appointment_id FROM appointments WHERE patient_id=? AND date=? AND status IN (' . self::SAME_DAY_BLOCKING_STATUSES . ') FOR UPDATE');
                $conflict->execute([$patientId, $schedule['sched_date']]);
                if ($conflict->fetchColumn()) throw new RuntimeException('This patient already has an appointment on that date. Choose another date or Book later.');
            }
            $this->conn->prepare("UPDATE appointment_deposits SET status = 'Retained for Rebooking' WHERE appointment_id = ? AND status = 'Verified'")->execute([$appointmentId]);
            $this->conn->prepare("UPDATE appointments SET status = 'Treatment Postponed', postponed_at = NOW(), postponement_reason = ? WHERE appointment_id = ?")->execute([$reason, $appointmentId]);
            $audit = $this->auditLog->record(
                'appointment',
                $appointmentId,
                'status_changed',
                "Treatment postponed for appointment #{$appointmentId}: {$reason}",
                ['status' => 'In Progress'],
                ['status' => 'Treatment Postponed', 'reason' => $reason, 'deposit_outcome' => 'Retained for Rebooking'],
                $actor
            );
            $replacementId = null;
            $replacementNotification = null;
            if ($schedule) {
                $this->conn->prepare("INSERT INTO appointments (patient_id,clinic_id,date,schedule_id,status,deposit_required)
                    VALUES (?,?,?,?,'Pending Review',1)")->execute([$patientId, $schedule['clinic_id'], $schedule['sched_date'], $scheduleId]);
                $replacementId = (int) $this->conn->lastInsertId();
                $services = $this->conn->prepare('INSERT INTO appointment_services (appointment_id,service_id,quantity,unit_price_snapshot,billing_unit_snapshot)
                    SELECT ?,service_id,quantity,unit_price_snapshot,billing_unit_snapshot FROM appointment_services WHERE appointment_id=?');
                $services->execute([$replacementId, $appointmentId]);
                if (!$services->rowCount()) throw new RuntimeException('The original visit has no booked services. Choose Book later and review its services.');
                $payment = $this->applyPaymentStatusChange($replacementId, 'Pending Review', 'Awaiting Deposit', $reason);
                $this->saveAppointmentStatus($replacementId, 'Awaiting Deposit', $userId, $reason, $payment['minutes']);
                $this->auditLog->record(
                    'appointment',
                    $replacementId,
                    'status_changed',
                    "Replacement agreed verbally after postponement of appointment #{$appointmentId}.",
                    ['status' => 'Pending Review'],
                    ['status' => 'Awaiting Deposit', 'source_appointment_id' => $appointmentId, 'schedule_id' => $scheduleId],
                    $actor
                );
                $deposit = $this->conn->prepare("SELECT deposit_id FROM appointment_deposits WHERE appointment_id=? AND status='Retained for Rebooking' FOR UPDATE");
                $deposit->execute([$appointmentId]);
                if ($deposit->fetchColumn()) {
                    $transfer = (new DepositModel($this->conn))->transferDeposit($appointmentId, $replacementId, $userId, 'Rebooking after postponed treatment');
                    if (!$transfer['success']) throw new RuntimeException($transfer['message']);
                    $replacementNotification = $transfer['notification'];
                } else {
                    $replacementNotification = $this->emailNotifications->enqueueAppointmentTemplate($replacementId, 'appointment_awaiting_deposit', 'Awaiting Deposit', 'postponement:' . $appointmentId . ':replacement');
                }
                $this->auditLog->record(
                    'appointment',
                    $appointmentId,
                    'postponement_rescheduled',
                    "Rescheduled to replacement appointment #{$replacementId}.",
                    null,
                    ['replacement_appointment_id' => $replacementId, 'schedule_id' => $scheduleId],
                    $actor
                );
            }
            $template = $replacementId ? 'treatment_postponed_rescheduled' : 'treatment_postponed';
            $notification = $this->emailNotifications->enqueueAppointmentTemplate(
                $appointmentId,
                $template,
                'Treatment Postponed',
                'audit:' . $audit['audit_log_id'] . ':' . $template,
                ['{replacement_schedule}' => $schedule ? $schedule['clinic_name'] . ' — ' . date('F j, Y', strtotime($schedule['sched_date'])) . ', ' . date('g:i A', strtotime($schedule['start_time'])) . '–' . date('g:i A', strtotime($schedule['end_time'])) : '']
            );
            $this->conn->commit();
            return [
                'success' => true,
                'message' => $replacementId ? 'Treatment postponed and replacement appointment scheduled.' : 'Treatment postponed. Any verified deposit is retained for rebooking.',
                'replacement_appointment_id' => $replacementId,
                'notification' => $notification,
                'replacement_notification' => $replacementNotification
            ];
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) $this->conn->rollBack();
            error_log('postponeTreatment: ' . $e->getMessage());
            return ['success' => false, 'code' => $e->getCode() === 409 ? 'schedule_full' : 'postponement_failed', 'message' => $e instanceof PDOException ? 'Unable to postpone treatment. Please try again.' : $e->getMessage()];
        }
    }

    public function getLastInsertedId()
    {
        return $this->conn->lastInsertId();
    }

    // ===== STATUS WORKFLOW HELPERS =====

    private function getAllowedStatusTransitions(): array
    {
        return [
            'Pending Review' => ['Awaiting Deposit', 'Rejected'],
            'Awaiting Deposit' => ['Cancelled'],
            'Payment Under Review' => [],
            'Confirmed' => ['Checked In', 'Cancelled', 'No-show'],
            'Checked In' => ['In Progress'],
            'In Progress' => [],
            'Completed' => [],
            'Cancelled' => [],
            'No-show' => [],
            'Rejected' => [],
        ];
    }

    private function validateTreatmentStart($appointment_id): ?string
    {
        $readiness = $this->conn->prepare("
            SELECT a.date, p.profile_status, ci.checkin_status,
                ci.queue_status, ci.serve_next_at
            FROM appointments a
            JOIN patients p ON p.patient_id = a.patient_id
            LEFT JOIN appointment_checkins ci ON ci.appointment_id = a.appointment_id
            WHERE a.appointment_id = :id
            FOR UPDATE
        ");
        $readiness->execute([':id' => $appointment_id]);
        $ready = $readiness->fetch(PDO::FETCH_ASSOC);

        if (!$ready || $ready['profile_status'] !== 'Complete' || $ready['checkin_status'] !== 'Ready') {
            return 'Complete the entire patient profile before starting treatment.';
        }
        if ($ready['date'] !== date('Y-m-d') || $ready['queue_status'] !== 'Waiting') {
            return 'Only a waiting patient in today\'s queue can start treatment.';
        }

        $active = $this->conn->prepare("
            SELECT appointment_id
            FROM appointments
            WHERE status = 'In Progress'
                AND date = CURDATE()
                AND appointment_id <> :id
            FOR UPDATE
        ");
        $active->execute([':id' => $appointment_id]);
        if ($active->fetchColumn() !== false) {
            return 'Complete the current patient\'s visit before starting the next patient.';
        }

        $next = $this->conn->query("
            SELECT a.appointment_id
            FROM appointments a
            JOIN appointment_checkins ci ON ci.appointment_id = a.appointment_id
            JOIN patients p ON p.patient_id = a.patient_id
            WHERE a.date = CURDATE()
                AND a.status = 'Checked In'
                AND p.profile_status = 'Complete'
                AND ci.checkin_status = 'Ready'
                AND ci.queue_status = 'Waiting'
            ORDER BY
                CASE WHEN ci.serve_next_at IS NOT NULL THEN 0 ELSE 1 END,
                ci.serve_next_at DESC,
                COALESCE(ci.queue_entered_at, ci.arrived_at) ASC,
                ci.arrived_at ASC,
                ci.checkin_id ASC
            LIMIT 1
            FOR UPDATE
        ")->fetchColumn();

        if ($next === false || (int) $next !== (int) $appointment_id) {
            return 'This patient is not next in the queue. Use Today\'s Logbook to adjust the queue first.';
        }

        $this->conn->prepare("
            UPDATE appointment_checkins
            SET serve_next_at = NULL, serve_next_reason = NULL, serve_next_by_user_id = NULL
            WHERE appointment_id = :id
        ")->execute([':id' => $appointment_id]);

        return null;
    }

    private function applyPaymentStatusChange($appointment_id, $oldStatus, $status, $reason): array
    {
        $amount = 0.0;
        $minutes = 480;

        if ($oldStatus === 'Pending Review' && $status === 'Awaiting Deposit') {
            $settings = $this->conn->query("
                SELECT deposit_amount, payment_deadline_minutes
                FROM site_settings
                WHERE id = 1
            ")->fetch(PDO::FETCH_ASSOC) ?: [];
            $amount = (float) ($settings['deposit_amount'] ?? 400);
            $minutes = max(1, (int) ($settings['payment_deadline_minutes'] ?? 480));
            $this->conn->prepare("
                INSERT INTO appointment_deposits (appointment_id, amount, status)
                VALUES (:appointment_id, :amount, 'Awaiting Submission')
                ON DUPLICATE KEY UPDATE amount = VALUES(amount), status = 'Awaiting Submission'
            ")->execute([':appointment_id' => $appointment_id, ':amount' => $amount]);
        }

        if ($status === 'No-show') {
            (new DepositModel($this->conn))->forfeitVerifiedDeposit((int) $appointment_id);
        }

        if ($status === 'Cancelled') {
            $this->conn->prepare("
                UPDATE appointment_deposits SET
                    refund_reason = CASE WHEN status = 'Verified' THEN :reason ELSE refund_reason END,
                    status = CASE WHEN status = 'Verified' THEN 'For Refund' ELSE 'Expired' END
                WHERE appointment_id = :id
                    AND status IN ('Verified', 'Awaiting Submission', 'Rejected', 'Under Review')
            ")->execute([':reason' => trim($reason), ':id' => $appointment_id]);
        }

        return ['amount' => $amount, 'minutes' => $minutes];
    }

    private function saveAppointmentStatus($appointment_id, $status, $performedByUserId, $reason, $minutes): void
    {
        $stmt = $this->conn->prepare("
            UPDATE appointments SET
                status = :status,
                reviewed_by_user_id = CASE WHEN :status IN ('Awaiting Deposit','Rejected') THEN :reviewer ELSE reviewed_by_user_id END,
                reviewed_at = CASE WHEN :status IN ('Awaiting Deposit','Rejected') THEN NOW() ELSE reviewed_at END,
                accepted_for_payment_at = CASE WHEN :status = 'Awaiting Deposit' THEN NOW() ELSE accepted_for_payment_at END,
                payment_deadline_at = CASE WHEN :status = 'Awaiting Deposit' THEN DATE_ADD(NOW(), INTERVAL :deadline_minutes MINUTE) ELSE payment_deadline_at END,
                rejected_at = CASE WHEN :status = 'Rejected' THEN NOW() ELSE rejected_at END,
                rejection_reason = CASE WHEN :status = 'Rejected' THEN :reason ELSE rejection_reason END,
                treatment_started_at = CASE WHEN :status = 'In Progress' THEN NOW() ELSE treatment_started_at END,
                completed_at = CASE WHEN :status = 'Completed' THEN NOW() ELSE completed_at END,
                cancelled_at = CASE WHEN :status = 'Cancelled' THEN NOW() ELSE cancelled_at END,
                cancellation_reason = CASE WHEN :status = 'Cancelled' THEN :reason ELSE cancellation_reason END
            WHERE appointment_id = :id
        ");
        $stmt->execute([
            ':status' => $status,
            ':reviewer' => $performedByUserId,
            ':deadline_minutes' => $minutes,
            ':reason' => trim($reason) ?: null,
            ':id' => $appointment_id,
        ]);
    }

    private function recordStatusChangeAndNotify($appointment_id, $oldStatus, $status, $reason, array $actor): array
    {
        $audit = $this->auditLog->record(
            'appointment',
            (int) $appointment_id,
            'status_changed',
            "Changed appointment #{$appointment_id} status from {$oldStatus} to {$status}.",
            ['status' => $oldStatus],
            ['status' => $status],
            $actor
        );

        $notification = null;
        $notificationTemplates = [
            'Awaiting Deposit' => 'appointment_awaiting_deposit',
            'Rejected' => 'appointment_rejected',
            'Cancelled' => 'appointment_cancelled',
        ];
        if (isset($notificationTemplates[$status])) {
            $notification = $this->emailNotifications->enqueueAppointmentTemplate(
                (int) $appointment_id,
                $notificationTemplates[$status],
                trim($reason) !== '' ? trim($reason) : $status,
                'audit:' . $audit['audit_log_id'] . ':' . $notificationTemplates[$status]
            );
        }

        return ['audit' => $audit, 'notification' => $notification];
    }
}
