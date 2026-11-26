<?xml version="1.0" encoding="utf-8"?>
<!DOCTYPE TS>
<TS version="2.0" language="zh_CN">
<context>
    <name>design/admin/parts/setup/menu</name>
    <message>
        <source>MCP</source>
        <translation>MCP</translation>
    </message>
</context>
<context>
    <name>extension/mcp</name>
    <message>
        <source>Console</source>
        <translation>控制台</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>站点访问</translation>
    </message>
    <message>
        <source>Copied</source>
        <translation>已复制</translation>
    </message>
    <message>
        <source>MCP server</source>
        <translation>MCP 服务器</translation>
    </message>
    <message>
        <source>Log</source>
        <translation>日志</translation>
    </message>
    <message>
        <source>Copy</source>
        <translation>复制</translation>
    </message>
    <message>
        <source>Dashboard</source>
        <translation>仪表板</translation>
    </message>
    <message>
        <source>Tools</source>
        <translation>工具</translation>
    </message>
    <message>
        <source>Settings</source>
        <translation>设置</translation>
    </message>
    <message>
        <source>Self-test</source>
        <translation>自检</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess is not on the allowlist of expmcp.ini.</source>
        <translation>站点访问 %siteaccess 不在 expmcp.ini 的允许列表中。</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess uses another database than this administration; its console and self-test run in its own administration.</source>
        <translation>站点访问 %siteaccess 使用的数据库与此管理界面不同；其控制台和自检在其自己的管理界面中运行。</translation>
    </message>
    <message>
        <source>The server process could not be started.</source>
        <translation>无法启动服务器进程。</translation>
    </message>
    <message>
        <source>No PHP command line binary was found. Set [AdminSettings] PhpBinary in expmcp.ini.</source>
        <translation>未找到 PHP 命令行二进制文件。请在 expmcp.ini 中设置 [AdminSettings] PhpBinary。</translation>
    </message>
    <message>
        <source>The server script is missing.</source>
        <translation>缺少服务器脚本。</translation>
    </message>
    <message>
        <source>The server closed its input before the request was sent.</source>
        <translation>服务器在请求发送之前关闭了其输入。</translation>
    </message>
    <message>
        <source>No answer to %method within %seconds seconds.</source>
        <translation>%seconds 秒内未收到 %method 的响应。</translation>
    </message>
    <message>
        <source>The server ended before it answered %method.</source>
        <translation>服务器在响应 %method 之前已结束。</translation>
    </message>
    <message>
        <source>The server gave no usable answer to %method.</source>
        <translation>服务器未对 %method 给出可用的响应。</translation>
    </message>
    <message>
        <source>The form token extension (ezformtoken) is not active, so nothing is run.</source>
        <translation>表单令牌扩展（ezformtoken）未激活，因此不会运行任何内容。</translation>
    </message>
    <message>
        <source>Dataset export</source>
        <translation>数据集导出</translation>
    </message>
</context>
<context>
    <name>extension/mcp/console</name>
    <message>
        <source>Run a read-only tool exactly as an AI client would: the server is started for the chosen siteaccess, answers the handshake and one tools/call, and stops again. Write tools are not available here; the server is started without --allow-write.</source>
        <translation>像 AI 客户端一样精确地运行只读工具：为所选站点访问启动服务器，完成握手和一次 tools/call，然后再次停止。此处不提供写入工具；服务器在启动时不带 --allow-write。</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess.</source>
        <translation>允许列表为空，因此服务器拒绝所有站点访问。</translation>
    </message>
    <message>
        <source>Tool</source>
        <translation>工具</translation>
    </message>
    <message>
        <source>Arguments from</source>
        <translation>参数来源</translation>
    </message>
    <message>
        <source>The fields</source>
        <translation>字段</translation>
    </message>
    <message>
        <source>JSON</source>
        <translation>JSON</translation>
    </message>
    <message>
        <source>(not set)</source>
        <translation>（未设置）</translation>
    </message>
    <message>
        <source>Separate values with commas, or write a JSON list.</source>
        <translation>用逗号分隔各值，或写成 JSON 列表。</translation>
    </message>
    <message>
        <source>This tool takes no arguments.</source>
        <translation>此工具不需要参数。</translation>
    </message>
    <message>
        <source>Arguments as JSON (used when JSON is chosen above)</source>
        <translation>JSON 格式的参数（在上方选择 JSON 时使用）</translation>
    </message>
    <message>
        <source>Run %tool</source>
        <translation>运行 %tool</translation>
    </message>
    <message>
        <source>Stops after %seconds seconds.</source>
        <translation>%seconds 秒后停止。</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>结果</translation>
    </message>
    <message>
        <source>No answer</source>
        <translation>无响应</translation>
    </message>
    <message>
        <source>Tool error</source>
        <translation>工具错误</translation>
    </message>
    <message>
        <source>OK</source>
        <translation>确定</translation>
    </message>
    <message>
        <source>tools/call</source>
        <translation>tools/call</translation>
    </message>
    <message>
        <source>Start to stop</source>
        <translation>从启动到停止</translation>
    </message>
    <message>
        <source>Answer</source>
        <translation>回答</translation>
    </message>
    <message>
        <source>Tools registered</source>
        <translation>已注册的工具</translation>
    </message>
    <message>
        <source>Copy the result</source>
        <translation>复制结果</translation>
    </message>
    <message>
        <source>The answer is long; only its beginning is shown.</source>
        <translation>响应较长，仅显示开头部分。</translation>
    </message>
    <message>
        <source>Request and process</source>
        <translation>请求和进程</translation>
    </message>
    <message>
        <source>Server %name %version, protocol %protocol</source>
        <translation>服务器 %name %version，协议 %protocol</translation>
    </message>
    <message>
        <source>Command</source>
        <translation>命令</translation>
    </message>
    <message>
        <source>Standard error</source>
        <translation>标准错误</translation>
    </message>
    <message>
        <source>Not a number.</source>
        <translation>不是数字。</translation>
    </message>
    <message>
        <source>Not a JSON list.</source>
        <translation>不是 JSON 列表。</translation>
    </message>
    <message>
        <source>Not a JSON object.</source>
        <translation>不是 JSON 对象。</translation>
    </message>
    <message>
        <source>There is no tool %tool.</source>
        <translation>不存在工具 %tool。</translation>
    </message>
    <message>
        <source>%tool is a write tool. The console runs read-only tools only, and the server it starts has no write tools.</source>
        <translation>%tool 是写入工具。控制台只运行只读工具，其启动的服务器没有写入工具。</translation>
    </message>
    <message>
        <source>The arguments are not a JSON object.</source>
        <translation>这些参数不是 JSON 对象。</translation>
    </message>
    <message>
        <source>Some arguments are not valid.</source>
        <translation>部分参数无效。</translation>
    </message>
