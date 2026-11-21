# Domain 14 — Developer Platform & Automation

> Design doc. Conforms to `PLATFORM_MAP.md` §10. Largely implemented — this doc records
> the contract.

## 1. Scope

App registry, app-to-app wiring, intents, webhooks, the outbox, idempotency — the
extension surface third-party developers and mini apps build on.

## 2. Existing runtime (REUSE — implemented)

| Table | Role |
| --- | --- |
| `mini_apps` | App registry (slug, module, capabilities, entities, links) |
| `mini_app_connections` | App↔app wiring |
| `mini_app_intents` | Declared intents between apps |
| `mini_app_event_logs` | Event log with publisher/listener, actor, duration |
| `webhook_deliveries` (+ `webhook_endpoints`) | Outbound delivery with attempts/history |
| `outbox_events` | Transactional event bus |
| `idempotency_keys` | Replay-safe mutations |
| `api_logs` | Opt-in request log |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `developer_apps` | Third-party developer registrations | `workspace_id`, `name`, `public_id`, `owner_user_id`, `status` |
| `developer_app_secrets` | Rotating credentials (hashed) | `developer_app_id`, `secret_hash`, `rotated_at` |
| `developer_scopes` | Granted capabilities per app | `developer_app_id`, `scope` (mirrors permission keys) |
| `api_rate_limits` | Per-app override buckets | `developer_app_id`, `bucket`, `per_minute` |

## 4. Rules

- Third-party apps authenticate with their own credentials and act through workspace
  subscriptions (`webhook_endpoints` + scoped tokens), never with a user's seat.
- Event publishing is outbox-only; the `WebhookDispatcher` is the sole delivery path.
- Capability grants mirror the `suite_permissions` vocabulary so internal and external
  authorization read the same catalogue.
