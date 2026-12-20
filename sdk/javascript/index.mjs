import crypto from 'node:crypto';

export class SMSHarborClient {
  constructor(baseUrl, apiKey, timeoutMs = 10000) {
    this.baseUrl = baseUrl.replace(/\/+$/, '');
    this.apiKey = apiKey;
    this.timeoutMs = timeoutMs;
  }

  async send({ recipient, body, idempotencyKey, deviceId = null, simId = null, priority = 'normal' }) {
    return this._request('POST', '/api/v1/messages', {
      recipient,
      body,
      transport: 'sms',
      device_id: deviceId,
      sim_id: simId,
      priority,
    }, { 'Idempotency-Key': idempotencyKey });
  }

  async getMessage(id) {
    return this._request('GET', `/api/v1/messages/${encodeURIComponent(id)}`);
  }

  async listDevices() {
    return this._request('GET', '/api/v1/devices');
  }

  static verifyWebhook(timestamp, rawBody, signature, secret, maxSkewSec = 300) {
    if (!/^\d+$/.test(timestamp)) return false;
    if (Math.abs(Math.floor(Date.now() / 1000) - Number(timestamp)) > maxSkewSec) return false;
    const expected = crypto.createHmac('sha256', secret).update(`${timestamp}.${rawBody}`).digest('hex');
    const a = Buffer.from(expected, 'hex');
    const b = Buffer.from(signature.toLowerCase(), 'hex');
    return a.length === b.length && crypto.timingSafeEqual(a, b);
  }

  async _request(method, path, payload = null, extraHeaders = {}) {
    const res = await fetch(`${this.baseUrl}${path}`, {
      method,
      headers: {
        Authorization: `Bearer ${this.apiKey}`,
        'Content-Type': 'application/json; charset=utf-8',
        ...extraHeaders,
      },
      body: payload ? JSON.stringify(payload) : undefined,
      signal: AbortSignal.timeout(this.timeoutMs),
    });
    const data = await res.json();
    if (!res.ok) {
      const err = new Error(`SMSHarbor API error ${res.status}`);
      err.status = res.status;
      err.body = data;
      throw err;
    }
    return data;
  }
}
