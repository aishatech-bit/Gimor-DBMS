<?php
require_once __DIR__ . '/backend/includes/helpers.php';
session_safe();

if (!empty($_SESSION['admin_id']) && empty($_SESSION['user_id'])) {
    header('Location: backend/admin/index.php');
    exit;
}

$services = DB::all("SELECT id, name FROM services WHERE is_active = 1 ORDER BY sort_order");
$tab = $_GET['tab'] ?? 'signup';
if (!in_array($tab, ['login', 'signup', 'book'], true)) {
    $tab = 'signup';
}
$errors = [];
$success = '';
$notify = '';

if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    unset($_SESSION['user_id'], $_SESSION['user'], $_SESSION['user_last_active']);
    session_regenerate_id(true);
    header('Location: portal.php?tab=login&logged_out=1');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['_action'] ?? '';

    if ($action === 'login') {
        $identity = trim($_POST['identity'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($identity === '' || $password === '') {
            $errors['login'] = 'Please enter your email or username and password.';
        } else {
            $admin = find_admin_user($identity);
            if ($admin && password_verify($password, $admin['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['admin_id']    = $admin['id'];
                $_SESSION['admin']       = $admin;
                $_SESSION['last_active'] = time();
                DB::run("UPDATE admin_users SET last_login = NOW() WHERE id = ?", [$admin['id']]);
                audit('login_success', $admin['id']);
                header('Location: backend/admin/index.php');
                exit;
            }

            $contact = authenticate_contact($identity, $password);
            if ($contact) {
                $_SESSION['user_id'] = $contact['id'];
                $_SESSION['user'] = [
                    'id' => $contact['id'],
                    'full_name' => $contact['full_name'],
                    'email' => $contact['email'],
                    'phone' => $contact['phone'],
                ];
                $_SESSION['user_last_active'] = time();
                $success = 'Welcome back, ' . h(explode(' ', $contact['full_name'])[0]) . '!';
                $tab = 'book';
            } else {
                $errors['login'] = 'Invalid credentials. If you do not have an account, please sign up.';
            }
        }
    }

    if ($action === 'signup') {
        $full_name = trim($_POST['full_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if ($full_name === '') {
            $errors['full_name'] = 'Full name is required.';
        }
        if ($email === '' || !is_valid_email($email)) {
            $errors['email'] = 'Please enter a valid email address.';
        }
        if ($phone === '' || !is_valid_nigerian_phone($phone)) {
            $errors['phone'] = 'Please enter a valid Nigerian phone number.';
        }
        if (strlen($password) < 8) {
            $errors['password'] = 'Password must be at least 8 characters.';
        }
        if ($password !== $confirm) {
            $errors['confirm_password'] = 'Passwords do not match.';
        }

        if (empty($errors)) {
            $existingAdmin = find_admin_user($email);
            if ($existingAdmin) {
                $errors['email'] = 'This email is reserved for admin access. Please sign in instead.';
            } else {
                $existingContact = contact_by_email($email);
                if ($existingContact && !empty($existingContact['password_hash'])) {
                    $errors['email'] = 'An account already exists with this email. Please log in.';
                }
            }
        }

        if (empty($errors)) {
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $contactId = upsert_contact($full_name, $email, $phone, 'booking', client_ip(), $passwordHash);
            $contact = contact_by_email($email);
            $_SESSION['user_id'] = $contactId;
            $_SESSION['user'] = [
                'id' => $contactId,
                'full_name' => $full_name,
                'email' => $email,
                'phone' => $phone,
            ];
            $_SESSION['user_last_active'] = time();
            $success = 'Account created successfully. You can now book your consultation.';
            $tab = 'book';
        }
    }

    if ($action === 'book') {
        if (empty($_SESSION['user_id'])) {
            header('Location: portal.php?tab=login');
            exit;
        }

        $serviceId = (int)($_POST['service_id'] ?? 0);
        $preferredDate = trim($_POST['preferred_date'] ?? '');
        $timeSlot = trim($_POST['time_slot'] ?? '');
        $message = trim($_POST['message'] ?? '');

        if (!$serviceId) {
            $errors['service_id'] = 'Please select a service.';
        }
        if ($preferredDate === '') {
            $errors['preferred_date'] = 'Please choose a preferred date.';
        }
        if ($timeSlot === '') {
            $errors['time_slot'] = 'Please choose a time slot.';
        }

        if (empty($errors)) {
            $contactId = (int)$_SESSION['user_id'];
            $contact = contact_by_email($_SESSION['user']['email']);
            if ($contact) {
                upsert_contact($contact['full_name'], $contact['email'], $contact['phone'], 'booking', client_ip());
            }
            DB::run(
                "INSERT INTO bookings (contact_id, service_id, preferred_date, time_slot, message, status)
                 VALUES (?, ?, ?, ?, ?, 'pending')",
                [$contactId, $serviceId, $preferredDate, $timeSlot, h($message)]
            );
            audit('booking_submit', null, 'bookings', 0, ['contact_id' => $contactId, 'service_id' => $serviceId, 'preferred_date' => $preferredDate, 'time_slot' => $timeSlot]);
            $success = 'Your consultation request has been submitted. Our team will contact you to confirm the slot.';
        }
    }
}

$user = $_SESSION['user'] ?? null;
if ($user) {
    $tab = 'book';
    $userBookings = DB::all(
        "SELECT b.*, s.name AS service_name
         FROM bookings b
         JOIN services s ON s.id = b.service_id
         WHERE b.contact_id = ?
         ORDER BY b.created_at DESC
         LIMIT 8",
        [$_SESSION['user_id']]
    );
} else {
    $userBookings = [];
}

$loggedOut = isset($_GET['logged_out']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Consultation Portal — Gilmor Engineering</title>
<style>
  :root { --red:#C8102E; --dark:#101010; --mid:#4d4d4d; --light:#f7f7f7; --white:#fff; --border:#e1e1e1; }
  *{box-sizing:border-box;}
  body{margin:0;font-family:'Barlow',sans-serif;background:#f3f3f3;color:var(--dark);}
  .page-wrap{max-width:1100px;margin:0 auto;padding:28px;}
  .topbar{display:flex;justify-content:space-between;align-items:center;padding:22px 0;}
  .brand{font-size:22px;font-weight:800;letter-spacing:1px;}
  .brand span{color:var(--red);}
  .tabs{display:flex;gap:8px;margin-top:20px;}
  .tab{padding:12px 18px;border:1px solid var(--border);background:var(--white);color:var(--mid);cursor:pointer;text-transform:uppercase;font-size:12px;font-weight:700;}
  .tab.active{border-color:var(--red);color:var(--red);}
  .card{background:var(--white);border:1px solid var(--border);border-radius:12px;overflow:hidden;}
  .card-body{padding:28px;}
  .section-title{font-size:28px;font-weight:800;margin-bottom:10px;}
  .section-desc{color:var(--mid);line-height:1.8;margin-bottom:22px;}
  .form-row{margin-bottom:18px;}
  label{display:block;font-size:12px;font-weight:700;margin-bottom:8px;color:var(--mid);}
  input, select, textarea{width:100%;padding:12px 14px;border:1px solid var(--border);border-radius:8px;font-size:14px;outline:none;}
  input:focus, select:focus, textarea:focus{border-color:var(--red);}
  button{background:var(--red);color:#fff;border:none;padding:13px 20px;border-radius:8px;font-size:14px;font-weight:700;cursor:pointer;}
  .small-note{font-size:13px;color:var(--mid);margin-top:4px;}
  .alert{padding:16px 18px;border-radius:10px;margin-bottom:18px;}
  .alert.success{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;}
  .alert.error{background:#fef2f2;color:#991b1b;border:1px solid #fecaca;}
  .link-muted{color:var(--mid);text-decoration:none;font-size:13px;}
  .booking-list{margin-top:24px;}
  .booking-item{border:1px solid var(--border);padding:16px 18px;border-radius:10px;margin-bottom:14px;background:#fafafa;}
  .booking-item strong{color:var(--dark);}
  .footer{margin-top:30px;padding:18px 0;font-size:13px;color:var(--mid);display:flex;flex-wrap:wrap;justify-content:space-between;gap:10px;}
  .footer a{color:var(--red);text-decoration:none;}
</style>
</head>
<body>
<div class="page-wrap">
  <div class="topbar">
    <div class="brand">G<span>ilmor</span> Engineering</div>
    <div><a href="index.php" class="link-muted">Return to Home</a></div>
  </div>

  <div class="card">
    <div class="card-body">
      <div class="section-title">Consultation Portal</div>
      <div class="section-desc">Create an account, sign in, and book your free consultation directly from one portal. If you are an admin, sign in with the same form to access the admin dashboard.</div>

      <div class="tabs">
        <div class="tab <?= $tab === 'signup' ? 'active' : '' ?>" onclick="location.href='portal.php?tab=signup'">Sign Up</div>
        <div class="tab <?= $tab === 'login' ? 'active' : '' ?>" onclick="location.href='portal.php?tab=login'">Sign In</div>
        <div class="tab <?= $tab === 'book' ? 'active' : '' ?>" onclick="location.href='portal.php?tab=book'">Book Consultation</div>
      </div>

      <?php if ($loggedOut): ?>
        <div class="alert success">You have been logged out successfully.</div>
      <?php endif; ?>
      <?php if ($success): ?>
        <div class="alert success"><?= h($success) ?></div>
      <?php endif; ?>
      <?php if (!empty($errors)): ?>
        <div class="alert error"><?= h(array_values($errors)[0]) ?></div>
      <?php endif; ?>

      <?php if ($tab === 'signup'): ?>
        <form method="POST">
          <input type="hidden" name="_action" value="signup">
          <div class="form-row"><label>Full Name</label><input type="text" name="full_name" value="<?= h($_POST['full_name'] ?? '') ?>" required></div>
          <div class="form-row"><label>Email</label><input type="email" name="email" value="<?= h($_POST['email'] ?? '') ?>" required></div>
          <div class="form-row"><label>Phone</label><input type="tel" name="phone" value="<?= h($_POST['phone'] ?? '') ?>" placeholder="08012345678" required></div>
          <div class="form-row"><label>Password</label><input type="password" name="password" required></div>
          <div class="form-row"><label>Confirm Password</label><input type="password" name="confirm_password" required></div>
          <button type="submit">Create Account & Book</button>
        </form>
        <p class="small-note">Already have an account? <a href="portal.php?tab=login">Sign in here</a>.</p>
      <?php elseif ($tab === 'login'): ?>
        <form method="POST">
          <input type="hidden" name="_action" value="login">
          <div class="form-row"><label>Email or Username</label><input type="text" name="identity" value="<?= h($_POST['identity'] ?? '') ?>" required></div>
          <div class="form-row"><label>Password</label><input type="password" name="password" required></div>
          <button type="submit">Sign In</button>
        </form>
        <p class="small-note">New here? <a href="portal.php?tab=signup">Create an account</a> to book a consultation.</p>
      <?php else: ?>
        <?php if (!$user): ?>
          <div class="alert error">Please sign in or sign up first to book a consultation.</div>
        <?php endif; ?>
        <?php if ($user): ?>
          <form method="POST">
            <input type="hidden" name="_action" value="book">
            <div class="form-row"><label>Service</label><select name="service_id" required><option value="">Select a service</option><?php foreach ($services as $service): ?><option value="<?= $service['id'] ?>" <?= ((int)($_POST['service_id'] ?? 0) === (int)$service['id']) ? 'selected' : '' ?>><?= h($service['name']) ?></option><?php endforeach; ?></select></div>
            <div class="form-row"><label>Preferred Date</label><input type="date" name="preferred_date" value="<?= h($_POST['preferred_date'] ?? '') ?>" required></div>
            <div class="form-row"><label>Preferred Time Slot</label><input type="text" name="time_slot" value="<?= h($_POST['time_slot'] ?? '') ?>" placeholder="10:00 AM - 12:00 PM" required></div>
            <div class="form-row"><label>Tell us about your project</label><textarea name="message" rows="5" placeholder="Briefly describe your goals or concerns."><?= h($_POST['message'] ?? '') ?></textarea></div>
            <button type="submit">Submit Booking Request</button>
          </form>

          <?php if ($userBookings): ?>
            <div class="booking-list">
              <h3>Your Recent Bookings</h3>
              <?php foreach ($userBookings as $booking): ?>
                <div class="booking-item">
                  <div><strong>Service:</strong> <?= h($booking['service_name']) ?></div>
                  <div><strong>Date:</strong> <?= h($booking['preferred_date']) ?></div>
                  <div><strong>Slot:</strong> <?= h($booking['time_slot']) ?></div>
                  <div><strong>Status:</strong> <?= h($booking['status']) ?></div>
                  <?php if (!empty($booking['message'])): ?><div><strong>Note:</strong> <?= h($booking['message']) ?></div><?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      <?php endif; ?>

    </div>
  </div>

  <div class="footer">
    <div>Need help? Call us: +234-80-97000600</div>
    <div><a href="index.php#contact">Contact</a> · <a href="index.php">Back to Welcome</a></div>
  </div>
</div>
</body>
</html>