<?php
/**
 * GILMOR ENGINEERING — Cost Estimate API
 * POST /api/estimate.php
 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); exit; }

require_once __DIR__ . '/../includes/helpers.php';

$body     = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$ip       = client_ip();

$svc_slug = trim($body['service']  ?? '');
$scale    = trim($body['scale']    ?? '');
$state_nm = trim($body['state']    ?? '');
$timeline = trim($body['timeline'] ?? 'standard');
// Optional contact info (for MIS lead capture)
$c_name   = trim($body['name']     ?? '');
$c_email  = trim($body['email']    ?? '');

// ── Rate limit ────────────────────────────────────────────────
if (!check_rate_limit('estimate_req', $ip, RATE_ESTIMATE)) {
    respond(false, 'Too many requests. Please slow down.', [], 429);
}

// ── Validate ──────────────────────────────────────────────────
$valid_scales    = ['small', 'medium', 'large', 'mega'];
$valid_timelines = ['standard', 'accelerated', 'flexible'];

if (!$svc_slug || !$scale || !$state_nm) {
    respond(false, 'Service, scale, and state are required.', [], 422);
}
if (!in_array($scale, $valid_scales, true)) {
    respond(false, 'Invalid project scale.', [], 422);
}
if (!in_array($timeline, $valid_timelines, true)) {
    $timeline = 'standard';
}

// ── Lookup service & state ────────────────────────────────────
$svc = DB::one("SELECT id, name FROM services WHERE slug = ? AND is_active = 1", [$svc_slug]);
if (!$svc) {
    respond(false, 'Unknown service slug.', [], 422);
}

$state = DB::one("SELECT id, cost_index FROM nigerian_states WHERE name = ?", [$state_nm]);
if (!$state) {
    $state = DB::one("SELECT id, cost_index FROM nigerian_states WHERE name='Other'");
}

// ── Rate table (₦ base at FCT, standard timeline) ────────────
$BASE = [
    'civil'      => ['small'=>[15e6,40e6],  'medium'=>[40e6,120e6],  'large'=>[120e6,400e6],  'mega'=>[400e6,2e9]],
    'electrical' => ['small'=>[5e6,15e6],   'medium'=>[15e6,50e6],   'large'=>[50e6,180e6],   'mega'=>[180e6,600e6]],
    'water'      => ['small'=>[10e6,30e6],  'medium'=>[30e6,90e6],   'large'=>[90e6,280e6],   'mega'=>[280e6,900e6]],
    'building'   => ['small'=>[20e6,60e6],  'medium'=>[60e6,200e6],  'large'=>[200e6,700e6],  'mega'=>[700e6,3e9]],
    'roads'      => ['small'=>[30e6,80e6],  'medium'=>[80e6,300e6],  'large'=>[300e6,1e9],    'mega'=>[1e9,5e9]],
    'pm'         => ['small'=>[2e6,6e6],    'medium'=>[6e6,20e6],    'large'=>[20e6,60e6],    'mega'=>[60e6,200e6]],
];

$t_mult = ['standard' => 1.00, 'accelerated' => 1.15, 'flexible' => 0.95][$timeline];
$l_mult = (float)$state['cost_index'];

[$base_lo, $base_hi] = $BASE[$svc_slug][$scale];
$est_low  = (int)round($base_lo * $l_mult * $t_mult);
$est_high = (int)round($base_hi * $l_mult * $t_mult);

// ── Format helper ─────────────────────────────────────────────
$fmt = function(int $n): string {
    if ($n >= 1_000_000_000) return '₦' . number_format($n / 1e9, 1) . 'B';
    return '₦' . number_format($n / 1e6, 0) . 'M';
};

$breakdown = [
    ['label' => 'Labour (≈35%)',                'pct' => .35],
    ['label' => 'Materials (≈45%)',             'pct' => .45],
    ['label' => 'Equipment & Logistics (≈12%)', 'pct' => .12],
    ['label' => 'Management & Overhead (≈8%)',  'pct' => .08],
];

$breakdown_out = array_map(fn($r) => [
    'label'    => $r['label'],
    'low_fmt'  => $fmt((int)($est_low  * $r['pct'])),
    'high_fmt' => $fmt((int)($est_high * $r['pct'])),
], $breakdown);

// ── Persist (MIS data capture) ────────────────────────────────
$contact_id = null;
if ($c_email && is_valid_email($c_email)) {
    $contact_id = upsert_contact($c_name ?: 'Estimate Request', $c_email, '', 'estimate', $ip);
}

DB::insert(
    "INSERT INTO estimates
       (contact_id, service_id, state_id, project_scale, timeline_pref, timeline_mult, est_low, est_high, ip_address)
     VALUES (?,?,?,?,?,?,?,?,?)",
    [$contact_id, $svc['id'], $state['id'], $scale, $timeline, $t_mult, $est_low, $est_high, $ip]
);

audit('estimate_req', null, 'estimates', 0, [
    'service' => $svc_slug, 'scale' => $scale, 'state' => $state_nm,
]);

respond(true, 'Estimate calculated.', [
    'service'     => $svc['name'],
    'scale'       => $scale,
    'state'       => $state_nm,
    'timeline'    => $timeline,
    'est_low'     => $est_low,
    'est_high'    => $est_high,
    'range_fmt'   => $fmt($est_low) . ' – ' . $fmt($est_high),
    'est_low_fmt' => $fmt($est_low),
    'est_high_fmt'=> $fmt($est_high),
    'breakdown'   => $breakdown_out,
    'note'        => 'Preliminary estimate. Final pricing requires site assessment.',
]);
