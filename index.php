<?php
/**
 * GILMOR ENGINEERING — MIS Admin Dashboard
 * admin/index.php
 *
 * Pages: dashboard | bookings | estimates | contacts | inquiries | reports
 */
require_once __DIR__ . '/../includes/helpers.php';
require_login();

$me   = admin();
$page = preg_replace('/[^a-z]/', '', $_GET['page'] ?? 'dashboard');
$pages = ['dashboard','bookings','estimates','contacts','inquiries','reports'];
if (!in_array($page, $pages, true)) $page = 'dashboard';

// ── Handle POST actions ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['_action'] ?? '';

    if ($act === 'update_booking' && can('bookings')) {
        $id     = (int)($_POST['id'] ?? 0);
        $status = $_POST['status'] ?? '';
        $notes  = h($_POST['staff_notes'] ?? '');
        $ok_s   = ['pending','confirmed','completed','cancelled','no_show'];
        if ($id && in_array($status, $ok_s, true)) {
            DB::run(
                "UPDATE bookings SET status=?, staff_notes=?,
                 confirmed_at=IF(?='confirmed' AND confirmed_at IS NULL, NOW(), confirmed_at),
                 completed_at=IF(?='completed' AND completed_at IS NULL, NOW(), completed_at)
                 WHERE id=?",
                [$status, $notes, $status, $status, $id]
            );
            audit('booking_update', $me['id'], 'bookings', $id,
                  ['status'=>$status]);
            header("Location: index.php?page=bookings&ok=1"); exit;
        }
    }

    if ($act === 'reply_inquiry' && can('inquiries')) {
        $id    = (int)($_POST['id'] ?? 0);
        $reply = h($_POST['reply_text'] ?? '');
        $inq   = DB::one(
            "SELECT i.*, c.email, c.full_name FROM inquiries i
             JOIN contacts c ON c.id=i.contact_id WHERE i.id=?", [$id]
        );
        if ($inq && $reply) {
            DB::run(
                "UPDATE inquiries SET status='replied', reply_text=?, replied_at=NOW() WHERE id=?",
                [$reply, $id]
            );
            $html = mail_template('Response from Gilmor Engineering', "
<p>Dear " . h($inq['full_name']) . ",</p>
<p>Thank you for contacting us. Here is our response:</p>
<p style='background:#f9f9f9;padding:16px;'>{$reply}</p>
<p>If you have further questions, please don't hesitate to contact us.</p>
");
            send_mail($inq['email'], 'Re: ' . h($inq['subject']), $html);
            audit('inquiry_reply', $me['id'], 'inquiries', $id);
            header("Location: index.php?page=inquiries&ok=1"); exit;
        }
    }
}

// ── Data for each page ────────────────────────────────────────
$data = [];

if ($page === 'dashboard') {
    $data['kpi'] = DB::one(
        "SELECT
            (SELECT COUNT(*) FROM bookings) AS total_bookings,
            (SELECT COUNT(*) FROM bookings WHERE status='pending') AS pending_bookings,
            (SELECT COUNT(*) FROM bookings WHERE DATE(created_at)=CURDATE()) AS bookings_today,
            (SELECT COUNT(*) FROM contacts) AS total_contacts,
            (SELECT COUNT(*) FROM estimates) AS total_estimates,
            (SELECT COUNT(*) FROM inquiries WHERE status='new') AS new_inquiries,
            (SELECT COUNT(*) FROM contacts WHERE DATE(created_at)>=DATE_SUB(CURDATE(),INTERVAL 30 DAY)) AS new_contacts_30d"
    ) ?? [];
    $data['recent_bookings'] = DB::all(
        "SELECT
            b.id, b.status, b.time_slot, b.preferred_date,
            b.message, b.staff_notes, b.created_at, b.email_sent,
            c.full_name, c.email, c.phone,
            s.name AS service, s.slug AS service_slug
         FROM bookings b
         JOIN contacts c ON c.id=b.contact_id
         JOIN services s ON s.id=b.service_id
         ORDER BY b.created_at DESC LIMIT 10"
    );
    $data['service_dist'] = DB::all(
        "SELECT s.name, COUNT(b.id) AS cnt
         FROM services s LEFT JOIN bookings b ON b.service_id=s.id
         GROUP BY s.id,s.name ORDER BY cnt DESC"
    );
    $data['pipeline'] = DB::all(
        "SELECT
            DATE_FORMAT(b.created_at,'%Y-%m') AS month,
            COUNT(*) AS total,
            SUM(b.status='pending') AS pending,
            SUM(b.status='confirmed') AS confirmed,
            SUM(b.status='completed') AS completed,
            SUM(b.status='cancelled') AS cancelled
         FROM bookings b
         GROUP BY DATE_FORMAT(b.created_at,'%Y-%m')
         ORDER BY month DESC LIMIT 6"
    );
}

