# CHACHA — Custom Single-Vendor E-Commerce

Initial development foundation for a single-vendor storefront and one central admin system.

## Stack
- HTML/CSS/JavaScript storefront and admin UI
- Node.js + Express API
- MySQL 8.4 (primary database)
- Redis 7 (cache / future OTP and session throttling)
- Docker Compose
- Email OTP delivery via SMTP / Nodemailer

## Start locally or on the VPS
1. Copy `.env.example` to `.env` and set strong unique secrets/passwords.
2. Add `MYSQL_ROOT_PASSWORD` to `.env` (not committed).
3. Run `docker compose up -d --build`.
4. Check `http://127.0.0.1:3000/api/health`.
5. Storefront: `http://127.0.0.1:3000/` · Admin UI: `http://127.0.0.1:3000/admin`.

## Important production gaps
This is a starter foundation, not a production-ready store. Before public launch, implement and test admin/customer account provisioning, JWT/session middleware and role checks on every admin endpoint, CSRF/origin policy, OTP resend/cooldown and attempt limits, password/account recovery, product image storage, full CRUD screens, cart/checkout, payment gateway webhooks, shipping/tax rules, order state transitions, audit logs, backups, monitoring and Nginx TLS configuration. Never commit `.env` or credentials.

## Initial database
MySQL schema is in `db/schema.sql`. The schema creates admin/customer, hierarchical category, product/image, order/item and OTP tables. Create the first owner admin through a one-time secure provisioning script before exposing admin routes.

## Admin authentication and catalog API (development milestone 2)
- Admin OTP login: `POST /api/auth/request-otp` with `{ "email": "...", "purpose": "admin_login" }`, then `POST /api/auth/verify-otp` with email, six-digit code and purpose. A short-lived JWT is returned.
- Provision the first owner once from the project root: `node scripts/create-owner.js "Owner Name" owner@example.com "A-long-unique-password"` (the password is stored as a bcrypt hash; sign-in is OTP based).
- Authenticated admin routes: `GET /api/admin/summary`, `GET/POST/PUT/DELETE /api/admin/categories`, `GET/POST/PUT/DELETE /api/admin/products`, and `GET /api/admin/orders`.
- Admin APIs fail closed without a valid JWT. Role permissions are checked server-side. Product/category delete operations archive/deactivate records instead of hard-deleting them.
- Configure SMTP before requesting OTP. The app does not include or store any real credentials.

## Deployment safety notes
Use HTTPS only in production, restrict MySQL/Redis to the private Docker network, set a unique JWT secret (32+ characters), configure SMTP credentials in the VPS environment (never Git), and run database backups before schema changes. This milestone is a development foundation; perform security review and end-to-end tests before taking payments or public orders.

## Premium UI direction and advanced catalogue

- Admin interface: `backend/public/admin/index.html` (premium SaaS-style dashboard and product editor preview).
- Storefront product detail: `frontend/product.html` (premium storefront product detail preview).
- MySQL extension: `db/002_product_variants_and_fulfilment.sql` adds reusable attribute libraries, product variants, sourcing, public specifications and shipment tracking.

The admin/product pages include interactive front-end previews. Their demo metrics, sample product records and button actions are not production persistence. Connect the product editor, media storage, variant matrix, order fulfilment and tracking screens to authenticated APIs before live use. Apply the SQL extension after the base `db/schema.sql`. Keep SMTP and database credentials in deployment environment secrets, never in source control.


## Advanced catalogue API (development stage)

Apply the base schema and then `db/002_product_variants_and_fulfilment.sql` to the same MySQL 8 database. The extension creates reusable attribute libraries, product variants, supplier traceability, public specifications and order shipments.

Authenticated admin endpoints (send `Authorization: Bearer <token>`):

