# Backend – rules for the team (Sprint 2)

## 1. Setup (once)

**PHP + MySQL** – either XAMPP (start Apache + MySQL) or on Mac with Homebrew:
```
brew install php mysql
brew services start mysql
```

**Database** – import the SQL files from `database/` (phpMyAdmin → Import, or):
```
mysql -u root < database/00_core_temp.sql
```

**Config** – copy the example and put your own DB data there (password is empty on a fresh XAMPP/Homebrew):
```
cp Project/config/config.example.php Project/config/config.php
```
`config.php` is in `.gitignore` – never commit it.

**Run** (without XAMPP), from the repo folder:
```
php -S localhost:8000
```
Open `http://localhost:8000/Project/api/me.php` → you should see `{"ok":false,"error":"You must be logged in"}`.

## 2. Folder structure (3-tier)

```
Project/
├── api/          endpoints (one file = one URL). Read request → call BLL → send Response
├── app/
│   ├── bootstrap.php   include at the top of every endpoint
│   ├── Core/     Database, Response, Auth, Request – shared, do not change without asking Michał
│   ├── BLL/      business rules (XxxService.php)
│   └── DAL/      SQL – ONLY here (XxxRepository.php)
└── config/
```

Rules:
1. **SQL only in `DAL/`**, always with `prepare()` and `?` (no variables inside the SQL string).
2. **File name = class name** (`OrderRepository.php` → `class OrderRepository`). The autoloader in `bootstrap.php` loads it automatically.
3. **Every endpoint answers with `Response::ok()` or `Response::error()`** – never `echo`.
4. **Validate in JS and again in PHP** – the frontend can be bypassed.
5. **Passwords**: `password_hash()` to save, `password_verify()` to check.

## 3. Response format

```json
{ "ok": true,  "data": { ... } }
{ "ok": false, "error": "Message for the user" }
```

HTTP codes: 200 OK, 400 bad data, 401 not logged in, 403 no permission, 404 not found, 405 wrong method, 409 conflict (e.g. email taken), 422 missing fields, 500 server error.

## 4. Template endpoint

```php
<?php
// POST api/orders.php – create an order (example)
require_once __DIR__ . '/../app/bootstrap.php';

Request::requireMethod('POST');
Auth::requireRole('client');                 // who can call it

$data = Request::json();                      // body sent by fetch()
Request::requireFields($data, ['weight_kg', 'volume_m3']);

$order = OrderService::create(Auth::userId(), $data);   // BLL does the rules, DAL does the SQL

Response::ok($order);
```

And in JS:
```js
const res = await fetch('../api/orders.php', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ weight_kg: 3, volume_m3: 0.02 })
});
const json = await res.json();
if (json.ok) { /* use json.data */ } else { alert(json.error); }
```

## 5. Ready to use

| What | How |
|---|---|
| Who is logged in | `Auth::userId()`, `Auth::role()`, `Auth::name()`; in JS: `GET api/me.php` |
| Allow only some roles | `Auth::requireRole('staff', 'admin');` |
| Database connection | `Database::get()` (only inside DAL) |
| Order price | `PricingService::calculate($distanceKm, $weightKg, $volumeM3)` → array with `total` and the breakdown |

Endpoints already done: `login.php` (POST), `logout.php` (POST), `me.php` (GET), `dev-login.php` (GET).

**WP3 – dispatch queue** (`DispatchService` / `DispatchRepository`, table `DISPATCH_OFFER`):
- `GET dispatch-offer.php` (courier) – the offer the courier must answer now, or `null`. Each call also moves the queue forward (expires old offers, offers waiting orders to the nearest courier).
- `POST dispatch-respond.php` (courier) – `{ "offer_id": 1, "action": "accept" | "decline" }`.
- Courier location = drop-off of their last completed delivery; FEUP if they have none. Offers last 60 s; a courier who declined can get the same order again after 5 min.
- **WP1:** after a payment succeeds and the order becomes `pending`, call `DispatchService::run();` so the first offer goes out immediately.
- Test orders: `http://localhost:8000/tests/new_order.php?from=maia&to=feup` (debug only, delete before submission).

