# Zoho API integration

Status: **scaffold** — the transport layer exists, is tested, and is wired to nothing.
Built 2026-11-19 alongside [the capability benchmark](../atutu/ATUTU_SUITE_CAPABILITY_MAP.md),
which decides *what* would be worth pulling from Zoho; this file covers *how* a call gets made.

## What is here

| File | Role |
| --- | --- |
| [config/zoho.php](../../config/zoho.php) | Driver, data centre, credentials, organisation, token store. |
| [Contracts/ZohoApiClient.php](../../app/Modules/Integrations/Zoho/Contracts/ZohoApiClient.php) | `connect`, `get`, `post`, `driverName`. |
| [ZohoManager.php](../../app/Modules/Integrations/Zoho/ZohoManager.php) | Reads config on every call and returns the driver it names. |
| [Drivers/HttpZohoApiClient.php](../../app/Modules/Integrations/Zoho/Drivers/HttpZohoApiClient.php) | The real client: OAuth refresh, headers, error surfacing. |
| [Drivers/LogZohoApiClient.php](../../app/Modules/Integrations/Zoho/Drivers/LogZohoApiClient.php) | Dry run: logs the call, answers in Zoho's shape. |
| [Drivers/DisabledZohoApiClient.php](../../app/Modules/Integrations/Zoho/Drivers/DisabledZohoApiClient.php) | Refuses, for an unset or misspelled driver. |
| [Support/ZohoDataCenter.php](../../app/Modules/Integrations/Zoho/Support/ZohoDataCenter.php) | The eight data centres and their accounts/API hosts. |
| [Support/ZohoTokenVault.php](../../app/Modules/Integrations/Zoho/Support/ZohoTokenVault.php) | The token pair, held in the cache between requests. |

## What is deliberately not here

Nothing is bound in a service provider, no route, migration, scheduler entry or screen
references this module, and there is no per-workspace connection. The reason is not
laziness: another session is actively building `app/Modules/Suite` right now, so the
only files this work added are new ones — a provider registration would have had to edit
a file that was being edited underneath it. A future caller constructs the client itself:

```php
$zoho = ZohoManager::make();          // or new ZohoManager('log') to develop without an account
$books = $zoho->get('/invoices');     // ['data' => [...], 'links' => [...]]
```

`post()` exists because creating in Zoho is a POST; `put` and `delete` do not, because
nothing in the benchmark asks for an edit or a deletion yet. Adding them is a driver
change, not a redesign.

## Setup

1. Register a client at <https://api-console.zoho.com>. A **Self Client** is enough to
   try this: it mints a grant code on demand. Note the data centre the account lives in.
2. Put the credentials in `.env` — the same place the AI key lives:

   | Key | Default | Notes |
   | --- | --- | --- |
   | `ZOHO_DRIVER` | `http` | `http`, `log`, or anything else to refuse. |
   | `ZOHO_DC` | `com` | One of the domains below. |
   | `ZOHO_CLIENT_ID` / `ZOHO_CLIENT_SECRET` | — | From the developer console. |
   | `ZOHO_ORGANIZATION_ID` | — | Books scopes every call to one organisation. |
   | `ZOHO_REFRESH_TOKEN` | — | Recovery path only; see below. |
   | `ZOHO_TOKEN_STORE` | `file` | Any Laravel cache store. |
   | `ZOHO_TIMEOUT` | `30` | Seconds. |
   | `ZOHO_ACCOUNTS_BASE_URL` / `ZOHO_API_BASE_URL` | from `ZOHO_DC` | Override to reach a host the table does not cover. |

3. Exchange a grant code once. Codes are one-time and expire in two minutes (three for a
   Self Client), so do this straight after generating one:

   ```php
   ZohoManager::make()->connect('1000.the-code-from-the-console');
   ```

   That stores the access/refresh pair; every later call refreshes itself. The answer
   reports the scope and whether a refresh token arrived, and never echoes a token.

## The OAuth rules this is built on

Taken from the [Books OAuth reference](https://www.zoho.com/books/api/v3/oauth/) and
enforced in `HttpZohoApiClient`:

- **Token parameters go in the query string.** Zoho documents that `/oauth/v2/token`
  "does not support sending params as a JSON object or as an array in the body", so
  `tokenEndpoint()` posts to a URL built with `http_build_query()` and an empty body.
- **The header is `Authorization: Zoho-oauthtoken {token}`** — not `Bearer`, and not a
  query parameter. `attempt()` sets it verbatim.
- **Access tokens last an hour.** `accessToken()` refreshes sixty seconds early rather
  than discovering the expiry mid-request.
- **A refresh response carries only a new access token.** `ZohoTokenVault::put()` keeps
  the stored refresh token when the response omits it, so consent survives the first refresh.
- **A token can be refused while still believed valid.** Zoho keeps at most fifteen live
  access tokens per refresh token and drops the oldest, so `send()` retries once with a
  forced refresh after a 401 — and only once.
- **Errors come back as `error.code` plus `error.message`**, or `error_code`/`error_message`
  depending on the endpoint. `describe()` flattens both shapes into the exception.

Throttles worth knowing before anything polls this: ten access tokens per refresh token
per ten minutes, ten grant tokens per client per ten minutes, twenty refresh tokens per
user (the twenty-first invalidates the oldest). A queue worker that mints per job will
hit these; a long-lived process using the vault will not.

## Data centres

A token minted in one centre is refused by another, which is why both hosts come from
`ZohoDataCenter` rather than from separate settings.

| Code | Centre | Accounts | API |
| --- | --- | --- | --- |
| `com` | United States | `accounts.zoho.com` | `www.zohoapis.com` |
| `eu` | Europe | `accounts.zoho.eu` | `www.zohoapis.eu` |
| `in` | India | `accounts.zoho.in` | `www.zohoapis.in` |
| `com.au` | Australia | `accounts.zoho.com.au` | `www.zohoapis.com.au` |
| `jp` | Japan | `accounts.zoho.jp` | `www.zohoapis.jp` |
| `ca` | Canada | `accounts.zoho.ca` | `www.zohoapis.ca` |
| `com.cn` | China | `accounts.zoho.com.cn` | `www.zohoapis.com.cn` |
| `sa` | Saudi Arabia | `accounts.zoho.sa` | `www.zohoapis.sa` |

## Testing

```bash
php artisan test --filter 'Zoho'
```

`tests/Feature/ZohoIntegrationTest.php` covers the driver choice, the query-string token
exchange, the header and organisation scoping, per-centre hosts, refresh, the 401 retry
and error surfacing; `tests/Unit/ZohoDataCenterTest.php` pins the table above. Neither
needs credentials — everything runs on `Http::fake()`.

One trap if you add to them: **the first stub registered wins.** `Http::fake()` with no
arguments matches everything, so a bare call in `setUp()` silently shadows every pattern
fake registered by a test. `preventStrayRequests()` is the other option, but it aborts
the call rather than returning an empty response.

## Two things to decide before this goes live

- **The token store is plain text on disk** under `storage/framework/cache` by default,
  because a database table would have been a migration in someone else's working set.
  `ZOHO_TOKEN_STORE` takes any cache store; pick one that is encrypted and shared if more
  than one node serves traffic, and keep `storage/` unreadable either way.
- **Egress.** API traffic from this machine leaves through the local proxy at
  `127.0.0.1:1080` (`HTTP_PROXY`/`HTTPS_PROXY` are set for the user and system, and Guzzle
  honours them). Direct calls are region-blocked, which is already true of the Gemini
  integration — so any queued or scheduled Zoho work inherits the same dependency and
  fails when the proxy is off.