</context>
<context>
    <name>extension/mcp/dashboard</name>
    <message>
        <source>HTTP transport</source>
        <translation>HTTP 传输</translation>
    </message>
    <message>
        <source>On, with bearer token and Host/Origin check</source>
        <translation>已开启，使用 Bearer 令牌并检查 Host/Origin</translation>
    </message>
    <message>
        <source>On without a bearer token</source>
        <translation>已开启，不使用 Bearer 令牌</translation>
    </message>
    <message>
        <source>Off ([TransportSettings] AllowHttp=false)</source>
        <translation>已关闭（[TransportSettings] AllowHttp=false）</translation>
    </message>
    <message>
        <source>expmcp lets an AI client (any MCP client) inspect this installation through the Model Context Protocol: resolved settings, content, classes, templates, roles and logs. The client starts the server itself, on this machine, for one siteaccess.</source>
        <translation>expmcp 允许 AI 客户端（任何 MCP 客户端）通过模型上下文协议检查此安装：已解析的设置、内容、类、模板、角色和日志。客户端在本机为一个站点访问自行启动服务器。</translation>
    </message>
    <message>
        <source>Overview</source>
        <translation>概览</translation>
    </message>
    <message>
        <source>Missing</source>
        <translation>缺失</translation>
    </message>
    <message>
        <source>Read-only tools</source>
        <translation>只读工具</translation>
    </message>
    <message>
        <source>Write tools (gated)</source>
        <translation>写入工具（受控）</translation>
    </message>
    <message>
        <source>Allowed siteaccesses</source>
        <translation>允许的站点访问</translation>
    </message>
    <message>
        <source>%met of 3</source>
        <translation>%met / 3</translation>
    </message>
    <message>
        <source>Closed</source>
        <translation>已关闭</translation>
    </message>
    <message>
        <source>Write gate conditions met</source>
        <translation>已满足的写入条件</translation>
    </message>
    <message>
        <source>Write gate</source>
        <translation>写入锁定</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>已通过</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>失败</translation>
    </message>
    <message>
        <source>Last self-test</source>
        <translation>上次自检</translation>
    </message>
    <message>
        <source>Server software</source>
        <translation>服务器软件</translation>
    </message>
    <message>
        <source>Installed</source>
        <translation>已安装</translation>
    </message>
    <message>
        <source>Not installed</source>
        <translation>未安装</translation>
    </message>
    <message>
        <source>SDK</source>
        <translation>SDK</translation>
    </message>
    <message>
        <source>Autoloader</source>
        <translation>自动加载器</translation>
    </message>
    <message>
        <source>%count packages</source>
        <translation>%count 个软件包</translation>
    </message>
    <message>
        <source>None found. Run composer install in the installation root.</source>
        <translation>未找到。请在安装根目录中运行 composer install。</translation>
    </message>
    <message>
        <source>Server</source>
        <translation>服务器</translation>
    </message>
    <message>
        <source>Entry point</source>
        <translation>入口点</translation>
    </message>
    <message>
        <source>PHP binary</source>
        <translation>PHP 二进制文件</translation>
    </message>
    <message>
        <source>None found</source>
        <translation>未找到</translation>
    </message>
    <message>
        <source>Transport</source>
        <translation>传输方式</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>默认</translation>
    </message>
    <message>
        <source>the client starts the server and talks to it over stdin and stdout; no network port is opened.</source>
        <translation>客户端启动服务器，并通过 stdin 和 stdout 与其通信；不会打开任何网络端口。</translation>
    </message>
    <message>
        <source>streamable HTTP; keep it behind a reverse proxy that checks credentials.</source>
        <translation>可流式传输的 HTTP；请将其置于检查凭据的反向代理之后。</translation>
    </message>
    <message>
        <source>HTTP host</source>
        <translation>HTTP 主机</translation>
    </message>
    <message>
        <source>HTTP port</source>
        <translation>HTTP 端口</translation>
    </message>
    <message>
        <source>HTTP path</source>
        <translation>HTTP 路径</translation>
    </message>
    <message>
        <source>Responses</source>
        <translation>响应</translation>
    </message>
    <message>
        <source>Plain JSON</source>
        <translation>纯 JSON</translation>
    </message>
    <message>
        <source>with sessions</source>
        <translation>带会话</translation>
    </message>
    <message>
        <source>Siteaccesses</source>
        <translation>站点访问</translation>
    </message>
    <message>
        <source>The extension is active on %active of %total siteaccesses. The server only runs for a siteaccess on the allowlist ([Security] AllowedSiteAccesses), even for read-only tools.</source>
        <translation>该扩展在 %total 个站点访问中的 %active 个上处于激活状态。服务器只为允许列表（[Security] AllowedSiteAccesses）中的站点访问运行，只读工具也不例外。</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>站点访问</translation>
    </message>
    <message>
        <source>Extension</source>
        <translation>扩展</translation>
    </message>
    <message>
        <source>Allowlist</source>
        <translation>允许列表</translation>
    </message>
    <message>
        <source>this page</source>
        <translation>本页面</translation>
    </message>
    <message>
        <source>Active everywhere</source>
        <translation>在所有站点访问上激活</translation>
    </message>
    <message>
        <source>Access extension</source>
        <translation>访问扩展</translation>
    </message>
    <message>
        <source>Inactive</source>
        <translation>未激活</translation>
    </message>
    <message>
        <source>Allowed</source>
        <translation>已允许</translation>
    </message>
    <message>
        <source>Not allowed</source>
        <translation>不允许</translation>
    </message>
    <message>
        <source>Siteaccesses where the extension is inactive and that are not allowed are not listed.</source>
        <translation>扩展未激活且未被允许的站点访问不会列出。</translation>
    </message>
    <message>
        <source>Can be opened with --allow-write</source>
        <translation>可通过 --allow-write 开启</translation>
    </message>
    <message>
        <source>Write tools are registered only when all three conditions hold. Otherwise they do not exist for the client.</source>
        <translation>只有同时满足这三个条件，才会注册写入工具；否则客户端看不到写入工具。</translation>
    </message>
    <message>
        <source>[Security] AllowWrite=true in expmcp.ini</source>
        <translation>expmcp.ini 中的 [Security] AllowWrite=true</translation>
    </message>
    <message>
        <source>met</source>
        <translation>已满足</translation>
    </message>
    <message>
        <source>not met</source>
        <translation>未满足</translation>
    </message>
    <message>
        <source>The --allow-write flag on the command line</source>
        <translation>命令行上的 --allow-write 标志</translation>
    </message>
    <message>
        <source>given per process</source>
        <translation>按进程指定</translation>
    </message>
    <message>
        <source>This admin never passes it.</source>
        <translation>此管理界面从不传递该标志。</translation>
    </message>
    <message>
        <source>The stdio transport</source>
        <translation>stdio 传输</translation>
    </message>
    <message>
        <source>met, the default is stdio</source>
        <translation>已满足，默认为 stdio</translation>
    </message>
    <message>
        <source>default is %transport, which never carries writes</source>
        <translation>默认为 %transport，它从不携带写入操作</translation>
    </message>
    <message>
        <source>Write account</source>
        <translation>写入帐户</translation>
    </message>
    <message>
        <source>none</source>
        <translation>无</translation>
    </message>
    <message>
        <source>A server started from the command line with --allow-write registers the write tools and acts as the write account, within its roles and policies. Servers started by this admin (console, settings, self-test) never do.</source>
        <translation>从命令行使用 --allow-write 启动的服务器会注册写入工具，并以写入帐户的身份在其角色和策略范围内操作。由此管理界面启动的服务器（控制台、设置、自检）从不如此。</translation>
    </message>
    <message>
        <source>No log yet</source>
        <translation>尚无日志</translation>
    </message>
    <message>
        <source>%count AUDIT</source>
        <translation>%count 条 AUDIT</translation>
    </message>
    <message>
        <source>File</source>
        <translation>文件</translation>
    </message>
    <message>
        <source>A server started by the web server cannot write to it; it runs, but does not log.</source>
        <translation>由 Web 服务器启动的服务器无法写入该日志；它会运行，但不记录日志。</translation>
    </message>
    <message>
        <source>Not writable for the web server</source>
        <translation>Web 服务器不可写</translation>
    </message>
    <message>
        <source>Last write</source>
        <translation>上次写入</translation>
    </message>
    <message>
        <source>Entries</source>
        <translation>条目</translation>
    </message>
    <message>
        <source>%info info, %warning warnings, %error errors</source>
        <translation>%info 条信息，%warning 条警告，%error 条错误</translation>
    </message>
    <message>
        <source>Open the log</source>
        <translation>打开日志</translation>
    </message>
    <message>
        <source>When</source>
        <translation>时间</translation>
    </message>
    <message>
        <source>by the cronjob</source>
        <translation>由 cron 任务执行</translation>
    </message>
    <message>
        <source>from the command line</source>
        <translation>从命令行执行</translation>
    </message>
    <message>
        <source>from this admin</source>
        <translation>来自此管理界面</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>结果</translation>
    </message>
    <message>
        <source>%ok checks passed, %failed failed, in %seconds s</source>
        <translation>%ok 项检查通过，%failed 项失败，用时 %seconds 秒</translation>
    </message>
    <message>
        <source>No self-test has been run from this page yet.</source>
        <translation>尚未从此页面运行过自检。</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>运行自检</translation>
    </message>
    <message>
        <source>Connect an MCP client</source>
        <translation>连接 MCP 客户端</translation>
    </message>
    <message>
        <source>Let your MCP client start the server with one of these commands, on this server and as a user who can read the installation. The server starts read-only over stdio and reports runtime state of the chosen siteaccess.</source>
        <translation>请让 MCP 客户端在此服务器上、以可读取该安装的用户身份，使用下列命令之一启动服务器。服务器通过 stdio 以只读方式启动，并报告所选站点访问的运行时状态。</translation>
    </message>
    <message>
        <source>Each entry shows the command line and the same server as JSON client configuration. Where this configuration goes depends on the MCP client.</source>
        <translation>每个条目显示命令行，以及同一服务器的 JSON 客户端配置。此配置的存放位置取决于 MCP 客户端。</translation>
    </message>
    <message>
        <source>For write access, register a second server with --allow-write appended to the command. It acts as the write account %account, and every completed write is logged as an AUDIT line.</source>
        <translation>如需写入权限，请再注册一个服务器，并在命令末尾追加 --allow-write。它以写入帐户 %account 的身份运行，每次完成的写入都会记录为一行 AUDIT。</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess. Add one to [Security] AllowedSiteAccesses in settings/override/expmcp.ini.append.php.</source>
        <translation>允许列表为空，因此服务器会拒绝所有站点访问。请在 settings/override/expmcp.ini.append.php 的 [Security] AllowedSiteAccesses 中添加一个。</translation>
    </message>
    <message>
        <source>These settings still come from ezmcp.ini, the settings file of the extension before it was renamed to expmcp. Rename the files to expmcp.ini.append.php; until then they are read while [Compatibility] LegacySettings is enabled.</source>
        <translation>这些设置仍来自 ezmcp.ini，即该扩展更名为 expmcp 之前的设置文件。请将文件重命名为 expmcp.ini.append.php；在此之前，只要 [Compatibility] LegacySettings 处于启用状态，就仍会读取它们。</translation>
    </message>
    <message>
        <source>What to ask</source>
        <translation>可以提问的内容</translation>
    </message>
    <message>
        <source>Which file sets SiteDesign for the admin siteaccess, and what does it resolve to?</source>
        <translation>管理站点访问的 SiteDesign 由哪个文件设置，解析结果是什么？</translation>
    </message>
    <message>
        <source>Which template renders the full view of a folder, and which override wins?</source>
        <translation>哪个模板用于渲染文件夹的完整视图，哪个覆盖模板优先？</translation>
    </message>
    <message>
        <source>Describe the attributes of the article class.</source>
        <translation>描述 article 类的属性。</translation>
    </message>
    <message>
        <source>What is below node 2, two levels deep?</source>
        <translation>节点 2 之下、深度为两级的内容有哪些？</translation>
    </message>
    <message>
        <source>Why may the Editors group not create a folder under the media library?</source>
        <translation>为什么 Editors 组不能在媒体库下创建文件夹？</translation>
    </message>
    <message>
        <source>Show the last errors in var/log/error.log.</source>
        <translation>显示 var/log/error.log 中最近的错误。</translation>
    </message>
    <message>
        <source>Try a tool in the console</source>
        <translation>在控制台中试用工具</translation>
    </message>
    <message>
        <source>All tools</source>
        <translation>所有工具</translation>
    </message>
    <message>
        <source>Generated service tools</source>
        <translation>生成的服务工具</translation>
    </message>
    <message>
        <source>Generated service tools (off)</source>
        <translation>生成的服务工具（已关闭）</translation>
    </message>
    <message>
        <source>Profile %profile (%source). Read identity of the services: %user. Personal data redacted: %redact. Role write: %role.</source>
        <translation>配置集 %profile（%source）。服务的读取身份：%user。个人数据已遮盖：%redact。写入角色：%role。</translation>
    </message>
    <message>
        <source>Profiles and tools</source>
        <translation>配置集和工具</translation>
    </message>
    <message>
        <source>Tool profile, %count tools</source>
        <translation>工具配置集，%count 个工具</translation>
    </message>
    <message>
        <source>allowed</source>
        <translation>允许</translation>
    </message>
    <message>
        <source>no</source>
        <translation>否</translation>
    </message>
    <message>
        <source>refused</source>
        <translation>已拒绝</translation>
    </message>
    <message>
        <source>yes</source>
        <translation>是</translation>
    </message>
