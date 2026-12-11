# Pinboard MCP

Pinboard exposes read-only performance data to MCP clients over Streamable HTTP.
The endpoint uses a personal credential issued to an authenticated Pinboard user.
Every request checks the user's current site permissions and the sites selected
for that credential. File and database user sources are supported.

## Requirements and setup

Install a [Pinba Engine](https://github.com/XOlegator/pinba_engine) build with atomic snapshot support.
The Engine snapshot change must be deployed before enabling MCP timer details. Older
engines can populate Live request metrics, but cannot supply authenticated
per-request timer snapshots. Saved requests collected before the update may not
have an unambiguous timer association.

Run the Pinboard migrations and set these values in the deployment's secret and
environment configuration:

```dotenv
APP_MCP_ENABLED=1
MCP_ALLOWED_HOSTS=pinboard.example.com
MCP_CREDENTIAL_SECRET=<unique-random-secret-at-least-32-bytes>
```

Use the externally reachable hostname in `MCP_ALLOWED_HOSTS`. It is a
comma-separated list of hostnames without ports. Terminate HTTPS at Pinboard or a
trusted proxy and configure trusted proxies so Pinboard sees the correct scheme
and client IP. Plain HTTP is accepted only for a loopback client connecting to a
loopback hostname. Protect the secret as a credential; changing it invalidates
all existing MCP keys and request references.

For file-based users, each account needs a unique 64-character lowercase
hexadecimal `mcp_generation` in the user configuration. On an uncommented,
writable file, an administrator can initialize missing generations with:

```bash
php bin/console mcp:initialize-file-users
```

The command leaves existing generations intact, refuses duplicate or malformed
values and uses an atomic replacement. If the file contains comments, is a
symbolic link, or is mounted so that it cannot be atomically replaced, add the
values on the configuration's source filesystem instead. Generate an
independent value for each user with `php -r 'echo bin2hex(random_bytes(32));'`.
Keep the same value when updating an existing account. A replacement account
needs a new value, even if it reuses the same login. Initializing or changing a
generation signs the affected browser session out. File and DB migration
commands invalidate existing MCP credentials. When MCP observes a different
user source, it invalidates keys from the previous source. Run `php bin/console
mcp:revoke-all` when manually switching sources (including switches with no
intervening MCP use) or restoring account data.

Enable the feature only after migrations and Engine support are deployed.
Use the signed-in account menu to open **MCP credentials**, choose sites and
create a named key. The key is shown once and expires after 30 days. Revoke it
from the same page. A user can have up to ten active keys.

For multiple web replicas, configure a shared rate-limiter cache and a shared
Symfony lock store. The default filesystem cache and flock store coordinate
workers on one host. Configure trusted proxies and trusted hosts for the public
deployment.

## Connect an agent

Set the key in a local environment variable and add a user-scoped Codex
configuration:

```toml
[mcp_servers.pinboard]
url = "https://pinboard.example.com/mcp"
bearer_token_env_var = "PINBOARD_MCP_TOKEN"
```

Claude Code supports a Streamable HTTP server with a bearer Authorization
header. Prefer its environment-variable or credential-helper configuration so a
key is not placed in a repository or shell history. The server also supports
the session-based MCP 2025-11-25 revision and stateless 2026-07-28 revision.
Interactive OAuth is a separate future enhancement.

## Tools and interpretation

- `pinboard_list_sites` lists the credential's currently authorized sites and
  hostnames observed in Live.
- `pinboard_list_live_requests` filters a site by hostname, route prefix or an
  exact request tag and ranks by recent time, elapsed time, CPU or peak memory.
  It examines at most 1,000 candidate rows and returns at most 100. Check
  `scan_truncated` and `truncated`.
- `pinboard_get_request` accepts the short-lived reference from a Live result.
  It verifies the collector instance and request generation before and after
  reading timer rows. A reused or expired request returns
  `not_found_or_unavailable`.
- `pinboard_get_request_by_url` accepts a saved request detail URL on the same
  Pinboard origin. `pinboard_get_saved_request` accepts its site, request ID
  and UTC timestamp separately. Ambiguous and unauthorized references return
  the same unavailable result.

Times are milliseconds and memory is bytes. CPU is user and system CPU time.
Peak memory is a request-level PHP metric. Timers can overlap, so their elapsed
times are not necessarily additive. `timers_complete` is false when rows or
tags were missing or truncated. Old saved snapshots without an authenticated
association report timers unavailable. The Engine keeps Live data in memory;
UDP loss, retention expiry and collector restart can affect the sample.

The optional [performance skill](../skills/pinboard-performance/SKILL.md)
describes a repeatable instrumentation and comparison workflow. It uses the
agent's own authorized access to the application under test.

MCP requests are limited per credential and per account. SQL reads have a
two-second statement limit and timer payloads are bounded. Credentials and
telemetry payloads are excluded from MCP debug logs and profiling. Audit entries
include the credential ID, account hash, method, tool, HTTP status and duration.
