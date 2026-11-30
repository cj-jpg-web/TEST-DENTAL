<?php
session_start();
require_once '../helpers/siteBranding.php';
require_once '../helpers/patientEligibility.php';
require_once '../support/RegistrationTermsConsent.php';
$db = new Database();
$conn = $db->connect();
$branding = vdLoadSiteBranding($conn);
$minimumPatientAge = PatientEligibility::minimumAge($conn);
$latestEligibleBirthdate = PatientEligibility::latestEligibleBirthdate($minimumPatientAge);
$eligibilityRequirement = PatientEligibility::requirementMessage($minimumPatientAge);
if (isset($_SESSION['user_id'])) {
    header('Location: ' . vdAppUrl('index.php'));
    exit;
}

// Browser Back should resume an in-progress verification. The explicit edit
// link is the one exception: keep the pending data and use it to refill the
// registration form.
$pendingRegistration = $_SESSION['pending_registration'] ?? null;
$isEditingRegistration = $pendingRegistration && isset($_GET['edit']);
if ($pendingRegistration && !$isEditingRegistration) {
    header('Location: ' . vdAppUrl('apps/views/verify-register.php?email=' . rawurlencode($pendingRegistration['email'])));
    exit;
}

$pendingIdentity = $pendingRegistration['identity'] ?? [];
$registrationValues = [
    'firstname' => $pendingIdentity['firstname'] ?? '',
    'middlename' => $pendingIdentity['middlename'] ?? '',
    'lastname' => $pendingIdentity['lastname'] ?? '',
    'suffix' => $pendingIdentity['suffix'] ?? '',
    'birthdate' => $pendingIdentity['birthdate'] ?? '',
    'gender' => $pendingIdentity['gender'] ?? '',
    'phone_number' => $pendingIdentity['phone_number'] ?? '',
    'email' => $pendingRegistration['email'] ?? '',
];
$escape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$termsConsentToken = RegistrationTermsConsent::issue($_SESSION);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Register | Dr. Aprille Ventura Clinica Dental</title>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,600;1,300&family=Jost:wght@300;400;500&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/dist/tabler-icons.min.css">
  <link rel="stylesheet" href="../../public/css/bootstrap.min.css">
  <link rel="stylesheet" href="../../public/css/styles.css?v=<?= filemtime(__DIR__ . '/../../public/css/styles.css') ?>">
  <link rel="stylesheet" href="../../public/css/auth.css?v=<?= filemtime(__DIR__ . '/../../public/css/auth.css') ?>">
  <link rel="stylesheet" href="../../public/css/terms.css?v=<?= filemtime(__DIR__ . '/../../public/css/terms.css') ?>">
    <link rel="stylesheet" href="../../public/css/loading.css">
    <script src="../../public/js/loading.js" defer></script>
