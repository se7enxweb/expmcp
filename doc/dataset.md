# Dataset export, anonymization and import

Since 4.0.0 expmcp can take a **realistic but anonymized slice** of an installation and rebuild it
in another one: the same tree, the same classes, sections, states, languages and roles, the same
ids, and content whose every value has been replaced by neutral text and generated placeholder
files unless a rule file explicitly keeps it. The purpose is a test or development installation
that behaves like the real one (templates resolve the same nodes, INI settings point at the same
ids, policies limit the same subtrees) without carrying the real one's data.

Three parts, each with its own gate:

1. **Export** reads the source installation, selects what a **rule file** describes, anonymizes
   it and writes a **package** (a ZIP). It never writes to the source database.
2. **Inspect** verifies a package and checks a target installation against it (the preflight).
3. **Import** writes the package into a **fresh, empty** target installation in eight steps.

All three run on one engine in `classes/dataset/` that needs only the kernel, not the MCP SDK.
The admin view, the command line scripts and the MCP tools are thin entry points around it.

- [The decision: ids are preserved](#the-decision-ids-are-preserved)
- [Export](#export)
- [Anonymization](#anonymization)
- [Leak scan](#leak-scan)
- [Report](#report)
- [Package format](#package-format)
- [Audit](#audit)
- [Import](#import)
- [Rule file reference](#rule-file-reference)
- [Limits and known gaps](#limits-and-known-gaps)
- [Safety notes](#safety-notes)

## The decision: ids are preserved

An eZ installation hangs a lot on numeric ids that live outside the content: `content.ini
[NodeSettings] RootNode`, start pages and menus in custom INI files, `override.ini` conditions
`Match[node]` and `Match[parent_node]`, policy limitations (`Subtree`, `Node`, `Class`, `Section`,
`StateGroup_*`), templates with `fetch( 'content', 'node', hash( 'node_id', 42 ) )`, and the
`/content/view/full/42` links editors pasted into text. A copy with new ids is a different site:
it renders differently, and a bug tied to one node cannot be reproduced on it.

So the import has two modes. **`preserve` is the default** unless the package recommends otherwise: the
rule file's `[Dataset] Mode` is recorded in the manifest, and an import without a mode uses it (the answer
names the mode and where it came from). An explicit mode always wins:

| | `preserve` | `remap` |
|---|---|---|
| Object, node, class, section, state, role and policy ids | as in the package | allocated by the target |
| Target | must be empty apart from the kernel's own data (cleandata) | may hold content (the preflight only warns) |
| Language ids | must match the package (see [dataset_target_prepare.php](#preparing-the-languages)) | matched by locale |
| INI settings, template fetches, override conditions | keep working unchanged | point at the wrong nodes until changed |
| Answer | counts | counts, the old-to-new **mapping**, an **INI override proposal** |

What `remap` translates on its own: everything that holds an id as data inside the package and
that the import writes itself, namely policy limitation values and role assignment limits
(`expMcpDatasetRemap`), the `IdColumn[]` columns of extra tables, and relations, links and embeds
(which travel by remote id anyway).

What `remap` **cannot** fix:

- INI settings. The import returns a proposal (`ini_override_proposal`, built from
  `ini_refs.json`) of `settings/siteaccess/<siteaccess>/<file>.append.php` blocks with the new ids;
  **it never writes it**. A key with several node ids (an array, a hash) is proposed only as
  comments, since rewriting some elements would drop the others. Values that name a place by URL
  alias instead of an id could not be resolved on export and are not in the proposal.
- Node ids written into templates, into custom code, or into the default placement parameters of
  `ezobjectrelation`/`ezobjectrelationlist` class attributes (copied as they are; step 2 warns
  about each such attribute).
- Columns of extra tables that hold ids but are not declared as `IdColumn[]`.
- Ids the package did not carry (kernel defaults such as node 2 or section 1): they are kept as
  they are and listed under `unmapped`.

Hence the preserve mode, and hence its price: it only works on a target that has nothing of its
own, because an id that is taken would be overwritten (see [Safety notes](#safety-notes)).

## Export

### Entry points

| Entry point | Who may run it | Rule files | Runs |
|---|---|---|---|
| Admin view `mcp/dataset` (Setup > MCP > Dataset export) | policy `mcp/dataset_export` | only those in `[Dataset] RuleFiles[]` | in slices of `[Dataset] WebSliceSeconds` per request; the page shows the progress and a **Continue** button (nothing re-posts by itself) |
| `bin/php/dataset_export.php` | the shell account; `--user=<login>` records the run for an account that must hold `mcp/dataset_export` | any readable file, or a name from `RuleFiles[]` | to the end in one process |
| MCP tool `exp_dataset_export` | the account the call runs as: the write account when the write gate is open, else `[Services] ServiceUserLogin`, else the anonymous user; it must hold `mcp/dataset_export` | only those in `RuleFiles[]` | in slices of `[Dataset] ToolSliceSeconds`; call again with `run_id` until `done` |

Every entry point needs `[Dataset] AllowExport=true`. The MCP tool is additionally **switched off
by default**: it is listed in the shipped `[Tools] Disabled[]`, so it must be removed from there
(and be in the server's profile, `system` or `all`). It is not available through the in-process
bridge. The admin view refuses every POST without the form token extension (`ezformtoken`).
There is no upload and no free path in the admin view or the tool, so no caller can make the
export read an arbitrary file. The CLI, like every other entry point, refuses a siteaccess that is
not on `[Security] AllowedSiteAccesses`. Only the CLI can override the leak scan
(`--allow-findings`); the admin view and the tool have no such switch (see [Leak scan](#leak-scan)).

```bash
# count only: what would be exported, and how big
php extension/expmcp/bin/php/dataset_export.php -s <siteaccess> --rules=<name or path> --dry-run
# build the package
php extension/expmcp/bin/php/dataset_export.php -s <siteaccess> --rules=<name or path> [--out=<file.zip>]
```

All options and exit codes: [cli.md](cli.md#extexpmcpdataset_export).

**The siteaccess decides the source**: its database, its var directory and its settings. Run the
export once per siteaccess you mean; a run never looks at another one.

A run lives in `<VarDir>/expmcp/dataset/<run_id>/` (state, selection, staging copy, report, the
run secret). The finished package is written to `[Dataset] PackageDir` (default
`<VarDir>/expmcp/dataset/packages`) as `<Name>-<run_id>.zip`, or moved to `--out`. Both directories
get a deny file (`.htaccess` with `Require all denied`, an empty `index.html`) when they are
created, in case the var directory lies below the document root.

**When a run ends** - `ok`, `dry-run`, `aborted` or `failed` - everything in its directory that
holds source values or keys is removed at once: `staging/`, `selection.json` (remote ids, node
rows), `meta.json`, `ini_refs.json`, the numbering state, the scan state and the secret. What stays
is `state.json`, the report, `result.json`, `package.json` and `selection-summary.json` (counts
only). An error's detail (message and trace) goes to the run's private `error.log` (mode 0600);
`result.json`, the admin view and the tool answer show the exception class and a fixed text only.

Runs and packages older than `[Dataset] KeepPackagesHours` are removed on the next export, on
every visit of the admin view and by the cronjob part `mcp` ([cronjobs.md](cronjobs.md)); the
cronjob and `dataset_export.php` cover the var directory of **every** siteaccess of the
installation, each with its own `[Dataset]` settings. Packages placed in the package directory by
hand (for an import) are never removed by that.

### Phases

`resolve` → `select` → `meta` → `objects` → `tables` → `scan` → `zip`. A dry run stops after
`select` and answers counts and an estimated size. `MaxObjects` and `MaxBytes` (default 500M) stop
the run in `select`, and `MaxBytes` again whenever the running size of what was written grows past
it (meta, objects, tables), with a report entry; nothing is cut silently. Before staging and before
packing the free space of the run and package directories is checked (the estimate plus 64M);
too little stops the run with `disk-space`.

`resolve` checks `[Seeds] SiteAccessList[]` first: every siteaccess listed there must use the
database of the exporting siteaccess (server, port, socket, database name). Otherwise its settings
would name node ids of another installation, and the run is aborted with `siteaccess-database`.

A run continued with its `run_id` (or `--resume`) picks up where it stopped. Every phase but
`select` keeps a cursor and checks the time budget as it goes: `meta` per class, `objects` per batch,
`tables` per page of rows, `scan` per file. `zip` writes `<package>.zip.part` and renames it when it
is complete; a run continued after a crash adopts a package an earlier attempt finished (its
manifest and every entry checksum must match the staging copy) and replaces anything else. A
process that dies in the middle of a phase (fatal error, `exit`) still ends its run: a shutdown
function marks it `aborted`, removes the private files and writes the audit line.

### Selection

In this order, each step reporting what it added, left out or cut:

1. **Seeds**: `[Seeds] NodeID[]`, `ObjectID[]` (their main node), and the node ids the INI values
   of `IniKey[]` point to, read per siteaccess of `SiteAccessList[]`, plus `override.ini`
   `Match[node]` and `Match[parent_node]` when `OverrideMatches` is on. An id is found in a
   scalar, in every element of an array, in a path such as `/content/view/full/42`, and in a hash
   under `Node`, `NodeID` or `node_id`. Every seed keeps its origin
   (`content.ini/NodeSettings/RootNode@<siteaccess>`), which becomes `ini_refs.json`. A value that
   names a place by URL alias cannot be resolved and is reported.
2. **Samples**: `SamplesPerClass[<class>]` objects per class (`SamplesPerClass[*]` for every class;
   with `IncludeAllClasses=true` and no number, 2 per class), newest first, oldest first or at
   random with a seed (`random(<n>)`; plain `random` uses the seed of the run, so every run without
   `[Dataset] Seed` samples anew), optionally only below `SampleSubtree[<class>]`. Random sampling
   keeps only the candidates it may take in memory, not one rank per object of the class.
3. **Children**: `ChildrenPerContainer` children (priority order) of every seed or sample whose
   class is a container. One level.
4. **User groups** that hold a role assignment. User accounts never.
5. **Relations**: object relations of the current version and the objects and nodes XML text links
   or embeds, up to `RelationDepth` (default 1). Missing targets are cut as orphan relations,
   excluded ones as excluded, farther ones as beyond `RelationDepth`; every cut is reported.
6. **Path closure**: every ancestor of every main node, so the tree can be rebuilt with the same
   `path_string`. Ancestors stay even when an exclusion matches them (reported). Secondary
   locations stay only when their parent is in the dataset; the others are reported as dropped.
7. **Placeholders**: a node a role names (a `Subtree` or `Node` limitation, a subtree-limited
   assignment) that is not in the dataset becomes a placeholder chain along its original path,
   so the limitation stays valid on the target.

Applied throughout: `ExcludeClass[]`, `ExcludeSubtree[]`, `ExcludeSection[]`; objects of classes
with an `ezuser` attribute are always excluded; published objects only (no drafts, no trash);
objects in at least one of `[Dataset] Languages[]` (empty: all languages).

**Classes the import refuses stay out.** Objects of a class with an attribute of another datatype
an import never writes (`ezinisetting`, `ezpackage`, `ezsubtreesubscription`: the kernel's common
INI settings and template look, for example) are excluded like an `ExcludeClass[]` entry, also from
samples, and the report names the class once with `class-excluded-denied-datatype` (count of
objects left out, the first id, whether the definition is exported). Such an object that is an
ancestor of a selected node is kept (`excluded-ancestor-kept`, rule `DeniedDatatype`): its denied
values are dropped by the anonymizer, its class definition is exported, and the import treats it
like any other object of such a class (see [What an import refuses](#what-an-import-refuses)).
With `IncludeAllClasses=true` the definitions of these classes, and of user classes, are left out
unless an exported object needs them.

### What comes along

| Part | File | Notes |
|---|---|---|
| Content classes | `classes/<id>.json` | Only the classes of selected objects, or every class with `IncludeAllClasses=true` (except user classes and classes with a datatype the import refuses). Raw class and attribute rows plus the portable `<attribute>` element of the class package format; `creator_id`/`modifier_id` exported as 0. Free-text datatype parameters (default texts) are replaced, see [Class definitions](#class-definitions) |
| Sections | `sections.json` | |
| Object states | `states.json` | Groups and states with their translations |
| Languages | `languages.json` | id and locale (ids are bits in `language_mask`) |
| Roles and policies | `roles.json` | With limitations; assignments only to user groups of the dataset |
| User group structure | objects and nodes | The user groups that hold assignments, with their ancestors; no user account |
| Test users | not exported | Created on import from `[Import] TestUser[]` |
| URL wildcards, manual URL aliases | `wildcards.json`, `url_aliases.json` | Only with `Wildcards` / `UrlAliases` enabled (default: off); every path segment replaced, see [URL aliases and wildcards](#url-aliases-and-wildcards) |
| INI references | `ini_refs.json` | Where each seed came from, for the remap proposal |
| Extra tables | `tables/<name>.json` | Only tables a `[Table_<name>]` block names |

The owner, creator and modifier of every object are never a source user: the package names the
placeholder of `OwnerPlaceholder`, and the import resolves it on the target.

## Anonymization

**Default deny.** Every attribute value is replaced unless the rule file keeps it. Per value:

1. Datatypes that are **never exported** are dropped with a warning, whatever `Keep[]` says:
   `ezuser` (login, e-mail, password hash), `ezinisetting` (writes into the target's settings on
   publish), `ezpackage`, `ezsubtreesubscription` (per-user notification state).
2. **`Keep[<class>/<attribute>]`**, the positive list, keeps the value in clear text: `always`,
   `seeds-only` (only on objects that came in as seeds) or `node:<id>,<id>` (only on those nodes).
   Relation handlers still run for kept values, because a relation to an object the target will
   not have cannot be imported. A kept **file** attribute still gets a placeholder file (see below).
3. The **handler** of the datatype replaces the value. A project handler from
   `[Anonymize] DatatypeHandler[<datatype>]=<Class>` wins over the built-in one.
4. **No handler**, an unloadable project handler, a handler that throws or returns something
   else: the value is **emptied** and reported. The run does not stop.

**A secret key per run.** All randomness comes from HMAC-SHA256 keyed with the seed of the run and
`<class>/<attribute>/<object>/<language>`. By default the seed is a **per-run secret** (32 random
bytes in `secret.key` of the run directory, mode 0600), which never reaches the package, the
report, the manifest or the audit line and is removed when the run ends. The rule file's checksum,
which the manifest and the audit line carry, is never used as a key. `[Dataset] Seed` replaces the
secret for byte-identical repeat runs (the same rule file on the same data gives the same package
bytes); the report then warns (`reproducible-seed`) that anybody who knows the seed can recompute
the pseudonyms.

**Numbered, not derived.** Within a run the same e-mail address always becomes the same
`user<n>@example.invalid`, the same URL the same `https://example.invalid/link-<n>`, the same name
the same invented name, the same keyword the same placeholder word. The numbers follow the order of
first appearance; no replacement is computed from a value and the seed alone, so even a known seed
does not let anybody test a guessed name against the package. The numbering is kept between the
slices of a run (only counters and HMACs keyed with the seed, never a clear value), so a package
built in many slices is the same as one built in one go.

### Built-in handlers

| Datatype | Handler | What happens |
|---|---|---|
| `ezstring`, `eztext` | `expMcpDatasetTextHandler` | Placeholder words of the same length; word count, capitalisation, punctuation and line breaks stay. Addresses and URLs inside the text become placeholders |
| `ezxmltext` (and `ezrichtext` where installed) | `expMcpDatasetXmlTextHandler` | Structure stays (sections, headers, paragraphs, lists, tables with their layout attributes, custom tags, literals, anchors, links, embeds); text nodes and text-bearing attributes (`title`, `alt`, custom tag captions) are replaced. External links become `https://example.invalid/link-<n>` unless `KeepLinkDomain[]` covers the host. Internal links and embeds stay when their target is in the dataset (with the public form of its remote id, see [Remote ids](#remote-ids)); otherwise a link is dissolved into its text and an embed removed (both reported as cut relations). Anchors (`<anchor name>`, and the `xml:id` of ezrichtext that `xlink:href="#..."` points to) become `anchor-<n>` consistently. In `<literal>`, tag and attribute names stay, quoted values and text are replaced |
| `ezemail` | `expMcpDatasetEmailHandler` | `user<n>@example.invalid` |
| `ezurl` | `expMcpDatasetUrlHandler` | `https://example.invalid/link-<n>` unless `KeepLinkDomain[]` covers the host, which keeps scheme, host and path only; link text replaced |
| `ezauthor` | `expMcpDatasetAuthorHandler` | Invented names (numbered per run), placeholder addresses |
| `ezmatrix` | `expMcpDatasetMatrixHandler` | Every cell replaced by text of the same shape; cells of credential-like columns (password, token, secret, user, login, credential, pwd) always emptied. Column names stay (they are class definition) |
| `ezkeyword`, `eztags` | `expMcpDatasetKeywordHandler` | Every keyword replaced, the same keyword the same way; tag ids, parents and locales stay |
| `ezimage` | `expMcpDatasetImageHandler` | A GD-drawn placeholder in the **original width, height and format** ("placeholder W x H"), above `MaxImagePixels` (default 4 megapixels) scaled down proportionally; named `file-<n>.<ext>`; the value's `files` entry keeps the original `width`/`height` and adds `placeholder_width`/`placeholder_height`; alternative text replaced. An image in a format the import does not take (SVG, BMP, AVIF, any extension other than jpg, jpeg, png, gif, webp) becomes a **PNG** placeholder (`file-<n>.png`, `image/png`) in the original size, or 640x480 when the source does not know it (usual for SVG); reported as `image-converted` |
| `ezbinaryfile`, `ezmedia` | `expMcpDatasetBinaryHandler` | A generated file of the same type and MIME type, named `file-<n>.<ext>`; for a **PDF a document with about the same page count** (up to `MaxPdfPages`). A value without its `<binary-file>`/`<media-file>` element is emptied |
| `ezobjectrelation`, `ezobjectrelationlist` | `expMcpDatasetRelationHandler` | A relation survives only when its target is in the dataset; the others are removed and reported as cut |
| `ezboolean`, `ezselection`, `ezcountry` | `expMcpDatasetKeepHandler` | **Kept** by default; listed in the report as clear text. A list in `KeepTypes[]` replaces the kept set: a boolean left out becomes random, a country is emptied, a selection is kept anyway (its values are option ids of the class) |
| `ezdate`, `ezdatetime`, `eztime` | `expMcpDatasetKeepHandler` | **Shifted** by the date offset of the run (`ShiftDates`, by default one random offset of up to a year for the whole run, so intervals stay; never recorded). `ShiftDates=0d`, or the type in `KeepTypes[]`, keeps them |
| `ezinteger`, `ezfloat`, `ezprice`, `ezisbn`, `ezidentifier` | `expMcpDatasetKeepHandler` | **Replaced by a value of the same shape** unless `KeepTypes[]` names the type: the same number of digits, sign and decimal point; an ISBN keeps its 978/979 prefix and gets a valid check digit; an identifier keeps its pattern (letters by letters, digits by digits); for a price only the amount, not the VAT type |
| `ezuser`, `ezinisetting`, `ezpackage`, `ezsubtreesubscription` | `expMcpDatasetDropHandler` | Never exported |
| any other | `expMcpDatasetEmptyHandler` | Emptied, reported as `unknown-datatype` |

**Comments and processing instructions** are removed from every XML value a handler writes (also
from an emptied one): no handler reads them, so a note an editor or an import left in a comment
(`<!-- Max Mustermann, ... -->`) would otherwise pass unchanged. A text value without its `<text>`
element is emptied rather than passed on.

**Contact links.** Wherever a URL is mapped (XML links, `ezurl`, text): `mailto:` becomes
placeholder addresses (the query with `cc`, `bcc`, `subject`, `body` is dropped); `tel:` and
`sms:` keep the shape of the number with every digit set to `0`; `callto:` a number the same way
or a name as `contact-<n>`. `KeepLinkDomain[]` applies to `http(s)` links only, never to these. In-page anchors (`#...`)
stay. `KeepLinkDomain[]` keeps scheme, host and path of a covered link only: the query, the
fragment, user info and the port are dropped (they carry session ids, tracking parameters,
logins).

**Files: never an original.** No file from the source's storage ever enters a package. The
datatypes' own serializers only *record* which file they would append; the handler replaces it by
a generated file, content-addressed as `files/<sha1>.<ext>`. Images are drawn in the original size
(above `MaxImagePixels`, default 4 megapixels, scaled down proportionally, with a note; equal
requests are drawn once per run; an image whose format the import does not take is drawn as PNG);
an SVG file of a binary attribute gets a rectangle of the original size; PDFs get placeholder pages ("Placeholder page X of N", the page count estimated from the
original and capped at `MaxPdfPages`); text formats, OOXML (docx, xlsx) and ODF documents a minimal
valid document; pptx and epub a minimal container; zip an archive with one text file; wav and mp3 a
short silent clip; mp4/m4a/mov only the container header; anything else an empty file with a note.
Images need `ext-gd` (without it they are empty files with a note), the package needs `ext-zip`.
Before packing, the package writer refuses any file under `files/` that is not named by the sha1
of its own content and referenced as a generated placeholder.

### Remote ids

A remote id in the form the kernel generates (32 hexadecimal digits, an md5) is **copied**: the
import needs it to match kernel default records and to find its own records again when it runs a
second time. Any other object, node or class remote id - a hand-made `customer-4711`, the key of a
source system - is replaced by a **pseudonym**: HMAC-SHA256 of kind and remote id keyed with the
seed of the run, cut to 32 hex digits. The pseudonym is the same everywhere the remote id is
referenced: the object document, its nodes and their parents, `nodes.jsonl`, the class files,
role assignments, relation values (`contentobject-remote-id`, `related-object-remote-id`) and
links and embeds in XML text (`object_remote_id`, `node_remote_id`). With the per-run secret two
exports of the same source get different pseudonyms, so a second package does not match the first
one's records on the target; with `[Dataset] Seed` they are the same.

### Class definitions

A class definition is structure and is exported as it is, but the datatype parameters of a class
attribute (`data_text1` to `data_text5`, the translated `serialized_data_text`) can hold text an
editor typed. `expMcpDatasetClassAnonymizer` replaces the free-text parameters (the default text of
`ezstring`, pre- and post-text of `ezidentifier`, the default of `ezurl`, `ezoption`,
`ezmultioption`, the default name of `ezmatrix`, and every translation in `serialized_data_text`)
in the raw row and in the `<datatype-parameters>` of the portable form. Parameters that are
structure stay: selection options, relation class constraints, matrix columns, date adjustments,
country lists, XML tag presets, tag subtrees, INI setting targets, media types. A parameter of a
datatype it does not know is replaced unless it is XML, a number or identifier-like (lower case
letters, digits and `_.,;:|/-`); such a value is kept and listed as clear text
(`class_<class>/<attribute>_data_text<n>`). The count of replaced parameters is
`class_parameters_replaced`.

### URL aliases and wildcards

Off by default (`UrlAliases=false`, `Wildcards=false`). Both carry paths built from real names.
When enabled:

- `url_aliases.json` holds the manual aliases of dataset nodes only, with **every path segment
  replaced** by a slug of the same shape (letters by letters, digits by digits, separators kept,
  lower case). The same segment gets the same slug in the whole run, so a path shared by an alias
  and a wildcard stays shared. This applies to nodes whose name `Keep[]` keeps as well: the alias
  segments are replaced anyway.
- `wildcards.json` holds only the wildcards whose source (the part before the first `*`) is the URL
  path of a dataset node or of one of its ancestors' paths; the others, and those whose destination
  is the view of a node outside the dataset (`content/view/full/<id>`), are dropped
  (`wildcards_dropped`). Source and destination are replaced segment by segment; `*` and `{<n>}`
  stay, an external destination becomes `https://example.invalid/link-<n>`.

### Project handlers

A project with its own datatypes writes a handler class that implements `expMcpDatasetHandler`
and registers it in the rule file:

```ini
[Anonymize]
DatatypeHandler[myproductcode]=myProjectProductCodeHandler
# or keep a datatype in clear text on purpose (it is then listed as clear text):
DatatypeHandler[myrating]=expMcpDatasetKeepHandler
# or empty it explicitly:
DatatypeHandler[mylegacy]=expMcpDatasetEmptyHandler
```

The class must be loadable by the autoloader and have a constructor without required arguments.
The contract (see the class comment of `classes/dataset/expmcpdatasethandler.php`): kernel-free (no
database, no INI, no object fetches), deterministic (every random choice from the context),
default-deny (replace or empty what it does not understand), form-preserving (the returned
serialized value must still be accepted by the datatype's `unserializeContentObjectAttribute()`),
and silent about values (notes in fixed wording, never quoting the value). A handler that cannot be
loaded empties the value and is reported as `handler-unusable`.

## Leak scan

After the objects and tables are written, `expMcpDatasetLeakScanner` searches every text the staged
package carries (JSON documents, reports, the text of generated files) for:

- e-mail addresses outside `example.invalid`;
- IBANs, confirmed by their mod-97 check digits;
- phone numbers: international (`+49 ...`, `0049 ...`) or national with a leading 0 and
  separators, at least 8 digits;
- IPv4 addresses, except `0.0.0.0`, `127.0.0.0/8`, `255.255.255.255` and the documentation ranges
  `192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24`;
- IPv6 addresses, except `::`, `::1` and `2001:db8::/32`;
- names from the deny list (`[Anonymize] DenyList`: a text file, one name per line, `#` comments;
  matched case-insensitively as whole words).

A finding is reported **masked** (`ma***@d***.de`, `DE89***00`) with its location
(`objects/123.json#attributes.body`). Any finding stops the export **before the ZIP is built**
(result `aborted`, warning `leak-findings`). The clear value of a finding is never stored or shown.
`exp_dataset_inspect` runs the scan again on any package.

A **false positive** is dismissed in the rule file, one by one, and the package is built with the
finding listed as allowed:

```ini
[Anonymize]
# exact values (case-insensitive)
LeakAllow[]=info@example.org
# a location prefix inside the package
LeakAllowLocation[]=tables/example_contacts.json
# e-mail addresses of this domain (and its subdomains) are no finding
LeakAllowEmailDomain[]=example.org
```

The only global override is `bin/php/dataset_export.php --allow-findings`, an operator on the
shell; it builds the package anyway and records `leak-findings-allowed`. Use it only after reading
every finding. The admin view and the MCP tool have no override: an `allow_findings` from them is
ignored.

## Report

Every run writes `report.json` and `report.md` into its run directory, and both into the package.
The report is meant to be read, attached to a ticket and shared, so it holds **no value**: it names
attributes by class and identifier, objects by id, findings by location and masked fragment.

| Section | Contents |
|---|---|
| meta | rule file, mode, result, package name and sha256, object count, `seed` (per-run secret or reproducible), `date_shift` (`random per run (not recorded)` or the days of the rule file), `kept_types` |
| counts | `selected_*` per kind, objects written, tables, leak findings, ... |
| **clear_text_attributes** | Every `<class>/<attribute>` exported **unchanged**, with the number of objects and the reason (`Keep[folder/name]=seeds-only`, `datatype ezboolean kept`, a project handler). **Read this list before passing a package on.** |
| cut_relations | relations, links and embeds removed because their target is not in the dataset |
| rejected_values | values that could not be exported |
| leak_findings | masked findings with location |
| warnings | code, fixed message, count and ids (`samples-short`, `object-without-node`, `not-exported`, `unknown-datatype`, `max-objects`, `max-bytes`, `disk-space`, `siteaccess-database`, `reproducible-seed`, `export-interrupted`, ...) |
| truncated | how many entries of a list were not kept (each list is capped) |

The admin view shows the report of every run, the CLI prints a summary, the MCP tool answers a
`summary` with the sizes of the lists.

## Package format

A ZIP, format version 1:

| Entry | Contents |
|---|---|
| `manifest.json` | `format` (1), `generator`, `version`, `created`, `source_host_hash` (sha256 of host and SiteURL with a per-package salt; no host name), `rule_file` (name, checksum), `mode`, `counts`, `seeds`, `languages`, `datatypes` (datatype => extension or `kernel`), `owner_placeholder`, `files` (path => sha256 and bytes for every other entry) |
| `objects/<id>.json` | One object: id, remote id (see [Remote ids](#remote-ids)), class, section, initial language, always available, published/modified (shifted by `ShiftDates`), states, owner placeholder, and per language and attribute the `serialized` form (`<ezobject:attribute>`), the `string` form and the generated `files` |
| `nodes.jsonl` | One node per line in path order: node id, parent, object, remote id, main or not, priority, sort field and order, hidden (no URL path) |
| `nodes.json` | The same as a JSON array |
| `classes/<id>.json` | One class (see [What comes along](#what-comes-along)) |
| `sections.json`, `languages.json`, `states.json`, `roles.json` | Metadata |
| `ini_refs.json` | The INI references of the seeds |
| `wildcards.json`, `url_aliases.json` | URL wildcards and manual aliases, segment by segment replaced; only when enabled |
| `tables/<name>.json` | Extra tables: name, mode, columns, key, id columns, rows |
| `files/<sha1>.<ext>` | Generated placeholder files |
| `report.json`, `report.md` | The export report |

The reader verifies before it extracts anything: format version, every entry listed in the
manifest with matching sha256 and size and every manifest entry present, no path that leaves the
extraction directory (absolute, `..`, backslash, NUL), and caps on the entry count and the
uncompressed size (a ZIP bomb is refused, not extracted).

## Audit

Every run writes one line to the expmcp log in the format of the write tools' audit lines:

```
AUDIT dataset.export {"rule_file":"demo.ini.append.php","rule_checksum":"...","package":"demo-<run>.zip","package_sha256":"...","mode":"preserve","counts":{...},"entry":"cli","actor":"shell","run_id":"...","result":"ok","dry_run":false,"siteaccess":"..."}
```

`dataset.export` once per export run (results `ok`, `dry-run`, `aborted`, `failed`),
`dataset.export.download` per download from the admin view, `dataset.import` per import call and
`dataset.import.step<N>` per import step. Only these keys are accepted: rule file name and
checksum, package name and sha256, mode, steps, counts, entry point (`admin`, `cli`, `mcp`), run id,
result, dry run, actor login and siteaccess. **Never a value.** The actor is never dropped: a login
with characters outside `[A-Za-z0-9_.@-]` is written with those characters percent-encoded. A run
whose process dies in the middle of a phase is still audited, as `aborted`. Where the kernel has `expAudit`,
the same fact is sent there as `system.mcp.dataset.<action>`. `ext:expmcp:log --audit` and the log
view of the admin module show the lines.

## Import

### Target requirements

- **A fresh installation**: the kernel schema plus `kernel/sql/common/cleandata.sql`, nothing else.
  In preserve mode the preflight refuses a target that holds objects beyond the kernel's own
  (objects 1, 4, 10–14, 41, 42, 45, 49–52, 54, 56 of cleandata), and an id or remote id that is
  taken by something else.
- **The extension SQL of every datatype and extra table the package uses**: the extensions that
  provide the datatypes (the manifest's `datatypes` names them) must be active, and their tables
  created. An extra table that does not exist in the target is refused in step 7 ("create it first
  (extension SQL)").
- **The same language ids** as the package (preserve), see below.
- A siteaccess of its own with its own var directory, listed in `[Security]
  AllowedSiteAccesses[]`, and expmcp active with `[Dataset] AllowImport=true`.
- An importing account with the policy `*/*` (`--user`, else `[Security] WriteUserLogin`).

### Preparing the languages

Language ids are bits in `language_mask` and `initial_language_id`, so a preserve import needs the
target to use the package's id for each locale. cleandata has `eng-GB` as id 2; a package made from
a site whose first language is another one carries that locale there, and the preflight refuses
with `language-mismatch`. `bin/php/dataset_target_prepare.php` fixes that on an empty target:

```bash
php extension/expmcp/bin/php/dataset_target_prepare.php -s <target siteaccess> --file=<package.zip>          # the plan
php extension/expmcp/bin/php/dataset_target_prepare.php -s <target siteaccess> --file=<package.zip> --apply  # write it
```

It moves a target language whose locale the package has to the package's id; makes the package's
primary language the target's primary one when the target lacks it (also in the translations of
the kernel's own records); moves other target languages to a free id when the package uses theirs;
and adds the missing package languages. It rewrites `ezcontent_language` and every language id and
mask of the kernel's records (objects, versions, attributes, names, classes, states, URL aliases).
It refuses when any object other than the kernel's own exists, when the siteaccess is not in
`[Security] AllowedSiteAccesses[]`, when `[Dataset] AllowImport` is not true, and when a package
locale is not of the form `xxx-XX`; it writes in one transaction, a database error rolls everything
back. Afterwards clear the caches and set
`[RegionalSettings]` of the target siteaccess to the package's languages (the script prints the
lines).

### Inspecting a package

`exp_dataset_inspect` (read-only; in the profiles `system` and `all`) and
`bin/php/dataset_inspect.php` verify a package and describe it: manifest, counts per kind, the
datatypes it needs, the report summary and a fresh leak scan. The scan applies the rule file's `DenyList` when the rule
file the package was made with is listed in `[Dataset] RuleFiles[]` (found by the checksum in the
manifest, as the import does); `leak_scan.deny_list` says whether it did, and otherwise that the
re-scan ran without a deny list. With the preflight (default on) they
check this installation as the target for `mode`:

| Check | Result |
|---|---|
| same id, different remote id or identifier | error `id-collision` |
| remote id already used under another id | error `remote-id-collision` |
| same id and same remote id | matched (a kernel default, or an earlier run of the same package); on SQLite an error as well |
| preserve on the `mongo` database type | error |
| a package node matched by id that holds another object | error `node-object-mismatch` in preserve (a warning for a kernel default node) |
| language with the same id and another locale, or the same locale under another id (preserve) | error `language-mismatch` |
| datatype of the package not available | error `datatype-missing` |
| objects beyond the kernel defaults | error in preserve, warning in remap |
| write account without `*/*` | error |
| active workflow triggers | warning (the import never runs them) |
| free disk space below twice the package size | warning |
| a class the target does not hold with an attribute of a denied datatype | error `datatype-denied` (the target holds it: warning `datatype-denied-kept`) |
| a user account, a value of a denied datatype, a new object of a class with a denied datatype | error `object-denied` (the target holds the object: warning `object-denied-kept`) |
| a serialized class field that is not a serialized list of texts | error `serialized-refused` |
| a file name a web server executes, or a file outside `files/` | error `file-refused` |
| a file extension off the import list | warning `file-type-not-imported` (the value is rejected) |
| with step 5: a role assignment to an object the package does not carry | error `role-assignment-outside-dataset` |
| with step 5: a `*/*` policy | warning `role-full-access-refused` |

The last group is explained in [What an import refuses](#what-an-import-refuses); the tool's
preflight checks roles too (`roles` on). A package file of the wrong shape answers `valid: false`
with the reason. Every entry names the ids concerned, never values. The tool reads packages only inside
`[Dataset] PackageDir` (no `..`, no outside path); the CLI also takes a path. The extracted copy is
removed afterwards.

### Running the import

```bash
# 1. dry run: preflight and planned counts per step; writes nothing
php extension/expmcp/bin/php/dataset_import.php -s <target siteaccess> --file=<package.zip>
# 2. the real run, confirmed with the object count and the package sha256 of the dry run
php extension/expmcp/bin/php/dataset_import.php -s <target siteaccess> --file=<package.zip> \
    --confirm-objects=<count> --confirm-package=<sha256>
```

The MCP tool `exp_dataset_import` takes the same arguments (`file` is a name inside `PackageDir`)
and works in slices of `[Dataset] ToolSliceSeconds`: until `done` is true the answer carries a
`run_id`; call again with only `run_id`. A continued call that passes a different argument is
refused with the `mismatch`. Above `[Dataset] ToolMaxObjects` objects the dry run recommends the
CLI, which runs every step in one process. `--resume=<run_id>` continues a stopped run, also one the
tool started.

**Dry run first, always.** `dry_run` defaults to true, and a real run needs `confirm_objects` equal
to the object count of the package (as `exp_class_write remove_attribute` does) **and**
`confirm_package` equal to the `package_sha256` the dry run reports: the confirmation is bound to
the package that was checked, a changed or swapped file is refused. The dry run makes the same
preflight as the real run and lists what the run would update: `existing` holds the count, the
action (`updated`, or `left alone` with `skip_existing`), per kind the count and the first 50 ids;
the CLI prints it as "Existing records: …" and ends with the complete command line ("Ready. Import
with: … --confirm-objects=<n> --confirm-package=<sha256>").

**Preflight on every real run.** When steps 1-3 run the full check runs again; a run without them
still runs the package checks (`package_only`: denied datatypes, serialized fields, files, roles).

The eight steps, in this order (`steps` / `--steps=1-4,6` runs a subset; each step is re-runnable):

| Step | Does |
|---|---|
| 1 meta | Languages, sections, object states (states stored with a preset id are linked to existing objects by the step itself, since the kernel's automatic link is skipped then) |
| 2 classes | Class groups, classes and class attributes. A matched class gets missing attributes added and existing ones updated; attributes the package lacks are never removed. A taken class attribute id gets a new id (warned). Attributes of a denied datatype are neither added nor changed (`class-attribute-denied-datatype`); no attribute is added to a class with more than 1000 objects (`class-attribute-not-added`) |
| 3 tree | Objects and nodes, top-down in path order, with the package ids (preserve) or new ones (remap). Attributes from the serialized form, else from the string form; files from the package; published by an own publisher **without workflows, notifications, search indexing or view cache**. Relation attributes wait for step 4. A node whose parent is neither in the target nor in the package is dropped with a warning, never re-parented. An object of a class with a denied datatype that the target holds is left alone (`object-account-class`); accounts are never written |
| 4 relations | Object relations, XML links and embeds (by remote id), URL links. A relation whose target is missing is warned about; names are recomputed |
| 5 roles | Roles, policies with limitations (id-holding values remapped), assignments to the package's user groups (and kernel default groups). A matched role's policies are replaced, but a `*/*` policy the target role has is kept. Never removes an assignment. `*/*` policies of the package are left out, see [What an import refuses](#what-an-import-refuses) |
| 6 users | The test users of `[Import] TestUser[]` (`login;group-node;password`), below a user group of the dataset, password hashed with the target's `[UserSettings] HashType`; weak passwords refused; warns `testusers-created` (development and test targets only) |
| 7 tables | Extra tables, **only with a rule file and only the tables it names**: copy and synthetic rows with `IdColumn[]` remapped, empty tables emptied. The mode always comes from the rule file (the package's is ignored), its `Column[]` limits the columns. Kernel tables are refused; only generic SQL |
| 8 finish | `PostImportTruncate[]` tables emptied (kernel tables refused); notification events created during the import removed (`DisableWorkflows`); URL aliases of renamed objects rebuilt, manual aliases and wildcards stored (a wildcard leading outside the installation is refused, `wildcard-external-refused`); every imported object queued in `ezpending_actions` for indexing; sequences moved past the highest id (never lowered); caches cleared |

**Run ids and slices.** Every import call works in a run directory `<VarDir>/expmcp/dataset/<run_id>/`
with the extracted package, the importer's state (step, cursors, id mapping) and the final answer
(`result.json`, in remap mode also `mapping.json`). Two runs never write to the same database at the
same time (a lock per target database). A finished run answers its stored result again.

**Idempotency.** Every step finds its records again (by id and remote id in preserve, by remote id
or identifier in remap) and updates them instead of creating them twice, so the same package can be
imported again. `skip_existing` decides what happens to records the target holds already: the
default is `true` in remap mode (matched classes, sections, states, roles and objects are left
alone) and `false` in preserve mode (they are updated, and the dry run lists them under
`existing`); `--skip-existing` / `--update-existing` set it explicitly. A second import of the same
package reports matched and updated counts and no new objects.

**Failures.** During the whole import database errors are exceptions, never a stopped process
inside a transaction. A failing step is rolled back to the transaction level it started with and
answered with `failed_step` and `error`; it stays failed when the run is resumed, until it
succeeds. After three failures of one step the run is closed with an error. A step that leaves a
transaction open counts as failed. Anything unexpected is answered as "The import stopped with an
internal error: …" with `rolled_back`. Resumed slices compare the manifest checksum stored after the
full verification instead of hashing the whole package again. The audit log has a
`dataset.import.start` line per call, `failed` as a step result, and an `interrupted` line when the
process ends inside a step; `mapping.json` is written with mode 0640.

**Workflows stay off.** The import's publisher never runs the `content/publish` operation's
triggers, never hands a version to the publishing queue and creates no search or cache work per
object. With `[Import] DisableWorkflows=true` (default) step 8 also removes the notification events
created during the import. `RunEditHandlers=true` runs the publish handlers of extensions, which
may index, mail or queue.

**Remap answer.** In remap mode the final answer carries `mapping` (old to new id per kind,
capped in the answer; complete in `mapping.json` of the run), `unmapped`, and
`ini_override_proposal`, the INI text described [above](#the-decision-ids-are-preserved), with
`ini_override_note: "A proposal only; nothing was written to any INI file."`

**Search index.** Step 8 only queues. The answer's `index_hints` name what to run on the target:

```bash
php runcronjobs.php -s <siteaccess> indexcontent
php extension/ezfind/bin/php/updatesearchindexsolr.php -s <siteaccess>   # when eZ Find is active
```

**Owner.** Every imported object is owned and created by the account `OwnerPlaceholder` names, when
it exists on the target, else by the importing account (`target-admin`). Never by a source user id.

**Rule file on import.** The `[Import]` options come from a rule file: `rules` (`--rules`) names one
of `[Dataset] RuleFiles[]`; without it the rule file the package was made with is used when a file
with the same checksum is listed there; otherwise the `[Import]` defaults apply (with a
`no-rule-file` warning).

### What an import refuses

**The package is untrusted.** Whoever made it, the import checks it as foreign input:

- **Denied datatypes**: `ezuser`, `ezinisetting`, `ezpackage`, `ezsubtreesubscription` (they write
  accounts or settings, install packages or subscribe users when published). A package class the
  target does not hold with such an attribute is a preflight error (`datatype-denied`); on a class
  the target holds, step 2 neither adds nor changes those attributes (`datatype-denied-kept`,
  `class-attribute-denied-datatype`). An object of a user class, a value for a denied attribute, or
  a *new* object of a class with a denied datatype is a preflight error (`object-denied`); such an
  object the target holds already (the kernel's common INI settings, object 52, and template look,
  object 54) is left alone (`object-denied-kept`, in step 3 `object-account-class`). The export
  leaves these objects out already (`class-excluded-denied-datatype`, see [Selection](#selection)).
- **Accounts are never written**, not even the administrator with matching id and remote id. Test
  accounts come only from `[Import] TestUser[]` (step 6).
- **Serialized class fields** (`serialized_name_list`, `serialized_description_list`,
  `serialized_data_text`) must unserialize, with classes forbidden, to arrays of texts; they are
  serialized again before the kernel sees them. Anything else is `serialized-refused`.
- **Package files**: an object or class file whose id differs from its file name, a JSON file of
  the wrong shape, or a duplicate ZIP entry (also in another letter case) refuses the whole package
  ("Package file … is refused: …").
- **Files of values** only as `files/<plain name>` with one of the extensions pdf, txt, csv, rtf,
  epub, png, jpg, jpeg, gif, webp, doc, docx, xls, xlsx, ppt, pptx, odt, ods, odp, zip, mp3, mp4. A
  name part a web server executes anywhere in the name (`php`, `phtml`, `phar`, `cgi`, `shtml`,
  `.htaccess`, `.user.ini`, …, also `x.php.pdf`) is a preflight error (`file-refused`); svg, html,
  js, xml and every other extension are a warning (`file-type-not-imported`) and the value is
  rejected. The export draws images of such formats as PNG for this reason.
- **Roles (step 5)**: `*/*` policies of the package are left out (`role-full-access-refused`; a
  matched target role keeps its own `*/*`); an assignment to an object the package does not carry
  is a preflight error (`role-assignment-outside-dataset`, checked only when step 5 runs) and is
  never written, nor is one to a user account; a role the importing account or one of its groups
  holds is never changed (`role-held-by-import-account`); limitation values and assignment limits
  naming a package record the import did not write are dropped (`limitation-id-dropped`), and a
  limitation that loses every value refuses its policy (`policy-refused`). `[Import]
  AllowFullAccessRoles=true` in the rule file lets `*/*` policies and assignments outside the
  package through.
- **Tables (step 7, step 8)**: every table of `kernel/sql/mysql/kernel_schema.sql` is refused, also
  for `PostImportTruncate[]`; table names must match `^[A-Za-z][A-Za-z0-9_]{0,63}$`. Extra tables
  are written only when a rule file names them.
- **Wildcards (step 8)** whose source or destination leaves the installation (a scheme, `//host`,
  a backslash, a control character) are refused (`wildcard-external-refused`).

### What a round trip shows

Verified end to end (export of a demo installation, `dataset_target_prepare.php`, preserve and
remap imports into fresh cleandata databases):

- **preserve keeps the ids**: objects, nodes, classes, class attributes, sections, roles, policies
  and states keep their ids, and every node its `path_string`;
- images arrive in their **original dimensions** (up to `MaxImagePixels`), named `file-<n>.<ext>`, with their aliases
  generated; SVG images as PNG (`file-<n>.png`); binary files carry the source's MIME type;
- **no original of the source reaches the target**: every file is a generated placeholder;
- **a second import creates nothing**: records are matched and updated, and stored files that did
  not change are recognised by sha1 and name (`files_unchanged`).

By design, kernel default records of the target are matched rather than replaced ("ids must match
or are skipped"):

- **Kernel default nodes keep the target's object.** The package's object on node 2 (the source's
  front page, for example) is not imported onto the target's node 2; the import warns with
  `node-object-mismatch`. Matched kernel nodes are not synchronised either (`is_hidden`, for
  example, stays the target's).
- Attributes of **matched kernel classes** are added and updated, never removed; a matched class
  attribute whose datatype differs keeps the target's datatype (`class-attribute-datatype-differs`).
- Sections without identifier are matched by id (preserve) or by name (remap).
- A remap import without `dataset_target_prepare.php` warns `translation-missing` for kernel
  default objects that lack a package language.
- Equal placeholder files may get storage names the kernel renamed; `original_filename` stays
  correct.

### The class remote id collision with cleandata

The kernel's cleandata ships ten classes with fixed remote ids (`folder` 1, `article` 2,
`user_group` 3, `user` 4, `image` 5, `link` 11, `file` 12, `comment` 13, `common_ini_settings` 14,
`template_look` 15). A source installation that created the same classes under **other ids**
(an `article` class with id 16 carrying the remote id `c15b600eb9198b1924063b5a68758232` of
cleandata's id 2, for example) cannot be imported in preserve mode: the class's remote id is taken
in the target under another id, and the preflight refuses with `remote-id-collision`. Classes with
the same id and remote id (`folder` 1, `user_group` 3) are matched and are no problem.

Two remedies:

1. **Leave the classes out of the export**: a variant of the rule file with `ExcludeClass[]` for
   each of them. Their objects stay out as well; whatever needs them is reported.
2. **Import in remap mode**: classes are matched by remote id, then identifier, so the target's
   class is used; the ids of everything else change too, with the consequences
   [described above](#the-decision-ids-are-preserved).

### Gates

| Gate | Export | Inspect | Import |
|---|---|---|---|
| `[Dataset] AllowExport=true` | yes | | |
| `[Dataset] AllowImport=true` | | | yes (also `dataset_target_prepare.php`) |
| Policy `mcp/dataset_export` | admin view, tool, `--user` | | |
| `exp_dataset_export` removed from `[Tools] Disabled[]` | tool | | |
| `[Dataset] RuleFiles[]` lists the rule file | admin view, tool | | `rules` of the tool and `--rules` |
| Write gate (`[Security] AllowWrite=true` and `--allow-write`, stdio) | | | tool |
| Importing account holds `*/*` | | | tool and CLI |
| `[Security] AllowRoleWrite=true` | | | tool and CLI, when step 5 runs (also on `--resume`) |
| `confirm_objects` and `confirm_package` from the dry run | | | real run, tool and CLI |
| `-s <siteaccess>` | CLI (required) | CLI (required) | CLI (required) |
| `[Security] AllowedSiteAccesses[]` | tool | tool and CLI | tool and CLI (also `dataset_target_prepare.php`) |

The import creates roles and policies, so a limited account could widen its own rights through it;
that is why it requires `*/*` of the importing account, as `exp_role_write` refuses to grant more
than the write account holds.

## Rule file reference

A rule file is an ordinary eZ INI file with the PHP comment wrapper; it may live anywhere (a path
relative to the installation root in `RuleFiles[]`, or absolute). A neutral example is
[examples/dataset-rules.example.ini.append.php](examples/dataset-rules.example.ini.append.php).

**Validation is strict**: an unknown section or key, or a value of the wrong form, is an error with
its line number, never a warning; a misspelled `Keep[...]` or `ExcludeClass[]` would otherwise export
more than meant. Booleans accept `true`/`false`, `enabled`/`disabled`, `1`/`0`. The checksum (sha256
of the raw file) goes into the package and the audit line; it is public and never a key.

### [Dataset]

| Key | Default | Meaning |
|---|---|---|
| `Name` | the file name without extensions | Name of the dataset; the package is called `<Name>-<run_id>.zip` |
| `Languages[]` | empty: all | Locales (`ger-DE`) whose translations are exported; objects without any of them are left out |
| `Mode` | `preserve` | `preserve` or `remap`; recorded in the manifest. An import without an explicit mode uses it, `preserve` if the manifest has none |
| `Seed` | empty: a per-run secret | Key of every random choice and pseudonym. Empty: a secret of the run that never leaves the run directory. A value makes repeat runs byte-identical and lets anybody who knows it recompute the pseudonyms (reported as `reproducible-seed`); with `Replace[]=hash` it needs `[Anonymize] AllowReproducibleHash=true` |
| `MaxObjects` | no limit | More selected objects stop the export (reported) |
| `MaxBytes` | `500M` | Size limit (`200M`, `1.5G`, `512K`, bytes); checked against the estimate and against the running size of what is written in every phase. `0` switches it off, empty keeps the default |
| `IncludeAllClasses` | `false` | Export every class, not only those of selected objects; also samples 2 objects per class when `SamplesPerClass[]` gives no number |
| `ShiftDates` | `random` | Move every date of the run (published/modified, `ezdate`, `ezdatetime`, `eztime`) by one offset: `random` (1 to 365 days either way, never recorded) or a number of days (`30d`, `-2w`, `6m` = 180 days); `0d` keeps the dates |
| `OwnerPlaceholder` | `target-admin` | `target-admin` (the importing account) or a login on the target that owns the imported objects |

### [Seeds]

| Key | Default | Meaning |
|---|---|---|
| `IniKey[]` | none | `file.ini/Section/Key` whose value holds node ids; needs `SiteAccessList[]` |
| `SiteAccessList[]` | none | Siteaccesses `IniKey[]` (and `override.ini`) are read for; each must use the database of the exporting siteaccess, or the run is aborted (`siteaccess-database`) |
| `OverrideMatches` | `enabled` | Also seed the nodes of `override.ini` `Match[node]` and `Match[parent_node]` |
| `NodeID[]` | none | Seed nodes |
| `ObjectID[]` | none | Seed objects (their main node) |

At least one seed, `SamplesPerClass[]` or `IncludeAllClasses=true` is required.

### [Samples]

| Key | Default | Meaning |
|---|---|---|
| `SamplesPerClass[<class>]` | none | Objects per class; `SamplesPerClass[*]` for every class |
| `Strategy` | `newest` | `newest`, `oldest`, `random` (seeded with the seed of the run: anew per run without `Seed`) or `random(<seed>)` |
| `SampleSubtree[<class>]` | none | Sample this class only below this node |
| `ChildrenPerContainer` | none | Children (priority order) taken from every selected container, one level |
| `ExcludeClass[]` | none | Class identifiers never exported (ancestors needed for the path are kept and reported) |
| `ExcludeSubtree[]` | none | Node ids whose subtree is never exported |
| `ExcludeSection[]` | none | Section ids or identifiers never exported |
| `RelationDepth` | `1` | How many relation hops are followed; `0` follows none |

### [Anonymize]

| Key | Default | Meaning |
|---|---|---|
| `Keep[<class>/<attribute>]` | none | `always`, `seeds-only` or `node:<id>[,<id>...]`: keep this attribute in clear text |
| `KeepTypes[]` | empty: `ezboolean`, `ezselection`, `ezcountry` | Datatypes kept in clear. A list replaces the default; it may name only `ezboolean`, `ezselection`, `ezcountry`, `ezdate`, `ezdatetime`, `eztime`, `ezinteger`, `ezfloat`, `ezprice`, `ezisbn`, `ezidentifier` (anything else is an error). Dates not listed are shifted, numbers, prices, ISBNs and identifiers replaced by values of the same shape (see [Built-in handlers](#built-in-handlers)); the report names the kept types (`kept_types`) |
| `KeepLinkDomain[]` | none | Hosts (and their subdomains) whose links keep scheme, host and path (query, fragment, user info and port are dropped) |
| `DenyList` | none | Text file of names the leak scan must not find (relative to the rule file, or absolute) |
| `DatatypeHandler[<datatype>]` | none | Project handler class for a datatype (see [Project handlers](#project-handlers)) |
| `MaxPdfPages` | `20` | Page cap of placeholder PDFs |
| `MaxImagePixels` | `4000000` | Pixel cap of placeholder images; larger ones are scaled down proportionally |
| `UrlAliases` | `disabled` | Export the manual URL aliases of the selected nodes, every segment replaced |
| `Wildcards` | `disabled` | Export the URL wildcards on the paths of dataset nodes, every segment replaced |
| `LeakAllow[]` | none | Exact values (case-insensitive) the leak scan lists as allowed instead of blocking |
| `LeakAllowLocation[]` | none | Package locations (prefixes such as `tables/name.json`) whose findings are allowed |
| `LeakAllowEmailDomain[]` | none | Domains whose e-mail addresses are no finding |
| `AllowReproducibleHash` | `false` | Allow `Replace[]=hash` together with `[Dataset] Seed` (the hashes can then be recomputed by anybody who knows the seed) |

### [Table_&lt;name&gt;]

One block per extra database table. No table leaves the source unless a block names it.

| Key | Default | Meaning |
|---|---|---|
| `Mode` | `copy` | `copy` (rows, whitelisted columns only), `empty` (no rows; the import empties the table) or `synthetic` (only the rows of `Row[]`) |
| `Column[]` | none | The column whitelist of `copy`; a copy without it is refused. A whitelisted column without `Replace[]` is copied as it is and reported as clear text |
| `Replace[<column>]` | none | `keep`, `empty`, `null`, `const:<value>`, `email`, `name`, `words`, `int-range:<a>-<b>`, `hash` (HMAC keyed with the seed of the run: equal values stay equal, nobody without the key can test candidates) |
| `Key[]` | the primary key | Columns that order the rows uniquely; they must be in `Column[]`. Without `Key[]` the table's primary key is read from the schema; a copy without either is refused (paging over a non-unique order skips or repeats rows). The package's `key`, which the import uses to find rows again |
| `MaxRows` | `10000` | Rows a copy may have; the rows are counted first and a larger table is refused |
| `IdColumn[<column>]` | none | The column holds an id of kind `object`, `node`, `user`, `class`, `section` or `role`; copied as it is, translated on a remap import |
| `Row[]` | none | `synthetic`: one JSON object per row, `{"column": "value"}`; at least one |

A copy streams its rows into the package a page at a time and can pause between pages. Tables
that hold accounts, sessions, orders, baskets, form submissions, collaboration and notification
data, pending actions, the attribute store, object names, URL aliases, search phrases, audit and
log tables (`ezuser*`, `ezsession`, `ezorder*`, `ezbasket*`, `ezinfocollection*`, `ezcollab*`,
`eznotification*`, `ezpending_actions`, `ezcontentobject_attribute`, `ezcontentobject_name`,
`ezurlalias_ml`, `ezsearch_*`, and any name with a `log`, `audit`, `session` or `token` part, among
others) are **never copied**, whatever the rule says; `Mode=empty` and `Mode=synthetic` stay
possible. Kernel tables (the content model) are refused on import: they are written through the kernel
classes only. Names are validated against the actual table before any SQL is built; only generic
SQL is used. The `mongo` database type is refused.

### [Import]

| Key | Default | Meaning |
|---|---|---|
| `DisableWorkflows` | `true` | Remove the notification events created during the import (the publisher never runs workflow triggers either way) |
| `RunEditHandlers` | `false` | Run the publish handlers of extensions (they may index, mail or queue) |
| `PostImportTruncate[]` | none | Tables emptied in step 8 (kernel tables refused) |
| `TestUser[]` | none | `login;group-node;password`: test accounts created in step 6, below a user group node of the dataset. The password needs at least 12 characters and 4 different ones, must not be the login and not a common password (also not with digits or punctuation appended) |
| `AllowFullAccessRoles` | `false` | Let step 5 write `*/*` policies of the package and role assignments to objects the package does not carry (accounts of the target); off, both are left out and the preflight refuses outside assignments |

## Limits and known gaps

- **No content jobs in this kernel.** Long runs work in time slices with a `run_id` instead
  (`WebSliceSeconds`, `ToolSliceSeconds`); for large sets use the CLI, which runs in one process.
- **mongo**: preserve mode and extra tables are refused on the `mongo` database type.
- **onPublish side effects of datatypes.** The import skips the workflow, search and cache part of
  publishing, but a datatype's own `onPublish` still runs (image aliases are generated, XML text
  registers its URLs). Datatypes of extensions may do more; `PostImportTruncate[]` empties what
  they leave behind.
- **Oracle** as a source or target is covered by code rules (generic SQL only, eZDB fetches,
  `correctSequenceValues()`), not by a live test.
- **`modified_subnode`** of ancestor nodes is not recomputed by the import; it carries what
  publishing set.
- **`[Dataset]` settings take effect only in `settings/override/expmcp.ini.append.php` or in the
  global settings of an extension**, not in a siteaccess-level `expmcp.ini.append.php`.
- **Kernel tables cannot be `[Table_<name>]` targets**, and an extra table must already exist in the
  target (extension SQL); step 7 refuses both with `table-refused`.
- **Binary and media files of a type the import does not take** (svg, html, xml, …) still get a
  placeholder of their own type in the package; the import rejects those values
  (`file-type-not-imported`). Only images are converted (to PNG).
- **Classes with a denied datatype** (`ezinisetting`, `ezpackage`, `ezsubtreesubscription`) do not
  travel unless an exported object needs them as an ancestor; the target keeps its own.
- **Kernel default records are matched, not replaced**: see
  [What a round trip shows](#what-a-round-trip-shows) (default nodes keep the target's object,
  matched classes never lose attributes, a differing attribute datatype stays the target's).
- **The `select` phase is not sliced.** It reads ids, remote ids and node rows only, but a huge
  selection still has to fit one request; use the CLI for those.
- **Kernel-made remote ids are copied** (32 hex digits): they carry no name, but they are the same
  ids as on the source. Any other remote id is pseudonymized, see [Remote ids](#remote-ids).

## Safety notes

- **Never import into a populated installation.** In preserve mode the kernel's
  `eZPersistentObject::storeObject()` UPDATEs a row whose key exists, so a taken id would silently
  overwrite a foreign record; on SQLite every insert is `INSERT OR REPLACE`, so a clash on any unique
  index deletes the other row. The preflight and the object factory refuse collisions, but the
  safe target is a fresh one with its own database, its own var directory and its own siteaccess.
- **Read the report before passing a package on**, above all `clear_text_attributes` and
  `leak_findings`. The anonymizer is default-deny and the leak scan is a second net, but a `Keep[]`,
  a `KeepTypes[]` entry, a project handler or a `copy` column whitelisted without `Replace[]` lets
  values through by design.
- **Grant `mcp/dataset_export` only to whoever may take data out**, keep `AllowExport` off where no
  export is planned and `exp_dataset_export` in `[Tools] Disabled[]` unless an AI client really
  needs it.
- Packages and run directories contain the report and the anonymized data; they are written with
  restrictive permissions, protected by deny files, and expire after `KeepPackagesHours`. While a
  run is in progress its directory also holds the selection (with source remote ids) and the run
  secret; both are removed when the run ends, whatever the result. A package moved with `--out` is
  outside that housekeeping.
