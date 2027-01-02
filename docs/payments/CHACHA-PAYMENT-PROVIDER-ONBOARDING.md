# CHACHA payment provider onboarding register

**Purpose:** operational evidence checklist for evaluating payment providers before any adapter, sandbox checkout or live connection is enabled.

**Current status:** planning and evidence collection only. No provider in this register is approved or connected. A provider name in this file is not proof of market coverage, merchant eligibility, currency support or a production contract.

## Approval rules

A provider may move from **Candidate** to **Documentation reviewed** only when its exact product and current official integration documentation are recorded. It may move to **Sandbox eligible** only after the merchant entity, market, supported currencies, sandbox account, callback verification, transaction inquiry and test credentials are independently confirmed. Live enablement requires separate written approval after security, reconciliation and operational tests pass.

Never store API secrets, passwords, private keys or full credentials in this register, Git, issue comments or frontend code. Store them only in the approved server-side deployment secret store.

## Provider evidence register

| Market | Candidate | Exact product / intended flow | Current evidence state | Blocking evidence |
|---|---|---|---|---|
| Pakistan | GoPayFast / PayFast Pakistan | Hosted online checkout; sandbox scaffold exists | Partial published hosted-checkout guide reviewed; sandbox endpoint paths are allowlisted in code | Merchant-specific current manual; callback signature/authentication; transaction inquiry/status API; event identifiers/retry policy; supported currencies and settlement; sandbox merchant credentials |
| Pakistan | HBL Internet Payment Gateway (CyberSource) | Online card acquiring candidate; UnionPay UPOP is a separately listed HBL option | HBL's published FAQ describes the service, notification-based backend updates, 3-D Secure, PCI DSS handling, merchant portal, USD/EUR/GBP/AED/PKR and two-working-day settlement. FAQ is old and must be reconfirmed. | Current merchant-specific API package and terms; confirmation that CHACHA's registered Pakistan entity and HBL business account qualify; current currencies/fees/settlement; sandbox; exact callback authentication and inquiry APIs; refunds/disputes |
| Pakistan | Cash on Delivery | Rider cash collection, handover and reconciliation | Operational workflow required; not a gateway | COD eligibility and limits; proof of delivery/collection; rider cash handover; discrepancy workflow; daily reconciliation and audit |
| China | Alipay / Alipay+ | Exact product still to be selected; Alipay+ Order Code is one documented option, not a blanket confirmation of every Alipay product | Official Alipay+ Order Code documentation describes signed API requests, signed notifications, acknowledgements and regional gateway selection; an inquiry API is documented separately. | Confirm whether CHACHA should contract for Alipay+ Order Code or another Alipay product; merchant/acquirer eligibility; sandbox account; current signature key lifecycle and inquiry contract; currencies, settlement, refunds and disputes |
| China | WeChat Pay Global | API v3 documented; exact mode (Native, H5, JSAPI, Mini Program or institutional mode) still to be selected | Official Global API v3 documentation describes SHA256-RSA request/response signatures, AES-256-GCM protected callback data, duplicate notification handling and order query. | Confirm CHACHA merchant mode and contracting entity; selected product and app/merchant IDs; official SDK/certificate onboarding; sandbox; currencies, settlement, refunds and disputes |
| China | Lian Lian Pay | Exact collection/acquiring product to be selected | Product and contracting route not confirmed | Product scope; legal entity eligibility; official API guide; sandbox; signature/callback; inquiry; currencies, settlement and fees |
| China / cross-border | PingPong Checkout | Hosted Redirect Checkout and non-hosted local payment APIs are documented; exact method/country/currency selection remains necessary | Official documentation describes payment notifications with signature verification, transaction query, refunds/refund query and settlement reconciliation. Documentation explicitly warns that browser return alone does not prove payment success. | Confirm contracting entity and merchant eligibility; enabled production/sandbox site; supported trade countries and payment methods; signing keys; currency precision; settlement terms and refund capabilities per method |
| UAE | Provider selection required | UAE-eligible acquiring / checkout provider | No provider selected | Select provider based on contracting entity, customer markets, presentment and settlement currencies, acquiring methods, fees, settlement and support |
| Cross-market | Payoneer Checkout | Hosted/embedded checkout candidate, but only for eligible incorporated entities | Official application guidance says Checkout is available to companies registered in the US, Hong Kong, UK and Singapore (jurisdiction-specific requirements apply). Current product page says the Checkout service is provided by Stripe entities exclusively to US and Hong Kong entities, is not intended for Mainland China entities, and its eligibility notice specifies a Hong Kong entity and monthly webstore volume above USD 20,000. The public pages therefore require direct clarification for any non-HK route. | Confirm exact contracting entity/product eligibility in writing; reconcile differences between public eligibility pages; current API version; sandbox; notification shared-secret verification; payment/chargeback state handling; currencies, fees and settlement |