- `GET /api/admin/attribute-libraries` — registered options and swatches.
- `POST /api/admin/attribute-libraries/:groupCode/values` — add a reusable option value.
- `PUT /api/admin/attribute-values/:id` — update or deactivate an option value.
- `GET /api/admin/products/:id/variants` — variant matrix and linked option values.
- `POST /api/admin/products/:id/variants` — create a variant and link registered option IDs.
- `PUT /api/admin/variants/:id` — update a variant and its option links.
- `GET /api/admin/products/:id/details` — product, images, sourcing and specifications.
- `PUT /api/admin/products/:id/sourcing` — save internal supplier/manufacturer information.
- `PUT /api/admin/products/:id/specifications` — replace the product specification set.
- `GET /api/admin/orders/:id/shipments` and `POST /api/admin/orders/:id/shipments` — manage shipment tracking.

Public storefront endpoint:

- `GET /api/products/:slug` — active product, gallery, public specifications and active variants with swatches.

These endpoints are backend foundations. The current admin HTML still contains preview/sample interactions in places; connect each editor control to these endpoints before treating the UI as production-ready. Image binary upload, checkout/payment capture, customer registration, and end-to-end order lifecycle remain subsequent implementation work.


## Product editor and media milestone

The admin product editor now loads category and option libraries from the authenticated API, generates a variant combination matrix from selected registered values, saves product basics and sourcing data, persists public specifications, uploads multiple product images, and refreshes the product list from MySQL. Image uploads are limited to JPEG, PNG, WebP and AVIF, 8 MB each, up to 12 images per request. Uploaded files are stored in `backend/public/uploads` and the Docker Compose bind mount preserves them across container recreation.

For a fresh Docker database, Compose mounts migrations 001–004 into MySQL's initialization directory. MySQL only runs initialization scripts when the data directory is empty. For an existing database, take a backup first, then apply `db/002_product_variants_and_fulfilment.sql` and `db/003_product_editor_fields.sql` manually in that order. Do not rerun an ALTER migration that has already been applied.

Product editor API flow: create product → save supplier traceability → save public specifications → create selected variant combinations → upload product media. If a later step fails, the base product may already exist; check the product list before retrying to avoid duplicate records. Product editing of existing records and transactional multi-step product publishing remain follow-up work.


## Catalogue operations added in this stage

- Admin product editing now loads the saved product, sourcing record, specifications and image previews into the product editor. Saving an existing product uses the update endpoint; new variant generation remains a create-product workflow.
- CSV export: `GET /api/admin/products/export.csv` (Bearer admin token).
- CSV import: `POST /api/admin/products/import.csv` as multipart form data with field `file`.
- CSV required columns: `name,price`. Optional columns: `sku,brand,compare_at_price,stock_qty,status,description`.
- CSV import is limited to 1,000 rows and 2 MB per file. Valid status values are `draft` and `active`. The response reports row-level failures; import is not all-or-nothing.
- Bulk status update: `POST /api/admin/products/bulk-status` with `{ "ids": [1,2], "status": "active" }`.
- Product image order: `PUT /api/admin/product-images/reorder` with `{ "items": [{"id": 1, "sort_order": 0}] }`.

### Deployment and verification note

Run `npm install`, apply `db/schema.sql`, `db/002_product_variants_and_fulfilment.sql`, and `db/003_product_editor_fields.sql` in that order, then configure `.env` from `.env.example`. The current build environment used for this source update does not have Docker installed, so `docker compose config`, container startup, and live MySQL/Redis integration could not be verified here. Run those checks on the Hostinger VPS before production use.

## Order operations update (v0.4)

Apply database migrations in order after the base schema and earlier migrations:

```bash
mysql -u "$MYSQL_USER" -p "$MYSQL_DATABASE" < db/002_product_variants_and_fulfilment.sql
mysql -u "$MYSQL_USER" -p "$MYSQL_DATABASE" < db/003_product_editor_fields.sql
mysql -u "$MYSQL_USER" -p "$MYSQL_DATABASE" < db/004_order_operations.sql
```

