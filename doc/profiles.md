# Tool profiles

expmcp can register several hundred tools: the native tools (`exp_*`) and, with the expservices
bridge switched on, one generated tool per remote service (`exp_svc_<domain>_<method>`, see
[services.md](services.md)). Some AI clients cap the number of tools they accept (around 40), and a
client shown hundreds of tools picks worse among them. So a server registers one **profile**, a
named selection, and nothing outside it.

## How a server decides

A tool is registered when all of these agree:

1. **It exists on this server.** Write tools only behind the write gate (INI switch,
   `--allow-write`, stdio transport; see [security.md](security.md)). Generated tools only with
   `[Services] Enabled=true`, their domain in `AllowedReadDomains[]`, and a generated write tool
   only when `AllowedWriteServices[]` lists it.
2. **The profile includes it.** `[ToolProfile_<name>] Tools[]` names it, or one of its
   `Patterns[]` matches it (shell patterns: `exp_svc_node_*`, `*`).
3. **`[Tools] Enabled[]` adds it**, when the profile does not (names or patterns).
4. **`[Tools] Disabled[]` does not name or match it.** Disabled wins over everything else.

The profile is `[Tools] Profile` in expmcp.ini, unless the server is started with
`--profile=<name>`, which overrides it for that process. An unknown profile name stops the server
with a message that lists the known ones: a server that silently registers nothing helps nobody.

```ini
[Tools]
Profile=core
Enabled[]
Enabled[]=exp_workflow
Disabled[]
Disabled[]=exp_render
```

## The profiles that ship

| Profile | What it is for | Native tools | Generated tools (patterns) |
|---|---|---|---|
| `core` (default) | The tools of 0.2.0 and the read-only tools of tier 1 | 28 (23 read, 5 write) | none |
| `content` | Content, locations, URLs, metadata, with their write tools | 19 | node, object, version, urlalias, location, relation, translation |
| `users` | Accounts, groups, roles, policies, access, audit | 8 | user, usergroup, role, policy, sessionadmin |
| `system` | Configuration, templates, modules, caches, cronjobs, schema, checks | 19 | system, cache, cronjob, ini, extension, package, workflow |
| `shop` | Orders, products, currencies, VAT, information collections | 6 | order, product, basket, currency, vat, discount, payment, shipping, wishlist |
| `services` | The expservices bridge | 3 | every `exp_svc_*` |
| `all` | Everything this server can register | all | all |

The number a profile actually registers depends on the installation (which extensions are active,
which services expservices declares, the write gate). `ext:expmcp:tools --profiles` prints it, as do
the admin view Setup > MCP > Tools (choose a profile there to see what it registers and why every
other tool is left out) and `exp_system_info` (`tools.profile`, `tools.registered`,
`tools.not_registered` with the reason per native tool).

With `[Compatibility] LegacyToolNames` enabled, every one of the 18 tools of 0.2.0 that a profile
registers is also registered under its old `ez_*` name. Those aliases count towards a client's cap;
switch them off once the clients use the new names ([upgrading.md](upgrading.md)).

## Choosing a profile per client

One installation can serve several clients with different profiles: each client starts its own
server process, so the profile goes into the command it registers.

```sh
# a content editor's assistant
php extension/expmcp/bin/php/server.php --siteaccess=admin --profile=content
# a developer, every tool
php extension/expmcp/bin/php/server.php --siteaccess=admin --profile=all
```

As JSON client configuration, two servers side by side:

```json
{
  "mcpServers": {
    "expmcp-admin-content": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=admin", "--profile=content"]
    },
    "expmcp-admin-all": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=admin", "--profile=all"]
    }
  }
}
```

Where this configuration lives depends on the MCP client.

## Writing your own profile

Add a block to an expmcp.ini override:

```ini
[ToolProfile_editorial]
Description=Reading content and its history, nothing else.
Tools[]
Tools[]=exp_system_info
Tools[]=exp_content_query
Tools[]=exp_content_get
Tools[]=exp_content_versions
Tools[]=exp_content_relations
Patterns[]
Patterns[]=exp_svc_version_*
```

Then `[Tools] Profile=editorial`, or `--profile=editorial` per client.

## Checking

```sh
./console ext:expmcp:tools --profiles                       # every profile with its count
./console ext:expmcp:tools --profile=content --active       # what content registers
./console ext:expmcp:tools --profile=all | wc -l            # the whole catalogue
php extension/expmcp/tests/probe_stdio.php --siteaccess=<name> --profile=all
```

The console and `ext:expmcp:call` start the server with the profile `all` when the configured
profile does not have the tool asked for, so every read-only tool can be tried from there.