</context>
<context>
    <name>extension/mcp/dataset</name>
    <message>
        <source>Exports an anonymized dataset of this installation as a ZIP package: the content a rule file selects, with every attribute value replaced unless the rule file keeps it, plus classes, sections, states, languages and roles. The export only reads; it writes the package below the var directory. Start with a dry run: it selects and counts, and writes nothing.</source>
        <translation>将此安装的匿名化数据集导出为 ZIP 软件包：包含规则文件所选的内容（除非规则文件保留，否则每个属性值都会被替换），以及类、分区、状态、语言和角色。导出只读取数据；软件包会写入 var 目录之下。请先试运行：它只进行选择和计数，不写入任何内容。</translation>
    </message>
    <message>
        <source>The dataset export is off: [Dataset] AllowExport is not true in expmcp.ini.</source>
        <translation>数据集导出已关闭：expmcp.ini 中的 [Dataset] AllowExport 不是 true。</translation>
    </message>
    <message>
        <source>New export</source>
        <translation>新建导出</translation>
    </message>
    <message>
        <source>A package with leak findings is never built from here. Dismiss a false positive in the rule file ([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[]); only an operator on the command line can override the scan.</source>
        <translation>含有泄露检查结果的软件包不会在此处生成。请在规则文件（[Anonymize] LeakAllow[]、LeakAllowLocation[]、LeakAllowEmailDomain[]）中排除误报；只有操作员可以在命令行上忽略该扫描。</translation>
    </message>
    <message>
        <source>Rule file</source>
        <translation>规则文件</translation>
    </message>
    <message>
        <source>missing</source>
        <translation>缺失</translation>
    </message>
    <message>
        <source>Dry run</source>
        <translation>试运行</translation>
    </message>
    <message>
        <source>Export</source>
        <translation>导出</translation>
    </message>
    <message>
        <source>Each request works for up to %seconds seconds; a longer run is continued with the Continue button. Packages are written to %dir and deleted after %hours hours.</source>
        <translation>每个请求最多运行 %seconds 秒；运行时间更长的任务可通过“继续”按钮接着运行。软件包写入 %dir，并在 %hours 小时后删除。</translation>
    </message>
    <message>
        <source>No rule file is configured. List the rule files the export may use in [Dataset] RuleFiles[] of expmcp.ini.</source>
        <translation>未配置规则文件。请在 expmcp.ini 的 [Dataset] RuleFiles[] 中列出导出可使用的规则文件。</translation>
    </message>
    <message>
        <source>Run %run</source>
        <translation>运行 %run</translation>
    </message>
    <message>
        <source>In progress</source>
        <translation>进行中</translation>
    </message>
    <message>
        <source>Package built</source>
        <translation>软件包已生成</translation>
    </message>
    <message>
        <source>Aborted</source>
        <translation>已中止</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>失败</translation>
    </message>
    <message>
        <source>Mode</source>
        <translation>模式</translation>
    </message>
    <message>
        <source>leak findings allowed</source>
        <translation>已允许泄露检查结果</translation>
    </message>
    <message>
        <source>Started from</source>
        <translation>启动自</translation>
    </message>
    <message>
        <source>Phase</source>
        <translation>阶段</translation>
    </message>
    <message>
        <source>Last change</source>
        <translation>最后更改</translation>
    </message>
    <message>
        <source>%done of %total objects written, %percent% in all.</source>
        <translation>已写入 %done 个对象，共 %total 个，总进度 %percent%。</translation>
    </message>
    <message>
        <source>Continue</source>
        <translation>继续</translation>
    </message>
    <message>
        <source>Estimated size</source>
        <translation>预计大小</translation>
    </message>
    <message>
        <source>Attributes in clear text</source>
        <translation>明文属性</translation>
    </message>
    <message>
        <source>Leak findings</source>
        <translation>泄露检查结果</translation>
    </message>
    <message>
        <source>Cut relations</source>
        <translation>已切断的关系</translation>
    </message>
    <message>
        <source>Rejected values</source>
        <translation>被拒绝的值</translation>
    </message>
    <message>
        <source>Download %file</source>
        <translation>下载 %file</translation>
    </message>
    <message>
        <source>The package %file is no longer in the package directory.</source>
        <translation>软件包 %file 已不在软件包目录中。</translation>
    </message>
    <message>
        <source>Counts</source>
        <translation>计数</translation>
    </message>
    <message>
        <source>Count</source>
        <translation>计数</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>值</translation>
    </message>
    <message>
        <source>Attributes exported in clear text</source>
        <translation>以明文导出的属性</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>类</translation>
    </message>
    <message>
        <source>Attribute</source>
        <translation>属性</translation>
    </message>
    <message>
        <source>Objects</source>
        <translation>对象</translation>
    </message>
    <message>
        <source>Reason</source>
        <translation>原因</translation>
    </message>
    <message>
        <source>Showing %shown of %total.</source>
        <translation>正在显示 %total 项中的 %shown 项。</translation>
    </message>
    <message>
        <source>None: every attribute value was replaced.</source>
        <translation>无：所有属性值均已替换。</translation>
    </message>
    <message>
        <source>Location</source>
        <translation>出处</translation>
    </message>
    <message>
        <source>Kind</source>
        <translation>类型</translation>
    </message>
    <message>
        <source>Masked</source>
        <translation>已遮盖</translation>
    </message>
    <message>
        <source>No leak findings.</source>
        <translation>没有泄露检查结果。</translation>
    </message>
    <message>
        <source>From object</source>
        <translation>源对象</translation>
    </message>
    <message>
        <source>To object</source>
        <translation>目标对象</translation>
    </message>
    <message>
        <source>Object</source>
        <translation>对象</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>警告</translation>
    </message>
    <message>
        <source>Recent runs</source>
        <translation>最近运行</translation>
    </message>
    <message>
        <source>Run</source>
        <translation>运行</translation>
    </message>
    <message>
        <source>Status</source>
        <translation>状态</translation>
    </message>
    <message>
        <source>Package</source>
        <translation>软件包</translation>
    </message>
    <message>
        <source>Download</source>
        <translation>下载</translation>
    </message>
    <message>
        <source>No export has been run yet.</source>
        <translation>尚未运行过导出。</translation>
    </message>
    <message>
        <source>A run id is 16 hexadecimal digits.</source>
        <translation>运行 ID 为 16 位十六进制数字。</translation>
    </message>
    <message>
        <source>Choose a rule file from [Dataset] RuleFiles[].</source>
        <translation>请从 [Dataset] RuleFiles[] 中选择一个规则文件。</translation>
    </message>
    <message>
        <source>The export did not start.</source>
        <translation>导出未能启动。</translation>
    </message>
    <message>
        <source>There is no export run %run.</source>
        <translation>不存在导出运行 %run。</translation>
    </message>
</context>
<context>
    <name>extension/mcp/log</name>
    <message>
        <source>What the MCP server wrote to its log, newest first. Every completed write is an AUDIT line; they are highlighted.</source>
        <translation>MCP 服务器写入其日志的内容，最新的在前。每次完成的写入都是一行 AUDIT，并以高亮显示。</translation>
    </message>
    <message>
        <source>Info</source>
        <translation>信息</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>警告</translation>
    </message>
    <message>
        <source>Errors</source>
        <translation>错误</translation>
    </message>
    <message>
        <source>AUDIT lines</source>
        <translation>AUDIT 行</translation>
    </message>
    <message>
        <source>The server has not written a log yet. It does so on its first start.</source>
        <translation>服务器尚未写入日志。首次启动时会写入。</translation>
    </message>
    <message>
        <source>The log exists but cannot be read by the web server.</source>
        <translation>日志存在，但 Web 服务器无法读取。</translation>
    </message>
    <message>
        <source>The web server cannot write to the log, so servers started from the console, the settings page or the self-test run without logging. A server started from the command line logs as usual.</source>
        <translation>Web 服务器无法写入日志，因此从控制台、设置页面或自检启动的服务器会在不记录日志的情况下运行。从命令行启动的服务器照常记录日志。</translation>
    </message>
    <message>
        <source>The log is large; only its end is read ([AdminSettings] LogReadBytes in expmcp.ini).</source>
        <translation>日志较大，仅读取其末尾部分（expmcp.ini 中的 [AdminSettings] LogReadBytes）。</translation>
    </message>
    <message>
        <source>Lowest level</source>
        <translation>最低级别</translation>
    </message>
    <message>
        <source>Search</source>
        <translation>搜索</translation>
    </message>
    <message>
        <source>AUDIT</source>
        <translation>AUDIT</translation>
    </message>
    <message>
        <source>Only AUDIT lines</source>
        <translation>仅 AUDIT 行</translation>
    </message>
    <message>
        <source>Show</source>
        <translation>显示</translation>
    </message>
    <message>
        <source>Entries %first to %last of %total, newest first</source>
        <translation>第 %first 至 %last 条，共 %total 条，最新的在前</translation>
    </message>
    <message>
        <source>No entry matches.</source>
        <translation>没有匹配的条目。</translation>
    </message>
    <message>
        <source>Newer</source>
        <translation>较新</translation>
    </message>
    <message>
        <source>Older</source>
        <translation>较旧</translation>
    </message>
</context>
<context>
    <name>extension/mcp/selftest</name>
    <message>
        <source>Runs the protocol probe of the extension (tests/probe_stdio.php) against the live kernel: it starts the server read-only and checks it against the tool contract tests/acceptance-cases.json: the handshake, the registered tools, every case of the contract and that the write gate is closed. Tools the contract excludes from positive cases are listed as skipped, with the reason. It takes a few seconds and runs at low priority.</source>
        <translation>针对运行中的内核运行此扩展的协议探测（tests/probe_stdio.php）：它以只读方式启动服务器，并依据工具契约 tests/acceptance-cases.json 进行检查，包括握手、已注册的工具、契约中的每个用例，以及写入关卡是否关闭。契约中不参与正向用例的工具会连同原因列为已跳过。运行需要几秒钟，并以低优先级进行。</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>运行自检</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to test.</source>
        <translation>允许列表为空，因此没有可测试的站点访问。</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>结果</translation>
    </message>
    <message>
        <source>Last result</source>
        <translation>上次结果</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>已通过</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>失败</translation>
    </message>
    <message>
        <source>Timed out</source>
        <translation>已超时</translation>
    </message>
    <message>
        <source>Checks passed</source>
        <translation>检查通过</translation>
    </message>
    <message>
        <source>Checks failed</source>
        <translation>检查失败</translation>
    </message>
    <message>
        <source>Checks skipped</source>
        <translation>检查已跳过</translation>
    </message>
    <message>
        <source>Duration</source>
        <translation>时长</translation>
    </message>
    <message>
        <source>Exit code: %code</source>
        <translation>退出代码：%code</translation>
    </message>
    <message>
        <source>The probe or the PHP command line binary is missing.</source>
        <translation>缺少探测程序或 PHP 命令行可执行文件。</translation>
    </message>
</context>
<context>
    <name>extension/mcp/settings</name>
    <message>
        <source>expmcp.ini as the server itself resolves it on each allowed siteaccess, with the file every value comes from. The values are read by the server tool exp_ini_resolve, started for that siteaccess.</source>
        <translation>服务器在每个允许的站点访问上自行解析得到的 expmcp.ini，以及每个值所来自的文件。这些值由为该站点访问启动的服务器工具 exp_ini_resolve 读取。</translation>
    </message>
    <message>
        <source>Resolve again</source>
        <translation>重新解析</translation>
    </message>
    <message>
        <source>The values below come from expmcp.ini only. On this siteaccess these settings are still taken from an old ezmcp.ini and apply as well:</source>
        <translation>以下值仅来自 expmcp.ini。在此站点访问上，仍会读取旧的 ezmcp.ini 中的这些设置，并同样生效：</translation>
    </message>
    <message>
        <source>Resolving starts the server for each siteaccess and needs the policy mcp/console. Shown is what was resolved last.</source>
        <translation>解析时会为每个站点访问启动服务器，并需要策略 mcp/console。显示的是上次解析的结果。</translation>
    </message>
    <message>
        <source>Not resolved yet</source>
        <translation>尚未解析</translation>
    </message>
    <message>
        <source>outdated</source>
        <translation>已过期</translation>
    </message>
    <message>
        <source>A result is kept for %seconds seconds, or until an INI file changes.</source>
        <translation>结果保留 %seconds 秒，或直到 INI 文件发生更改。</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to resolve the settings for.</source>
        <translation>允许列表为空，因此没有可解析设置的站点访问。</translation>
    </message>
    <message>
        <source>Siteaccess %siteaccess</source>
        <translation>站点访问 %siteaccess</translation>
    </message>
    <message>
        <source>Resolved</source>
        <translation>已解析</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>失败</translation>
    </message>
    <message>
        <source>kept from %time</source>
        <translation>保留自 %time</translation>
    </message>
    <message>
        <source>just now, %ms ms</source>
        <translation>刚刚，%ms 毫秒</translation>
    </message>
    <message>
        <source>Setting</source>
        <translation>设置</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>值</translation>
    </message>
    <message>
        <source>Defined in</source>
        <translation>定义于</translation>
    </message>
    <message>
        <source>empty list</source>
        <translation>空列表</translation>
    </message>
    <message>
        <source>empty</source>
        <translation>空</translation>
    </message>
</context>
<context>
    <name>extension/mcp/tools</name>
    <message>
        <source>Read-only</source>
        <translation>只读</translation>
    </message>
    <message>
        <source>required</source>
        <translation>必填</translation>
    </message>
    <message>
        <source>Every tool the server registers, with the description and the input schema the AI client receives. The list is read from the server and its tool classes, so it always matches the installed version.</source>
        <translation>服务器注册的每个工具，以及 AI 客户端收到的描述和输入架构。该列表读取自服务器及其工具类，因此始终与已安装的版本一致。</translation>
    </message>
    <message>
        <source>Registered on %siteaccess, %time</source>
        <translation>已在 %siteaccess 上注册，%time</translation>
    </message>
    <message>
        <source>Which tools a running server really registers is shown here after the console, the settings page or the self-test has started it once.</source>
        <translation>在控制台、设置页面或自检启动过一次运行中的服务器之后，此处会显示它实际注册了哪些工具。</translation>
    </message>
    <message>
        <source>Write, gated</source>
        <translation>写入，受关卡控制</translation>
    </message>
    <message>
        <source>registered on %siteaccess</source>
        <translation>已在 %siteaccess 上注册</translation>
    </message>
    <message>
        <source>absent on %siteaccess (gate closed)</source>
        <translation>在 %siteaccess 上不存在（关卡已关闭）</translation>
    </message>
    <message>
        <source>missing on %siteaccess</source>
        <translation>在 %siteaccess 上缺失</translation>
    </message>
    <message>
        <source>Run in the console</source>
        <translation>在控制台中运行</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>类</translation>
    </message>
    <message>
        <source>Argument</source>
        <translation>参数</translation>
    </message>
    <message>
        <source>Type</source>
        <translation>类型</translation>
    </message>
    <message>
        <source>Description</source>
        <translation>描述</translation>
    </message>
    <message>
        <source>One of</source>
        <translation>可选值</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>默认</translation>
    </message>
    <message>
        <source>No arguments.</source>
        <translation>无参数。</translation>
    </message>
    <message>
        <source>Input schema as JSON</source>
        <translation>JSON 格式的输入架构</translation>
    </message>
    <message>
        <source>%count tools, %active registered by %profile</source>
        <translation>%count 个工具，其中 %active 个由 %profile 注册</translation>
    </message>
    <message>
        <source>A server registers one profile: [Tools] Profile in expmcp.ini, or the --profile option of the server. [Tools] Enabled[] adds tools to it, Disabled[] removes them. Write tools also need the write gate, the generated tools [Services] Enabled.</source>
        <translation>服务器注册一个配置集：expmcp.ini 中的 [Tools] Profile，或服务器的 --profile 选项。[Tools] Enabled[] 向其中添加工具，Disabled[] 则移除工具。写入工具还需要写入关卡，即生成的工具 [Services] Enabled。</translation>
    </message>
    <message>
        <source>Disabled[]</source>
        <translation>Disabled[]</translation>
    </message>
    <message>
        <source>Enabled[]</source>
        <translation>Enabled[]</translation>
    </message>
    <message>
        <source>Generated service tools</source>
        <translation>生成的服务工具</translation>
    </message>
    <message>
        <source>Generated service tools, read</source>
        <translation>生成的服务工具，读取</translation>
    </message>
    <message>
        <source>Generated service tools, write</source>
        <translation>生成的服务工具，写入</translation>
    </message>
    <message>
        <source>Native read-only tools</source>
        <translation>原生只读工具</translation>
    </message>
    <message>
        <source>Native tools</source>
        <translation>原生工具</translation>
    </message>
    <message>
        <source>Native write tools, behind the write gate</source>
        <translation>原生写入工具，受写入关卡控制</translation>
    </message>
    <message>
        <source>One tool per expservices service, exp_svc_&lt;domain&gt;_&lt;method&gt;. Read services run as [Services] ServiceUserLogin; write services only behind the write gate and when listed in [Services] AllowedWriteServices[].</source>
        <translation>每个 expservices 服务对应一个工具，名称为 exp_svc_&lt;domain&gt;_&lt;method&gt;。读取服务以 [Services] ServiceUserLogin 的身份运行；写入服务仅在写入关卡之后运行，并且必须列在 [Services] AllowedWriteServices[] 中。</translation>
    </message>
    <message>
        <source>Profile</source>
        <translation>个人资料</translation>
    </message>
    <message>
        <source>Profiles</source>
        <translation>配置集</translation>
    </message>
    <message>
        <source>Read</source>
        <translation>读取</translation>
    </message>
    <message>
        <source>Registered by the profile %profile</source>
        <translation>由配置集 %profile 注册</translation>
    </message>
    <message>
        <source>The extension expservices is not active, so there are no generated tools.</source>
        <translation>扩展 expservices 未激活，因此没有生成的工具。</translation>
    </message>
    <message>
        <source>Write</source>
        <translation>写入</translation>
    </message>
    <message>
        <source>[Services] Enabled is not true: no generated tool is registered.</source>
        <translation>[Services] Enabled 不是 true：不会注册生成的工具。</translation>
    </message>
    <message>
        <source>configured</source>
        <translation>已配置</translation>
    </message>
    <message>
        <source>in profile %profile</source>
        <translation>在配置集 %profile 中</translation>
    </message>
    <message>
        <source>not registered: %reason</source>
        <translation>未注册：%reason</translation>
    </message>
    <message>
        <source>registered</source>
        <translation>已注册</translation>
    </message>
    <message>
        <source>shown</source>
        <translation>已显示</translation>
    </message>
</context>
</TS>
