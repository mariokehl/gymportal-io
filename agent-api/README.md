# Agent API for gymportal.io

An interface through which AI agents and automations access **one gym** on gymportal.io:
answering questions about members, contracts, access, payments and occupancy, and, if
wanted, writing (change contact data, cancel, pause, resume, add a
note).

Built on top of [mariokehl/gymportal-io](https://github.com/mariokehl/gymportal-io), based on
`develop` at v0.0.156. Licensed like the project: GPL-3.0.

## Why this is needed

gymportal.io has interfaces for the member app (`/api/pwa`), the sign-up widget
(`/api/widget`), the guest shop (`/api/guests`) and the scanners (`/api/scanner`). For the
operator themselves there is only the browser interface. An agent that takes work off the
operator's hands therefore has no way in. This API closes that gap without copying business
logic: cancellation dates, deadlines and pause rules come from the same models and services
that the portal and the member app use.

## Three guarantees

1. **The gym comes from the token.** A token belongs to exactly one gym. Nothing in the
   request can select another gym; a member of another gym does not exist for the token
   (404).
2. **A token can only do what its abilities allow.** Each area has its own read ability,
   and writing is separate from reading. An agent that only needs to know the plans sees no
   members, and an agent that only answers questions gets no write ability. If the gym has
   neither a trial nor a subscription, the API stops answering, just like the portal (403
   `gym_without_access`).
3. **Writing takes two steps.** Without `"confirm": true` every write request only returns
   the preview (`"preview": true`) and changes nothing, so the agent can show the person the
   exact effect before anything is saved. `confirm` only counts in the JSON body, never in
   the URL. When confirming, a cancellation repeats the date from the preview
   (`expected_effective_date`) and a pause the new contract end (`expected_end_date`);
   if that date has moved, nothing is saved (409). A pause is refused with 409 while
   another pause is scheduled or the contract is cancelled, and an agent may pause for
   at most `AGENT_API_PAUSE_MAX_MONTHS` months (default 3).

On top of that there is an audit log: every request is written to `agent_api_logs` (who,
what, which member, status code, whether data was changed), without the content of the
response. For an executed write, `changed_data` is set and `changes` holds the old and the
new value; for reads both stay empty. The line of an executed write is stored in the same
transaction as the change: if it cannot be stored, the change is rolled back, and a failure
after the commit (a listener, a mail) only changes the status of that line.
A confirmed cancellation always sends the cancellation confirmation to the member (§ 312k
BGB), a confirmed pause a pause confirmation (template type `pause`, editable in the e-mail
templates of the gym), so a member learns about every contract change made on their behalf.

Concurrent confirms are serialised: cancellation, pause and resume lock the membership and
check again, so the second of two identical confirms answers 409 and sends no second mail or
event. A note is appended to the notes as they are at that moment, and a confirm with an
`Idempotency-Key` header is stored once per key and day; a repeat returns the first result
with `Idempotent-Replayed: true`.

Executed writes are limited per token: `AGENT_API_WRITES_PER_MINUTE` (default 30) and
`AGENT_API_CONTRACT_CHANGES_PER_DAY` for cancellations and pauses (default 10). Beyond that a
write answers 429 (`write_limit_reached`, `daily_contract_limit_reached`, with `retry_after`)
and the staff of the gym gets one notification in the portal per limit window. Previews and
reads are not counted.

For a note only the appended line is kept, never the earlier notes. Lines are deleted after
`AGENT_API_LOG_RETENTION_DAYS` days (default 180, daily `model:prune`), and the values in
`changes` are removed when the member is deleted.

## Endpoints

Base: `/api/v1/agent`, authentication via `Authorization: Bearer <token>`. Fully described in
[`openapi.yaml`](openapi.yaml).

| Method | Path | Ability | Purpose |
| --- | --- | --- | --- |
| GET | `/health` | – | Gym and abilities of the token, plus until when the gym has access (`access`: trial or subscription end) |
| GET | `/plans` | `plans.read` | Plans, prices, term, notice period, promotional phases (`discount_phases`), add-ons |
| GET | `/settings` | `plans.read` | Payment methods the gym accepts, links to its legal texts; no provider credentials |
| GET | `/members` | `members.read` | Search by name, email, member number |
| GET | `/members/lookup` | `members.read` | Exactly one member by email, number or phone |
| GET | `/members/{id}` | `members.read` | Master data |
| GET | `/members/{id}/contract` | `contracts.read` | Contract, next possible cancellation date, pause, withdrawal; during a free period also the paid contract (`contract_membership`) |
| GET | `/members/{id}/access` | `access.read` | Whether access should work by the scanner rules (`blockers`), and the last denied scan with the reason the portal stored (`last_denied_attempt`) |
| GET | `/members/{id}/access-attempts` | `access.read` | Scans and station check-ins, granted or denied (`result=denied`), with the portal's own denial reason, including other locations of the organisation |
| GET | `/members/{id}/check-ins` | `access.read` | Recent visits |
| GET | `/members/{id}/payments` | `payments.read` | Payments, open and failed |
| GET | `/occupancy` | `stats.read` | Visits by weekday and hour |
| GET | `/stats` | `stats.read` | Key figures of the gym (every revenue figure only with `payments.read`) |
| GET | `/insights/inactive-members` | `stats.read` | Running contract, but no visit for N days |
| PATCH | `/members/{id}` | `members.write` | Change contact data (not the email, which is the login of the member app) |
| POST | `/members/{id}/notes` | `members.write` | Add a note to the member |
| POST | `/members/{id}/contract/cancellation` | `contracts.write` | Regular cancellation at the next possible date |
| POST | `/members/{id}/contract/pause` | `contracts.write` | Pause from/to |
| POST | `/members/{id}/contract/resume` | `contracts.write` | End a pause |

Responses always share the same envelope: `{"success": true, "data": {...}}` or
`{"success": false, "error": {"code": "...", "message": "..."}}`.

## Issuing tokens

```bash
php artisan agent:token create --gym=<id or slug> --name="Assistant" \
    --purpose="Answers member questions" --abilities=read
php artisan agent:token list --gym=<id or slug>
php artisan agent:token revoke --id=<id>
```

`--abilities` takes `read` (every read ability) and a list such as `read,members.write` or
`members.read,contracts.read,contracts.write`. Write abilities are only granted when named;
`all` is refused, and the command warns when a token can change data.
The token is shown once and stored only as a hash. `--expires=2027-01-31` sets an expiry
date. The purpose is required because it belongs in the record of processing activities.

## Example

```bash
curl -H "Authorization: Bearer $TOKEN" "$URL/api/v1/agent/members/lookup?email=mia@example.org"
curl -H "Authorization: Bearer $TOKEN" "$URL/api/v1/agent/members/7/contract"

# Preview: changes nothing
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{"reason":"move"}' "$URL/api/v1/agent/members/7/contract/cancellation"

# Execute
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
     -d '{"reason":"move","confirm":true,"expected_effective_date":"2027-01-31"}' \
     "$URL/api/v1/agent/members/7/contract/cancellation"
```

## For AI agents: MCP server

[`mcp/server.mjs`](mcp/server.mjs) exposes the API as 21 tools via the Model Context
Protocol (Node 18 or later, no dependencies). This lets any MCP-capable agent (desktop
assistants, n8n, custom agents) work with it directly:

```json
{
  "mcpServers": {
    "gymportal-io": {
      "command": "node",
      "args": ["agent-api/mcp/server.mjs"],
      "env": { "GYMPORTAL_API_URL": "https://<portal>", "GYMPORTAL_API_TOKEN": "gpa_..." }
    }
  }
}
```

The write tools pass `confirm` through; without `confirm: true` they only return the preview.

## Integration into gymportal.io

New files: `routes/agent.php`, `app/Http/Controllers/Api/Agent/*`,
`app/Http/Middleware/AuthenticateAgent.php`, `app/Models/GymApiClient.php`,
`app/Models/AgentApiLog.php`, `app/Console/Commands/AgentTokenCommand.php`, one migration
(two new tables, no change to existing ones), `tests/Feature/Api/Agent/AgentApiTest.php`,
`database/seeders/AgentApiDemoSeeder.php`.

Only two existing files are changed, by a few lines each: `routes/api.php` loads
`agent.php` inside the existing `v1` group (prefix `agent`), and `bootstrap/app.php` registers
the `agent.auth` alias and excludes `api/v1/agent/*` from CSRF verification.

```bash
php artisan migrate
php artisan test tests/Feature/Api/Agent
php artisan db:seed --class=AgentApiDemoSeeder   # invented data to try things out
```

## Tests

36 tests in `tests/Feature/Api/Agent/AgentApiTest.php` against the real business logic
(in-memory SQLite like the rest of the suite): authentication, revoked and expired tokens,
abilities, tenant isolation, contract data, access, occupancy, key figures, every write path
with preview and execution, audit log, command line, plus a test that keeps `openapi.yaml`
and the MCP server in sync with the actual routes.