**WP2 – route pooling** (`RouteService` / `RouteRepository`, tables `ROUTE`, `ROUTE_ORDER`), courier-only, `api/routes.php`:
- `GET` – the courier's vehicles, open orders (`initiated` / `in_progress`) and pooled routes (stops in order, km, road line for Leaflet).
- `POST { "action": "preview", "order_ids": [3, 10], "vehicle_id": 2 }` – checks and plans, saves nothing.
- `POST { "action": "pool", ... }` – same checks, then moves the orders onto one route (one transaction; empty routes are deleted).
- `POST { "action": "split", "route_id": 1 }` – undo: orders not picked up yet go back to one route each.
- Rules: the orders must be the courier's open orders; total weight and volume ≤ vehicle limit (the smaller of `VEHICLE` and `VEHICLE_TYPE`); a route that already started keeps its vehicle; 2–10 orders.
- Itinerary: nearest stop first from the courier's position (last drop-off), a drop-off only after its pickup. `ROUTE_ORDER.stop_sequence` = delivery order.
- **Shared OSRM function:** `RoadDistanceService::route([['lat'=>..,'lng'=>..], ...])` → `km`, `minutes`, `geometry`, `road` (false = OSRM down, straight lines). Works with 2 points, so pricing can use it for the order distance.
- `CourierService::start()` now checks the load of the whole route, and `courier-active-order.php` follows the route's delivery order.

**Captcha (Cloudflare Turnstile)** – `CaptchaService::verify($token)`:
- `POST captcha-verify.php` `{ "token": "..." }` – the register form calls it before saving the account.
- Uses `turnstile_secret` from `config.php` (same as `config.example.php`; if the line is missing the team secret is used anyway). Widget hostnames: `localhost`, `127.0.0.1`.
- **Whoever builds `register.php`:** call `CaptchaService::verify()` there before creating the user, and drop the separate call from `login.js` – a token works only once.

**Courier cockpit** (`CourierService` / `CourierRepository`), all courier-only:
- `GET courier-vehicles.php` – the courier's vehicles (`usable` = approved + documents valid).
- `GET courier-active-order.php` – order being worked on, or `null`.
- `GET courier-completed.php` – last 10 deliveries.
- `POST courier-order-status.php`
  - `{ "order_id", "action": "start", "vehicle_id" }` – initiated → in_progress (vehicle must be the courier's, usable and big enough)
  - form data `order_id, action=complete, pod_type=signature|photo, file` – in_progress → completed. Image saved in `Project/uploads/pod/`.
  - `{ "order_id", "action": "cancel", "reason" }` – in_progress → cancelled → back to `pending` (attempt + 1) for the dispatch queue.
- Every change is logged in `ORDER_STATUS_HISTORY`.
- **WP4** (real weight at pickup): add your check in `CourierService::start()` at the `WP4` comment.
- **WP5** (delivery code): add your check in `CourierService::complete()` at the `WP5` comment, and send the code from `courier.js` in the same form data.

## 6. Test accounts

Password for all: `password123`

| Role | Email |
|---|---|
| client | client@cms.pt |
| courier | courier@cms.pt |
| staff | staff@cms.pt |
| admin | admin@cms.pt |

**Quick login without the form** (only while `debug` is true):
`http://localhost:8000/Project/api/dev-login.php?role=courier` – then open your page in the same browser.
This file will be deleted before submission.

## 7. Database while Hugo is away

Need a table that does not exist yet? Create it **exactly as in the ER diagram** in your own file
`database/NN_<module>_temp.sql` (e.g. `02_orders_temp.sql`). Hugo will merge everything into one `cms.sql`.

## 8. WP1 payments: local setup and test

Use the team's MockGateway Stripe test gateway. No real money is charged.
Get the test key privately from the team; never commit it.

For XAMPP, add these fields inside the returned array in your local
`Project/config/config.php` (see `config.example.php`):

```php
'mockgateway_slug' => 'stripe-nto8tj',
'mockgateway_key' => 'YOUR_TEST_KEY',
```

For Docker, add these lines to the local `.env` next to `docker-compose.yml`
(and recreate the web container with `docker compose up -d`):

```dotenv
MOCKGATEWAY_SLUG=stripe-nto8tj
MOCKGATEWAY_KEY=YOUR_TEST_KEY
```

Both local configuration files are ignored by Git.

As a client, create an order, open its details, click Pay, open the test
checkout, select an outcome and return to CMS to click Check payment.
PHP checks the payment with the gateway before marking the order paid.
Successful payments are recorded in PAYMENT and trigger dispatch.

Known issue: the hosted simulator displayed EUR 549.00 for a EUR 5.49
order during the local test. The Stripe-style API uses integer minor units
(549 cents); CMS checks the API amount and currency and records EUR 5.49.
The hosted display discrepancy remains open. The canceled-payment path
has not yet been tested end to end. Docker payment setup is not yet tested.
