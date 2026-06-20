<?php
/**
 * GILMOR ENGINEERING — Inquiry / Contact Form API
 * POST /api/inquiry.php
 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); exit; }

require_once __DIR__ . '/../includes/helpers.php';

$body    = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$ip      = client_ip();

$name    = trim($body['name']    ?? '');
$email   = trim($body['email']   ?? '');
$phone   = trim($body['phone']   ?? '');
$subject = trim($body['subject'] ?? 'Website Inquiry');
$message = trim($body['message'] ?? '');
$channel = trim($body['channel'] ?? 'website');

// ── Rate limit ────────────────────────────────────────────────
if (!check_rate_limit('inquiry_submit', $ip, RATE_INQUIRY)) {
    respond(false, 'Too many submissions. Please wait a moment.', [], 429);
}

// ── Validate ──────────────────────────────────────────────────
$errors = require_fields(
    ['name'=>$name,'email'=>$email,'message'=>$message],
    ['name','email','message']
);
if ($email && !is_valid_email($email))  $errors['email']   = 'Invalid email address.';
if (strlen($message) < 10)              $errors['message'] = 'Message must be at least 10 characters.';

if (!empty($errors)) {
    respond(false, 'Please correct the errors below.', ['errors' => $errors], 422);
}

$allowed_channels = ['website','chat','phone','email'];
if (!in_array($channel, $allowed_channels, true)) $channel = 'website';

// ── Persist ───────────────────────────────────────────────────
try {
    DB::begin();

    $contact_id = upsert_contact($name, $email, $phone, 'inquiry', $ip);

    $inq_id = DB::insert(
        "INSERT INTO inquiries (contact_id, channel, subject, message, ip_address)
         VALUES (?,?,?,?,?)",
        [$contact_id, $channel, h($subject), h($message), $ip]
    );

    audit('inquiry_submit', null, 'inquiries', $inq_id,
          ['contact_id' => $contact_id, 'channel' => $channel]);

    DB::commit();
} catch (Throwable $e) {
    DB::rollback();
    error_log('Inquiry error: ' . $e->getMessage());
    respond(false, 'Server error. Please try again.', [], 500);
}

// ── Emails ────────────────────────────────────────────────────
$c_body = mail_template('Message Received', "
<p>Dear " . h($name) . ",</p>
<p>Thank you for contacting <strong>Gilmor Engineering (Nigeria) Limited</strong>.
   We have received your message and will respond within <strong>24 business hours</strong>.</p>
<table>
  <tr><td>Subject</td><td>" . h($subject) . "</td></tr>
  <tr><td>Your Message</td><td>" . nl2br(h($message)) . "</td></tr>
</table>
");
send_mail($email, 'We received your message — Gilmor Engineering', $c_body);

$a_body = mail_template('New Website Inquiry', "
<p>New inquiry submitted via the website.</p>
<table>
  <tr><td>Name</td><td>" . h($name) . "</td></tr>
  <tr><td>Email</td><td>" . h($email) . "</td></tr>
  <tr><td>Phone</td><td>" . h($phone ?: '—') . "</td></tr>
  <tr><td>Channel</td><td>{$channel}</td></tr>
  <tr><td>Subject</td><td>" . h($subject) . "</td></tr>
  <tr><td>Message</td><td>" . nl2br(h($message)) . "</td></tr>
</table>
<a href='https://yourdomain.com/admin/' class='btn'>View in Admin Panel</a>
");
send_mail(MAIL_ADMIN, 'New Inquiry — ' . h($name), $a_body);

respond(true, 'Your message has been received. We will respond within 24 hours. Thank you!');
