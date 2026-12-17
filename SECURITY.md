# Security policy

expmcp gives an AI agent access to a running Exponential installation. We take reports about it seriously and
handle them before anything else.

## Supported versions

| Version | Supported |
|---|---|
| 8.2.x | yes |
| 8.0.x, 8.1.x | no: upgrade to 8.2.0, which fixes two security issues (see `doc/changelog/8.2.0.md`) |
| < 8.0 | no |

Security fixes are released for the latest minor version only.

## Reporting a vulnerability

**Do not open a public issue.** Report privately through GitHub's
[private vulnerability reporting](../../security/advisories/new) of this repository.

Please include:

- the expmcp version (`exp_system_info`, or `[ServerSettings] Version` in `expmcp.ini`),
- the transport (stdio, HTTP listener, web endpoint) and the relevant `[Security]` and `[TransportSettings]` values
  (never send real secrets or tokens),
- the tool and arguments, or the request, that show the problem, and what an attacker gains.

## What to expect

- A first answer within **72 hours**.
- An assessment (accepted or not, severity) within **7 days**.
- For a critical or high issue a fixed release within **14 days** of the assessment, earlier where possible.
- A GitHub security advisory with credit to the reporter, unless you ask to stay anonymous, once the fix is released.

Please give us that time before you publish anything.

## Scope

In scope: everything in this repository, including the admin module, the CLI commands, the web endpoint, the
dataset export and import, and the default settings shipped in `settings/`.

Out of scope, report them to the project concerned:

- the Exponential kernel and other extensions (<https://github.com/se7enxweb/exponential>),
- the MCP PHP SDK (<https://github.com/modelcontextprotocol/php-sdk>),
- an MCP client or AI model following instructions it read in content (prompt injection) — unless expmcp lets it
  cross a boundary the documentation promises, such as writing without the write gate or reading outside the
  allowed siteaccesses.

## Hardening

The security model, the defaults and what they do not protect against are described in
[doc/security.md](doc/security.md). In short: keep the defaults (HTTP off, writes off, empty siteaccess allowlist),
allow only the siteaccess you need, use per-agent tokens, and put a reverse proxy with TLS in front of any HTTP
access.
