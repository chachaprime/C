'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const { canonicalize, signBody, verifyBodySignature } = require('./lianlian-global');

test('canonicalizes nested request parameters deterministically', () => {
  const a = { z: 'last', customer: { phone: '123', email: 'a@b.com' }, amount: '1.00' };
  const b = { amount: '1.00', customer: { email: 'a@b.com', phone: '123' }, z: 'last' };
  assert.equal(canonicalize(a), canonicalize(b));
  assert.ok(canonicalize(a).length > 0);
});
test('signs and verifies canonical request factors with RSA-SHA1', () => {
  const { privateKey, publicKey } = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
  const body = { merchant_id: 'M123', merchant_transaction_id: 'CH123', merchant_order: { order_amount: 12.5, order_currency_code: 'USD' } };
  const signature = signBody(body, privateKey);
  assert.equal(verifyBodySignature(body, signature, publicKey), true);
  assert.equal(verifyBodySignature({ ...body, merchant_transaction_id: 'CH456' }, signature, publicKey), false);
});
