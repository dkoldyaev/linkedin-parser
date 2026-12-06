import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import crypto from 'node:crypto';
import http from 'node:http';
import { test } from 'node:test';

const SECRET = 'test-secret';

function listen(server) {
  return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve(server.address().port)));
}

async function startMock() {
  const probe = http.createServer();
  const port = await listen(probe);
  await new Promise((r) => probe.close(r));
  const child = spawn(process.execPath, ['server.mjs'], {
    cwd: new URL('.', import.meta.url).pathname,
    env: { ...process.env, PORT: String(port), BASE_PATH: '/mock-pay', PUBLIC_URL: `http://127.0.0.1:${port}/mock-pay`, MOCK_PAYMENT_SECRET: SECRET },
    stdio: 'ignore',
  });
  const base = `http://127.0.0.1:${port}/mock-pay`;
  for (let i = 0; i < 50; i++) {
    try {
      if ((await fetch(`${base}/health`)).ok) return { child, base };
    } catch {
      /* not up yet */
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  child.kill();
  throw new Error('payment-mock did not start');
}

test('checkout → signed webhook → redirect, and the session can be read back', async () => {
  const received = [];
  const hook = http.createServer((req, res) => {
    let body = '';
    req.on('data', (c) => (body += c));
    req.on('end', () => {
      received.push({ body, signature: req.headers['mock-signature'] });
      res.end('{"status":"ok"}');
    });
  });
  const hookPort = await listen(hook);
  const { child, base } = await startMock();
  try {
    const auth = { Authorization: `Bearer ${SECRET}`, 'Content-Type': 'application/json' };
    assert.equal((await fetch(`${base}/v1/checkout/sessions`, { method: 'POST', body: '{}' })).status, 401);

    const created = await fetch(`${base}/v1/checkout/sessions`, {
      method: 'POST',
      headers: auth,
      body: JSON.stringify({
        amount: 1200,
        currency: 'usd',
        description: 'Pro',
        reference: 'pay-1',
        success_url: 'http://app.test/billing?result=success',
        cancel_url: 'http://app.test/billing?result=cancel',
        webhook_url: `http://127.0.0.1:${hookPort}/hook`,
      }),
    });
    assert.equal(created.status, 201);
    const session = await created.json();
    assert.match(session.id, /^mcs_/);
    assert.equal(session.status, 'open');
    assert.equal(session.webhook_url, undefined, 'internal URLs are not exposed');

    const page = await fetch(session.url);
    assert.match(await page.text(), /\$12\.00/);

    const done = await fetch(session.url, {
      method: 'POST',
      body: new URLSearchParams({ outcome: 'paid' }),
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      redirect: 'manual',
    });
    assert.equal(done.status, 303);
    assert.equal(done.headers.get('location'), 'http://app.test/billing?result=success');

    assert.equal(received.length, 1);
    const { body, signature } = received[0];
    const [, t, v1] = signature.match(/^t=(\d+),v1=([0-9a-f]+)$/);
    assert.equal(v1, crypto.createHmac('sha256', SECRET).update(`${t}.${body}`).digest('hex'));
    const event = JSON.parse(body);
    assert.equal(event.type, 'checkout.session.completed');
    assert.equal(event.data.status, 'paid');
    assert.equal(event.data.reference, 'pay-1');
    assert.equal(event.data.amount, 1200);

    // A second submit does not change the outcome or resend the webhook
    await fetch(session.url, { method: 'POST', body: new URLSearchParams({ outcome: 'failed' }), redirect: 'manual' });
    const readBack = await (await fetch(`${base}/v1/checkout/sessions/${session.id}`, { headers: auth })).json();
    assert.equal(readBack.status, 'paid');
    assert.equal(received.length, 1);
  } finally {
    child.kill();
    hook.close();
  }
});
