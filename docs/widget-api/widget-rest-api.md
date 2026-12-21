# gymportal.io widget REST API

With the widget REST API, a gym (or its agency) can build its own sign-up UI and conclude memberships from its own server.

Base URL: `https://<gymportal.io host>/api/v1/signup`

The API is versioned in the path. The embedded JavaScript widget uses its own, unversioned routes under `/api/widget` (rendered HTML, public key only); they are not part of this API and reject the secret key with `403 secret_key_not_accepted`.

## Authentication

| Key | Header | Format | Use |
| --- | --- | --- | --- |
| Public key | `X-API-Key: pk_live_…` (plus `X-Studio-ID: <gym id>`) | shown in the widget settings | Reading the catalog; the embedded browser widget |
| Secret key | `Authorization: Bearer sk_live_…` (`X-Studio-ID` optional) | shown **once** when generated | Server-to-server integrations |

- The secret key is created in the backend under *Online-Widget → REST API → API-Schlüssel*. Only its SHA-256 hash is stored. If you lose the key, generate a new one; the old key stops working immediately.
- A request with the secret key **and** an `Origin` header is rejected with `403 secret_key_in_browser`. Browsers always send `Origin`, so this catches keys that leaked into a frontend. Never ship the secret key to a browser or app.
- After 10 failed secret-key attempts, the client IP is blocked for 15 minutes (`429 too_many_failed_attempts`).
- Rate limit: 100 requests per minute per gym.

### Write access

| Endpoint | Secret key | Public key |
| --- | --- | --- |
| `GET /plans`, `/payment-methods`, `/legal-documents`, `/checkout-summary`, `/form-settings` | ✓ | ✓ (origin must be on the allowed list, if sent) |
| `POST /contracts` | ✓ | ✗ |

Otherwise the response is `403 {"error": "secret_key_required"}`.

> The embedded widget concludes contracts through its own route (`POST /api/widget/contracts`) with the public key. Which websites may use it is set under *Erlaubte Domains* (all domains or a list of domains).

## Endpoints

### `GET /plans`

Sellable plans in the order configured in the widget settings, each with the same data as `checkout_data.plan` of `/markup/checkout` plus its active add-ons.

```json
{
  "success": true,
  "data": [
    {
      "id": 12,
      "name": "Premium",
      "description": "…",
      "price": "39.90",
      "original_price": null,
      "billing_cycle": "monthly",
      "setup_fee": "19.00",
      "membership_price": {
        "activation_fee": 19,
        "regular_price": 39.9,
        "billing_cycle": "monthly",
        "minimum_duration_months": 12,
        "actual_duration_months": 12,
        "recurring_costs": { "type": "monthly", "unit_price": 39.9, "number_of_payments": 12, "total": 478.8 },
        "total_price": 497.8,
        "average_monthly_price": 41.48,
        "savings_vs_monthly": 0
      },
      "currency": "EUR",
      "discount_segments": [
        { "from": 1, "to": 3, "price": 29.9, "original_price": 39.9, "promo": true },
        { "from": 4, "to": null, "price": 39.9, "original_price": null, "promo": false }
      ],
      "entry_price": { "price": 29.9, "original_price": 39.9, "has_discount": true, "discount_percent": 25 },
      "discounted_contract_total": 448.8,
      "commitment_months": 12,
      "auto_renew_type": "monthly",
      "cancellation_period": 1,
      "cancellation_period_unit": "months",
      "start_date_mode": "immediate",
      "fixed_start_date": null,
      "gym_id": 3,
      "addons": [
        {
          "id": 3,
          "name": "Sauna",
          "description": "…",
          "price": 9.9,
          "mode": "optional",
          "billing_type": "recurring",
          "is_recurring": true,
          "price_display": "monthly",
          "shows_weekly_price": false,
          "weekly_price": 2.28
        }
      ]
    }
  ]
}
```

- `mode`: `included` add-ons are part of the plan at no charge; `optional` add-ons can be booked with `selected_addons`.
- The discount options are `discount_segments` (price ladder per contract month), `entry_price` and `discounted_contract_total`. Add-ons have no discount of their own.

### `GET /payment-methods`

```json
{
  "success": true,
  "data": [
    { "key": "sepa_direct_debit", "name": "SEPA-Lastschrift", "description": "…", "type": "standard", "requires_iban": true, "mollie_method_id": null },
    { "key": "mollie_creditcard", "name": "Kreditkarte", "description": "Via Mollie", "type": "mollie", "requires_iban": false, "mollie_method_id": "creditcard" }
  ],
  "sepa_mandate": {
    "creditor_name": "Studio GmbH",
    "creditor_identifier": "DE98ZZZ09999999999",
    "text": "Mit der Erteilung des SEPA-Lastschriftmandats ermächtigen Sie Studio GmbH, Gläubiger-ID DE98ZZZ09999999999, fällige Beiträge …",
    "refund_notice": "Sie haben das Recht, innerhalb von acht Wochen …",
    "acknowledgment": "Ich erteile hiermit das SEPA-Lastschriftmandat und stimme dem Einzug der Mitgliedschaftsbeiträge per Lastschrift zu."
  }
}
```

`sepa_mandate` carries the creditor and the mandate wording of the embedded form (`text`, `refund_notice`, and `acknowledgment` as the label of the confirmation). Show them before the customer confirms the direct debit.

### `GET /legal-documents`