if ($page === 'bookings') {
    $where  = ['1=1'];
    $params = [];
    $status = $_GET['status'] ?? '';
    $q      = trim($_GET['q'] ?? '');
    if ($status) { $where[] = 'b.status=?';  $params[] = $status; }
    if ($q)      {
        $where[] = '(c.full_name LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%");
    }
    $sql = "SELECT b.*, c.full_name, c.email, c.phone, s.name AS service_name
            FROM bookings b
            JOIN contacts c ON c.id=b.contact_id
            JOIN services  s ON s.id=b.service_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY b.created_at DESC LIMIT 150";
    $data['bookings'] = DB::all($sql, $params);
}

if ($page === 'estimates') {
    $data['estimates'] = DB::all(
        "SELECT e.*, c.full_name, c.email,
                s.name AS service_name, ns.name AS state_name
         FROM estimates e
         LEFT JOIN contacts c ON c.id=e.contact_id
         JOIN services s         ON s.id=e.service_id
         JOIN nigerian_states ns  ON ns.id=e.state_id
         ORDER BY e.created_at DESC LIMIT 200"
    );
}

if ($page === 'contacts') {
    $data['contacts'] = DB::all(
        "SELECT c.*,
                COUNT(DISTINCT b.id) AS total_bookings,
                COUNT(DISTINCT e.id) AS total_estimates,
                COUNT(DISTINCT i.id) AS total_inquiries
         FROM contacts c
         LEFT JOIN bookings b  ON b.contact_id=c.id
         LEFT JOIN estimates e ON e.contact_id=c.id
         LEFT JOIN inquiries i ON i.contact_id=c.id
         GROUP BY c.id ORDER BY c.lead_score DESC, c.created_at DESC LIMIT 200"
    );
}

if ($page === 'inquiries') {
    $data['inquiries'] = DB::all(
        "SELECT i.*, c.full_name, c.email
         FROM inquiries i
         LEFT JOIN contacts c ON c.id=i.contact_id
         ORDER BY FIELD(i.status,'new','read','replied','closed'), i.created_at DESC
         LIMIT 200"
    );
}

if ($page === 'reports') {
    $data['demand']   = DB::all(
        "SELECT
            s.name AS service,
            e.project_scale AS scale,
            ns.name AS state,
            COUNT(*) AS requests,
            ROUND(AVG(e.est_low)) AS avg_low,
            ROUND(AVG(e.est_high)) AS avg_high,
            SUM(e.converted) AS conversions,
            ROUND(SUM(e.converted)/COUNT(*)*100,1) AS conv_rate_pct
         FROM estimates e
         JOIN services s ON s.id=e.service_id
         JOIN nigerian_states ns ON ns.id=e.state_id
         GROUP BY s.name, e.project_scale, ns.name
         ORDER BY requests DESC"
    );
    $data['pipeline'] = DB::all(
        "SELECT
            DATE_FORMAT(b.created_at,'%Y-%m') AS month,
            COUNT(*) AS total,
            SUM(b.status='pending') AS pending,
            SUM(b.status='confirmed') AS confirmed,
            SUM(b.status='completed') AS completed,
            SUM(b.status='cancelled') AS cancelled
         FROM bookings b
         GROUP BY DATE_FORMAT(b.created_at,'%Y-%m')
         ORDER BY month DESC LIMIT 12"
    );
    $data['sources']  = DB::all(
        "SELECT source, COUNT(*) AS cnt FROM contacts GROUP BY source ORDER BY cnt DESC"
    );
}

