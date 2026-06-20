# Gilmor Engineering (Nigeria) Limited — PHP MIS Backend

Complete PHP 8+ backend for managing form submissions, DBMS data handling, and MIS reporting.

---

## Project Structure

```
gilmor-backend/
├── config/
│   ├── config.php          ← DB connection, constants, PDO helper class
│   └── schema.sql          ← Full MySQL schema: tables, triggers (views disabled for shared hosts)
├── api/
│   ├── booking.php         ← POST: consultation booking submissions
│   ├── estimate.php        ← POST: cost estimate requests + MIS logging
│   └── inquiry.php         ← POST: general contact/inquiry submissions
├── admin/
│   ├── login.php           ← Secure admin sign-in (brute-force protected)
│   ├── index.php           ← Full MIS dashboard (all pages)
│   └── logout.php          ← Session destroy + audit log
├── includes/
│   └── helpers.php         ← Validation, email, rate limiting, audit, sessions
├── setup.php               ← One-click installer (DELETE AFTER USE)
├── .htaccess               ← Apache security rules
├── .env.example            ← Environment variable template
└── README.md               ← This file
```

---

## Requirements

- PHP 8.1+
- MySQL 8.0+ (or MariaDB 10.6+)
- Apache with mod_rewrite enabled

---

## Quick Setup

### 1 — Create the database

```sql
CREATE DATABASE gilmor_mis CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'gilmor_user'@'localhost' IDENTIFIED BY 'StrongPassword';
GRANT ALL PRIVILEGES ON gilmor_mis.* TO 'gilmor_user'@'localhost';
FLUSH PRIVILEGES;
```

### 2 — Configure credentials

Edit `config/config.php`:
```php
define('DB_PASS', 'YourActualPassword');
define('MAIL_ADMIN', 'admin@gilmornig.com');
```

Or set environment variables (recommended):
```bash
export DB_PASS="YourPassword"
export APP_ENV="production"
```

### 3 — Run the installer

Upload all files to your server, then visit:
```
https://yourdomain.com/setup.php?key=gilmor_setup_2025
```
This creates all tables, views, triggers, and the default admin account.

**Delete setup.php immediately after!**

### 4 — Connect the frontend

In `gilmor-engineering.html`, find this line near the bottom of the `<script>` block:
```javascript
const API_BASE = '';
```
Change it to your server URL:
```javascript
const API_BASE = 'https://yourdomain.com';
```

### 5 — Access the admin panel

```
https://yourdomain.com/admin/login.php
```
Default credentials (change immediately):
- Username: `admin`
- Password: `Gilmor@2025`

---

## Database Design (DBMS Concepts Applied)

| Table | Purpose |
|---|---|
| `contacts` | Unified person record — normalised, email unique key |
| `bookings` | Consultation bookings with FK to contacts + services |
| `estimates` | Every estimate request logged for demand analysis |
| `inquiries` | Website/chat messages with reply tracking |
| `services` | Lookup table — services referenced by FK everywhere |
| `nigerian_states` | Lookup with cost_index for regional pricing |
| `admin_users` | Admin accounts with bcrypt passwords + roles |
| `audit_log` | Full action trail — every API call and admin action |

### MIS Views (for reporting)

| View | Purpose |
|---|---|
| `vw_dashboard_kpis` | Single-row KPI summary for the dashboard |
| `vw_bookings_detail` | Joined view of bookings + contact + service |
| `vw_estimate_demand` | Demand analysis: requests, avg range, conversion rate |
| `vw_monthly_pipeline` | Month-by-month booking pipeline |

---

## API Reference

### POST /api/booking.php
```json
{
  "name":      "John Doe",
  "email":     "john@example.com",
  "phone":     "08012345678",
  "service":   "Building Construction",
  "time_slot": "10:30 AM",
  "message":   "Optional message"
}
```
**Response:**
```json
{ "success": true, "message": "Booking confirmed!", "data": { "booking_ref": "GEL-00001" } }
```

### POST /api/estimate.php
```json
{
  "service":  "building",
  "scale":    "medium",
  "state":    "Abuja (FCT)",
  "timeline": "standard"
}
```
**Response:**
```json
{
  "success": true,
  "data": {
    "range_fmt": "₦60M – ₦200M",
    "breakdown": [{ "label": "Labour (≈35%)", "low_fmt": "₦21M", "high_fmt": "₦70M" }]
  }
}
```

### POST /api/inquiry.php
```json
{
  "name":    "Jane Doe",
  "email":   "jane@example.com",
  "phone":   "08098765432",
  "subject": "Project enquiry",
  "message": "I would like to discuss a road construction project..."
}
```

---

## Admin Dashboard Features

| Page | What You Can Do |
|---|---|
| **Dashboard** | KPI cards, recent bookings, service distribution chart, monthly pipeline |
| **Bookings** | Search/filter, update status (pending→confirmed→completed), add staff notes |
| **Estimates** | Full log with service, scale, state, range, and conversion tracking |
| **Contacts** | CRM view with lead score, booking/estimate/inquiry history per contact |
| **Inquiries** | Read messages and send email replies directly from the panel |
| **Reports** | MIS demand analysis, monthly pipeline, lead source breakdown |

---

## Security Features

- Prepared statements everywhere (SQL injection protection)
- bcrypt password hashing (cost factor 12)
- Brute-force login protection (8 attempts per 15 min per IP)
- Rate limiting on all API endpoints
- Session timeout (2 hours inactivity)
- CSRF-safe session cookies (httponly, samesite=Strict)
- .htaccess blocks config/, includes/, logs/ directories
- Full audit trail of all API submissions and admin actions
