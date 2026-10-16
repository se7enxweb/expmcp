# The in-process bridge

The MCP servers of expmcp (stdio and HTTP) inspect a whole installation for a
developer or an operator: most read tools see everything, and the few that
mean something only for a user run as `[Services] ServiceUserLogin`. That is
right for a server and wrong for a client that runs **inside a web request on
behalf of the signed-in user**, such as an AI panel in the administration
interface (the extension expai). Such a client must not hand its user, or a
model provider, anything the user could not open himself.

The bridge is the seam for that client. It calls a tool in the client's own
process, without MCP, in **bridge mode**:

- **No server objects.** A tool is built without an `expMcpSecurity` object or
  a logger. Settings default to `expmcp.ini`, the logger to one that drops
  everything, the siteaccess to the current one, and the security gate to a
  read-only gate for the transport `bridge`.
- **The current user.** The tool acts as `eZUser::currentUser()`: never as the
  service account, never as `[Security] WriteUserLogin`.
- **Read access decides.** Every answer is limited to what the current user may
  read (content/read, content/versionread, and for the administration parts of
  `exp_url`, `exp_content_meta` and `exp_access_check` the policy the
  administration interface asks for). Hidden and invisible nodes count only
  where the siteaccess shows them (`site.ini [SiteAccessSettings]
  ShowHiddenNodes`). Content the user may not read is answered exactly like
  content that does not exist. That includes `exp_access_check`: a node or
object the current user may not read is answered with the same "does not
exist" error as a missing one, so the check cannot be used to probe what
exists.
- **Never a write.** A tool in bridge mode has no write guard, and its write
  check refuses whatever the settings say.
- **Only declared tools.** A tool class lists its bridge-safe tools in
  `bridgeSafe()`. The bridge offers those and refuses every other name.
- **The allowlist still applies.** A call on a siteaccess that is not on
  `[Security] AllowedSiteAccesses` is refused, as on the servers.

The servers do not change: they build their tools with all arguments, and a
tool built that way never runs in bridge mode.

## The bridge-safe tools

| Tool | What bridge mode does |
|---|---|
| `exp_content_query` | The user's read limitation applies to the rows and the total; hidden nodes as the siteaccess shows them |
| `exp_content_get` | Only a readable object or node; an `ezuser` attribute value is `[redacted]` as a whole while `[Privacy] RedactPersonalData` is on. (Outside the bridge the servers mask the login and e-mail of an `ezuser` value and the value of an `ezemail` attribute under the same setting, and the password hash always) |
| `exp_search` | Runs as the current user; every hit is checked again (`withheld`) |
| `exp_content_relations` | The object must be readable; unreadable locations and related objects are left out, totals count what is left |
| `exp_content_versions` | The object must be readable; only versions the user may read (published: content/read; others: content/versionread); attribute values as `exp_content_get` gives them |
| `exp_content_meta` | Vocabulary (sections, states, languages) as on the servers; `object` and object tags need a readable object; the tag tree needs tags/read |
| `exp_url` | `resolve` and `node` only for readable nodes; `wildcards` needs content/urltranslator, `links` the url module |
| `exp_access_check` | Checks the current user; another user only with the role module; personal data redacted as configured |
| `exp_class_list`, `exp_class_describe` | Unchanged: class definitions are the same for every user |

Not bridge-safe, and refused: `exp_fetch` (runs arbitrary fetch functions),
`exp_solr_query` and `exp_index_check` (read the index unfiltered), `exp_render`, `exp_service` and
the generated `exp_svc_*` tools (service account), `exp_user_get`,
`exp_role_describe`, `exp_log_tail`, `exp_audit`, every system tool and every
write tool. Making one of them bridge-safe is a security decision: it needs a
bridge-mode path that filters by the current user, a `bridgeSafe()` entry, and
cases in the `bridge` section of `tests/acceptance-cases.json`.

## Using it

```php
// Which tools there are (name => class, method, description and schema methods)
$names = expMcpBridge::toolNames();
if ( expMcpBridge::isBridgeSafe( 'exp_content_get' ) ) { ... }

// What to tell a model about a tool
$description = expMcpBridge::description( 'exp_content_get' );
$schema      = expMcpBridge::inputSchema( 'exp_content_get' );

// Call it as the current user, with the arguments of its schema by name
$answer = expMcpBridge::call( 'exp_content_get', array( 'node_id' => 2 ) );
if ( isset( $answer['error'] ) ) { ... }   // refusals and misses are answers, as over MCP
```

`call()` throws `InvalidArgumentException` for a tool that is not bridge-safe,
an argument the tool does not take, or a required argument left out, and
`RuntimeException` when the siteaccess is not on the allowlist. A tool that
fails in the kernel throws what the kernel threw. Optional third and fourth
arguments name the siteaccess and the `eZINI` of `expmcp.ini`.

The tool object itself is available when a client keeps one:

```php
$tool = expMcpBridge::tool( 'exp_content_query' );      // or expMcpContentTool::forBridge()
$tool->runsAsCurrentUser();                               // true
$answer = $tool->runQuery( 2, null, 1 );                  // positional, as the method declares
```

A tool object asks for the current user at every call, so one object serves
whichever user is current when it is called.

Two lower-level switches exist for code that builds tools itself: every
constructor argument of `expMcpToolBase` may be left out (`new
expMcpContentTool()`), and `setRunAsCurrentUser( true )` switches bridge mode on
(and drops a write guard). A tool built without arguments but without that
switch behaves like a server tool and sees everything; use `forBridge()` or
the facade.

## What a client still has to do

The bridge decides what the **user** may read. A client that passes answers
on to a third party (a model provider) may have rules of its own on top, such
as a data policy that keeps some classes or regions away from some providers;
those stay the client's job. Answers carry `node_id` and `object_id` on their
rows (`nodes` of `exp_content_query`, `items` of `exp_search`,
`exp_content_relations` and the `drafts`/`pending` lists of
`exp_content_versions`), so such a filter can work on any of them.

The client should also keep its own permission for using the bridge at all
(expai: the policy `expai/mcp` with `Server` `exp`).

## Testing

```bash
php extension/expmcp/tests/bridge_unit.php --siteaccess=<name>        # no database writes
php extension/expmcp/tests/bridge_inprocess.php --siteaccess=<name>   # two users, see below
```

`bridge_unit.php` checks the seam: construction without a security object and
logger, the declared set against the audited one, that each declaration names
a method whose parameters cover the input schema, the refusals, and that tools
built as the servers build them keep bridge mode off.

`bridge_inprocess.php` creates a user group, a user in it with a random
password hash (nobody can sign in with it) and a role that reads one subtree
below node 2, then runs the cases of the `bridge` section of
`tests/acceptance-cases.json` as that user and as an administrator, and
removes all three again (also when a case fails; `--keep` leaves them). The
cases prove that the restricted user gets nothing from the second subtree:
empty queries, refused gets, versions, metadata and aliases, paths that
resolve to nothing, and only readable rows in searches, relations and drafts.
Both tests load the classes of the extension they belong to, so they check a
working copy as well as the installed extension. Run them as the web server's
user, so the caches they write stay readable to it.
