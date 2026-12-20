import crypto from 'node:crypto';

export interface SendMessageOptions {
  recipient: string;
  body: string;
  idempotencyKey: string;
  deviceId?: string;
  simId?: string;
  priority?: 'high' | 'normal' | 'low';
  respectQuietHours?: boolean;
}

export class SMSHarborClient {
  private readonly baseUrl: string;
  private readonly apiKey: string;

  constructor(baseUrl: string, apiKey: string) {
    this.baseUrl = baseUrl.replace(/\/+$/, '');
    this.apiKey = apiKey;
  }

  async send(opts: SendMessageOptions): Promise<Record<string, unknown>> {
    const res = await fetch(`${this.baseUrl}/api/v1/messages`, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${this.apiKey}`,
        'Content-Type': 'application/json; charset=utf-8',
        'Idempotency-Key': opts.idempotencyKey,
      },
      body: JSON.stringify({
        recipient: opts.recipient,
        body: opts.body,
        transport: 'sms',
        device_id: opts.deviceId ?? null,
        sim_id: opts.simId ?? null,
        priority: opts.priority ?? 'normal',
        respect_quiet_hours: opts.respectQuietHours ?? false,
      }),
    });
    return (await res.json()) as Record<string, unknown>;
  }

  static verifyWebhook(timestamp: string, rawBody: string, signature: string, secret: string, maxSkewSec = 300): boolean {
    if (!/^\d+$/.test(timestamp)) return false;
    if (Math.abs(Math.floor(Date.now() / 1000) - Number(timestamp)) > maxSkewSec) return false;
    const expected = crypto.createHmac('sha256', secret).update(`${timestamp}.${rawBody}`).digest('hex');
    const a = Buffer.from(expected, 'hex');
    const b = Buffer.from(signature.toLowerCase(), 'hex');
    return a.length === b.length && crypto.timingSafeEqual(a, b);
  }
}