</head>
<body class="vd-auth-body">

  <div class="vd-auth-split vd-register-split">

    <!-- LEFT -->
    <div class="vd-auth-left">
      <div class="vd-auth-geo vd-geo-1"></div>
      <div class="vd-auth-geo vd-geo-2"></div>
      <div class="vd-auth-geo vd-geo-3"></div>
      <div class="vd-auth-sq vd-sq-1"></div>
      <div class="vd-auth-sq vd-sq-2"></div>
      <div class="vd-auth-brand">
        <?= vdRenderSiteBranding($branding, '../../public/assets', 'auth') ?>
        <div class="vd-auth-tagline">
          Create an account to manage<br>your appointments with ease.
        </div>
      </div>
    </div>

    <!-- RIGHT -->
    <div class="vd-auth-right">
      <div class="vd-auth-form-wrap vd-register-wrap">

        <div class="vd-auth-heading">
          <h1 class="vd-auth-title">Create account</h1>
          <div class="vd-auth-sub">Fill in your details to get started.</div>
        </div>

        <div class="vd-register-progress" aria-label="Registration progress">
          <div class="vd-register-progress-text"><span id="registerStepCount">Step 1 of 2</span><span id="registerStepName">Personal information</span></div>
          <div class="vd-register-progress-track" id="registerProgressBar" role="progressbar" aria-label="Registration progress" aria-valuemin="1" aria-valuemax="2" aria-valuenow="1"><span></span></div>
        </div>

        <div id="registerError" class="vd-auth-error d-none" role="alert" aria-live="assertive" aria-atomic="true"></div>
        <div id="registerSuccess" class="vd-auth-success d-none" role="status" aria-live="polite"></div>

        <form id="registerForm" class="vd-auth-form vd-register-grid" novalidate>
          <section class="vd-register-step" id="registerPersonalStep" aria-labelledby="registerPersonalHeading">
          <h2 class="vd-register-step-heading vd-register-span-2" id="registerPersonalHeading" tabindex="-1">Personal information</h2>
          <div class="vd-auth-group"><label class="vd-label" for="regFirstName">First Name</label><input type="text" name="firstname" pattern=" *\p{L}[\p{L}\p{M}]*(?: +\p{L}[\p{L}\p{M}]*)* *" title="Use letters and spaces only." id="regFirstName" class="vd-auth-input" value="<?= $escape($registrationValues['firstname']) ?>" required autocomplete="given-name"></div>
          <div class="vd-auth-group"><label class="vd-label" for="regMiddleName">Middle Name <span class="text-muted">(optional)</span></label><input type="text" name="middlename" pattern=" *\p{L}[\p{L}\p{M}]*(?: +\p{L}[\p{L}\p{M}]*)* *" title="Use letters and spaces only." id="regMiddleName" class="vd-auth-input" value="<?= $escape($registrationValues['middlename']) ?>" autocomplete="additional-name"></div>
          <div class="vd-auth-group"><label class="vd-label" for="regLastName">Last Name</label><input type="text" name="lastname" pattern=" *\p{L}[\p{L}\p{M}]*(?: +\p{L}[\p{L}\p{M}]*)* *" title="Use letters and spaces only." id="regLastName" class="vd-auth-input" value="<?= $escape($registrationValues['lastname']) ?>" required autocomplete="family-name"></div>
          <div class="vd-auth-group"><label class="vd-label" for="regSuffix">Suffix <span class="text-muted">(optional)</span></label><input type="text" name="suffix" id="regSuffix" class="vd-auth-input" value="<?= $escape($registrationValues['suffix']) ?>" placeholder="Jr., Sr., III"></div>
          <div class="vd-auth-group">
            <label class="vd-label" for="regBirthdate">Birthdate</label>
            <input type="date" name="birthdate" id="regBirthdate" class="vd-auth-input"
              value="<?= $escape($registrationValues['birthdate']) ?>" max="<?= $escape($latestEligibleBirthdate) ?>"
              required autocomplete="bday" aria-describedby="regBirthdateHint">
            <div class="vd-auth-hint" id="regBirthdateHint"><?= $escape($eligibilityRequirement) ?></div>
          </div>
          <div class="vd-auth-group">
            <label class="vd-label" for="regGender">Gender</label>
            <select name="gender" id="regGender" class="vd-auth-input" required>
              <option value="" <?= $registrationValues['gender'] === '' ? 'selected' : '' ?> disabled>Select gender</option>
              <option value="Male" <?= $registrationValues['gender'] === 'Male' ? 'selected' : '' ?>>Male</option>
              <option value="Female" <?= $registrationValues['gender'] === 'Female' ? 'selected' : '' ?>>Female</option>
              <option value="Prefer not to say" <?= $registrationValues['gender'] === 'Prefer not to say' ? 'selected' : '' ?>>Prefer not to say</option>
            </select>
          </div>
          <button type="button" class="vd-auth-btn vd-register-span-2" id="registerNextBtn">Continue to account details</button>
          </section>

          <section class="vd-register-step" id="registerAccountStep" aria-labelledby="registerAccountHeading" hidden>
          <h2 class="vd-register-step-heading vd-register-span-2" id="registerAccountHeading" tabindex="-1">Contact and account</h2>
          <div class="vd-auth-group"><label class="vd-label" for="regPhoneNumber">Contact Number</label><input type="tel" name="phone_number" id="regPhoneNumber" class="vd-auth-input" value="<?= $escape($registrationValues['phone_number']) ?>" placeholder="09XXXXXXXXX" required maxlength="11" minlength="11" inputmode="numeric" pattern="[0-9]{11}" autocomplete="tel"></div>
          <div class="vd-auth-group">
            <label class="vd-label" for="regEmail">Email Address</label>
            <input type="email" name="email" id="regEmail" class="vd-auth-input"
              value="<?= $escape($registrationValues['email']) ?>" placeholder="email@example.com" required autocomplete="email">
          </div>
          <div class="vd-auth-group">
            <label class="vd-label" for="regPassword">Password</label>
            <div class="vd-auth-input-wrap">
              <input type="password" name="password" id="regPassword" class="vd-auth-input"
                placeholder="Min. 8 characters" required autocomplete="new-password" aria-describedby="regPasswordHint">
              <button type="button" class="vd-pw-toggle" id="toggleRegPw" aria-label="Show password">
                <i class="ti ti-eye" id="regEyeIcon"></i>
              </button>
            </div>
          </div>
          <div class="vd-auth-group">
            <label class="vd-label" for="regConfirmPassword">Confirm Password</label>
            <div class="vd-auth-input-wrap">
              <input type="password" name="confirm_password" id="regConfirmPassword" class="vd-auth-input"
                placeholder="Re-enter password" required autocomplete="new-password" aria-describedby="regPasswordHint">
              <button type="button" class="vd-pw-toggle" id="toggleRegConfirmPw" aria-label="Show password">
                <i class="ti ti-eye" id="regConfirmEyeIcon"></i>
              </button>
            </div>
          </div>

          <ul class="vd-auth-password-requirements vd-register-span-2" id="regPasswordHint" aria-label="Password requirements" aria-live="polite">
            <li data-register-password-rule="length">At least 8 characters</li>
            <li data-register-password-rule="uppercase">One uppercase letter</li>
            <li data-register-password-rule="lowercase">One lowercase letter</li>
            <li data-register-password-rule="number">One number</li>
            <li data-register-password-rule="special">One special character</li>
            <li data-register-password-rule="match">Passwords match</li>
          </ul>

          <div class="vd-terms-consent vd-register-span-2" id="termsConsentGroup">
            <input type="hidden" name="terms_consent_token" value="<?= $escape($termsConsentToken) ?>">
            <input type="checkbox" class="vd-terms-checkbox" id="termsAccepted" name="terms_accepted" value="1" required disabled
              aria-labelledby="termsConsentLabel openSystemTerms" aria-describedby="termsConsentHint termsConsentError">
            <div class="vd-terms-consent-copy">
              <label class="vd-terms-consent-label" id="termsConsentLabel" for="termsAccepted">I agree to the</label>
              <button type="button" class="vd-terms-trigger" id="openSystemTerms" data-bs-toggle="modal" data-bs-target="#systemTermsModal"
                aria-haspopup="dialog" aria-controls="systemTermsModal" aria-expanded="false">Terms and Conditions</button>
            </div>
            <p class="vd-terms-consent-hint" id="termsConsentHint">Open and review the Terms and Conditions before agreeing.</p>
            <p class="vd-terms-consent-error" id="termsConsentError" role="alert" hidden>Please agree to the Terms and Conditions to create your account.</p>
          </div>

          <div class="vd-register-actions vd-register-span-2">
            <button type="button" class="vd-register-back" id="registerBackBtn">Back</button>
            <button type="submit" class="vd-auth-btn" id="registerBtn">Create Account</button>
          </div>
          </section>
        </form>

        <div class="vd-auth-footer">
          Already have an account? <a href="login.php">Sign in</a>
        </div>

        <div class="vd-auth-footer mt-2">
          <a href="../../index.php">← Back to home</a>
        </div>

      </div>
    </div>

  </div>

  <?php require __DIR__ . '/system-terms.php'; ?>

  <script src="../../public/js/identity-input.js?v=<?= filemtime(__DIR__ . '/../../public/js/identity-input.js') ?>"></script>
  <script src="../../public/js/bootstrap.bundle.min.js"></script>
  <script>
    function togglePassword(inputId, iconId) {
      const input = document.getElementById(inputId);
      const icon  = document.getElementById(iconId);
      const isHidden = input.type === 'password';
      input.type     = isHidden ? 'text' : 'password';
      icon.className = isHidden ? 'ti ti-eye-off' : 'ti ti-eye';
    }

    document.getElementById('toggleRegPw').addEventListener('click', function () {
      togglePassword('regPassword', 'regEyeIcon');
    });
    document.getElementById('toggleRegConfirmPw').addEventListener('click', function () {
      togglePassword('regConfirmPassword', 'regConfirmEyeIcon');
    });

    const registerForm = document.getElementById('registerForm');
    function updateRegistrationPasswordRequirements() {
      const password = document.getElementById('regPassword').value;
      const confirmation = document.getElementById('regConfirmPassword').value;
      const state = {
        length: password.length >= 8,
        uppercase: /[A-Z]/.test(password),
        lowercase: /[a-z]/.test(password),
        number: /[0-9]/.test(password),
        special: /[\x21-\x2f\x3a-\x40\x5b-\x60\x7b-\x7e]/.test(password),
        match: password.length > 0 && password === confirmation
      };
      document.querySelectorAll('[data-register-password-rule]').forEach(item => {
        item.classList.toggle('is-met', state[item.dataset.registerPasswordRule]);
      });
      return state;
    }
    ['regPassword', 'regConfirmPassword'].forEach(id => {
      document.getElementById(id).addEventListener('input', updateRegistrationPasswordRequirements);
    });
    updateRegistrationPasswordRequirements();
    const termsAccepted = document.getElementById('termsAccepted');
    const termsConsentGroup = document.getElementById('termsConsentGroup');
    const termsConsentHint = document.getElementById('termsConsentHint');
    const termsConsentError = document.getElementById('termsConsentError');
    const termsModal = document.getElementById('systemTermsModal');
    const termsHeading = document.getElementById('systemTermsModalLabel');
    const termsTrigger = document.getElementById('openSystemTerms');
    const registrationPasswordKey = 'pendingRegistrationPasswords';
    const isEditingRegistration = <?= $isEditingRegistration ? 'true' : 'false' ?>;
    const minimumPatientAge = <?= $minimumPatientAge ?>;
    const latestEligibleBirthdate = <?= json_encode($latestEligibleBirthdate) ?>;
    const birthdateInput = document.getElementById('regBirthdate');
    let termsOpener = termsTrigger;
    let termsModalShown = false;
    let termsEscapePending = false;

    // Do not leave Bootstrap's transition state machine active when the user
    // has requested reduced motion. A zero-duration CSS transition can still
    // make Bootstrap treat the modal as animated for one event-loop turn.
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      termsModal.classList.remove('fade');
    }

    termsModal.addEventListener('show.bs.modal', function (event) {
      termsOpener = event.relatedTarget || document.activeElement || termsTrigger;
      termsTrigger.setAttribute('aria-expanded', 'true');
    });

    termsModal.addEventListener('shown.bs.modal', function () {
      termsModalShown = true;
      termsAccepted.disabled = false;
      termsConsentHint.hidden = true;
      termsConsentGroup.classList.remove('vd-terms-consent-invalid');
      termsConsentError.hidden = true;
      termsAccepted.removeAttribute('aria-invalid');
      termsHeading.focus();

      // Bootstrap ignores hide() while its opening transition is still in
      // progress. Edge can deliver Escape during that small interval even
      // when reduced motion makes the transition visually instantaneous.
      if (termsEscapePending) {
        termsEscapePending = false;
        bootstrap.Modal.getOrCreateInstance(termsModal).hide();
      }
    });

    termsModal.addEventListener('hide.bs.modal', function () {
      termsModalShown = false;
      termsEscapePending = false;
    });

    termsModal.addEventListener('hidden.bs.modal', function () {
      termsTrigger.setAttribute('aria-expanded', 'false');
      if (termsOpener && typeof termsOpener.focus === 'function') {
        termsOpener.focus();
      }
    });

    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && termsModal.classList.contains('show')) {
        event.preventDefault();
        event.stopImmediatePropagation();
        if (termsModalShown) {
          bootstrap.Modal.getOrCreateInstance(termsModal).hide();
        } else {
          termsEscapePending = true;
        }
      }
    }, true);

    termsModal.addEventListener('keydown', function (event) {
      if (event.key !== 'Tab') {
        return;
      }

      const focusable = Array.from(termsModal.querySelectorAll(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
      )).filter(function (element) {
        return element.getClientRects().length > 0 && element.getAttribute('aria-hidden') !== 'true';
      });
      if (!focusable.length) {
        event.preventDefault();
        termsHeading.focus();
        return;
      }

      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && (document.activeElement === first || document.activeElement === termsHeading)) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && (document.activeElement === last || document.activeElement === termsHeading)) {
        event.preventDefault();
        first.focus();
      }
    });

    termsAccepted.addEventListener('change', function () {
      if (termsAccepted.checked) {
        termsAccepted.removeAttribute('aria-invalid');
        termsConsentGroup.classList.remove('vd-terms-consent-invalid');
        termsConsentError.hidden = true;
      }
    });

    // Passwords cannot be reconstructed from the secure server-side hash. Keep
    // them only in this tab while email verification is in progress.
    if (isEditingRegistration) {
      try {
        const savedPasswords = JSON.parse(sessionStorage.getItem(registrationPasswordKey) || 'null');
        if (savedPasswords) {
          document.getElementById('regPassword').value = savedPasswords.password || '';
          document.getElementById('regConfirmPassword').value = savedPasswords.confirmPassword || '';
        }
      } catch (err) {
        // The other registration details are still restored by the server.
      }
    }
    updateRegistrationPasswordRequirements();

    function isRequiredFieldMissing(field) {
      return field.required && !String(field.value).trim();
    }

    const personalStep = document.getElementById('registerPersonalStep');
    const accountStep = document.getElementById('registerAccountStep');
    const registerStepCount = document.getElementById('registerStepCount');
    const registerStepName = document.getElementById('registerStepName');
    const registerProgressBar = document.getElementById('registerProgressBar');
    const registerError = document.getElementById('registerError');

    function showRegisterStep(stepNumber, focusHeading = true) {
      const isAccountStep = stepNumber === 2;
      personalStep.hidden = isAccountStep;
      accountStep.hidden = !isAccountStep;
      registerStepCount.textContent = `Step ${stepNumber} of 2`;
      registerStepName.textContent = isAccountStep ? 'Contact and account' : 'Personal information';
      registerProgressBar.setAttribute('aria-valuenow', String(stepNumber));
      if (focusHeading) {
        document.getElementById(isAccountStep ? 'registerAccountHeading' : 'registerPersonalHeading').focus({ preventScroll: true });
        window.scrollTo(0, 0);
      }
    }

    function validatePersonalStep() {
      const requiredFields = Array.from(personalStep.querySelectorAll('[required]'));
      const missingFields = requiredFields.filter(isRequiredFieldMissing);
      requiredFields.forEach(function (field) {
        const isMissing = missingFields.includes(field);
        field.classList.toggle('vd-auth-input-invalid', isMissing);
        if (isMissing) field.setAttribute('aria-invalid', 'true');
        else field.removeAttribute('aria-invalid');
      });

      if (missingFields.length) {
        showRegisterStep(1, false);
        registerError.textContent = 'Please fill in all required personal information.';
        registerError.classList.remove('d-none');
        missingFields[0].focus();
        return false;
      }

      if (birthdateInput.value > latestEligibleBirthdate) {
        const ageUnit = minimumPatientAge === 1 ? 'year' : 'years';
        showRegisterStep(1, false);
        birthdateInput.classList.add('vd-auth-input-invalid');
        birthdateInput.setAttribute('aria-invalid', 'true');
        registerError.textContent = minimumPatientAge === 0
          ? 'Please enter a valid birthdate.'
          : `Patients must be at least ${minimumPatientAge} ${ageUnit} old to register.`;
        registerError.classList.remove('d-none');
        birthdateInput.focus();
        return false;
      }
      return true;
    }

    document.getElementById('registerNextBtn').addEventListener('click', function () {
      registerError.classList.add('d-none');
      if (validatePersonalStep()) showRegisterStep(2);
    });

    document.getElementById('registerBackBtn').addEventListener('click', function () {
      registerError.classList.add('d-none');
      showRegisterStep(1);
    });

    function clearRequiredError(field) {
      if (!isRequiredFieldMissing(field)) {
        field.classList.remove('vd-auth-input-invalid');
        field.removeAttribute('aria-invalid');
      }
    }

    registerForm.querySelectorAll('[required]').forEach(function (field) {
      field.addEventListener(field.tagName === 'SELECT' ? 'change' : 'input', function () {
        clearRequiredError(field);
      });
    });

    const phoneNumber = document.getElementById('regPhoneNumber');
    phoneNumber.addEventListener('input', function () {
      this.value = this.value.replace(/\D/g, '').slice(0, 11);
    });

    birthdateInput.addEventListener('change', function () {
      const isEligible = this.value === '' || this.value <= latestEligibleBirthdate;
      this.classList.toggle('vd-auth-input-invalid', !isEligible);
      if (isEligible) {
        this.removeAttribute('aria-invalid');
      } else {
        this.setAttribute('aria-invalid', 'true');
      }
    });

    registerForm.addEventListener('submit', async function (e) {
      e.preventDefault();

      const btn   = document.getElementById('registerBtn');
      const errEl = document.getElementById('registerError');
      const sucEl = document.getElementById('registerSuccess');
      errEl.classList.add('d-none');
      sucEl.classList.add('d-none');

      if (!validatePersonalStep()) return;
      if (accountStep.hidden) {
        showRegisterStep(2);
        return;
      }

      const formData = new FormData(this);
      const pw       = formData.get('password');
      const cpw      = formData.get('confirm_password');

      const requiredFields = Array.from(accountStep.querySelectorAll('[required]'));
      const missingFields = requiredFields.filter(isRequiredFieldMissing);

      requiredFields.forEach(function (field) {
        const isMissing = missingFields.includes(field);
        field.classList.toggle('vd-auth-input-invalid', isMissing);
        if (isMissing) {
          field.setAttribute('aria-invalid', 'true');
        } else {
          field.removeAttribute('aria-invalid');
        }
      });

      if (missingFields.length) {
        errEl.textContent = 'Please fill in all required fields.';
        errEl.classList.remove('d-none');
        missingFields[0].focus();
        return;
      }

      if (!/^\d{11}$/.test(phoneNumber.value)) {
        phoneNumber.classList.add('vd-auth-input-invalid');
        phoneNumber.setAttribute('aria-invalid', 'true');
        errEl.textContent = 'Contact number must contain exactly 11 digits.';
        errEl.classList.remove('d-none');
        phoneNumber.focus();
        return;
      }

      if (pw !== cpw) {
        errEl.textContent = 'Passwords do not match.';
        errEl.classList.remove('d-none');
        return;
      }

      const passwordState = updateRegistrationPasswordRequirements();
      if (!passwordState.length || !passwordState.uppercase || !passwordState.lowercase || !passwordState.number || !passwordState.special) {
        errEl.textContent = 'Complete all password requirements.';
        errEl.classList.remove('d-none');
        return;
      }

      if (!termsAccepted.checked) {
        termsConsentGroup.classList.add('vd-terms-consent-invalid');
        termsAccepted.setAttribute('aria-invalid', 'true');
        termsConsentError.textContent = termsAccepted.disabled
          ? 'Open and review the Terms and Conditions before creating your account.'
          : 'Please agree to the Terms and Conditions to create your account.';
        termsConsentError.hidden = false;
        (termsAccepted.disabled ? termsTrigger : termsAccepted).focus();
        return;
      }

      formData.append('action', 'sendRegisterOTP');
      LoadingUI.setButton(btn, true, 'Sending code…');

      try {
        const res    = await fetch(<?= json_encode(vdAppUrl('apps/controllers/userController.php'), JSON_UNESCAPED_SLASHES) ?>, {
          method: 'POST', body: formData
        });
        const result = await res.json();

        if (result.success) {
          try {
            sessionStorage.setItem(registrationPasswordKey, JSON.stringify({
              password: pw,
              confirmPassword: cpw
            }));
            if (!result.resumed) {
              sessionStorage.setItem('registerOtpResendAvailableAt', String(Date.now() + 60000));
            }
          } catch (err) {
            // Registration can continue even when browser storage is disabled.
          }
          sucEl.textContent = result.message + ' Redirecting…';
          sucEl.classList.remove('d-none');
          const email = formData.get('email');
          setTimeout(() => {
            window.location.href = <?= json_encode(vdAppUrl('apps/views/verify-register.php?email='), JSON_UNESCAPED_SLASHES) ?> + encodeURIComponent(email);
          }, 1500);
        } else {
          errEl.textContent = result.message;
          errEl.classList.remove('d-none');
          LoadingUI.setButton(btn, false);
        }
      } catch (err) {
        errEl.textContent = 'Network error. Please try again.';
        errEl.classList.remove('d-none');
        LoadingUI.setButton(btn, false);
      }
    });
  </script>

</body>
</html>