The admin Orders workspace now uses the authenticated order list/detail APIs, searchable status filters, guarded order-status transitions, shipment creation, and an order activity timeline. A random 192-bit tracking token is generated when a shipment is first recorded; the public tracking endpoint returns only order status, carrier/tracking data, and customer-safe activity (not customer address or email).

Important: the repository still needs a real deployment configuration and end-to-end testing against the target MySQL version, Redis, SMTP provider, and VPS reverse proxy before production use. Do not expose the admin API publicly without HTTPS, secure secrets, backups, and a provisioned owner account.


### Order operations and tracking milestone

For an existing database that already has migrations 002 and 003, apply only `db/004_order_operations.sql` after taking a backup. Fresh Docker volumes automatically receive migration 004. The Orders page now lists real orders from MySQL, filters by status and order/email search, opens an order detail view, shows line items and address, records guarded status changes, adds courier/tracking information, and displays an order activity timeline.

A cryptographically random 48-character token is created when the first shipment is recorded. The customer-facing page is `/track/<token>` and calls the privacy-limited `GET /api/track/:token` endpoint. It does not expose customer email or shipping address. Carrier tracking URLs must use HTTPS.

Verification performed for this source package: Node.js syntax check on the Express server and inline admin JavaScript; ZIP archive integrity check. Docker, MySQL migration execution, SMTP, browser rendering, and VPS deployment have not been tested in this environment.


## Checkout & payments (v0.7–v0.8)
- Checkout accepts LianLian Global Acquiring only. Cash on Delivery is not offered in the checkout UI or API. Legacy enum values remain solely for reading old records.
- The integration uses the v3 Global Acquiring API and LianLian-hosted cashier page. The request omits `payment_method` so the cashier can show the methods enabled for the merchant account.
- Checkout recalculates prices server-side, locks and reserves inventory, creates the order and payment transaction, then redirects the customer to the returned HTTPS `payment_url`.
- Verified notifications and an authenticated admin payment-query action can confirm a payment. Redirects alone never mark an order paid. Payment confirmation compares amount/currency when those values are present in the provider response.
- If hosted-checkout creation fails, reserved stock is released transactionally once and the order is marked cancelled/failed.
- The admin now includes live database-backed overview metrics, products, category management, orders/fulfilment, inventory adjustments, customer listing, daily sales/top-product reports, payment reconciliation and read-only configuration diagnostics.
- At v0.8, Marketing and editable store settings were not yet implemented; these are added in v0.9 below.
- The checkout UI expects a customer JWT in `localStorage.chacha_customer_token` and a cart in `localStorage.chacha_cart` with `product_id`, optional `variant_id`, and `quantity`. The server ignores client prices.

The documented signing algorithm is **SHA1withRSA**, not RSA-SHA256. The request headers include `signature`, `timezone`, `timestamp` (`yyyyMMddHHmmss`), `accept-version` and `Content-Type: application/json`. Merchant public key is registered in the LianLian merchant portal; the merchant keeps its PKCS8 private key securely on the server. The provider public key is used to verify LianLian responses/notifications.

The payment-create request omits `payment_method` in hosted cashier mode so LianLian can present the methods enabled for the merchant. Their payment method catalogue includes international cards, Apple Pay, Google Pay, Afterpay, Klarna, Alipay CN/HK, WeChat Pay and various country-specific wallets/bank methods. Actual methods shown depend on merchant approval, country, currency, transaction context and LianLian's enablement.

Configuration required:
- `LIANLIAN_MODE=sandbox` until certification is passed.
- `LIANLIAN_MERCHANT_STATUS=pending` keeps production locked.
- `LIANLIAN_MERCHANT_ID`, optional `LIANLIAN_SUB_MERCHANT_ID`, `LIANLIAN_MERCHANT_COUNTRY`.
- `LIANLIAN_PRIVATE_KEY_FILE` (merchant PKCS8 private key) and `LIANLIAN_PUBLIC_KEY_FILE` (LianLian public key).
- Set `LIANLIAN_MODE=production` and merchant status `approved` only after LianLian confirms production credentials and certification.

