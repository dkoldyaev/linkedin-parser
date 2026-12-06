# payment-mock

An emulated payment gateway for the app's `PAYMENT_GATEWAY=mock` adapter. It is a standalone container
in `docker-compose.yml`, has no dependencies, and charges no real money.

It follows the hosted-checkout flow of real gateways such as Stripe Checkout:

1. The app calls `POST {BASE}/v1/checkout/sessions` with `Authorization: Bearer $MOCK_PAYMENT_SECRET`.
   The body carries `amount` (in cents), `currency`, `description`, `reference`, `success_url`, `cancel_url` and `webhook_url`.
   The response is `{ id, url, status: "open" }`.
2. The user opens `url` (`{PUBLIC_URL}/checkout/:id`) and picks an outcome: **paid**, **failed** (a card decline) or **canceled**.
3. The service posts `{ type: "checkout.session.completed", data: <session> }` to `webhook_url`.
   - The webhook carries the header `Mock-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<body>">`, which is Stripe's scheme.
   - A failed delivery is retried up to 3 times.
   - The user is then redirected to `success_url` or `cancel_url`.
4. `GET {BASE}/v1/checkout/sessions/:id` returns the session status. The app uses it to reconcile a payment when the webhook arrives late.

Sessions live in memory for 24 hours, so a restart loses any open checkout.

| Variable | Default | Purpose |
|---|---|---|
| `PORT` | `4010` | Port the service listens on |
| `BASE_PATH` | `/mock-pay` | Prefix for every route, so the app's public domain can route `/mock-pay` here |
| `PUBLIC_URL` | `http://localhost:$PORT$BASE_PATH` | Browser-facing base URL of the checkout page |
| `MOCK_PAYMENT_SECRET` | none (required) | API token and webhook HMAC key; must equal the app's `PAYMENT_MOCK_SECRET` |

To run the test, which covers the full flow including signature verification:

```sh
node --test
```
