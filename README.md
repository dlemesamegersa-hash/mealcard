<<<<<<< HEAD
# Oda Bultum University Meal Attendance API

This Stage 2 backend provides the MySQL schema, a small PHP REST API, and CLI tools for importing students and provisioning accounts, devices, and QR meal cards. It is an API foundation; the administration website and Android application are not included yet.

## Requirements

- PHP 8.1 or later with `pdo_mysql`
- MySQL 8.0+ (or a compatible XAMPP MariaDB release)
- Apache with `mod_rewrite` enabled for the XAMPP setup

## Local setup with XAMPP

1. Start Apache and MySQL in the XAMPP Control Panel.
2. In phpMyAdmin, import [`database/schema.sql`](database/schema.sql). It creates the database and eight operational tables plus `api_tokens`, and seeds Breakfast, Lunch and Dinner. The script is safe to rerun for existing tables; it does not migrate changed table definitions.
3. Copy `config/local.example.php` to `config/local.php`, then enter your local MySQL connection settings. Do not publish `config/local.php`.
4. For XAMPP, place the project under `C:\xampp\htdocs\OdaBultumMealSystem` and open that project folder in VS Code. Ensure Apache allows `.htaccess` overrides so the configuration, source, import, and schema folders are not served publicly. For the API routes, set Apache's document root to this project's `public` directory, or run the PHP development server from the project directory:

   ```powershell
   php -S 127.0.0.1:8000 -t public public/index.php
   ```

5. Check `GET http://127.0.0.1:8000/api/v1/health`. It should return `{"ok":true,"database":"connected"}`.

### Create the first administrator

After importing the schema and configuring `config/local.php`, open
`http://localhost/OdaBultumMealSystem/create_admin.php` in a browser. If
Apache's document root is this project's `public` directory, open
`http://localhost/create_admin.php` instead.
The page is restricted to localhost and only works while no administrator
account exists. Choose a username and a password of at least 12 characters;
the password is hashed before it is saved. Once created, remove both
`create_admin.php` files from the web folder. The setup page is disabled once
an administrator exists.

The existing command-line alternative is `php bin/create_user.php <username> admin`.

The sample CSV is fictional and intended only for local testing. Import it with:

```powershell
php bin/import_students.php data/sample_students.csv
```

CSV imports are insert-only and transactional: the entire import rolls back on malformed rows or duplicate university IDs. The header must be exactly `university_id,full_name,department,study_year`. Export real university records with appropriate authorization and keep the source file access-controlled.

Create a worker or administrator and a scanner device from a local terminal:

```powershell
php bin/create_user.php cafeteria-worker worker
php bin/register_device.php cafeteria-entrance-1 "Cafeteria entrance 1"
```

The account command prompts for a password (input is visible in the terminal); use a private terminal and a unique password of at least 12 characters. The device command prints a random secret once. Store it securely in the Android app's protected storage; do not commit it or put it in a QR code.

Issue a card to a registered student:

```powershell
php bin/issue_card.php DEMO-0001
```

The command prints the random QR token once and revokes that student's previously active card. Encode the token as the QR payload, and treat it as a secret.

## Opening a meal session

Attendance is accepted only for an open session on the current local date and within its configured time range. Create the day's session in phpMyAdmin or MySQL after confirming the service schedule:

```sql
INSERT INTO meal_sessions (meal_type_id, service_date, start_time, end_time, session_status)
SELECT meal_type_id, CURRENT_DATE(), '07:00:00', '09:00:00', 'open'
FROM meal_types
WHERE meal_name = 'Breakfast';
```

Use the approved service times for Lunch and Dinner as appropriate. The default application timezone is `Africa/Addis_Ababa`; configure it in `config/local.php` if needed.

## REST endpoints

All responses are JSON. API tokens expire after eight hours. Attendance requires both a worker/admin bearer token and an active device code + secret.

### Health check

`GET /api/v1/health`

### Login

`POST /api/v1/auth/login`

```json
{"username":"cafeteria-worker","password":"<worker-password>"}
```

The response contains a bearer token. Keep it private and send it over HTTPS outside local development.

### Record meal attendance

`POST /api/v1/attendance`

Headers:

```text
Authorization: Bearer <access-token>
X-Device-Code: cafeteria-entrance-1
X-Device-Secret: <one-time-provisioned-device-secret>
Content-Type: application/json
```

Body:

```json
{
  "card_token": "<QR-token>",
  "meal_type": "Breakfast",
  "request_id": "c1be5aa4-204f-4f3e-b54d-c19143d56f46"
}
```

Generate a new UUID for each scan attempt and reuse that same ID when retrying a request after a network timeout. A retry with the same ID returns the existing result; a different ID for a student already recorded in the same meal session returns HTTP 409. The database enforces both rules so concurrent scanners cannot create duplicate attendance.

PowerShell example after obtaining the values from the setup commands:

```powershell
$headers = @{
    Authorization = "Bearer $accessToken"
    "X-Device-Code" = "cafeteria-entrance-1"
    "X-Device-Secret" = $deviceSecret
}
$body = @{
    card_token = $cardToken
    meal_type = "Breakfast"
    request_id = [guid]::NewGuid().ToString()
} | ConvertTo-Json
Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8000/api/v1/attendance" `
    -Headers $headers -ContentType "application/json" -Body $body
```

Expected outcomes: first valid scan returns `status: recorded`; exact retry returns `status: already_recorded`; second scan with a new request ID for the same student/session returns HTTP 409. Inactive/missing cards are rejected, and scans outside an open meal window are rejected.

## Important deployment notes

- XAMPP with an empty MySQL root password is for local development only. Use a least-privilege database account and a strong password for shared or production deployments.
- Use HTTPS for worker login and attendance requests. Do not expose this development server directly to the university network.
- Keep PHP error display disabled on a shared server; unexpected server errors are logged and returned without stack traces.
- Protect backups and imported student data. The `data/sample_students.csv` entry is synthetic.
- This initial schema has no web administration UI or reporting endpoints. Those are subsequent development work.
=======
# mealcard
>>>>>>> 865678efd26f98f602ff3ac30ef065c8e0e601a9
