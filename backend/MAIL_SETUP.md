# CHACHA outbound email setup

CHACHA sends account verification OTPs and ecosystem notifications through the Laravel mail transport. All application emails use this sender:

- From address: `no-reply@chachaprime.com`
- From name: `CHACHA Marketplace`
- Transport: SMTP

Configure the following values in the backend deployment's private `.env` file (never commit SMTP credentials):

```dotenv
MAIL_MAILER=smtp
MAIL_FROM_ADDRESS=no-reply@chachaprime.com
MAIL_FROM_NAME="CHACHA Marketplace"
MAIL_HOST=<SMTP_HOST_FROM_EMAIL_PROVIDER>
MAIL_PORT=<SMTP_PORT_FROM_EMAIL_PROVIDER>
MAIL_USERNAME=no-reply@chachaprime.com
MAIL_PASSWORD=<SMTP_MAILBOX_PASSWORD>
MAIL_SCHEME=<SMTP_SCHEME_FROM_EMAIL_PROVIDER>
MAIL_EHLO_DOMAIN=chachaprime.com
```

Use the SMTP host, port, and encryption scheme shown by the provider that hosts the `no-reply@chachaprime.com` mailbox. Do not guess these values. The mailbox must exist and be permitted to send mail for `chachaprime.com`.

After updating the deployment environment, refresh Laravel's cached configuration:

```bash
php artisan config:clear
php artisan config:cache
```

Then send a test message from the deployed application and verify inbox delivery, spam placement, and the From address. A successful application response alone does not prove delivery.

Email OTPs are six digits, stored as hashes, expire after ten minutes, and are limited to five verification attempts per issued code. Resending is rate-limited. OTP and ecosystem notifications use email only; no SMS transport is configured.
