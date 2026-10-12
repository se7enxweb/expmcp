# The expservices bridge

Exponential 6 ships the extension **expservices**: remote services over
`ezjscore/call/exp<domain>::<method>`, about seventy domains (node, version, urlalias, state, section,
cache, cronjob, workflow, audit, image, tags, order, ...) with well over a thousand services. Each one
is declared in its domain class:

```php
'children' => array( 'summary' => 'Children of a node, paged, sorted and filtered',
    'access' => array( 'content', 'read' ), 'write' => false,
    'args' => array( 'node_id' => 'int', 'sort' => 'string', 'order' => 'string', 'limit' => 'int', ... ),
    'returns' => 'page of nodes' ),
```

expmcp makes these services available to an AI client in two ways:

- **`exp_service`** (read) and **`exp_service_write`** (write): one tool each that takes a domain,
  a method and the arguments. Few tools, the whole catalogue behind them.
- **Generated tools**: one MCP tool per service, `exp_svc_<domain>_<method>`, with the service's own
  description and a typed input schema. More tools, each one self-describing. Profiles choose
  among them ([profiles.md](profiles.md)).

Both are off until `[Services] Enabled=true`, and both exist only where expservices is active:
expmcp detects it and stays fully usable without it.

## How a service becomes a tool

| Declaration | Tool |
|---|---|
| domain `node`, method `getByRemoteId` | `exp_svc_node_get_by_remote_id` (camel case to snake case; characters outside `[a-z0-9_]` become `_`; a name over 64 characters is cut and given an 8-digit hash of the full name, so it stays stable and the description says it was shortened) |
| `summary`, `access`, `returns` | the description: summary, the service it calls, its access rule, what it returns, and which account it runs as |
| `args`: `int` / `string` / `bool` / `list` / `json` | properties of type `integer` / `string` / `boolean` / `array` / `object`, `array` or JSON string |
| `string asc\|desc` | a `string` with an `enum` |
| an argument marked `POST` | a property, sent as a POST field |
| (write services) `POST: field, ...` in the summary | a `post` object for further POST fields, its description listing them |
| required | an argument the service's own code reads without a default (`self::arg( $args, n, 'type' )`, `self::post( 'name', 'type' )`) is `required`; the declaration itself does not say, the code does |
| `write => false` / `true`, method name | read or write, see [Read or write](#read-or-write) below |
| (every tool) | annotations: title `<domain> service: <method>`, `readOnlyHint` and `idempotentHint` for reads, `openWorldHint: false`; writes are marked destructive when the method removes, deletes, purges, empties, revokes, cancels, kills or clears |

The descriptors are cached in `var/cache/expmcp-<uid>/catalogue-<hash>.json`, keyed by the
modification times of the domain class files, so a server start reads them in a few milliseconds and a
changed service is picked up at the next start.

The MCP library binds call arguments to the handler's parameter **names**, so each generated tool needs
a handler with its own parameter names. expmcp writes one handler per distinct parameter list into
`var/cache/expmcp-<uid>/handlers-<hash>.php` (a few hundred lists for over a thousand services). Only
names matching `[a-z_][a-z0-9_]*` reach that file; anything else stops the generation. The file is
rewritten under a new name when the lists change; the cache directory is per system user, since the web
server, the command line and Velocity may run as different users.

## Read or write

Reading has to be shown; writing is the default. A service counts as a
**read** only when

- its declaration says `write => false` or `read => true`, or
- its method name starts with a reading verb: `get`, `list`, `fetch`, `find`,
  `search`, `count`, `describe`, `read`, `show`, `has`, `is`, `exists`,
  `resolve`, `check`, `info`.

A declaration `write => true`, or a method name starting with a writing verb
(`set`, `add`, `remove`, `delete`, `update`, `create`, `move`, `publish`,
`purge`, `clear`, `unlock`, `run`, ... the list is
`expMcpServiceCatalog::WRITE_VERBS`), makes a service a write **whatever else
is declared**. Everything else is a write too. A missing or wrong
declaration thus costs a read, never an unguarded write. (Up to 0.3.1 it was
the other way round: a service was a read unless declared or named as a
write.)

## Security model

The bridge is never more permissive than the web route `ezjscore/call`, and never runs a service
without the checks the service itself makes.

**Reads** (`exp_service` action `call`, every generated read tool):

1. `[Services] Enabled=true` and expservices active.
2. The domain is in `[Services] AllowedReadDomains[]` (default `*`).
3. A service declared `write` is refused by the read side.
4. The call runs as `[Services] ServiceUserLogin` (the anonymous user when empty), switched in for
   the one call and switched back in a `finally` block.
5. That account must hold the `ezjscore/call` policy, which the web route requires. expservices
   declares no `Functions[]` limitation, so a limited policy counts as granted, as the router reads it.
6. The service's own `access` check runs (public, a signed-in user, or a module/function policy with
   limitations), exactly as for a person calling the URL.
