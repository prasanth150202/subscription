# Subscriptions (PHP)

Razorpay subscriptions that create paid Shopify orders. Plain PHP, no framework and no Composer packages.
The previous Node/TypeScript version is kept in `legacy-node/` for reference.

## Requirements

PHP 8.1 or newer with the `pdo_pgsql`, `curl`, `openssl` and `mbstring` extensions, and PostgreSQL
(a local server or Supabase, see below).

## Setup

1. Copy `.env.example` to `.env` and fill it in (an `.env` from the Node version works as it is).
2. Create the tables: `php bin/migrate.php`. On a database the Node version already set up, this changes nothing.
3. Point the web server's document root at `public/`.
   - Apache: `public/.htaccess` sends every request to `public/index.php`.
   - nginx: `root /path/to/subscription/public; location / { try_files $uri /index.php$is_args$args; }` plus the usual PHP-FPM block.
   - Shared hosting where the document root can't change (for example Hostinger Git deploy into `public_html`): deploy the whole repo there. The root `.htaccess` sends every request into `public/`, so `.env`, `src/` and `storage/` are never served. Create `.env` on the server by hand, since it isn't in Git.
   - Local development: `php -S localhost:3000 -t public public/index.php`
4. Make `storage/` writable by the web server (logs, rate-limit counters and the cached Shopify token).
5. Schedule the daily check for 09:00 India time (03:30 UTC):
   `30 3 * * * php /path/to/subscription/bin/daily-check.php > /dev/null 2>&1`
6. Set `APP_ENV=production` in production.

## Supabase

1. In the Supabase dashboard open your project, click **Connect**, and copy the **Transaction pooler** string
   (host `aws-0-<region>.pooler.supabase.com`, port `6543`, user `postgres.<project-ref>`).
   Put your database password in it (URL-encode characters like `@`, `#`, `/`) and use it as `DATABASE_URL`.
   - Don't use the "Direct connection" (`db.<ref>.supabase.co`): it is IPv6-only, which many servers can't reach.
   - The **Session pooler** (same host, port `5432`) also works.
2. Run `php bin/migrate.php`. It creates the tables and enables row-level security on them, so Supabase's
   public Data API (anon key) cannot read customer data. The app itself is unaffected.
3. Use the `postgres` user from the connection string: the app needs to own the tables.

## Shopify access token

The app needs the scopes `read_products`, `read_customers`, `write_customers` and `write_orders`.

