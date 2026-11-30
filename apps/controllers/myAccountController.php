<?php
require_once __DIR__ . '/../../config/conn.php';
require_once __DIR__ . '/../models/staffModel.php';
require_once __DIR__ . '/../models/auditLogModel.php';
require_once __DIR__ . '/../helpers/csrf.php';
require_once __DIR__ . '/../helpers/authorization.php';
require_once __DIR__ . '/../support/IdentityInput.php';
require_once __DIR__ . '/../models/accountEmailChangeModel.php';

header('Content-Type: application/json');
vdRequireRoleJson(['Admin', 'Dental Assistant']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($_POST['action'] ?? '', ['updateMyAccount', 'requestEmailChange', 'verifyEmailChange'], true)) {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}
if (!validate_csrf()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Your session expired. Refresh and try again.']);
    exit;
}

$userId = (int) $_SESSION['user_id'];
$db = (new Database())->connect();
if (!$db) { http_response_code(503); echo json_encode(['success'=>false,'message'=>'Account service is unavailable.']); exit; }
$staff = new Staff($db);
$old = $staff->getMyAccount($userId);
if (!$old) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Account not found.']);
    exit;
}

$action = $_POST['action'];
if ($action !== 'updateMyAccount') {
    $changes = new AccountEmailChange($db);
    if ($action === 'requestEmailChange') {
        require_once __DIR__ . '/../../config/mailer.php';
        $result = $changes->request($userId, (string) ($_POST['email'] ?? ''), (string) ($_POST['current_password'] ?? ''),
            static function ($email, $code) use ($old) {
                $name = trim(($old['firstname'] ?? '') . ' ' . ($old['lastname'] ?? ''));
                return !empty(sendTemplateEmail($email, $name, 'account_email_change', $code)['success']);
            });
    } else {
        $result = $changes->verify($userId, trim((string) ($_POST['code'] ?? '')), (string) ($_POST['current_password'] ?? ''));
        if ($result['success']) {
            $_SESSION['email'] = $result['email'];
            session_regenerate_id(true);
        }
    }
    if (!$result['success']) http_response_code(422);
    echo json_encode($result);
    exit;
}

$fields = [];
foreach (['firstname', 'middlename', 'lastname', 'phone_number'] as $key) {
    $fields[$key] = trim((string) ($_POST[$key] ?? ''));
}
$fields['email'] = $old['login_email'];
if (isset($_POST['email']) && trim((string) $_POST['email']) !== $old['login_email']) {
    http_response_code(422); echo json_encode(['success'=>false,'message'=>'Use the email verification section to change your address.','field'=>'email']); exit;
}
if ($fields['firstname'] === '' || $fields['lastname'] === '' || $fields['phone_number'] === '' || $fields['email'] === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Complete all required fields.']);
    exit;
}
$identityErrors = IdentityInput::errors($fields);
if ($identityErrors) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => reset($identityErrors), 'field' => array_key_first($identityErrors)]);
    exit;
}
$oldValues = [
    'firstname' => (string) ($old['firstname'] ?? ''), 'middlename' => (string) ($old['middlename'] ?? ''),
    'lastname' => (string) ($old['lastname'] ?? ''), 'phone_number' => (string) ($old['phone_number'] ?? ''),
    'email' => $old['login_email'],
];
if ($oldValues === $fields) {
    echo json_encode(['success' => true, 'message' => 'No changes to save.']);
    exit;
}

$result = $staff->updateMyAccount($userId, $fields);
if (!$result['success']) {
    http_response_code($result['message'] === 'This email is already in use.' ? 422 : 500);
    echo json_encode($result);
    exit;
}

$_SESSION['email'] = $staff->getMyAccount($userId)['login_email'];
$_SESSION['display_name'] = trim(implode(' ', array_filter([$fields['firstname'], $fields['middlename'], $fields['lastname']])));
try {
    $audit = new AuditLog((new Database())->connect());
    $audit->recordForUser('staff', (int) $result['staff_id'], 'staff_profile_updated', 'Updated own staff account details.', $oldValues, $fields, $userId);
} catch (Throwable $e) {
    error_log('My Account audit error: ' . $e->getMessage());
}

echo json_encode(['success' => true, 'message' => 'Account details saved.', 'display_name' => $_SESSION['display_name']]);