7. The answer is redacted while `[Privacy] RedactPersonalData` is on (default): values under keys such
   as `email`, `ip`, `user_agent`, `phone`, `address`, `first_name`, `password_hash`, `token` become
   `"[redacted]"`.

**Writes** (`exp_service_write`, generated write tools):

1. Registered only behind the write gate: `[Security] AllowWrite=true`, `--allow-write`, stdio.
2. Only services in `[Services] AllowedWriteServices[]`, as `<domain>::<method>` (patterns allowed,
   `node::setPriority`, `tags::*`) or by tool name. **An empty list denies every write service**, and
   a generated write tool not on the list is not even registered.
3. The call runs as `[Security] WriteUserLogin`, which must hold `ezjscore/call` and pass the service's
   own access check.
4. expservices requires POST and a form token for a write. The bridge sets
   `expServiceBase::$trustRequest` (the hook expservices provides for callers outside a web request)
   and passes the POST fields through `expServiceBase::$postData`, for that one call; both are put back
   in a `finally` block.
5. expservices writes its audit event (`service.<domain>.<method>`); expmcp adds `AUDIT service.call`
   to its log and `system.mcp.service.call` to the audit trail where expAudit exists.
6. The in-process object cache is dropped after the call, so the next read sees the change.

**Native ezjscore functions** (`ezjsc::time`, ...) are not expservices services and read the web
request themselves. `exp_service` calls one only when `[Services] AllowedNativeFunctions[]` names it as
`<class>::<function>`, and only behind the write gate (`AllowWrite=true`, `--allow-write`, stdio): a native
function may write, and nothing declares whether it does. The list is empty by default. A native
function runs as `[Security] WriteUserLogin` (not as `ServiceUserLogin`), for that one call; the account
needs `ezjscore/call` and ezjscore's own `Functions[]` policy for the function, and a missing or disabled
write account is refused. Every call drops the in-process object cache and leaves the line
`AUDIT service.native` (function and arguments) in the expmcp log.

## Settings

```ini
[Services]
Enabled=false
ServiceUserLogin=
AllowedReadDomains[]
AllowedReadDomains[]=*
AllowedWriteServices[]
AllowedNativeFunctions[]

[Privacy]
RedactPersonalData=true
```

expservices has its own master switch, `expservices.ini [Services] Enabled`; when that is off every
service answers 403, through the bridge too.

## Listing them

```sh
php bin/php/console ext:expmcp:tools --generated                 # every generated tool, with why it is or is not registered
php bin/php/console ext:expmcp:tools --generated --profile=all --active
php bin/php/console ext:expmcp:call --tool=exp_service --args='{"action":"domains"}'
php bin/php/console ext:expmcp:call --tool=exp_service --args='{"action":"describe","domain":"node"}'
php bin/php/console ext:expmcp:call --tool=exp_svc_node_children --args='{"node_id":2,"limit":5}'
```

The admin view Setup > MCP > Tools lists the generated tools by domain, with their state for the
chosen profile.
