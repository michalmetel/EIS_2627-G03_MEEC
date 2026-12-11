# Courier Management System (CMS) – Team G03

Web app for ordering and delivering parcels: HTML, CSS and JavaScript in the browser, PHP (3 tiers: `api/` → `app/BLL` → `app/DAL`) and a MySQL database.

## Run the site

The backend needs PHP and MySQL, so **do not use `python3 run.py`** for anything that calls `api/` (it only serves static files). Use XAMPP or Docker (see "Database" below and `docs/BACKEND.md`). On a Mac with Homebrew, from the repo folder: `php -S localhost:8000`, then open `http://localhost:8000/Project/Pages/HomePage.html`.

## Login

The Courier, Staff and Admin pages ask for a login first (`Project/Assets/js/auth.js`). The Client page is public and only asks for a login when an order is submitted; the order is kept and sent after the login.

Everything is checked on the server, in the database:

- **Login** – `api/login.php` compares the password with its bcrypt hash (`password_verify`).
- **Register** – `api/register.php` creates the account with a hashed password (`password_hash`) and checks the captcha on the server. Clients can log in right away. Couriers send their ID card and criminal record and wait for staff; staff and admin accounts wait for an admin.
- **Staff page** – `api/couriers.php` and `api/vehicles.php` list pending couriers and vehicles and save the approve/reject decisions. Documents open through `api/courier-document.php` (staff and admins only). Couriers renew vehicle certificates with `api/vehicle-documents.php`, which alerts staff.

- **Forgot password** – "Forgot password?" on the login page emails a one-time link (valid 30 minutes, only a hash of it is stored). No API key needed:
  - **Docker:** the email lands in the Mailpit inbox at http://localhost:8025.
  - **XAMPP:** the email is saved as a text file in `Project/uploads/emails/`; open it and click the link. (Optional: run Mailpit on Windows and set `smtp_host` to `127.0.0.1` in `config.php` to get the inbox too.)

- **My Account** – clicking your name or photo in the header opens `account.html` (`api/account.php`): see your data, change name/phone/NIF, change the password (current password needed, a notice email is sent) and change the email (current password needed; it only changes after the link sent to the new address is opened, and the old address is told).
- **New tables** (`PASSWORD_RESET`, `EMAIL_CHANGE`) are in `cms.sql`, and the server also creates them by itself if an older database doesn't have them yet, so nobody needs to re-import.
- **Errors** are always shown as plain sentences. Technical details only go to the PHP error log (XAMPP: `xampp/php/logs/php_error_log`, Docker: `docker compose logs web`).

Test accounts (from `database/cms.sql`): `client@cms.pt`, `courier@cms.pt`, `staff@cms.pt`, `admin@cms.pt`.

## Styles

Every page loads `Project/Assets/css/common.css` first (colours, background, top bar, navbar, footer), then its own stylesheet for what is specific to that page.

## Database

## 1. Set up your local database 
 
1. Start **Apache** and **MySQL** in XAMPP.
2. Copy `Project/config/config.example.php` to `Project/config/config.php` (never commit it).
3. Open `http://localhost/phpmyadmin` → **Import** → choose `database/cms.sql` → **Go**.
4. Check that the `cms` database now has `USER` and `PRICING_SETTINGS`.

## 2. Which server to use
 
The backend needs PHP, so **do not use `python run.py`** for anything that calls `api/`. It only serves
static files and `POST` requests fail with `501 Unsupported method`.

go to http://localhost/EIS_2627-G03_MEEC/Project/Pages/login.html or any other pages directly in the browser, it should work.

If the repo is not inside `C:\xampp\htdocs`, create a folder link (PowerShell):

```
New-Item -ItemType Junction -Path "C:\xampp\htdocs\EIS_2627-G03_MEEC" -Target "<path to your repo>"
```

## 4. Test accounts
 
Password for all of them: `password123`
 
| Email | Role | Status |
|---|---|---|
| client@cms.pt | client | approved |
| courier@cms.pt | courier | approved |
| staff@cms.pt | staff | approved |
| admin@cms.pt | admin | approved |
| courier2@cms.pt | courier | pending (to test approvals) |
| staff2@cms.pt | staff | pending (to test approvals) |

## 5. Run with Docker (alternative to XAMPP)

Needs only [Docker Desktop](https://www.docker.com/products/docker-desktop/). From the project folder:

```
docker compose up --build
```

- Site: http://localhost:8080/EIS_2627-G03_MEEC/Project/Pages/HomePage.html
- phpMyAdmin: http://localhost:8081 (logs in as root automatically)

It runs Apache + PHP 8.2, MySQL 8 and phpMyAdmin. `database/cms.sql` is imported automatically on the first start, and `docker/config.docker.php` is used instead of your `config.php`, so the XAMPP setup above keeps working. Use `localhost` (not 127.0.0.1 or an IP) so the captcha accepts the page.

- Stop: `Ctrl+C` or `docker compose down`
- Reset the database to a fresh `cms.sql` (e.g. after editing it): `docker compose down -v`, then `docker compose up`

## 6. AI chat assistant

The chat bubble on the Home and Client pages works with no setup: it uses a free AI that needs no key. If that is down, it gives simple scripted answers.
