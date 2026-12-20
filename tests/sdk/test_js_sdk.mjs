import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import test from 'node:test';
import { SMSHarborClient } from '../../sdk/javascript/index.mjs';

test('verifyWebhook accepts valid HMAC and rejects tampered or stale payloads', () => {
  const secret = 'whsec_js_test_key';
  const ts = String(Math.floor(Date.now() / 1000));
  const body = '{"event":"sms.sent"}';
  const sig = crypto.createHmac('sha256', secret).update(`${ts}.${body}`).digest('hex');

  assert.equal(SMSHarborClient.verifyWebhook(ts, body, sig, secret), true);
  assert.equal(SMSHarborClient.verifyWebhook(ts, '{"event":"sms.failed"}', sig, secret), false);
  assert.equal(SMSHarborClient.verifyWebhook('1000000', body, sig, secret), false);
});
