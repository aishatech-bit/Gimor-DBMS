<?php
/**
 * GILMOR ENGINEERING — Booking API
 * POST /api/booking.php
 *
 * Accepts JSON or form-encoded body.
 * Returns JSON: { success, message, data }
 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); exit; }

require_once __DIR__ . '/../includes/helpers.php';

// ── Parse request ─────────────────────────────────────────────
$raw  = file_get_contents('php://input');
$body = json_decode($raw, true) ?? $_POST;

$name     = trim($body['name']      ?? '');
$email    = trim($body['email']     ?? '');
$phone    = trim($body['phone']     ?? '');
$service  = trim($body['service']   ?? '');
$slot     = trim($body['time_slot'] ?? '');
$message  = trim($body['message']   ?? '');
$ip       = client_ip();

// ── Rate limit ────────────────────────────────────────────────
if (!check_rate_limit('booking_submit', $ip, RATE_BOOKING)) {
    respond(false, 'Too many requests. Please wait before submitting again.', [], 429);
}

// ── Validate ──────────────────────────────────────────────────
$errors = require_fields(['name'=>$name,'email'=>$email,'phone'=>$phone,'service'=>$service],
                          ['name','email','phone','service']);

if ($email && !is_valid_email($email))
    $errors['email'] = 'Please enter a valid email address.';

if ($phone && !is_valid_nigerian_phone($phone))
    $errors['phone'] = 'Please enter a valid Nigerian phone number (e.g. 08012345678).';

if (!empty($errors)) {
    respond(false, 'Please correct the highlighted fields.', ['errors' => $errors], 422);
}

// ── Resolve service ──────────────────────────────────────────
// Accept either the full service name OR the slug
$svc = DB::one(
    "SELECT id, name FROM services WHERE (name = ? OR slug = ?) AND is_active = 1",
    [$service, $service]
);
if (!$svc) {
    respond(false, 'Invalid service selected. Please choose from the list.', [], 422);
}

// ── Persist ───────────────────────────────────────────────────
try {
    DB::begin();

    $contact_id = upsert_contact($name, $email, $phone, 'booking', $ip);

    $booking_id = DB::insert(
        "INSERT INTO bookings
           (contact_id, service_id, preferred_date, time_slot, message, status)
         VALUES (?, ?, CURDATE(), ?, ?, 'pending')",
        [$contact_id, $svc['id'], $slot ?: null, h($message)]
    );

    audit('booking_submit', null, 'bookings', $booking_id, [
        'contact_id' => $contact_id,
        'service'    => $svc['name'],
        'time_slot'  => $slot,
    ]);

    DB::commit();

} catch (Throwable $e) {
    DB::rollback();
    error_log('Booking error: ' . $e->getMessage());
    respond(false, 'A server error occurred. Please try again or call us directly.', [], 500);
}

$ref = 'GEL-' . str_pad($booking_id, 5, '0', STR_PAD_LEFT);

// ── Send emails ───────────────────────────────────────────────
// Client confirmation
$client_html = mail_template('Booking Received!', "
<p>Dear " . h($name) . ",</p>
<p>Thank you for booking a consultation with <strong>Gilmor Engineering (Nigeria) Limited</strong>.
   Our team will contact you within <strong>2 business hours</strong> to confirm your slot.</p>
<table>
  <tr><td>Booking Reference</td><td><strong>{$ref}</strong></td></tr>
  <tr><td>Service</td><td>" . h($svc['name']) . "</td></tr>
  <tr><td>Time Slot</td><td>" . h($slot ?: 'To be confirmed') . "</td></tr>
</table>
<p>If you need to reach us urgently, please reply to this email or call our office.</p>
");
send_mail($email, "Booking Confirmed — Gilmor Engineering [{$ref}]", $client_html);

// Admin alert
$admin_html = mail_template('New Consultation Booking', "
<p>A new booking has been submitted via the website.</p>
<table>
  <tr><td>Reference</td><td><strong>{$ref}</strong></td></tr>
  <tr><td>Name</td><td>" . h($name) . "</td></tr>
  <tr><td>Email</td><td>" . h($email) . "</td></tr>
  <tr><td>Phone</td><td>" . h($phone) . "</td></tr>
  <tr><td>Service</td><td>" . h($svc['name']) . "</td></tr>
  <tr><td>Time Slot</td><td>" . h($slot ?: '—') . "</td></tr>
  <tr><td>Message</td><td>" . nl2br(h($message)) . "</td></tr>
  <tr><td>IP Address</td><td>{$ip}</td></tr>
</table>
<a href='https://yourdomain.com/admin/' class='btn'>Open in Admin Panel</a>
");
send_mail(MAIL_ADMIN, "New Booking {$ref} — " . h($name), $admin_html);

// Mark email as sent
DB::run("UPDATE bookings SET email_sent=1 WHERE id=?", [$booking_id]);

respond(true, 'Your booking has been received! We will contact you within 2 business hours.', [
    'booking_ref' => $ref,
]);
