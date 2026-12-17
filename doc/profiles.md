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

| Profile | What it is for | Native tools listed | Registered on a plain installation | Generated tools (patterns) |
|---|---|---|---|---|
| `core` (default) | The tools of 0.2.0 and the read-only tools of tier 1 | 30 (24 read, 6 write) | 28 (22 read, 6 write) | none |
| `content` | Content, locations, URLs, metadata, the search index, with their write tools | 25 (17 read, 8 write) | 18 (13 read, 5 write) | node, object, version, urlalias, location, relation, translation |
| `users` | Accounts, groups, roles, policies, access, audit | 8 (6 read, 2 write) | 6 (4 read, 2 write) | user, usergroup, role, policy, sessionadmin |
| `system` | Configuration, templates, modules, caches, cronjobs, schema, checks, sections and states, dataset export and import, the search index | 26 (20 read, 6 write) | 22 (17 read, 5 write) | system, cache, cronjob, ini, extension, package, workflow |
| `shop` | Orders, products, currencies, VAT, information collections | 6 (6 read) | 6 (6 read) | order, product, basket, currency, vat, discount, payment, shipping, wishlist |
| `services` | The expservices bridge | 3 (2 read, 1 write) | 1 (1 read) | every `exp_svc_*` |
| `all` | Everything this server can register | all 58 (41 read, 17 write) | 46 (33 read, 13 write) | all |

"Listed" is what the profile names in expmcp.ini. "Registered on a plain installation" is what
`ext:expmcp:tools --profiles` reports on an Exponential 6 installation without the optional parts
some tools need, with the shipped `[Tools] Disabled[]` (`exp_render`, `exp_dataset_export`), and with the write tools counted
as if the write gate were open. The counts leave out:

- **tools switched off by `[Tools] Disabled[]`** (`exp_render` and `exp_dataset_export` by default);
- **tools whose optional part is missing.** They are not registered at all, whatever the profile:
  `exp_access_check` needs the kernel class `expContentAccessReport`, `exp_audit` the audit trail
  (`expAudit`), `exp_content_job` and `exp_content_job_write` content jobs (`expContentJob`),
  `exp_service` and `exp_service_write` the extension expservices, `exp_index_check` and
  `exp_index_write` the extension ezfind (active for the siteaccess), `exp_workflow_instance` and
  `exp_workflow_instance_write` the extension expworkflow (active for the siteaccess). `exp_system_info` names each of
  them under `tools.not_registered` with that reason;
- **generated tools** while `[Services] Enabled` is off.

The number a profile actually registers therefore depends on the installation (which extensions are
active, which services expservices declares, the write gate). `ext:expmcp:tools --profiles` prints
it, as do the admin view Setup > MCP > Tools (choose a profile there to see what it registers and
why every other tool is left out) and `exp_system_info` (`tools.profile`, `tools.registered`,
`tools.not_registered` with the reason per native tool). On a read-only server (write gate closed)
the write tools are not registered either; `exp_system_info` lists them with `write gate closed`.

`[Compatibility] LegacyToolNames` is `disabled` by default. Enabled, every one of the 18 tools of
0.2.0 that a profile registers is also registered under its old `ez_*` name. Those aliases count
towards a client's cap; switch them off again once the clients use the new names
([upgrading.md](upgrading.md)). Tools added since 0.2.0, `exp_trash_write` among them, never had an
old name.

## Choosing a profile per client

One installation can serve several clients with different profiles: each client starts its own
server process, so the profile goes into the command it registers.

```sh
# a content editor's assistant
php extension/expmcp/bin/php/server.php --siteaccess=exponential_admin --profile=content
# a developer, every tool
php extension/expmcp/bin/php/server.php --siteaccess=exponential_admin --profile=all
```

As JSON client configuration, two servers side by side:

```json
{
  "mcpServers": {
    "expmcp-exponential_admin-content": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=exponential_admin", "--profile=content"]
    },
    "expmcp-exponential_admin-all": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=exponential_admin", "--profile=all"]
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
php bin/php/console ext:expmcp:tools -s <siteaccess> --profiles                  # every profile with its count
php bin/php/console ext:expmcp:tools -s <siteaccess> --profile=content --active  # what content registers
php bin/php/console ext:expmcp:tools -s <siteaccess> --profile=all | wc -l       # the whole catalogue
php extension/expmcp/tests/probe_stdio.php --siteaccess=<name> --profile=all
```

The console and `ext:expmcp:call` start the server with the profile `all` when the configured
profile does not have the tool asked for, so every read-only tool can be tried from there.