// ── Helpers ───────────────────────────────────────────────────
function ngn(int $n): string {
    if ($n >= 1_000_000_000) return '₦' . number_format($n/1e9,1) . 'B';
    return '₦' . number_format($n/1e6,0) . 'M';
}
function sbadge(string $s): string {
    $colors = [
        'pending'  =>'#f59e0b','confirmed'=>'#3b82f6','completed'=>'#10b981',
        'cancelled'=>'#ef4444','no_show'  =>'#6b7280',
        'new'      =>'#f59e0b','read'     =>'#3b82f6','replied'  =>'#10b981','closed'=>'#6b7280',
    ];
    $c = $colors[$s] ?? '#aaa';
    return "<span style='background:{$c};color:#fff;padding:2px 9px;font-size:10px;font-weight:700;text-transform:uppercase;border-radius:2px;'>$s</span>";
}
function ref(int $id): string { return 'GEL-' . str_pad($id, 5, '0', STR_PAD_LEFT); }

$pending_bk = DB::val("SELECT COUNT(*) FROM bookings WHERE status='pending'");
$new_inq    = DB::val("SELECT COUNT(*) FROM inquiries WHERE status='new'");
$page_title = ucfirst($page === 'dashboard' ? 'Dashboard' : $page);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $page_title ?> — Gilmor MIS Admin</title>
<style>
*, *::before, *::after { margin:0; padding:0; box-sizing:border-box; }
:root {
  --red:#C8102E; --dark:#1a1a1a; --mid:#555; --dim:#888;
  --bg:#f0f2f5; --white:#fff; --border:#e4e4e4; --light:#f7f7f7;
}
body { font-family:'Segoe UI',Arial,sans-serif; background:var(--bg); color:var(--dark); }

/* SIDEBAR */
.sb { position:fixed; top:0; left:0; bottom:0; width:230px; background:var(--dark);
      display:flex; flex-direction:column; z-index:100; overflow-y:auto; }
.sb-logo { padding:22px 18px 16px; border-bottom:1px solid rgba(255,255,255,.07); }
.sb-logo-g { display:inline-block; background:var(--red); color:#fff;
             width:34px; height:34px; line-height:34px; text-align:center;
             font-size:20px; font-weight:900; vertical-align:middle; }
