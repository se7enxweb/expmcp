# Using expmcp

expmcp lets an AI agent ask the running installation instead of guessing
from files. This page shows how to use it from three places: an AI client,
the administration interface and the command line. Installation is in
[INSTALL.md](INSTALL.md); every tool argument is in [doc/tools.md](doc/tools.md).

Siteaccess names in angle brackets are placeholders.

## From an AI client

Once the server is registered (INSTALL.md, step 9), the agent sees the
tools and picks them by their descriptions. You ask in plain language; you
do not have to name a tool, although naming one helps when you want a
specific answer.

### Typical questions and the tool that answers them

| Ask | Tool | Typical arguments |
|---|---|---|
| Which siteaccesses and extensions are active? Is the database connected? | `exp_system_info` | none |
| What is `SiteDesign` on this siteaccess, and which file sets it? | `exp_ini_resolve` | `{"file":"site.ini","block":"DesignSettings","setting":"SiteDesign"}` |
| Which INI files contribute to `ActiveExtensions`? | `exp_ini_resolve` | `{"file":"site.ini","block":"ExtensionSettings","setting":"ActiveExtensions"}` |
| Which template renders the full view of a folder, and which override wins? | `exp_template_resolve` | `{"template":"node/view/full.tpl","conditions":{"class_identifier":"folder"}}` |
| Which content classes exist? Is there a class for events? | `exp_class_list` | `{"filter":"event"}` |
| Which class groups exist, and which classes are in Media? | `exp_class_list` | `{"groups":true}`, then `{"group":"Media"}` |
| Describe the attributes of the article class. | `exp_class_describe` | `{"identifier":"article"}` |
| What is below node 2, two levels deep? | `exp_content_query` | `{"parent_node_id":2,"depth":2}` |
| Show me all articles below this folder. | `exp_content_query` | `{"parent_node_id":<node>,"class_identifier":["article"]}` |
| What does this object contain right now? | `exp_content_get` | `{"node_id":<node>}` or `{"remote_id":"..."}` |
| What does `fetch('content','list', ...)` return here? | `exp_fetch` | `{"module":"content","function":"list","execute":true,"parameters":{"parent_node_id":2}}` |
| Is this object in the search index, and with which fields? | `exp_solr_query` | `{"q":"*:*","fq":["<field>:<value>"],"fl":["<field>",...],"limit":3}` (needs ezfind; field names depend on your Solr schema) |
| Is this object indexed in every language, and is the index up to date? | `exp_index_check` | `{"action":"object","node_id":<node>}` (needs ezfind) |
| What is missing, stale or orphaned in the index below this node? | `exp_index_check` | `{"action":"drift","parent_node_id":<node>,"limit":100}`, then again with `"offset"` = `next_offset` |
| Remove the orphaned index documents of that batch. | `exp_index_write` | `{"action":"remove_orphans","parent_node_id":<node>,"limit":100}` (dry run), then the same with `"confirm_count":<count>`; write gate and `mcp/index` |
| Show the last errors in `var/log/error.log`. | `exp_log_tail` | `{"file":"error.log","lines":50}` |
| Why may the anonymous user not read this? Why was a write refused? | `exp_role_describe` | `{"login":"anonymous","module":"content","function":"read"}` |
| What is in the trash? | `exp_trash` | `{}` |
| Which groups and roles does this account have, and is it enabled? | `exp_user_get` | `{"login":"<login>"}` |
| What is `SiteDesign` on another siteaccess than the server runs on? | `exp_ini_resolve` | `{"file":"site.ini","block":"DesignSettings","setting":"SiteDesign","siteaccess":"<siteaccess>"}` |

Good habits for prompts:

- Ask for the runtime answer explicitly ("check with expmcp", "resolve it on
  the admin siteaccess") when the source tree would suggest a different one.
- For INI questions, ask for the *file a value came from*. That is the part
  reading the settings directory by hand gets wrong.
- For large trees, ask for a class filter and a depth. A `limit` above
  `[ToolSettings] MaxLimit` (default 200) is refused by the input schema;
  results say when there is more (`has_more`, `truncated`), and an answer
  larger than `[ToolSettings] ResponseMaxBytes` (default 100000 bytes) is cut
  to the rows that fit, with `response_truncated` saying so.
- A result with an `error` key is sent with `isError: true`, but it is an
  answer, not a crash: the JSON is intact, usually with a `hint`. The agent
  is expected to read the hint and try again.

One server answers for one siteaccess; only `exp_ini_resolve` can be asked
about another allowed one (`"siteaccess"`). Register a second server for the
other tools on another siteaccess.

### Writes

With a write-enabled server (INSTALL.md, step 10) the agent can also change
content, classes and accounts. The tools are built to stop and report before a
destructive step, and to go ahead only when called again with the number
they reported:

| Request | What happens |
|---|---|
| "Create a folder 'Archive' below node 2." | `exp_content_write` `create` with `parent_node_id`, `class_identifier` and `attributes` (`{"name":"Archive"}`). Checked against `content/create` of the write account. Unknown attribute names are refused with the valid list |
| "Change the title of node X." | `exp_content_write` `update`. Publishes a new version; reports `version_before` and `version_after` |
| "Import these 30 articles; running it again must not duplicate anything." | `exp_content_write` `upsert` with `items` (each with `remote_id`, `class_identifier`, `parent_node_id` or `parent_remote_id`, `attributes`). First with `dry_run: true` to see the plan; a second run reports `unchanged` and publishes no new version. Existing objects are never moved (`parent_differs` warning) |
| "Import these products with their pictures and data sheets." | `exp_content_write` `upsert`, image and file attributes as `{"source": "/srv/import/p1.jpg", "alt": "..."}` or `{"source": "https://media.example.org/p1.pdf"}` -- only from `[FileImport] AllowedDirectories[]` / `AllowedHosts[]` (off by default). A file with the same sha1 as the stored one is `unchanged`. With `[RichText] ImageParentNodeID`, images in `markdown`/`html` become image objects, reused by content; refused ones stay links with a warning |
| "Remove the imported articles that are no longer in the feed." | `exp_content_write` `prune` with `parent_node_id`, `class_identifier`, `remote_id_prefix` (the prefix the import gave its remote ids, e.g. `feed-`) and `keep_remote_ids` (every remote id still in the feed). The first call lists the candidates and what it skips (`outside_scope`, `has_children`, ...) with a `count` and a `plan_hash`; the second with `"confirm_objects": <count>` and `"confirm_plan": "<plan_hash>"` moves them to the trash, at most `[ToolSettings] ContentWritePruneMax` per call. Removing everything in scope needs an explicit `keep_remote_ids: []` |
| "Delete node X." | First call: `performed: false`, `affected_nodes: N` (the whole subtree) and the request to repeat with `"confirm_nodes": N`. Second call with that number deletes, to the trash by default. A single node without children is deleted at once. Refused, as the administration interface refuses it, when the write account may not remove every node of the subtree, an object in it is being published, or the subtree has more nodes than `content.ini [RemoveSettings] MaxNodesRemoveSubtree` |
| "Restore what was just deleted." | `exp_trash` (`list`, read-only), then `exp_trash_write` `restore` with `object_id` (optionally `parent_node_id`). The write account needs `content/restore` and `content/create` for the class below the target node |
| "Empty that object from the trash." | `exp_trash_write` `purge` needs `"confirm": true`; it is irreversible. `purge_all` empties the whole trash and asks for the count first (`confirm_objects`) |
| "Remove the attribute X from class Y." | First call reports `affected_objects: N` and asks for `"confirm_objects": N`, **even when N is 0**. The attribute's data in every object is deleted, without trash |
| "Add a text line attribute 'subtitle' to the article class." | `exp_class_write` `add_attribute` with `datatype: "ezstring"`; the attribute is added to every existing object |
| "Set the naming pattern of the folder class." | `exp_class_write` `set_field` with `field: "contentobject_name"` |
| "Clear the template cache." | `exp_cache_clear` without arguments lists the cache ids and clears nothing; then `{"cache_id":["template"]}`. `{"all":true}` clears everything |
| "Create an account for <name> in the editors group." | `exp_user_write` `create` with `login`, `password`, `email`, `parent_node_id` (the group node) and `attributes` (`first_name`, `last_name`). The password is hashed with the configured hash type and never appears in the result or the log; check with `exp_user_get` |
| "Move this account to another group." | `exp_user_write` `assign_group`, then `remove_group`; checked as the administration interface checks it (edit on the account or `content/manage_locations`, and creating its class below the group). Removing the last group is refused, and so is changing the groups of the write account itself |
| "Make the search ignore attribute X of class Y." | `exp_class_write` `set_attribute_field` with `attribute_field: "is_searchable"`, `value: "0"` |
| "Delete the class X." | `exp_class_write` `delete`: the first call reports `affected_objects: N` and asks for `"confirm_objects": N` (even when N is 0); the class and every object of it are deleted, without trash. The user and user group classes and classes with accounts are refused |
| "Put class X into the Media group." | `exp_class_write` `add_to_group` with `group: "Media"` (name or id); `remove_from_group` never removes the last group. `group_create` / `group_rename` take `name`; `group_delete` deletes empty groups only |
| "Give class X a French name." | `exp_class_write` `set_name` with `language: "fre-FR"` and `name`; attribute names with `set_attribute_name`, descriptions with `set_description`. `set_main_language` and `remove_translation` (never the main language) as in the class translation view |
| "Regenerate the autoloads." | `exp_autoload_regen`. New classes are visible to the running server only after it restarts |

Review what the agent proposes before it repeats a call with a
confirmation number. Every completed write is an AUDIT line in the log:

```bash
php bin/php/console ext:expmcp:log -s <siteaccess> --audit
```

## In the administration interface (Setup > MCP)

Open **Setup > MCP** (policy `mcp/dashboard`). The tabs:

1. **Dashboard** — is the SDK installed, where is the extension active,
   which siteaccesses are allowed, is the write gate open, what did the log
   and the last self-test say. The section *Connect an MCP client* has
   the server command and the JSON client configuration for each allowed
   siteaccess, ready to copy.
2. **Tools** — every tool with its arguments. Write tools are marked as
   gated.
3. **Console** (policy `mcp/console`) — pick a read-only tool and an allowed
   siteaccess (a tool outside the configured profile runs on a server started
   with `--profile=all`; tools switched off by `[Tools] Disabled[]` or whose
   optional part is missing are not offered), fill in the arguments (form or JSON) and run it. You see
   exactly the JSON an agent would get, the time it took and the command
   that ran. Example: tool `exp_class_list`, JSON `{"limit": 2}` returns
   `total`, `returned: 2` and two classes.
4. **Log** — the server log, newest first; filter by lowest level, AUDIT
   only, or a search text.
5. **Settings** — `expmcp.ini` as each allowed siteaccess resolves it, with
   the file every value comes from. Use it to find out why a setting does
   not take effect.
6. **Self-test** (policy `mcp/console`) — run the protocol probe for a
   siteaccess; the result also appears on the dashboard.

The console and the self-test start the server as a separate, read-only
process. Nothing in the administration interface can run a write tool.

Details: [doc/admin-module.md](doc/admin-module.md).

## On the command line

All commands take `-s <siteaccess>`. Run them as the installation's owner.
Full reference: [doc/cli.md](doc/cli.md).

```bash
# Is everything in place?
php bin/php/console ext:expmcp:status -s <siteaccess>

# Which tools are there, and what arguments do they take?
php bin/php/console ext:expmcp:tools -s <siteaccess> --read-only
php bin/php/console ext:expmcp:tools -s <siteaccess> --name=exp_template_resolve

# Ask the server something, exactly as an agent would
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_system_info
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_ini_resolve \
    --args='{"file":"expmcp.ini","block":"Security"}'
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_template_resolve \
    --args='{"template":"node/view/full.tpl","conditions":{"class_identifier":"folder"}}'
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_content_query \
    --args='{"parent_node_id":2,"depth":2,"limit":3}'
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_role_describe \
    --args='{"login":"anonymous","module":"content","function":"read"}'

# The whole JSON-RPC response instead of the decoded result
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_class_list --args='{"limit":2}' --raw

# Health and housekeeping
php bin/php/console ext:expmcp:selftest -s <siteaccess> --summary
php bin/php/console ext:expmcp:log -s <siteaccess> --level=warning --lines=20
php bin/php/console ext:expmcp:log-rotate -s <siteaccess> --dry-run
php bin/php/console ext:expmcp:prune -s <siteaccess> --dry-run
```

`ext:expmcp:call --allow-write` runs a write tool through a write-enabled
server (it still needs `[Security] AllowWrite=true`). It changes the CMS;
use it with the same care as the admin interface.

Without the console script `bin/php/console`, call the scripts directly, for example
`php extension/expmcp/bin/php/call.php -s <siteaccess> --tool=exp_system_info`.

## Reading results

The server sends every answer as compact JSON; `ext:expmcp:call` and the
console print it indented. A typical answer, from `exp_ini_resolve`:

```json
{
    "file": "site.ini",
    "siteaccess": "<siteaccess>",
    "block": "SiteSettings",
    "setting": "DefaultAccess",
    "value": "<value>",
    "is_array": false,
    "defined_in": "settings/override/site.ini.append.php"
}
```

and an error answer, from `exp_class_describe` (sent with `isError: true`):

```json
{
    "error": "No content class with identifier 'no_such_class'.",
    "hint": "Use exp_class_list to see what exists."
}
```

On a read-only server the write tools are not registered at all; calling
one ends in a JSON-RPC error (`Tool '<name>' not found.`, code -32601), and `exp_system_info` lists it under
`tools.not_registered` with `write gate closed: ...`.

List results carry `total`, `returned` and `truncated` or `has_more`; ask
for the next page with `offset` or narrow the query.
