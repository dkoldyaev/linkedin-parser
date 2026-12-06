// Emulated payment gateway for the vacancy-parser app (PAYMENT_GATEWAY=mock).
//
// Same shape as a hosted-checkout gateway such as Stripe Checkout:
//   POST {BASE}/v1/checkout/sessions      (Bearer secret) create a session → { id, url, status: "open" }
//   GET  {BASE}/v1/checkout/sessions/:id  (Bearer secret) read a session (reconciliation)
//   GET  {BASE}/checkout/:id              hosted page where the payer chooses the outcome
//   POST {BASE}/checkout/:id              outcome=paid|failed|canceled → signed webhook, then redirect back
//   GET  {BASE}/health
// Webhooks: POST session.webhook_url, JSON { type: "checkout.session.completed", data: <session> },
// header "Mock-Signature: t=<unix>,v1=<hex hmac-sha256(secret, `${t}.${body}`)>" (Stripe's scheme).
// Sessions live in memory: a restart forgets open checkouts, as a test gateway may.

import crypto from 'node:crypto';
import http from 'node:http';

const PORT = Number(process.env.PORT || 4010);
const BASE_PATH = (process.env.BASE_PATH || '').replace(/\/+$/, '');
const PUBLIC_URL = (process.env.PUBLIC_URL || `http://localhost:${PORT}${BASE_PATH}`).replace(/\/+$/, '');
const SECRET = process.env.MOCK_PAYMENT_SECRET || '';
const SESSION_TTL_MS = 24 * 60 * 60 * 1000;
const OUTCOMES = new Set(['paid', 'failed', 'canceled']);

if (!SECRET) {
  console.error('MOCK_PAYMENT_SECRET is required');
  process.exit(1);
}

/** @type {Map<string, any>} */
const sessions = new Map();

export function sign(payload, secret, timestamp = Math.floor(Date.now() / 1000)) {
  const digest = crypto.createHmac('sha256', secret).update(`${timestamp}.${payload}`).digest('hex');
  return `t=${timestamp},v1=${digest}`;
}

function log(message, extra = {}) {
  console.log(JSON.stringify({ time: new Date().toISOString(), message, ...extra }));
}

function send(res, status, body, headers = {}) {
  const isJson = typeof body !== 'string';
  res.writeHead(status, {
    'Content-Type': isJson ? 'application/json' : 'text/html; charset=utf-8',
    'Cache-Control': 'no-store',
    ...headers,
  });
  res.end(isJson ? JSON.stringify(body) : body);
}

function readBody(req, limit = 64 * 1024) {
  return new Promise((resolve, reject) => {
    let size = 0;
    const chunks = [];
    req.on('data', (chunk) => {
      size += chunk.length;
      if (size > limit) {
        reject(new Error('Body too large'));
        req.destroy();
        return;
      }
      chunks.push(chunk);
    });
    req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
    req.on('error', reject);
  });
}

function authorized(req) {
  const header = req.headers.authorization || '';
  const expected = Buffer.from(`Bearer ${SECRET}`);
  const given = Buffer.from(header);
  return given.length === expected.length && crypto.timingSafeEqual(given, expected);
}

function isHttpUrl(value) {
  try {
    const url = new URL(value);
    return url.protocol === 'http:' || url.protocol === 'https:';
  } catch {
    return false;
  }
}

function publicSession(s) {
  const { webhook_url: _w, success_url: _s, cancel_url: _c, ...rest } = s;
  return rest;
}

function escapeHtml(value) {
  return String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
}

function formatAmount(amount, currency) {
  try {
    return new Intl.NumberFormat('en-US', { style: 'currency', currency }).format(amount / 100);
  } catch {
    return `${(amount / 100).toFixed(2)} ${currency}`;
  }
}

async function deliverWebhook(session) {
  const body = JSON.stringify({ type: 'checkout.session.completed', data: publicSession(session) });
  for (let attempt = 1; attempt <= 3; attempt++) {
    try {
      const res = await fetch(session.webhook_url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Mock-Signature': sign(body, SECRET) },
        body,
        signal: AbortSignal.timeout(10_000),
      });
      log('webhook delivered', { id: session.id, status: res.status, attempt });
      if (res.ok) return true;
      if (res.status < 500) return false;
    } catch (err) {
      log('webhook failed', { id: session.id, attempt, error: String(err.message || err) });
    }
    await new Promise((r) => setTimeout(r, 500 * attempt));
  }
  return false;
}