Migration `db/006_lianlian_only.sql` is for databases that already applied migration 005. Back up the database first. If previous test COD orders exist, reconcile/archive them before changing the ENUM. The migration adds `merchant_transaction_id` for callback matching and makes LianLian the only provider.

Important: this is an integration implementation against the published API schema, not proof of a successful sandbox transaction. Before production, validate the exact merchant-specific required fields, response signature header format, fixed callback acknowledgement, payment status query and failure/expiry stock-release process using LianLian's issued sandbox merchant credentials and test scenarios. Do not treat redirect success as proof of payment; only verified provider notification/query can mark an order paid. Do not store API secrets or private keys in Git.


## Admin operations update (v0.8)

The dashboard no longer displays hard-coded sample sales/orders/customers. Overview figures and recent orders are read from MySQL. Added admin APIs for inventory listing/adjustment, customer listing, daily sales/top-product reports, configuration diagnostics, and LianLian payment query reconciliation. Category management is connected to the existing category APIs. Admin payment verification uses the provider query endpoint and does not trust the browser redirect.

Verification performed for v0.8 source: `node --check` on the Express server and LianLian adapter, `node --check` on the admin inline JavaScript, and the two adapter unit tests. No Docker, MySQL migrations, Redis, SMTP delivery, browser end-to-end, LianLian sandbox credentials, provider callback, or VPS deployment tests were possible here. The package is an integration-ready development build, not a production-certified deployment.


## Storefront CMS & marketing update (v0.9)

Migration `db/007_marketing_storefront.sql` adds MySQL-backed public store settings, scheduled storefront banners, and coupon definitions. The admin Marketing workspace can create/pause coupon codes and publish/pause/delete HTTPS banners. The storefront now reads its announcement bar, tagline, display currency, top-level categories, products, active homepage hero banner and homepage promotional banners from the API. Store settings can edit store profile text, support contacts, policy URLs and social links; public settings are explicitly allow-listed.

Coupon definitions are currently managed in Admin but are **not yet applied at checkout**: discount calculation, usage reservation, redemption audit and refund/reversal handling must be implemented before offering coupon codes to customers. The Admin screen states this limitation. `default_currency` is a storefront display setting; checkout charging currency remains `STORE_CURRENCY` in the server environment.

For a fresh Docker database, Compose now mounts migrations 006 and 007 after 005. For an existing database, back up MySQL and apply only migrations not previously applied, in order. MySQL initialization mounts run only when the data volume is first created; existing installations must run the new migration manually:

```bash
mysql -u "$MYSQL_USER" -p "$MYSQL_DATABASE" < db/007_marketing_storefront.sql
```

If migration 006 has not been applied yet, apply it before 007. Do not rerun already-applied ALTER migrations.


## v0.10 — Customer accounts and coupon redemption
- Customer email OTP can create a customer account on first verification (name required); existing customers sign in without re-registration.
- Customer account endpoints support profile, saved delivery addresses, order history and order detail.
- `frontend/account.html` is the customer account portal. The storefront Account link opens it.
- Checkout can preload a saved/default address and accepts a coupon code.
- Coupon eligibility, minimum spend, expiry, usage limit and discount are recalculated from server-side product prices in the checkout transaction. Redemptions are recorded and released if hosted payment initiation fails.
- Apply the new migration after v0.9: `mysql -u "$MYSQL_USER" -p "$MYSQL_DATABASE" < db/008_customer_accounts_and_coupons.sql`.
- Do not reset or delete the existing MySQL volume when upgrading.


