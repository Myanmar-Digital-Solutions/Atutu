# API_ARCHITECTURE.md — Atutu EBS

> Conforms to `PLATFORM_MAP.md` and ADR-002 (both `/api` and `/api/v1` exist; `/api/v1`
> is the versioned contract for the suite and all new domain modules).

## 1. Surface

- `GET /up` — health probe.
- `/api/**` — legacy/unversioned mobile routes (kept, deprecation headers via
  `LegacyApiDeprecation`).
- `/api/v1/**` — versioned routes, same `routes/api.php` file mounted with the
  `ApiEnvelope` middleware under the `api/v1` prefix.
- `api/v1/broadcasting/**` — authenticated Echo channels (`token.ability:mobile`).

## 2. Standard pipeline

```
throttle:api → auth:sanctum → token.ability (mobile) → suite.workspace
```

Per-route additions: `idempotent` (replay-safe mutations), `dedupe`, `cache.public`,
`admin.api`. Rate limits: see `SECURITY_ARCHITECTURE.md` §6.

## 3. Conventions

- **Envelope** — every JSON response goes through `ApiEnvelope`:
  success `{ "data": … }`, failure `{ "error": { "code", "message", "details" } }` with
  stable machine codes.
- **Auth** — Sanctum bearer token; workspace + seat resolved by `EnsureSuiteWorkspace`
  (`suite.workspace` middleware). Endpoints outside a workspace context are platform
  endpoints and must say so in their route group.
- **Resources** — controllers return Eloquent resources / arrays; serialization stays
  explicit (no model toArray leaks of hidden/encrypted casts).
- **Validation** — Form Requests; services never touch `Request`.

## 4. Pagination, filtering, sorting

- Pagination: Laravel paginator (`page[n]`, `per_page` ≤ 100), envelope keeps meta.
- Filtering: simple query params per field; cross-module automation filters use the
  suite `FilterGrammar` JSON (`[{field, op, value}]`, ops `eq/neq/contains/gt/lt/in/empty`),
  compiled through `SuiteSubjects` so subjects stay whitelisted.
- Sorting: `sort=field`, `sort=-field` (whitelisted per endpoint).

## 5. Webhooks and events (outbound)

- Endpoints: platform-configured (config `services.webhooks.endpoints`, HMAC-signed) or
  workspace-subscribed (`webhook_endpoints` rows; secret stored hashed, deliveries
  unsigned but attributable via `endpoint_id`).
- Dispatch: services call `WebhookDispatcher::dispatch($event, $payload)`; with the
  outbox enabled the event is recorded durably and relayed (inline by default, batch by
  the relay command), so a crash cannot lose an event.
- Delivery: `webhook_deliveries` rows + `DeliverWebhook` queue job; retry via the
  dispatcher (`retry()`), attempts and errors recorded on the row.

## 6. Import / export

`import_jobs` / `export_jobs` rows track workspace-scoped bulk operations; exports are
delivered as `suite_attachments` subject rows. API shape: `POST /api/v1/{domain}/imports`,
poll `GET /api/v1/imports/{id}`.

## 7. Documentation

OpenAPI is generated per domain module as domains land (`docs/api/`); this document plus
`PLATFORM_MAP.md` are the binding conventions until then.