## Initial official-documentation findings (29 December 2026)

These are documentation observations, not merchant approvals or production capability claims:

- **HBL:** its published Internet Payment Gateway FAQ says the service is provided through CyberSource, describes notification-based backend updates and lists 3-D Secure, PCI DSS handling, merchant portal, USD/EUR/GBP/AED/PKR and two-working-day settlement. The FAQ also states a registered Pakistan business and a business-named HBL account are basic requirements. Because the accessible FAQ is old, all commercial and technical details must be reconfirmed directly with HBL before relying on them. [HBL Internet Payment Gateway FAQ](https://www.hbl.com/assets/documents/HBL_IPG_FAQs.pdf).
- **WeChat Pay Global:** official API v3 documentation specifies SHA256-RSA signatures and AES-256-GCM protection for callback data, recommends official SDKs, and its Global API documents order query and repeated-notification handling. The correct merchant mode and legal entity remain unconfirmed. [API v3 introduction](https://pay.wechatpay.cn/doc/global/v3/en/4012357105), [Global Query Order](https://pay.wechatpay.cn/doc/global/v3/en/4012356519), [Payment Result Notification](https://pay.wechatpay.cn/doc/global/v3/en/4012356834).
- **Alipay+:** official Order Code Payment documentation describes signed requests and notifications, notification acknowledgement, and regional gateway selection. The `inquiryPayment` API is documented in the Alipay+ API reference. This does not establish that every Alipay product or direct merchant route is available to CHACHA. [Accept payments](https://docs.alipayplus.com/alipayplus/alipayplus/ams_oc/acceptpayment), [inquiryPayment](https://docs.alipayplus.com/alipayplus/alipayplus/api_mpp_std/inquiry_payment).
- **LianLian Global:** official documentation describes hosted cashier, embedded iframe and Direct API modes, with PCI qualification required for Direct API, and lists payment/query/refund APIs and notifications. Product eligibility and contracting terms remain unconfirmed. [LianLian Global Acquiring documentation](https://doc.lianlianpay.com/).

## Additional official-documentation findings (29 December 2026)

- **PingPong Checkout:** official Redirect Checkout documentation specifies a hosted payment URL, asynchronous payment notification, transaction query, refund/refund query and reconciliation resources. The non-hosted local payment guide documents signed notifications and recommends transaction query when notifications are delayed; payment-method availability and required shopper/device fields vary by trade country and method. Browser return is not proof of payment. [Redirect Checkout](https://acquirer-api-docs-v4-en.pingpongx.com/en/notes/integrate/link/), [Transaction Query](https://acquirer-api-docs-v4-en.pingpongx.com/en/notes/checkout/api/getOne/), [Non-hosted Local Payment](https://acquirer-api-docs-v4.pingpongx.com/en/notes/integrate/non-hosted-apm/).
- **Payoneer Checkout:** public eligibility information is not uniform across the product pages. The application page lists US, Hong Kong, UK and Singapore incorporated companies (with jurisdiction-specific requirements); the current product page states the service is provided by Stripe entities exclusively to US and Hong Kong entities, excludes Mainland China entities, and displays an eligibility notice requiring a Hong Kong entity and monthly webstore volume above USD 20,000. Do not assume CHACHA qualifies: obtain written confirmation for the exact contracting entity and product. Its notification documentation recommends shared-secret validation, HTTP 200 acknowledgement and notes retries for unacknowledged events. [Apply for Checkout](https://checkoutdocs.payoneer.com/docs/apply-for-checkout), [Checkout product and eligibility](https://www.payoneer.com/checkout/), [Notifications](https://checkoutdocs.payoneer.com/docs/create-notification-endpoints).
- **Product identity warning:** the GoPay merchant API at `gopay.com.pk` is a separate service from GoPayFast / PayFast Pakistan at `gopayfast.com`. Do not treat its API, credentials, endpoints or webhook behavior as GoPayFast documentation. [GoPay Merchant API](https://gopay.com.pk/developer/docs).

## Required evidence for every provider

Record the following in an approved internal provider record before implementation:

1. **Merchant and legal scope:** contracting legal entity, registration country, merchant account owner, supported sales countries and any restrictions.
2. **Exact product:** product name and checkout mode (hosted page, SDK, API, QR, wallet, collection or payout). Do not infer checkout capability from a provider brand.
3. **Technical documentation:** official documentation URL, version/date, API base URLs by environment, authentication, request/response schemas, rate limits and support contact.
4. **Sandbox access:** sandbox merchant identifier and credential presence verified in server secret storage; test card/wallet/account instructions; allowed callback domains.
5. **Payment verification:** exact signature algorithm or maintained verification library, raw-body rules, timestamp/replay behavior where supported, event ID, retry policy and duplicate handling.
6. **Status inquiry:** server-to-server query endpoint, authentication, provider reference fields, state mapping and timeout/retry rules.
7. **Money and settlement:** presentment currencies, settlement currencies, decimal precision, FX behavior, fees, reserves, settlement cycle and bank account requirements.
8. **Post-payment operations:** partial/full refunds, voids, reversals, chargebacks/disputes, evidence deadlines and reconciliation file/API format.
9. **Security and privacy:** PCI scope, data retention, personal-data handling, key rotation, webhook IP guidance if officially provided, and incident escalation.
10. **Approval:** technical reviewer, finance reviewer, legal/compliance reviewer, sandbox test evidence and explicit production approver.

## Status vocabulary

- **Candidate:** named for evaluation; no eligibility implied.
- **Documentation reviewed:** exact product and current official technical documents recorded.
- **Commercially eligible:** provider confirms the CHACHA contracting entity and market.
- **Sandbox eligible:** credentials provisioned securely and verification/inquiry behavior is documented.
- **Sandbox tested:** positive, negative, duplicate, replay, mismatch, refund and reconciliation tests pass.
- **Live approved:** explicit written approval exists and live secrets are installed server-side.
- **Connected:** production health checks and operational monitoring confirm the integration is active.

Do not skip statuses or infer a later status from configuration fields alone.

## CHACHA implementation sequence

1. Complete the PayFast Pakistan documentation gaps with the provider; keep checkout blocked until then.
2. Obtain HBL's official merchant/API package and verify Pakistan entity eligibility.
3. Select the exact Alipay and WeChat Pay checkout products against CHACHA's contracting entity and intended customer journey.
4. Determine whether Lian Lian Pay and PingPong are checkout, collection or payout services for the actual merchant contract.
5. Select a UAE provider only after the UAE contracting entity and settlement requirements are known.
6. Reassess Payoneer Checkout only against its current product availability and merchant eligibility.

**Safety invariant:** browser return pages never prove payment success. Only a provider-authenticated server event or independently authenticated server-side status inquiry, matched to the internal order, amount, currency and merchant account, may advance payment state.

## PayFast Pakistan verification research update (29 December 2026)

A further review of the publicly accessible PayFast material clarifies the operational flow but does not close the cryptographic verification gate:

- The published GoPayFast Google Pay / hosted-checkout PDF documents the server-side access-token request and hosted form POST. It identifies `CHECKOUT_URL` as the backend destination to which payment information is pushed, and describes `SIGNATURE` and `VERSION` as random merchant-supplied strings. Its “Validation Hash” section is present but contains no algorithm or implementation. The document therefore does **not** establish a secure IPN authentication algorithm or server-side transaction-inquiry contract. [GoPayFast hosted-checkout guide](https://gopayfast.com/wp-content/uploads/google-pay-developer-doc.pdf).
- The Premier PayFast Merchant Portal 2.0 guide (Version 2.0, September 2026) confirms that Payment Notifications (IPN) are sent to the merchant website/system and can be reviewed in the portal when a website did not receive confirmation. It also documents transaction search by Order ID / Transaction ID, refunds, and settlement exports. These are useful operational capabilities, but the guide is a merchant-portal manual, not an API specification: it does not define the callback signature, raw-body rules, replay protection, webhook event identifiers, retry contract or server-to-server inquiry endpoint. [Premier PayFast Merchant Portal User Guide](https://premier-payfast.github.io/Merchant-Portal-User-Guide/).
- Third-party libraries and integrations describe validation-hash and inquiry patterns, but they are not authoritative provider specifications. Do not copy their algorithms or endpoints into CHACHA without written confirmation from PayFast for the actual merchant account and API version.

**Updated PayFast blocker / provider request:** ask PayFast technical support to supply the current merchant-specific OneCheckout/IPG integration pack, including (1) exact IPN payload schema and cryptographic validation-hash formula or official verification SDK, including field ordering/encoding and passphrase rules; (2) replay/timestamp and retry behavior; (3) authenticated transaction inquiry endpoint, request/response schema and status mapping; (4) transaction reference and event identity rules; (5) refund API documentation and enablement requirements; and (6) sandbox merchant credentials and test scenarios. The Merchant Portal guide lists support at cs@gopayfast.com and +92 21 37133278; use the merchant's own account contact details if they differ.

**Implementation decision remains unchanged:** keep `PAYFAST_ENABLED=false`, keep the customer checkout route disabled, and do not accept browser return parameters or the random `SIGNATURE` field as proof of payment. Once PayFast supplies the missing written technical contract, implement and test the provider-specific verifier and status inquiry before any order/payment state transition.