function checkoutPage(session) {
  const amount = formatAmount(session.amount, session.currency);
  const closed = session.status !== 'open';
  const action = `${PUBLIC_URL}/checkout/${encodeURIComponent(session.id)}`;
  const button = (outcome, label, cls) =>
    `<button name="outcome" value="${outcome}" class="${cls}"${closed ? ' disabled' : ''}>${label}</button>`;
  return `<!DOCTYPE html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Mock Pay · ${escapeHtml(amount)}</title>
<style>
  :root { color-scheme: light dark; font-family: ui-sans-serif, system-ui, sans-serif; }
  body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: Canvas; color: CanvasText; }
  main { width: min(420px, calc(100vw - 32px)); border: 1px solid color-mix(in srgb, CanvasText 18%, transparent); padding: 28px; }
  .badge { display: inline-block; font: 600 11px/1 ui-monospace, monospace; letter-spacing: .08em; padding: 6px 8px;
           background: #f5c518; color: #111; }
  h1 { font-size: 15px; font-weight: 500; margin: 18px 0 4px; }
  .amount { font-size: 34px; font-weight: 700; margin: 0 0 6px; font-variant-numeric: tabular-nums; }
  .muted { opacity: .65; font-size: 13px; margin: 0 0 22px; overflow-wrap: anywhere; }
  .card { font: 14px/1.4 ui-monospace, monospace; padding: 12px; margin-bottom: 18px;
          border: 1px dashed color-mix(in srgb, CanvasText 30%, transparent); }
  form { display: grid; gap: 10px; }
  button { font: inherit; font-size: 15px; padding: 12px; border: 1px solid transparent; cursor: pointer; }
  button:disabled { cursor: not-allowed; opacity: .45; }
  .pay { background: #1f7a4d; color: #fff; }
  .fail { background: transparent; color: #b3261e; border-color: #b3261e; }
  .cancel { background: transparent; color: inherit; border-color: color-mix(in srgb, CanvasText 30%, transparent); }
  .status { font-weight: 600; }
</style></head>
<body><main>
  <span class="badge">TEST MODE · NO REAL MONEY</span>
  <h1>${escapeHtml(session.description || 'Payment')}</h1>
  <p class="amount">${escapeHtml(amount)}</p>
  <p class="muted">Session ${escapeHtml(session.id)}${closed ? ` · <span class="status">${escapeHtml(session.status)}</span>` : ''}</p>
  <div class="card">4242 4242 4242 4242 · 12/34 · 123</div>
  <form method="post" action="${escapeHtml(action)}">
    ${button('paid', 'Оплатить', 'pay')}
    ${button('failed', 'Отказ банка', 'fail')}
    ${button('canceled', 'Отменить и вернуться', 'cancel')}
  </form>
</main></body></html>`;
}

function prune() {
  const now = Date.now();
  for (const [id, s] of sessions) {
    if (now - s.created_ms > SESSION_TTL_MS) sessions.delete(id);
  }
}

async function handle(req, res) {
  const url = new URL(req.url || '/', 'http://localhost');
  if (BASE_PATH && !url.pathname.startsWith(`${BASE_PATH}/`) && url.pathname !== BASE_PATH) {
    return send(res, 404, { error: 'not_found' });
  }
  const path = url.pathname.slice(BASE_PATH.length) || '/';

  if (req.method === 'GET' && path === '/health') {
    return send(res, 200, { status: 'ok', service: 'payment-mock', sessions: sessions.size });
  }

  if (path === '/v1/checkout/sessions' && req.method === 'POST') {
    if (!authorized(req)) return send(res, 401, { error: 'unauthorized' });
    let input;
    try {
      input = JSON.parse(await readBody(req));
    } catch {
      return send(res, 400, { error: 'invalid_json' });
    }
    const { amount, currency, description = '', reference = null, success_url, cancel_url, webhook_url } = input || {};
    if (!Number.isInteger(amount) || amount <= 0) return send(res, 422, { error: 'amount must be a positive integer (minor units)' });
    if (typeof currency !== 'string' || !/^[A-Za-z]{3}$/.test(currency)) return send(res, 422, { error: 'currency must be ISO 4217' });
    for (const [name, value] of Object.entries({ success_url, cancel_url, webhook_url })) {
      if (!isHttpUrl(value)) return send(res, 422, { error: `${name} must be an http(s) URL` });
    }
    prune();
    const id = `mcs_${crypto.randomBytes(12).toString('hex')}`;
    const session = {
      id,
      object: 'checkout.session',
      status: 'open',
      amount,
      currency: currency.toUpperCase(),
      description: String(description).slice(0, 200),
      reference: reference === null ? null : String(reference).slice(0, 100),
      url: `${PUBLIC_URL}/checkout/${id}`,
      created: Math.floor(Date.now() / 1000),
      created_ms: Date.now(),
      completed: null,
      success_url,
      cancel_url,
      webhook_url,
    };
    sessions.set(id, session);
    log('session created', { id, amount, currency: session.currency, reference: session.reference });
    return send(res, 201, publicSession(session));
  }

  let m = path.match(/^\/v1\/checkout\/sessions\/([\w-]+)$/);
  if (m && req.method === 'GET') {
    if (!authorized(req)) return send(res, 401, { error: 'unauthorized' });
    const session = sessions.get(m[1]);
    return session ? send(res, 200, publicSession(session)) : send(res, 404, { error: 'no_such_session' });
  }

  m = path.match(/^\/checkout\/([\w-]+)$/);
  if (m) {
    const session = sessions.get(m[1]);
    if (!session) return send(res, 404, '<!DOCTYPE html><p>Checkout session not found or expired.</p>');
    if (req.method === 'GET') return send(res, 200, checkoutPage(session));
    if (req.method === 'POST') {
      const outcome = new URLSearchParams(await readBody(req)).get('outcome');
      if (!OUTCOMES.has(outcome)) return send(res, 422, '<!DOCTYPE html><p>Unknown outcome.</p>');
      if (session.status === 'open') {
        session.status = outcome;
        session.completed = Math.floor(Date.now() / 1000);
        log('session completed', { id: session.id, outcome });
        // Delivered before the redirect, so the app usually knows the outcome when the payer lands back.
        await deliverWebhook(session);
      }
      const back = session.status === 'paid' ? session.success_url : session.cancel_url;
      res.writeHead(303, { Location: back });
      return res.end();
    }
  }

  return send(res, 404, { error: 'not_found' });
}

const server = http.createServer((req, res) => {
  handle(req, res).catch((err) => {
    log('request failed', { error: String(err.message || err) });
    if (!res.headersSent) send(res, 500, { error: 'internal_error' });
    else res.end();
  });
});

server.listen(PORT, () => log('payment-mock listening', { port: PORT, base: BASE_PATH, public: PUBLIC_URL }));

for (const signal of ['SIGTERM', 'SIGINT']) {
  process.on(signal, () => server.close(() => process.exit(0)));
}
