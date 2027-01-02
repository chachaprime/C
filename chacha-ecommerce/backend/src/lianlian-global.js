'use strict';
const crypto = require('crypto');
const fs = require('fs');

const SANDBOX_BASE = 'https://celer-api.LianLianpay-inc.com';
const PRODUCTION_BASE = 'https://gpapi.lianlianpay.com';

function readKey(fileEnv, inlineEnv) {
  if (process.env[fileEnv] && fs.existsSync(process.env[fileEnv])) return fs.readFileSync(process.env[fileEnv], 'utf8');
  if (process.env[inlineEnv]) return process.env[inlineEnv].replace(/\\n/g, '\n');
  return null;
}
function getConfig() {
  const mode = (process.env.LIANLIAN_MODE || 'sandbox').toLowerCase();
  return {
    mode,
    merchantId: process.env.LIANLIAN_MERCHANT_ID || '',
    subMerchantId: process.env.LIANLIAN_SUB_MERCHANT_ID || '',
    country: (process.env.LIANLIAN_MERCHANT_COUNTRY || '').toUpperCase(),
    timezone: process.env.LIANLIAN_TIMEZONE || 'Asia/Shanghai',
    acceptVersion: process.env.LIANLIAN_ACCEPT_VERSION || '3.5',
    privateKey: readKey('LIANLIAN_PRIVATE_KEY_FILE', 'LIANLIAN_PRIVATE_KEY'),
    publicKey: readKey('LIANLIAN_PUBLIC_KEY_FILE', 'LIANLIAN_PUBLIC_KEY'),
    baseUrl: mode === 'production' ? PRODUCTION_BASE : SANDBOX_BASE
  };
}
function isConfigured() {
  const c = getConfig();
  return Boolean(c.merchantId && c.country && c.privateKey && c.publicKey);
}
function sortedValue(value) {
  if (Array.isArray(value)) return value.map(sortedValue);
  if (value && typeof value === 'object') {
    return Object.fromEntries(Object.keys(value).sort().filter(k => value[k] !== null && value[k] !== undefined).map(k => [k, sortedValue(value[k])]));
  }
  return value;
}
function flattenFactors(value, prefix = '') {
  const parts = [];
  if (Array.isArray(value)) {
    for (const item of value) parts.push(...flattenFactors(item, prefix));
  } else if (value && typeof value === 'object') {
    for (const key of Object.keys(value).sort()) {
      const v = value[key];
      if (v === null || v === undefined) continue;
      const nested = flattenFactors(v, key);
      parts.push(...nested);
    }
  } else if (prefix) {
    parts.push(`${prefix}=${String(value)}`);
  }
  return parts;
}
function canonicalize(value) {
  const sorted = sortedValue(value);
  return flattenFactors(sorted).join('&');
}
function signBody(bodyObject, privateKey) {
  const canonical = canonicalize(bodyObject);
  return crypto.sign('RSA-SHA1', Buffer.from(canonical, 'utf8'), privateKey).toString('base64');
}
function verifyBodySignature(bodyObject, signature, publicKey) {
  if (!signature || !publicKey) return false;
  return crypto.verify('RSA-SHA1', Buffer.from(canonicalize(bodyObject), 'utf8'), publicKey, Buffer.from(signature, 'base64'));
}
function timestampForProvider(date = new Date()) {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: getConfig().timezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
  }).formatToParts(date);
  const p = Object.fromEntries(parts.map(x => [x.type, x.value]));
  return `${p.year}${p.month}${p.day}${p.hour}${p.minute}${p.second}`;
}
async function request(path, method, bodyObject = null) {
  const c = getConfig();
  if (!isConfigured()) throw Object.assign(new Error('Configure the LianLian Global Acquiring merchant ID, merchant public-key registration, and PKCS8 merchant private key.'), { code: 'LIANLIAN_NOT_CONFIGURED', status: 503 });
  if (c.mode === 'production' && (process.env.LIANLIAN_MERCHANT_STATUS || 'pending').toLowerCase() !== 'approved') {
    throw Object.assign(new Error('Production payment is locked until the LianLian merchant application is approved.'), { code: 'LIANLIAN_MERCHANT_PENDING', status: 503 });
  }
  const timestamp = timestampForProvider();
  const headers = {
    'Content-Type': 'application/json',
    'timezone': c.timezone,
    'timestamp': timestamp,
    'accept-version': c.acceptVersion
  };
  if (bodyObject) headers.signature = signBody(bodyObject, c.privateKey);
  const response = await fetch(`${c.baseUrl}${path}`, {
    method,
    headers,
    ...(bodyObject ? { body: JSON.stringify(bodyObject) } : {}),
    signal: AbortSignal.timeout(20000)
  });
  const raw = await response.text();
  let data;
  try { data = raw ? JSON.parse(raw) : {}; } catch { throw Object.assign(new Error('LianLian returned a non-JSON response.'), { status: 502 }); }
  const responseSignature = response.headers.get('signature');
  if (!responseSignature || !verifyBodySignature(data, responseSignature, c.publicKey)) {
    throw Object.assign(new Error('LianLian response signature is missing or invalid.'), { code: 'LIANLIAN_BAD_RESPONSE_SIGNATURE', status: 502 });
  }
  if (!response.ok || data.return_code !== 'SUCCESS') {
    throw Object.assign(new Error(data.return_message || `LianLian API request failed (${response.status}).`), { status: 502, providerCode: data.decline_code || data.return_code || null, traceId: data.trace_id || null });
  }
  return data;
}
async function createHostedCheckout({ merchantTransactionId, orderNumber, amount, currency, country, customer, shipping, products, siteUrl, paymentMethodOrder = null }) {
  const c = getConfig();
  const body = {
    merchant_transaction_id: merchantTransactionId,
    merchant_id: c.merchantId,
    ...(c.subMerchantId ? { sub_merchant_id: c.subMerchantId } : {}),
    notification_url: `${siteUrl.replace(/\/$/, '')}/api/payments/lianlian/notify`,
    redirect_url: `${siteUrl.replace(/\/$/, '')}/payment/return`,
    cancel_url: `${siteUrl.replace(/\/$/, '')}/payment/cancel`,
    country: c.country,
    // Omit payment_method in cashier mode to show all methods enabled for this merchant.
    merchant_order: {
      merchant_order_id: orderNumber,
      merchant_user_no: String(customer.id),
      merchant_order_time: timestampForProvider(),
      order_description: `CHACHA order ${orderNumber}`.slice(0, 256),
      order_amount: Number(amount.toFixed(2)),
      order_currency_code: currency,
      products: products.map(p => ({
        product_id: String(p.product_id),
        name: String(p.name).slice(0, 128),
        description: String(p.description || p.name).slice(0, 256),
        price: Number(Number(p.price).toFixed(2)),
        quantity: Number(p.quantity),
        sku: String(p.sku || '').slice(0, 64),
        shipping_provider: 'other'
      })),
      shipping: {
        name: shipping.recipient_name,
        phone: shipping.phone,
        address: {
          line1: shipping.address_line1,
          line2: shipping.address_line2 || '',
          country: shipping.country_code,
          city: shipping.city,
          state: shipping.state_region || '',
          postal_code: shipping.postal_code || ''
        }
      }
    },
    customer: {
      customer_type: 'I',
      full_name: customer.full_name || shipping.recipient_name,
      email: customer.email,
      phone: customer.phone || shipping.phone
    },
    additional_info: JSON.stringify({
      site_url: siteUrl,
      ...(Array.isArray(paymentMethodOrder) && paymentMethodOrder.length ? {
        payment_methods: paymentMethodOrder.map((x, i) => ({ payment_method: x.payment_method, sort: Number(x.sort ?? i) }))
      } : {})
    })
  };
  const result = await request(`/v3/merchants/${encodeURIComponent(c.merchantId)}/payments`, 'POST', body);
  const order = result.order || {};
  if (!order.payment_url || !/^https:\/\//i.test(order.payment_url)) {
    throw Object.assign(new Error('LianLian response did not include a valid HTTPS payment_url.'), { status: 502, traceId: result.trace_id || null });
  }
  return { paymentUrl: order.payment_url, llTransactionId: order.ll_transaction_id || null, merchantTransactionId, paymentStatus: order.payment_data?.payment_status || 'PP', raw: result };
}
async function queryPayment(merchantTransactionId) {
  const c = getConfig();
  return request(`/v3/merchants/${encodeURIComponent(c.merchantId)}/payments/${encodeURIComponent(merchantTransactionId)}`, 'GET');
}
function verifyNotification(body, signature) {
  const c = getConfig();
  return verifyBodySignature(body, signature, c.publicKey);
}
module.exports = {
  SANDBOX_BASE, PRODUCTION_BASE, getConfig, isConfigured,
  canonicalize, signBody, verifyBodySignature, createHostedCheckout, queryPayment, verifyNotification
};