- **Dev Dashboard apps** (created from 2026): their tokens expire after 24 hours. Set `SHOPIFY_CLIENT_ID` and
  `SHOPIFY_CLIENT_SECRET` (the app's **Settings** page in the Dev Dashboard) and leave `SHOPIFY_ADMIN_TOKEN` blank.
  The app fetches a token with the client credentials grant, caches it in `storage/cache/shopify-token.json`,
  and fetches a new one about 5 minutes before it expires, or at once if Shopify rejects it.
  Check the setup with `php bin/shopify-token.php` (add `--renew` to force a new token). The app must be
  installed on the store, and the store must belong to the same organization as the app.
- **App and store in different organizations** (e.g. a client-owned store; client credentials answer `shop_not_permitted`):
  set `SHOPIFY_CLIENT_ID` and `SHOPIFY_CLIENT_SECRET`, add `<APP_URL>/admin/shopify/callback` to the app's **Redirect URLs**
  (new app version, released), then open `/admin/shopify` on the live site and click **Connect Shopify**. The app gets an
  expiring offline token (1 hour) plus a refresh token (90 days), keeps both in the `shopify_token` table (shared by every
  server), and renews them itself. Once connected this method is used before client credentials. If the refresh token
  expires or the client secret is rotated, the admin gets an email: click Connect again.
- **Older custom apps**: put the fixed Admin API access token in `SHOPIFY_ADMIN_TOKEN`.

## Endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/health` | Status and database check |
| POST | `/api/subscriptions` | Storefront starts a subscription |
| POST | `/api/subscriptions/callback` | Razorpay Checkout redirect; sends the customer to `CHECKOUT_RESULT_URL` |
| GET | `/pay?subscription_id=…&token=…` | Sends the customer to Razorpay's own payment page (Hosted Checkout) for an unpaid subscription; `POST /api/subscriptions` returns this link as `paymentUrl`. After paying, Razorpay posts to the callback → result page; Cancel/back → result page (cancelled), whose "Try again" comes back here. Paid/ended → result page |
| POST | `/api/customers/lookup` | Basket form, returning customers: `{email}` or `{phone}` → `{found, savedDetailsToken, name, email, phone, area, has}` with masked values only. Send `savedDetailsToken` to `POST /api/subscriptions` and the server fills in any name, email, phone or address left empty (token valid 3 h; 10 lookups per 15 min) |
| GET | `/api/subscriptions/status` | Result page details (needs the link's token): state, plan, products, payment, order |
| GET | `/api/subscriptions/manage` | Manage page details (needs the manage link's token) |
| POST | `/api/subscriptions/cancel` | Customer cancels from the manage page |
| POST | `/api/create-order`, `/api/verify-payment` | One-time payments (demo page: `/checkout.html`) |
| POST | `/webhooks/razorpay` | Razorpay webhooks |
| GET/POST | `/admin/login` | Admin sign-in page: password `ADMIN_PASSWORD` (plus username `ADMIN_USER` if set). Signed cookie session: ends after 2 h unused or 12 h in all; changing the password signs everyone out; 10 sign-in attempts per 15 min |
| POST | `/admin/logout` | Log out button in the admin header |
| GET | `/admin` | Admin (signed in): subscriptions by status, search |
| GET | `/admin/subscriptions/{id}` | One subscription: basket, payments, orders; edit customer and address; sync, pause, resume, cancel, delete draft |
| GET/POST | `/admin/new`, `/admin/subscriptions` | Create a basket subscription and get its payment link |
| GET | `/admin/payments` | Payment tracker: money collected this month and in all, refunds, upcoming charges (7 days / 5 weeks / 90 days), failed monthly payments, every payment with its charge number (2 of 6), order and refund; search and tabs |
| GET | `/admin/store?shop=…` | Header "Store" picker: show one Shopify store's subscriptions, payments and cancellations (remembered in a cookie; empty = all stores). Each subscription saves `shopDomain` (SHOPIFY_STORE_DOMAIN when created) |
| GET | `/admin/shopify` | Shopify connection: method, live check, scopes, token expiry, **Connect Shopify** (one-time approval for expiring tokens) |
| GET | `/admin/plans` | Plan options and the Razorpay plans, with a form to create a plan |
| POST | `/admin/plans` | Create a Razorpay plan (name, monthly ₹, length, description) |
| POST | `/admin/plans/{id}/retire` | Stop new subscriptions using a plan; running ones keep going |
| POST | `/admin/plans/{id}/restore` | Use a retired plan again (refused if another plan holds that price and length) |

### Basket subscriptions

`POST /api/subscriptions` with an `items` list starts a basket subscription: several products, one monthly charge, one Shopify order per charge with every product.

```json
{
  "items": [
    { "shopifyVariantId": "45170481201175", "quantity": 1 },
    { "shopifyVariantId": "45178053328919", "quantity": 2 }
  ],
  "planMonths": 6,
  "discountPercent": 30,
  "expectedMonthlyAmount": 251297,
  "name": "Priya Kumar", "email": "priya@example.com", "phone": "9876543210",
  "shippingAddress": { "address1": "12 MG Road", "address2": "", "city": "Chennai", "provinceCode": "TN", "zip": "600001" }
}
```

- The server prices each line from Shopify and applies the discount for `planMonths` from `SUBSCRIPTION_PLANS` (default `3:15,6:30,12:40`). Monthly amount = `round(basket total × (100 − discount) / 100)`, in paise.
- `discountPercent` and `expectedMonthlyAmount` are optional cross-checks. A different discount gives 400, a different amount gives 409 with the server's `monthlyAmount`, so the page can ask the customer to refresh.
- The server creates (or reuses) a Razorpay monthly plan for that amount, and the subscription runs for `planMonths` charges.
- Each order lists every product at the price locked in at signup, with the plan discount as a discount code (`SUBSCRIPTION-6M-30OFF`), so the order total equals the amount charged.
- Without `items`, the request is the original single-product one (`planId` + `shopifyVariantId`).

### After payment: the result page

Customers land on `CHECKOUT_RESULT_URL` (default `STORE_URL/pages/subscriptioncheckout`). The theme files are in `shopify-theme/` (section `subscription-checkout.liquid` and template `page.subscriptioncheckout.json`).

| Scenario | Who sends them | Link |
| --- | --- | --- |
| Paid | Razorpay → `/api/subscriptions/callback` | `?status=success&subscription_id=…&payment_id=…&token=…` |
| Payment failed | Razorpay → callback (error fields) | `?status=failed&…&error_code=…&error_reason=…&error_step=…&error_source=…&error_description=…` |
| Bad signature | callback | `?status=failed&error_code=SIGNATURE_MISMATCH&…` |
| Window closed | storefront, `result.cancelledUrl` from `POST /api/subscriptions` | `?status=cancelled&subscription_id=…&token=…` |
| Window timed out (`CHECKOUT_TIMEOUT_SECONDS`) | storefront, `result.timeoutUrl` | `?status=timeout&subscription_id=…&token=…` |

The link holds no personal data. The page calls `GET /api/subscriptions/status?subscription_id=…&payment_id=…&token=…`, which returns `state` (`confirmed`, `processing`, `awaiting_payment`, `payment_problem`, `paused`, `ended`), the plan, products, payment (amount, method such as "UPI · s•••@okhdfc" or "Visa card •••• 1111", date), the Shopify order number once the webhook has created it, and for unpaid subscriptions `paymentLink` to finish paying the same subscription. The page polls while `state` is `processing`. Once paid, the response also has `manageUrl`.

### Customer cancellation: the manage page

Every "subscription active" and "payment received" email, and the result page, links to `MANAGE_SUBSCRIPTION_URL` (default `STORE_URL/pages/manage-subscription`) with `?subscription_id=…&token=…`. The token only opens that subscription and doesn't expire. Theme files: section `manage-subscription.liquid` and template `page.manage-subscription.json`.

- `GET /api/subscriptions/manage?subscription_id=…&token=…` returns `state` (`active`, `cancel_scheduled`, `ended`, `awaiting_payment`, `other`), the plan, products, orders, `cancellation` {requested, requestedAt, effectiveAt, by}, `canCancel`, `cancelMode` (`cycle_end` or `now`) and `cancelNotice` (the sentence to show before cancelling).
- `POST /api/subscriptions/cancel` with `{"subscription_id", "token", "reason"}` returns `result` (`scheduled`, `cancelled`, `already_scheduled`, `already_ended`), `message` and the same details as above. Limited to 10 requests per 15 minutes per IP.

Policy: an **active** subscription is cancelled **at the end of the current cycle**, so the month already paid for is delivered and nothing more is charged. Razorpay keeps it `active` until then (the manage page and admin show "Ends after this month"), and the `subscription.cancelled` webhook marks it cancelled when the cycle ends. A subscription that isn't active (unpaid, paused, failed payments) is cancelled straight away. The customer gets a confirmation email and the admin gets an alert with the reason. The admin "Cancel at cycle end" button records the same fields (`cancelledBy = admin`).

## Layout

- `public/index.php`: front controller and routes
- `src/Routes/`: request handlers
- `src/Services/`: Razorpay, Shopify, email (built-in SMTP client) and order creation
- `src/Jobs/DailyCheck.php`: daily sync, also runnable from `/admin`
- `migrations/`: SQL files applied by `bin/migrate.php`
