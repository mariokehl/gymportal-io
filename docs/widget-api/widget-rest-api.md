# gymportal.io widget REST API

With the widget REST API (sign-up API), a gym (or its agency) can build its own sign-up UI and conclude memberships from its own server.

The reference (authentication, endpoints, fields, errors) is the OpenAPI description [`docs/api/specs/signup.yaml`](../api/specs/signup.yaml), published on docs.gymportal.io. A Postman collection for trying the API lives in [`postman/`](postman/).

## Consent log

Every contract concluded through the widget or the REST API creates a `contract_consents` record. It holds:

- `explicit`: `true` when the customer confirmed the legal texts (REST API, `legal_consents`), `false` when the embedded widget only showed them as a note in the checkout;
- the three legal texts with URL, version and `confirmation` (`accepted` / `acknowledged` for the REST API; `shown` for the embedded widget);
- the time (`accepted_at`, with microseconds), IP address, user agent, channel (`widget` | `api`), member and membership.