.sb-logo-n { font-size:17px; font-weight:700; color:#fff; vertical-align:middle; margin-left:5px; }
.sb-logo-s { font-size:9px; color:rgba(255,255,255,.35); display:block; margin-top:2px; letter-spacing:1.5px; }
.sb-section { font-size:9px; font-weight:700; letter-spacing:2px;
              text-transform:uppercase; color:rgba(255,255,255,.28);
              padding:14px 18px 5px; }
.sb-link { display:flex; align-items:center; gap:9px; padding:10px 18px;
           font-size:13px; color:rgba(255,255,255,.62); text-decoration:none;
           border-left:3px solid transparent; transition:all .15s; }
.sb-link:hover { color:#fff; background:rgba(255,255,255,.06); }
.sb-link.on { color:#fff; background:rgba(200,16,46,.18); border-left-color:var(--red); }
.sb-badge { margin-left:auto; background:var(--red); color:#fff;
            font-size:10px; padding:1px 7px; border-radius:10px; font-weight:700; }
.sb-foot { margin-top:auto; padding:14px 18px; border-top:1px solid rgba(255,255,255,.07);
           font-size:11px; color:rgba(255,255,255,.35); }
.sb-foot strong { color:rgba(255,255,255,.7); }

/* MAIN */
.main { margin-left:230px; min-height:100vh; }
.topbar { background:var(--white); border-bottom:1px solid var(--border);
          padding:0 28px; height:56px; display:flex; align-items:center;
          justify-content:space-between; position:sticky; top:0; z-index:10; }
.topbar-title { font-size:15px; font-weight:700; }
.topbar-sub { font-size:12px; color:var(--dim); }
.body { padding:28px; }

/* KPI GRID */
.kpis { display:grid; grid-template-columns:repeat(auto-fill,minmax(160px,1fr)); gap:14px; margin-bottom:26px; }
.kpi { background:var(--white); padding:20px 18px; border-top:3px solid var(--border); }
.kpi.hot { border-top-color:var(--red); }
.kpi-n { font-size:34px; font-weight:800; line-height:1; }
.kpi.hot .kpi-n { color:var(--red); }
.kpi-l { font-size:11px; color:var(--dim); margin-top:5px; text-transform:uppercase; letter-spacing:.5px; }

/* PANELS */
.panel { background:var(--white); margin-bottom:22px; }
.ph { padding:15px 22px; border-bottom:1px solid var(--border);
      display:flex; align-items:center; justify-content:space-between; }
.ph-title { font-size:13px; font-weight:700; text-transform:uppercase; letter-spacing:.5px; }
.ph-link { font-size:12px; color:var(--red); text-decoration:none; }

/* TABLE */
.tbl { width:100%; border-collapse:collapse; font-size:13px; }
.tbl th { background:var(--light); padding:9px 14px; text-align:left;
          font-size:10px; font-weight:700; text-transform:uppercase;
          letter-spacing:.8px; color:var(--dim); border-bottom:1px solid var(--border); }
.tbl td { padding:11px 14px; border-bottom:1px solid #f4f4f4; vertical-align:top; }
.tbl tr:last-child td { border-bottom:none; }
.tbl tr:hover td { background:#fafafa; }
.tbl .small { font-size:11px; color:var(--dim); }

/* FILTER BAR */
.fbar { display:flex; gap:8px; flex-wrap:wrap; padding:14px 22px; border-bottom:1px solid var(--border); }
.fbar input, .fbar select {
  border:1px solid var(--border); padding:7px 11px; font-size:13px;
  outline:none; font-family:inherit; background:#fff;
}
.fbar input:focus, .fbar select:focus { border-color:var(--red); }

/* BUTTONS */
.btn { padding:7px 16px; font-size:12px; font-weight:700; cursor:pointer;
       border:none; font-family:inherit; letter-spacing:.5px; text-transform:uppercase; }
.btn-red { background:var(--red); color:#fff; }
.btn-red:hover { background:#a30e26; }
.btn-ghost { background:transparent; border:1px solid var(--red); color:var(--red); }
.btn-ghost:hover { background:var(--red); color:#fff; }
.btn-sm { padding:4px 10px; font-size:11px; }

/* COLLAPSIBLE ACTION FORM */
.af { display:none; margin-top:8px; padding:14px; background:var(--light);
      border:1px solid var(--border); }
.af.open { display:block; }
.af select, .af textarea {
  width:100%; border:1px solid var(--border); padding:8px 10px;
  font-size:13px; font-family:inherit; margin-bottom:8px; outline:none;
}
.af select:focus, .af textarea:focus { border-color:var(--red); }

/* TWO COL */
.two { display:grid; grid-template-columns:1fr 1fr; gap:22px; }

/* BAR CHART */
.bc { padding:14px 22px; }
.bc-row { display:flex; align-items:center; gap:10px; margin-bottom:8px; }
.bc-label { width:120px; font-size:11px; color:var(--mid); white-space:nowrap;
            overflow:hidden; text-overflow:ellipsis; }
.bc-track { flex:1; background:#f0f0f0; height:18px; }
.bc-fill { height:100%; background:var(--red); }
.bc-val { width:36px; font-size:11px; font-weight:700; text-align:right; color:var(--dark); }

/* ALERT */
.alert { padding:11px 18px; margin-bottom:18px; font-size:13px; }
.alert-ok { background:#d1fae5; color:#065f46; border-left:4px solid #10b981; }
</style>
</head>
<body>

<!-- SIDEBAR -->
<aside class="sb">
  <div class="sb-logo">
    <span class="sb-logo-g">G</span>
    <span class="sb-logo-n">ilmor</span>
    <span class="sb-logo-s">ENGINEERING MIS ADMIN</span>
  </div>

  <div class="sb-section">Overview</div>
  <a href="?page=dashboard" class="sb-link <?= $page==='dashboard'?'on':'' ?>">📊 Dashboard</a>

  <div class="sb-section">Operations</div>
  <a href="?page=bookings" class="sb-link <?= $page==='bookings'?'on':'' ?>">
    📅 Bookings
    <?php if ($pending_bk > 0): ?><span class="sb-badge"><?= $pending_bk ?></span><?php endif; ?>
  </a>
  <a href="?page=inquiries" class="sb-link <?= $page==='inquiries'?'on':'' ?>">
    ✉️ Inquiries
    <?php if ($new_inq > 0): ?><span class="sb-badge"><?= $new_inq ?></span><?php endif; ?>
  </a>
  <a href="?page=estimates" class="sb-link <?= $page==='estimates'?'on':'' ?>">💰 Estimates</a>

  <div class="sb-section">CRM</div>
  <a href="?page=contacts" class="sb-link <?= $page==='contacts'?'on':'' ?>">👤 Contacts</a>

  <div class="sb-section">MIS</div>
  <a href="?page=reports" class="sb-link <?= $page==='reports'?'on':'' ?>">📈 Reports</a>

  <div class="sb-section">System</div>
  <a href="logout.php" class="sb-link">🚪 Sign Out</a>

  <div class="sb-foot">
    Signed in as <strong><?= h($me['full_name']) ?></strong><br>
    <?= ucfirst($me['role']) ?> · <?= date('d M Y') ?>
  </div>
</aside>

<!-- MAIN -->
<div class="main">
  <div class="topbar">
    <div class="topbar-title"><?= $page_title ?></div>
    <div class="topbar-sub"><?= date('D d M Y, H:i') ?></div>
  </div>
  <div class="body">

  <?php if (!empty($_GET['ok'])): ?>
    <div class="alert alert-ok">✓ Action completed successfully.</div>
  <?php endif; ?>

  <?php /* ═══════════ DASHBOARD ═══════════ */ if ($page === 'dashboard'):
    $k = $data['kpi']; ?>

    <div class="kpis">
      <div class="kpi hot"><div class="kpi-n"><?= $k['pending_bookings'] ?></div><div class="kpi-l">Pending Bookings</div></div>
      <div class="kpi hot"><div class="kpi-n"><?= $k['new_inquiries'] ?></div><div class="kpi-l">New Inquiries</div></div>
      <div class="kpi"><div class="kpi-n"><?= $k['total_bookings'] ?></div><div class="kpi-l">Total Bookings</div></div>
      <div class="kpi"><div class="kpi-n"><?= $k['total_contacts'] ?></div><div class="kpi-l">Total Contacts</div></div>
      <div class="kpi"><div class="kpi-n"><?= $k['total_estimates'] ?></div><div class="kpi-l">Estimates Logged</div></div>
      <div class="kpi"><div class="kpi-n"><?= $k['bookings_today'] ?></div><div class="kpi-l">Bookings Today</div></div>
      <div class="kpi"><div class="kpi-n"><?= $k['new_contacts_30d'] ?></div><div class="kpi-l">New Contacts (30d)</div></div>
    </div>

    <div class="two">
      <div class="panel">
        <div class="ph">
          <span class="ph-title">Recent Bookings</span>
          <a class="ph-link" href="?page=bookings">View All →</a>
        </div>
        <table class="tbl">
          <tr><th>Ref</th><th>Client</th><th>Service</th><th>Status</th></tr>
          <?php foreach ($data['recent_bookings'] as $b): ?>
          <tr>
            <td class="small"><?= ref($b['id']) ?></td>
            <td><strong><?= h($b['full_name']) ?></strong><br>
                <span class="small"><?= h($b['email']) ?></span></td>
            <td class="small"><?= h($b['service']) ?></td>
            <td><?= sbadge($b['status']) ?></td>
          </tr>
          <?php endforeach; ?>
        </table>
      </div>

      <div class="panel">
        <div class="ph"><span class="ph-title">Bookings by Service</span></div>
        <div class="bc">
          <?php
          $max = max(1, max(array_column($data['service_dist'], 'cnt') ?: [1]));
          foreach ($data['service_dist'] as $sd):
            $short = preg_replace('/Civil & Structural|Power & Electrical|Building Construction|Roads & Infrastructure|Project Management|Water Works/',
              fn($m) => ['Civil','Electrical','Building','Roads','PM','Water'][array_search($m[0],['Civil & Structural','Power & Electrical','Building Construction','Roads & Infrastructure','Project Management','Water Works'])]??$m[0], $sd['name']);
            $pct = $sd['cnt'] ? round($sd['cnt']/$max*100) : 0;
          ?>
          <div class="bc-row">
            <div class="bc-label"><?= h($sd['name']) ?></div>
            <div class="bc-track"><div class="bc-fill" style="width:<?= $pct ?>%"></div></div>
            <div class="bc-val"><?= $sd['cnt'] ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="panel">
      <div class="ph"><span class="ph-title">Monthly Booking Pipeline</span></div>
      <table class="tbl">
        <tr><th>Month</th><th>Total</th><th>Pending</th><th>Confirmed</th><th>Completed</th><th>Cancelled</th></tr>
        <?php foreach ($data['pipeline'] as $p): ?>
        <tr>
          <td><?= $p['month'] ?></td>
          <td><strong><?= $p['total'] ?></strong></td>
          <td><?= $p['pending'] ?></td>
          <td><?= $p['confirmed'] ?></td>
          <td><?= $p['completed'] ?></td>
          <td><?= $p['cancelled'] ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>

  <?php /* ═══════════ BOOKINGS ═══════════ */ elseif ($page === 'bookings'): ?>

    <div class="panel">
      <div class="ph">
        <span class="ph-title">Consultation Bookings</span>
        <span class="small"><?= count($data['bookings']) ?> records</span>
      </div>
      <form method="GET" class="fbar">
        <input type="hidden" name="page" value="bookings">
        <input type="text" name="q" placeholder="Search name / email / phone…"
               value="<?= h($_GET['q'] ?? '') ?>">
        <select name="status">
          <option value="">All Statuses</option>
          <?php foreach (['pending','confirmed','completed','cancelled','no_show'] as $s): ?>
            <option value="<?= $s ?>" <?= ($_GET['status']??'')===$s?'selected':'' ?>>
              <?= ucwords(str_replace('_',' ',$s)) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-red" type="submit">Filter</button>
        <a class="btn btn-ghost" href="?page=bookings">Clear</a>
      </form>
      <table class="tbl">
        <tr><th>Ref</th><th>Client</th><th>Service</th><th>Slot</th><th>Status</th><th>Date</th><th>Action</th></tr>
        <?php foreach ($data['bookings'] as $b): ?>
        <tr>
          <td><strong><?= ref($b['id']) ?></strong></td>
          <td>
            <strong><?= h($b['full_name']) ?></strong><br>
            <span class="small"><?= h($b['email']) ?><br><?= h($b['phone']) ?></span>
          </td>
          <td class="small"><?= h($b['service_name']) ?></td>
          <td class="small"><?= h($b['time_slot'] ?: '—') ?></td>
          <td><?= sbadge($b['status']) ?></td>
          <td class="small"><?= date('d M Y', strtotime($b['created_at'])) ?></td>
          <td>
            <button class="btn btn-ghost btn-sm" onclick="toggle('af-<?= $b['id'] ?>')">Update</button>
            <div class="af" id="af-<?= $b['id'] ?>">
              <?php if ($b['message']): ?>
                <p style="font-size:12px;color:#555;margin-bottom:10px;"><strong>Client message:</strong> <?= h($b['message']) ?></p>
              <?php endif; ?>
              <form method="POST">
                <input type="hidden" name="_action" value="update_booking">
                <input type="hidden" name="id" value="<?= $b['id'] ?>">
                <select name="status">
                  <?php foreach (['pending','confirmed','completed','cancelled','no_show'] as $s): ?>
                    <option value="<?= $s ?>" <?= $b['status']===$s?'selected':'' ?>>
                      <?= ucwords(str_replace('_',' ',$s)) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <textarea name="staff_notes" rows="2"
                          placeholder="Staff notes (optional)…"><?= h($b['staff_notes'] ?? '') ?></textarea>
                <button class="btn btn-red btn-sm" type="submit">Save Changes</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>

  <?php /* ═══════════ ESTIMATES ═══════════ */ elseif ($page === 'estimates'): ?>

    <div class="panel">
      <div class="ph">
        <span class="ph-title">Cost Estimate Requests</span>
        <span class="small"><?= count($data['estimates']) ?> records</span>
      </div>
      <table class="tbl">
        <tr><th>Date</th><th>Contact</th><th>Service</th><th>Scale</th><th>State</th><th>Timeline</th><th>Range</th><th>Conv.</th></tr>
        <?php foreach ($data['estimates'] as $e): ?>
        <tr>
          <td class="small"><?= date('d M Y', strtotime($e['created_at'])) ?></td>
          <td>
            <?= h($e['full_name'] ?: 'Guest') ?>
            <?php if ($e['email']): ?><br><span class="small"><?= h($e['email']) ?></span><?php endif; ?>
          </td>
          <td class="small"><?= h($e['service_name']) ?></td>
          <td class="small"><?= ucfirst($e['project_scale']) ?></td>
          <td class="small"><?= h($e['state_name']) ?></td>
          <td class="small"><?= ucfirst($e['timeline_pref']) ?></td>
          <td><strong><?= ngn((int)$e['est_low']) ?> – <?= ngn((int)$e['est_high']) ?></strong></td>
          <td><?= $e['converted'] ? '✅' : '—' ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>

  <?php /* ═══════════ CONTACTS ═══════════ */ elseif ($page === 'contacts'): ?>

    <div class="panel">
      <div class="ph">
        <span class="ph-title">Contact CRM</span>
        <span class="small"><?= count($data['contacts']) ?> contacts</span>
      </div>
      <table class="tbl">
        <tr><th>Name</th><th>Email</th><th>Phone</th><th>Source</th><th>Lead Score</th><th>Bookings</th><th>Estimates</th><th>Inquiries</th><th>Since</th></tr>
        <?php foreach ($data['contacts'] as $c): ?>
        <tr>
          <td><strong><?= h($c['full_name']) ?></strong></td>
          <td class="small"><?= h($c['email']) ?></td>
          <td class="small"><?= h($c['phone'] ?: '—') ?></td>
          <td><?= sbadge($c['source']) ?></td>
          <td>
            <div style="display:flex;align-items:center;gap:6px;">
              <div style="width:60px;height:6px;background:#f0f0f0;">
                <div style="width:<?= min(100,(int)$c['lead_score']) ?>%;height:100%;background:#C8102E;"></div>
              </div>
              <span class="small"><?= $c['lead_score'] ?></span>
            </div>
          </td>
          <td class="small"><?= $c['total_bookings'] ?></td>
          <td class="small"><?= $c['total_estimates'] ?></td>
          <td class="small"><?= $c['total_inquiries'] ?></td>
          <td class="small"><?= date('d M Y', strtotime($c['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>

  <?php /* ═══════════ INQUIRIES ═══════════ */ elseif ($page === 'inquiries'): ?>

    <div class="panel">
      <div class="ph">
        <span class="ph-title">Inquiries & Messages</span>
        <span class="small"><?= count($data['inquiries']) ?> records</span>
      </div>
      <table class="tbl">
        <tr><th>Date</th><th>From</th><th>Channel</th><th>Subject / Message</th><th>Status</th><th>Action</th></tr>
        <?php foreach ($data['inquiries'] as $i): ?>
        <tr>
          <td class="small"><?= date('d M Y H:i', strtotime($i['created_at'])) ?></td>
          <td>
            <strong><?= h($i['full_name'] ?: 'Unknown') ?></strong><br>
            <span class="small"><?= h($i['email'] ?: '') ?></span>
          </td>
          <td class="small"><?= ucfirst($i['channel']) ?></td>
          <td>
            <?= h($i['subject'] ?: '—') ?><br>
            <span class="small"><?= h(mb_substr($i['message'], 0, 80)) ?>…</span>
            <?php if ($i['reply_text']): ?>
              <br><span class="small" style="color:#10b981;">↳ <?= h(mb_substr($i['reply_text'],0,60)) ?>…</span>
            <?php endif; ?>
          </td>
          <td><?= sbadge($i['status']) ?></td>
          <td>
            <?php if ($i['status'] !== 'replied' && $i['status'] !== 'closed'): ?>
              <button class="btn btn-ghost btn-sm" onclick="toggle('iq-<?= $i['id'] ?>')">Reply</button>
              <div class="af" id="iq-<?= $i['id'] ?>">
                <form method="POST">
                  <input type="hidden" name="_action" value="reply_inquiry">
                  <input type="hidden" name="id" value="<?= $i['id'] ?>">
                  <p class="small" style="margin-bottom:8px;"><strong>Original:</strong> <?= h(mb_substr($i['message'],0,200)) ?></p>
                  <textarea name="reply_text" rows="3" placeholder="Your reply (will be emailed to client)…"></textarea>
                  <button class="btn btn-red btn-sm" type="submit">Send Reply</button>
                </form>
              </div>
            <?php else: ?>
              <span class="small" style="color:#10b981;">✓ Done</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>

  <?php /* ═══════════ REPORTS ═══════════ */ elseif ($page === 'reports'): ?>

    <div class="two">
      <div class="panel">
        <div class="ph"><span class="ph-title">Monthly Pipeline</span></div>
        <table class="tbl">
          <tr><th>Month</th><th>Total</th><th>Confirmed</th><th>Completed</th></tr>
          <?php foreach ($data['pipeline'] as $p): ?>
          <tr>
            <td><?= $p['month'] ?></td>
            <td><strong><?= $p['total'] ?></strong></td>
            <td><?= $p['confirmed'] ?></td>
            <td><?= $p['completed'] ?></td>
          </tr>
          <?php endforeach; ?>
        </table>
      </div>

      <div class="panel">
        <div class="ph"><span class="ph-title">Lead Source Breakdown</span></div>
        <div class="bc">
          <?php
          $max_s = max(1, max(array_column($data['sources'],'cnt') ?: [1]));
          foreach ($data['sources'] as $src):
            $pct = round($src['cnt']/$max_s*100);
          ?>
          <div class="bc-row">
            <div class="bc-label"><?= ucfirst($src['source']) ?></div>
            <div class="bc-track"><div class="bc-fill" style="width:<?= $pct ?>%"></div></div>
            <div class="bc-val"><?= $src['cnt'] ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="panel">
      <div class="ph"><span class="ph-title">Estimate Demand Analysis (MIS)</span></div>
      <table class="tbl">
        <tr><th>Service</th><th>Scale</th><th>State</th><th>Requests</th><th>Avg Range</th><th>Conversions</th><th>Conv Rate</th></tr>
        <?php foreach ($data['demand'] as $d): ?>
        <tr>
          <td><?= h($d['service']) ?></td>
          <td><?= ucfirst($d['scale']) ?></td>
          <td><?= h($d['state']) ?></td>
          <td><strong><?= $d['requests'] ?></strong></td>
          <td class="small"><?= ngn((int)$d['avg_low']) ?> – <?= ngn((int)$d['avg_high']) ?></td>
          <td><?= $d['conversions'] ?></td>
          <td><?= $d['conv_rate_pct'] ?>%</td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>

  <?php endif; ?>

  </div><!-- /body -->
</div><!-- /main -->

<script>
function toggle(id) {
  const el = document.getElementById(id);
  el && el.classList.toggle('open');
}
</script>
</body>
</html>