The legal texts a customer must see before concluding the contract, with the version that is current right now.

```json
{
  "success": true,
  "data": [
    { "type": "terms_and_conditions", "label": "Allgemeine Geschäftsbedingungen", "url": "https://…/agb", "version": "2026-01", "valid_from": "2026-01-01" },
    { "type": "cancellation_policy", "label": "Widerrufsbelehrung", "url": "https://…/widerruf", "version": "2026-01", "valid_from": "2026-01-01" },
    { "type": "privacy_policy", "label": "Datenschutzerklärung", "url": "https://…/datenschutz", "version": "2026-01", "valid_from": null }
  ]
}
```

The gym maintains the versions in *Einstellungen → Rechtliche Dokumente*. Without a label, the version is `auto-<time of the last change, UTC>`. A text without a URL is returned with `url` and `version` set to `null`.

### `GET /checkout-summary?plan_id=12&selected_addons[]=3`

The contract overview for a sign-up today, as the checkout shows it. The start is computed the way the membership is created: a fixed start date still in the future wins; a gym whose contracts start on the first of a month puts a free period up to the end of the month before it; otherwise the contract starts today.

```json
{
  "success": true,
  "data": {
    "plan_id": 12,
    "contract_start": "2027-01-01",
    "free_period": { "name": "Gratis-Testzeitraum", "start_date": "2026-12-18", "end_date": "2026-12-31" },
    "commitment_months": 12,
    "auto_renew_type": "monthly",
    "cancellation_period": 1,
    "cancellation_period_unit": "months",
    "cancellation_to_month_end": true,
    "addons": [{ "name": "Sauna", "price": 9.9, "mode": "optional", "billing_type": "recurring", "is_recurring": true, "description": "…", "shows_weekly_price": false, "weekly_price": 2.28 }],
    "contract_total": 497.8,
    "addons_total": 118.8,
    "total_over_term": 616.6
  }
}
```

- `free_period` is `null` without a free period (fixed start, first of the month, or the gym setting is off).
- `addons` are the included add-ons plus the selected optional ones; ids that are not optional for the plan are ignored.
- `total_over_term` is `contract_total` (contributions and activation fee) plus `addons_total` (recurring add-ons for every month of the initial term, one-time add-ons once).
- An unknown plan, or one of another gym, gives `422` with `errors.plan_id`.

### `GET /form-settings`

Rules of the sign-up form that depend on the gym.

```json
{
  "success": true,
  "data": {
    "birth_date": { "required": true, "min_age": 18, "earliest": "1926-12-18", "latest": "2008-12-18" }
  }
}
```

`POST /contracts` rejects a birth date outside `earliest` and `latest`, and a missing one when `required` is true.

### `POST /contracts` (secret key)

Headers: `Authorization: Bearer sk_live_…`, `Idempotency-Key: <8–255 chars, A–Z a–z 0–9 _ . : ->`, `Content-Type: application/json`.

| Field | Rules |
| --- | --- |
| `plan_id` | required, a plan of this gym |
| `first_name`, `last_name` | required, max 255 |
| `email` | required, valid, no disposable domains, not yet registered at this gym |
| `phone` | required, max 20 |
| `birth_date` | `YYYY-MM-DD`; required and checked against the minimum age when the gym enables it |
| `salutation`, `address`, `address_addition`, `postal_code`, `city`, `country`, `voucher_code`, `fitness_goals` | optional |
| `payment_method` | required, a `key` from `/payment-methods` |
| `iban`, `account_holder`, `sepa_mandate_acknowledged` (`true`) | required when `requires_iban` is true |
| `selected_addons` | optional array of optional add-on ids of this gym |
| `legal_consents` | required, see below |
| `customer_ip`, `customer_user_agent` | optional: the customer's browser data for the consent log (otherwise your server's IP is logged) |

```json
"legal_consents": {
  "terms_and_conditions": { "accepted": true, "version": "2026-01" },
  "cancellation_policy": { "acknowledged": true, "version": "2026-01" },
  "privacy_policy": { "acknowledged": true, "version": "2026-01" }
}
```

Each `version` must equal the current version from `/legal-documents` (`null` if the text is not configured). Otherwise the response is `422` with `"error": "legal_version_outdated"`: load the texts again and show them to the customer.

Responses:

- `201`: contract created. The body has `member`, `membership`, `plan`, `payments` and `next_steps`. For Mollie redirect methods it has `requires_payment: true` and a `checkout_url` to send the customer to.
- `400 idempotency_key_required`: the `Idempotency-Key` header is missing or invalid.
- `409 duplicate_request`: this `Idempotency-Key` was used in the last 24 hours or is still being processed. A request that failed (validation, 5xx, `email_already_registered`) can be repeated with the same key.
- `422`: validation failed (`{"success": false, "errors": {…}}`), the e-mail is already registered (`email_already_registered`), or the sign-up was rejected.

## Consent log

Every contract concluded through the widget or the REST API creates a `contract_consents` record. It holds:

- `explicit`: `true` when the customer confirmed the legal texts (REST API, `legal_consents`), `false` when the embedded widget only showed them as a note in the checkout;
- the three legal texts with URL, version and `confirmation` (`accepted` / `acknowledged` for the REST API; `shown` for the embedded widget);
- the time (`accepted_at`, with microseconds), IP address, user agent, channel (`widget` | `api`), member and membership.