## v0.11 — Storefront shopping experience
- Product detail page loads live product data, images, published specifications and variant options from the catalog API. Variant price and stock are selected from server-provided variant records.
- Search endpoint searches active products by name, SKU and description with bounded results.
- Storefront cards link to product detail pages and support quick-add for simple products.
- Browser cart supports quantity changes and item removal; checkout still revalidates products, variants, prices and stock on the server.
- Customer wishlist API is authenticated and customer-scoped; add/remove and wishlist page are included.
- New pages: `/cart.html` and `/wishlist.html`; product details are at `/product.html?slug=<product-slug>`.
- Apply migration after v0.10: `mysql -u "$MYSQL_USER" -p "$MYSQL_DATABASE" < db/009_storefront_cart_wishlist.sql`.
- The cart is intentionally browser-local in this version. Server-side stock and price remain authoritative at checkout.


## Hostinger KVM 1 deployment and automatic updates

The production VPS is Ubuntu 24.04 on Hostinger KVM. This repository uses SSH-based GitHub Actions deployment rather than the Hostinger Docker Manager API because the currently installed Ubuntu image reports that Docker Manager is unsupported. Docker Engine and the Compose plugin are installed directly on Ubuntu.

### First-time VPS setup (run once as root in PuTTY)

After confirming the VPS is running and you are logged in as root, run:

```bash
curl -fsSL https://raw.githubusercontent.com/chachaprime/chacha/main/chacha-ecommerce/scripts/vps-bootstrap-ubuntu24.sh -o /root/chacha-bootstrap.sh
bash /root/chacha-bootstrap.sh
```

The bootstrap script installs Docker Engine, Docker Compose, Git, Nginx and Certbot; creates the restricted-purpose `chacha-deploy` account; clones this public repository to `/opt/chacha/repo`; creates generated database/JWT secrets in `/etc/chacha/chacha.env`; configures an Nginx reverse proxy; and starts the initial Compose project. It does not delete Docker volumes. Keep `/etc/chacha/chacha.env` and `/etc/chacha/secrets` outside Git.

At the end, the script prints a one-time SSH private key. Copy it directly from PuTTY into the GitHub Actions secret `VPS_PRIVATE_KEY`; do not send it in chat. The matching public key is installed for `chacha-deploy`, and the temporary private-key file is deleted from the VPS.

### GitHub Actions settings

In repository Settings → Secrets and variables → Actions, create these repository secrets:

- `VPS_HOST` — the VPS IPv4 address shown in Hostinger.
- `VPS_USER` — `chacha-deploy`.
- `VPS_PRIVATE_KEY` — the complete private key printed once by the bootstrap script.

Optional variable: `VPS_PORT` = `22`.

The workflow `.github/workflows/deploy.yml` runs source checks and the LianLian adapter tests on every push to `main`. When the three SSH secrets exist, it connects to the VPS and runs `scripts/deploy-vps.sh`, which fetches the latest `main`, validates Compose configuration, rebuilds/restarts the containers and checks `/api/health`. Until those secrets exist, tests still run and deployment is intentionally skipped.

### Runtime configuration

The bootstrap script generates strong MySQL and JWT secrets in `/etc/chacha/chacha.env`. Configure SMTP values there when ready. Payment remains in LianLian sandbox mode with merchant status pending. Do not switch to production until LianLian approval and verified merchant keys are in place. Put the PKCS#8 merchant private key and LianLian public key under `/etc/chacha/secrets/` with restrictive permissions; never commit them.

### Domain and TLS

Point the apex and `www` DNS A records to the VPS IPv4 address. After DNS resolves to this server, run:

```bash
certbot --nginx -d chachaprime.com -d www.chachaprime.com --redirect
```

The Nginx site proxies HTTPS traffic to the app bound only to `127.0.0.1:3000`. MySQL and Redis are not published to the public network.

### Database safety

MySQL data persists in the named Docker volume `mysql_data`; Redis data persists in `redis_data`; product uploads persist in the bind-mounted `backend/public/uploads` folder. Never run `docker compose down -v` on production. MySQL initialization migrations 001–009 are mounted for a fresh data volume. MySQL only runs its initialization directory when the data directory is empty; existing databases need reviewed, one-time migration execution rather than re-running initialization scripts.
