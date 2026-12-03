<?xml version="1.0" encoding="utf-8"?>
<!DOCTYPE TS>
<TS version="2.0" language="zh_TW">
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
        <translation>主控台</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>網站存取</translation>
    </message>
    <message>
        <source>Copied</source>
        <translation>已複製</translation>
    </message>
    <message>
        <source>MCP server</source>
        <translation>MCP 伺服器</translation>
    </message>
    <message>
        <source>Log</source>
        <translation>日誌</translation>
    </message>
    <message>
        <source>Copy</source>
        <translation>複製</translation>
    </message>
    <message>
        <source>Dashboard</source>
        <translation>儀表板</translation>
    </message>
    <message>
        <source>Tools</source>
        <translation>工具</translation>
    </message>
    <message>
        <source>Settings</source>
        <translation>設定</translation>
    </message>
    <message>
        <source>Self-test</source>
        <translation>自我測試</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess is not on the allowlist of expmcp.ini.</source>
        <translation>網站存取 %siteaccess 不在 expmcp.ini 的允許清單中。</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess uses another database than this administration; its console and self-test run in its own administration.</source>
        <translation>網站存取 %siteaccess 使用的資料庫與此管理介面不同；其主控台和自我測試須在其自己的管理介面中執行。</translation>
    </message>
    <message>
        <source>The server process could not be started.</source>
        <translation>無法啟動伺服器處理程序。</translation>
    </message>
    <message>
        <source>No PHP command line binary was found. Set [AdminSettings] PhpBinary in expmcp.ini.</source>
        <translation>找不到 PHP 命令列執行檔。請在 expmcp.ini 中設定 [AdminSettings] PhpBinary。</translation>
    </message>
    <message>
        <source>The server script is missing.</source>
        <translation>缺少伺服器指令碼。</translation>
    </message>
    <message>
        <source>The server closed its input before the request was sent.</source>
        <translation>伺服器在要求送出之前就關閉了其輸入。</translation>
    </message>
    <message>
        <source>No answer to %method within %seconds seconds.</source>
        <translation>在 %seconds 秒內沒有收到對 %method 的回應。</translation>
    </message>
    <message>
        <source>The server ended before it answered %method.</source>
        <translation>伺服器在回應 %method 之前就結束了。</translation>
    </message>
    <message>
        <source>The server gave no usable answer to %method.</source>
        <translation>伺服器未對 %method 給出可用的回應。</translation>
    </message>
    <message>
        <source>The form token extension (ezformtoken) is not active, so nothing is run.</source>
        <translation>表單權杖擴充功能 (ezformtoken) 未啟用，因此不會執行任何動作。</translation>
    </message>
    <message>
        <source>Dataset export</source>
        <translation>資料集匯出</translation>
    </message>
</context>
<context>
    <name>extension/mcp/console</name>
    <message>
        <source>Run a read-only tool exactly as an AI client would: the server is started for the chosen siteaccess, answers the handshake and one tools/call, and stops again. Write tools are not available here; the server is started without --allow-write.</source>
        <translation>完全比照 AI 用戶端的方式執行唯讀工具：伺服器會針對所選的網站存取啟動，回應交握和一次 tools/call，然後再次停止。此處無法使用寫入工具；伺服器在啟動時不帶 --allow-write。</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess.</source>
        <translation>允許清單是空的，因此伺服器會拒絕所有網站存取。</translation>
    </message>
    <message>
        <source>Tool</source>
        <translation>工具</translation>
    </message>
    <message>
        <source>Arguments from</source>
        <translation>引數來源</translation>
    </message>
    <message>
        <source>The fields</source>
        <translation>欄位</translation>
    </message>
    <message>
        <source>JSON</source>
        <translation>JSON</translation>
    </message>
    <message>
        <source>(not set)</source>
        <translation>（未設定）</translation>
    </message>
    <message>
        <source>Separate values with commas, or write a JSON list.</source>
        <translation>以逗號分隔多個值，或寫成 JSON 清單。</translation>
    </message>
    <message>
        <source>This tool takes no arguments.</source>
        <translation>此工具不接受任何引數。</translation>
    </message>
    <message>
        <source>Arguments as JSON (used when JSON is chosen above)</source>
        <translation>以 JSON 表示的引數（上方選擇 JSON 時使用）</translation>
    </message>
    <message>
        <source>Run %tool</source>
        <translation>執行 %tool</translation>
    </message>
    <message>
        <source>Stops after %seconds seconds.</source>
        <translation>將在 %seconds 秒後停止。</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>結果</translation>
    </message>
    <message>
        <source>No answer</source>
        <translation>沒有回應</translation>
    </message>
    <message>
        <source>Tool error</source>
        <translation>工具錯誤</translation>
    </message>
    <message>
        <source>OK</source>
        <translation>確定</translation>
    </message>
    <message>
        <source>tools/call</source>
        <translation>tools/call</translation>
    </message>
    <message>
        <source>Start to stop</source>
        <translation>從啟動到停止</translation>
    </message>
    <message>
        <source>Answer</source>
        <translation>回答</translation>
    </message>
    <message>
        <source>Tools registered</source>
        <translation>已註冊的工具</translation>
    </message>
    <message>
        <source>Copy the result</source>
        <translation>複製結果</translation>
    </message>
    <message>
        <source>The answer is long; only its beginning is shown.</source>
        <translation>回應內容過長，僅顯示開頭部分。</translation>
    </message>
    <message>
        <source>Request and process</source>
        <translation>要求與處理程序</translation>
    </message>
    <message>
        <source>Server %name %version, protocol %protocol</source>
        <translation>伺服器 %name %version，通訊協定 %protocol</translation>
    </message>
    <message>
        <source>Command</source>
        <translation>指令</translation>
    </message>
    <message>
        <source>Standard error</source>
        <translation>標準錯誤</translation>
    </message>
    <message>
        <source>Not a number.</source>
        <translation>不是數字。</translation>
    </message>
    <message>
        <source>Not a JSON list.</source>
        <translation>不是 JSON 清單。</translation>
    </message>
    <message>
        <source>Not a JSON object.</source>
        <translation>不是 JSON 物件。</translation>
    </message>
    <message>
        <source>There is no tool %tool.</source>
        <translation>沒有名為 %tool 的工具。</translation>
    </message>
    <message>
        <source>%tool is a write tool. The console runs read-only tools only, and the server it starts has no write tools.</source>
        <translation>%tool 是寫入工具。主控台只執行唯讀工具，其啟動的伺服器沒有寫入工具。</translation>
    </message>
    <message>
        <source>The arguments are not a JSON object.</source>
        <translation>引數不是 JSON 物件。</translation>
    </message>
    <message>
        <source>Some arguments are not valid.</source>
        <translation>部分引數無效。</translation>
    </message>
</context>
<context>
    <name>extension/mcp/dashboard</name>
    <message>
        <source>HTTP transport</source>
        <translation>HTTP 傳輸方式</translation>
    </message>
    <message>
        <source>On, with bearer token and Host/Origin check</source>
        <translation>開啟，附 Bearer 權杖及 Host/Origin 檢查</translation>
    </message>
    <message>
        <source>On without a bearer token</source>
        <translation>開啟，不含 Bearer 權杖</translation>
    </message>
    <message>
        <source>Off ([TransportSettings] AllowHttp=false)</source>
        <translation>關閉 ([TransportSettings] AllowHttp=false)</translation>
    </message>
    <message>
        <source>expmcp lets an AI client (any MCP client) inspect this installation through the Model Context Protocol: resolved settings, content, classes, templates, roles and logs. The client starts the server itself, on this machine, for one siteaccess.</source>
        <translation>expmcp 可讓 AI 用戶端（任何 MCP 用戶端）透過 Model Context Protocol 檢查此安裝：已解析的設定、內容、類別、範本、角色和日誌。用戶端會在這台電腦上，針對一個網站存取自行啟動伺服器。</translation>
    </message>
    <message>
        <source>Overview</source>
        <translation>概覽</translation>
    </message>
    <message>
        <source>Missing</source>
        <translation>缺少</translation>
    </message>
    <message>
        <source>Read-only tools</source>
        <translation>唯讀工具</translation>
    </message>
    <message>
        <source>Write tools (gated)</source>
        <translation>寫入工具（受限制）</translation>
    </message>
    <message>
        <source>Allowed siteaccesses</source>
        <translation>允許的網站存取</translation>
    </message>
    <message>
        <source>%met of 3</source>
        <translation>%met / 3</translation>
    </message>
    <message>
        <source>Closed</source>
        <translation>已關閉</translation>
    </message>
    <message>
        <source>Write gate conditions met</source>
        <translation>已符合的寫入閘門條件</translation>
    </message>
    <message>
        <source>Write gate</source>
        <translation>寫入閘門</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>已通過</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>失敗</translation>
    </message>
    <message>
        <source>Last self-test</source>
        <translation>上次自我測試</translation>
    </message>
    <message>
        <source>Server software</source>
        <translation>伺服器軟體</translation>
    </message>
    <message>
        <source>Installed</source>
        <translation>已安裝</translation>
    </message>
    <message>
        <source>Not installed</source>
        <translation>未安裝</translation>
    </message>
    <message>
        <source>SDK</source>
        <translation>SDK</translation>
    </message>
    <message>
        <source>Autoloader</source>
        <translation>自動載入器</translation>
    </message>
    <message>
        <source>%count packages</source>
        <translation>%count 個套件</translation>
    </message>
    <message>
        <source>None found. Run composer install in the installation root.</source>
        <translation>找不到。請在安裝的根目錄中執行 composer install。</translation>
    </message>
    <message>
        <source>Server</source>
        <translation>伺服器</translation>
    </message>
    <message>
        <source>Entry point</source>
        <translation>進入點</translation>
    </message>
    <message>
        <source>PHP binary</source>
        <translation>PHP 執行檔</translation>
    </message>
    <message>
        <source>None found</source>
        <translation>找不到</translation>
    </message>
    <message>
        <source>Transport</source>
        <translation>傳輸方式</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>預設</translation>
    </message>
    <message>
        <source>the client starts the server and talks to it over stdin and stdout; no network port is opened.</source>
        <translation>用戶端會啟動伺服器，並透過 stdin 和 stdout 與其通訊；不會開啟任何網路連接埠。</translation>
    </message>
    <message>
        <source>streamable HTTP; keep it behind a reverse proxy that checks credentials.</source>
        <translation>可串流 HTTP；請置於會檢查憑證的反向代理伺服器之後。</translation>
    </message>
    <message>
        <source>HTTP host</source>
        <translation>HTTP 主機</translation>
    </message>
    <message>
        <source>HTTP port</source>
        <translation>HTTP 連接埠</translation>
    </message>
    <message>
        <source>HTTP path</source>
        <translation>HTTP 路徑</translation>
    </message>
    <message>
        <source>Responses</source>
        <translation>回應</translation>
    </message>
    <message>
        <source>Plain JSON</source>
        <translation>純 JSON</translation>
    </message>
    <message>
        <source>with sessions</source>
        <translation>含工作階段</translation>
    </message>
    <message>
        <source>Siteaccesses</source>
        <translation>網站存取</translation>
    </message>
    <message>
        <source>The extension is active on %active of %total siteaccesses. The server only runs for a siteaccess on the allowlist ([Security] AllowedSiteAccesses), even for read-only tools.</source>
        <translation>此擴充功能在 %total 個網站存取中的 %active 個上啟用。即使是唯讀工具，伺服器也只會針對允許清單 ([Security] AllowedSiteAccesses) 中的網站存取執行。</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>網站存取</translation>
    </message>
    <message>
        <source>Extension</source>
        <translation>擴充功能</translation>
    </message>
    <message>
        <source>Allowlist</source>
        <translation>允許清單</translation>
    </message>
    <message>
        <source>this page</source>
        <translation>此頁面</translation>
    </message>
    <message>
        <source>Active everywhere</source>
        <translation>全部啟用</translation>
    </message>
    <message>
        <source>Access extension</source>
        <translation>存取擴充功能</translation>
    </message>
    <message>
        <source>Inactive</source>
        <translation>未啟用</translation>
    </message>
    <message>
        <source>Allowed</source>
        <translation>已允許</translation>
    </message>
    <message>
        <source>Not allowed</source>
        <translation>不允許</translation>
    </message>
    <message>
        <source>Siteaccesses where the extension is inactive and that are not allowed are not listed.</source>
        <translation>擴充功能未啟用且未獲允許的網站存取不會列出。</translation>
    </message>
    <message>
        <source>Can be opened with --allow-write</source>
        <translation>可使用 --allow-write 開啟</translation>
    </message>
    <message>
        <source>Write tools are registered only when all three conditions hold. Otherwise they do not exist for the client.</source>
        <translation>只有在三個條件全部成立時，才會註冊寫入工具。否則用戶端看不到這些工具。</translation>
    </message>
    <message>
        <source>[Security] AllowWrite=true in expmcp.ini</source>
        <translation>expmcp.ini 中的 [Security] AllowWrite=true</translation>
    </message>
    <message>
        <source>met</source>
        <translation>已符合</translation>
    </message>
    <message>
        <source>not met</source>
        <translation>未符合</translation>
    </message>
    <message>
        <source>The --allow-write flag on the command line</source>
        <translation>命令列上的 --allow-write 旗標</translation>
    </message>
    <message>
        <source>given per process</source>
        <translation>依各處理程序指定</translation>
    </message>
    <message>
        <source>This admin never passes it.</source>
        <translation>此管理介面絕不會傳遞它。</translation>
    </message>
    <message>
        <source>The stdio transport</source>
        <translation>stdio 傳輸方式</translation>
    </message>
    <message>
        <source>met, the default is stdio</source>
        <translation>已符合，預設為 stdio</translation>
    </message>
    <message>
        <source>default is %transport, which never carries writes</source>
        <translation>預設為 %transport，此傳輸方式從不傳遞寫入</translation>
    </message>
    <message>
        <source>Write account</source>
        <translation>寫入帳號</translation>
    </message>
    <message>
        <source>none</source>
        <translation>無</translation>
    </message>
    <message>
        <source>A server started from the command line with --allow-write registers the write tools and acts as the write account, within its roles and policies. Servers started by this admin (console, settings, self-test) never do.</source>
        <translation>從命令列以 --allow-write 啟動的伺服器會註冊寫入工具，並以寫入帳號的身分在其角色和原則範圍內運作。由此管理介面啟動的伺服器（主控台、設定、自我測試）則絕不會這樣做。</translation>
    </message>
    <message>
        <source>No log yet</source>
        <translation>尚無日誌</translation>
    </message>
    <message>
        <source>%count AUDIT</source>
        <translation>%count 筆 AUDIT</translation>
    </message>
    <message>
        <source>File</source>
        <translation>檔案</translation>
    </message>
    <message>
        <source>A server started by the web server cannot write to it; it runs, but does not log.</source>
        <translation>由 Web 伺服器啟動的伺服器無法寫入該日誌；它會執行，但不記錄。</translation>
    </message>
    <message>
        <source>Not writable for the web server</source>
        <translation>Web 伺服器無法寫入</translation>
    </message>
    <message>
        <source>Last write</source>
        <translation>上次寫入</translation>
    </message>
    <message>
        <source>Entries</source>
        <translation>項目</translation>
    </message>
    <message>
        <source>%info info, %warning warnings, %error errors</source>
        <translation>%info 則資訊、%warning 則警告、%error 個錯誤</translation>
    </message>
    <message>
        <source>Open the log</source>
        <translation>開啟日誌</translation>
    </message>
    <message>
        <source>When</source>
        <translation>時間</translation>
    </message>
    <message>
        <source>by the cronjob</source>
        <translation>由 cron 工作</translation>
    </message>
    <message>
        <source>from the command line</source>
        <translation>從命令列</translation>
    </message>
    <message>
        <source>from this admin</source>
        <translation>來自此管理介面</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>結果</translation>
    </message>
    <message>
        <source>%ok checks passed, %failed failed, in %seconds s</source>
        <translation>%ok 項檢查通過，%failed 項失敗，耗時 %seconds 秒</translation>
    </message>
    <message>
        <source>No self-test has been run from this page yet.</source>
        <translation>尚未從此頁面執行過自我測試。</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>執行自我測試</translation>
    </message>
    <message>
        <source>Connect an MCP client</source>
        <translation>連接 MCP 用戶端</translation>
    </message>
    <message>
        <source>Let your MCP client start the server with one of these commands, on this server and as a user who can read the installation. The server starts read-only over stdio and reports runtime state of the chosen siteaccess.</source>
        <translation>請讓 MCP 用戶端在此伺服器上，以可讀取安裝內容的使用者身分，透過下列其中一個命令啟動伺服器。伺服器會以唯讀方式透過 stdio 啟動，並回報所選網站存取的執行階段狀態。</translation>
    </message>
    <message>
        <source>Each entry shows the command line and the same server as JSON client configuration. Where this configuration goes depends on the MCP client.</source>
        <translation>每個項目都會顯示命令列，以及同一個伺服器的 JSON 用戶端設定。此設定要放在哪裡，取決於 MCP 用戶端。</translation>
    </message>
    <message>
        <source>For write access, register a second server with --allow-write appended to the command. It acts as the write account %account, and every completed write is logged as an AUDIT line.</source>
        <translation>若需要寫入存取，請另外註冊第二個伺服器，並在命令後加上 --allow-write。它會以寫入帳號 %account 運作，每次完成的寫入都會記錄為一行 AUDIT。</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess. Add one to [Security] AllowedSiteAccesses in settings/override/expmcp.ini.append.php.</source>
        <translation>允許清單是空的，因此伺服器會拒絕所有網站存取。請在 settings/override/expmcp.ini.append.php 的 [Security] AllowedSiteAccesses 中加入一個。</translation>
    </message>
    <message>
        <source>These settings still come from ezmcp.ini, the settings file of the extension before it was renamed to expmcp. Rename the files to expmcp.ini.append.php; until then they are read while [Compatibility] LegacySettings is enabled.</source>
        <translation>這些設定仍來自 ezmcp.ini，也就是擴充功能更名為 expmcp 之前的設定檔。請將檔案重新命名為 expmcp.ini.append.php；在此之前，只要啟用 [Compatibility] LegacySettings，就會繼續讀取它們。</translation>
    </message>
    <message>
        <source>What to ask</source>
        <translation>可以詢問什麼</translation>
    </message>
    <message>
        <source>Which file sets SiteDesign for the admin siteaccess, and what does it resolve to?</source>
        <translation>哪個檔案為管理用網站存取設定了 SiteDesign？其解析結果是什麼？</translation>
    </message>
    <message>
        <source>Which template renders the full view of a folder, and which override wins?</source>
        <translation>哪個範本負責顯示資料夾的完整檢視？哪個覆寫範本優先？</translation>
    </message>
    <message>
        <source>Describe the attributes of the article class.</source>
        <translation>說明 article 類別的屬性。</translation>
    </message>
    <message>
        <source>What is below node 2, two levels deep?</source>
        <translation>節點 2 底下兩層深的內容有哪些？</translation>
    </message>
    <message>
        <source>Why may the Editors group not create a folder under the media library?</source>
        <translation>為什麼 Editors 群組無法在媒體庫下建立資料夾？</translation>
    </message>
    <message>
        <source>Show the last errors in var/log/error.log.</source>
        <translation>顯示 var/log/error.log 中最近的錯誤。</translation>
    </message>
    <message>
        <source>Try a tool in the console</source>
        <translation>在主控台中試用工具</translation>
    </message>
    <message>
        <source>All tools</source>
        <translation>所有工具</translation>
    </message>
    <message>
        <source>Generated service tools</source>
        <translation>產生的服務工具</translation>
    </message>
    <message>
        <source>Generated service tools (off)</source>
        <translation>產生的服務工具（已關閉）</translation>
    </message>
    <message>
        <source>Profile %profile (%source). Read identity of the services: %user. Personal data redacted: %redact. Role write: %role.</source>
        <translation>設定檔 %profile (%source)。服務的讀取身分：%user。個人資料已遮罩：%redact。角色寫入：%role。</translation>
    </message>
    <message>
        <source>Profiles and tools</source>
        <translation>設定檔與工具</translation>
    </message>
    <message>
        <source>Tool profile, %count tools</source>
        <translation>工具設定檔，%count 個工具</translation>
    </message>
    <message>
        <source>allowed</source>
        <translation>允許</translation>
    </message>
    <message>
        <source>no</source>
        <translation>否</translation>
    </message>
    <message>
        <source>refused</source>
        <translation>已拒絕</translation>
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
        <translation>將此安裝的匿名化資料集匯出為 ZIP 套件：包含規則檔案所選取的內容（除非規則檔案保留，否則每個屬性值都會被取代），以及類別、區段、狀態、語言和角色。匯出只會讀取；套件會寫入 var 目錄之下。請先試行：它只會選取並計數，不會寫入任何內容。</translation>
    </message>
    <message>
        <source>The dataset export is off: [Dataset] AllowExport is not true in expmcp.ini.</source>
        <translation>資料集匯出已關閉：expmcp.ini 中的 [Dataset] AllowExport 不是 true。</translation>
    </message>
    <message>
        <source>New export</source>
        <translation>新增匯出</translation>
    </message>
    <message>
        <source>A package with leak findings is never built from here. Dismiss a false positive in the rule file ([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[]); only an operator on the command line can override the scan.</source>
        <translation>含有洩漏檢查結果的套件不會從這裡建置。請在規則檔案中關閉誤報（[Anonymize] LeakAllow[]、LeakAllowLocation[]、LeakAllowEmailDomain[]）；只有在命令列上的操作員才能略過掃描。</translation>
    </message>
    <message>
        <source>Rule file</source>
        <translation>規則檔案</translation>
    </message>
    <message>
        <source>missing</source>
        <translation>缺少</translation>
    </message>
    <message>
        <source>Dry run</source>
        <translation>試執行</translation>
    </message>
    <message>
        <source>Export</source>
        <translation>匯出</translation>
    </message>
    <message>
        <source>Each request works for up to %seconds seconds; a longer run is continued with the Continue button. Packages are written to %dir and deleted after %hours hours.</source>
        <translation>每個要求最多運作 %seconds 秒；較長的執行可用「繼續」按鈕接續。套件會寫入 %dir，並在 %hours 小時後刪除。</translation>
    </message>
    <message>
        <source>No rule file is configured. List the rule files the export may use in [Dataset] RuleFiles[] of expmcp.ini.</source>
        <translation>尚未設定規則檔案。請在 expmcp.ini 的 [Dataset] RuleFiles[] 中列出匯出可使用的規則檔案。</translation>
    </message>
    <message>
        <source>Run %run</source>
        <translation>執行 %run</translation>
    </message>
    <message>
        <source>In progress</source>
        <translation>進行中</translation>
    </message>
    <message>
        <source>Package built</source>
        <translation>套件已建置</translation>
    </message>
    <message>
        <source>Aborted</source>
        <translation>已中止</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>失敗</translation>
    </message>
    <message>
        <source>Mode</source>
        <translation>類型</translation>
    </message>
    <message>
        <source>leak findings allowed</source>
        <translation>允許洩漏檢查結果</translation>
    </message>
    <message>
        <source>Started from</source>
        <translation>啟動自</translation>
    </message>
    <message>
        <source>Phase</source>
        <translation>階段</translation>
    </message>
    <message>
        <source>Last change</source>
        <translation>最後變更</translation>
    </message>
    <message>
        <source>%done of %total objects written, %percent% in all.</source>
        <translation>已寫入 %done 個物件，共 %total 個，整體進度 %percent%。</translation>
    </message>
    <message>
        <source>Continue</source>
        <translation>繼續</translation>
    </message>
    <message>
        <source>Estimated size</source>
        <translation>預估大小</translation>
    </message>
    <message>
        <source>Attributes in clear text</source>
        <translation>明文屬性</translation>
    </message>
    <message>
        <source>Leak findings</source>
        <translation>洩漏檢查結果</translation>
    </message>
    <message>
        <source>Cut relations</source>
        <translation>已切斷的關聯</translation>
    </message>
    <message>
        <source>Rejected values</source>
        <translation>遭拒的值</translation>
    </message>
    <message>
        <source>Download %file</source>
        <translation>下載 %file</translation>
    </message>
    <message>
        <source>The package %file is no longer in the package directory.</source>
        <translation>套件 %file 已不在套件目錄中。</translation>
    </message>
    <message>
        <source>Counts</source>
        <translation>計數</translation>
    </message>
    <message>
        <source>Count</source>
        <translation>計數</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>值</translation>
    </message>
    <message>
        <source>Attributes exported in clear text</source>
        <translation>以明文匯出的屬性</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>類別</translation>
    </message>
    <message>
        <source>Attribute</source>
        <translation>屬性</translation>
    </message>
    <message>
        <source>Objects</source>
        <translation>物件</translation>
    </message>
    <message>
        <source>Reason</source>
        <translation>原因</translation>
    </message>
    <message>
        <source>Showing %shown of %total.</source>
        <translation>顯示 %total 項中的 %shown 項。</translation>
    </message>
    <message>
        <source>None: every attribute value was replaced.</source>
        <translation>無：所有屬性值都已被取代。</translation>
    </message>
    <message>
        <source>Location</source>
        <translation>位置</translation>
    </message>
    <message>
        <source>Kind</source>
        <translation>種類</translation>
    </message>
    <message>
        <source>Masked</source>
        <translation>已遮罩</translation>
    </message>
    <message>
        <source>No leak findings.</source>
        <translation>沒有洩漏檢查結果。</translation>
    </message>
    <message>
        <source>From object</source>
        <translation>來源物件</translation>
    </message>
    <message>
        <source>To object</source>
        <translation>目標物件</translation>
    </message>
    <message>
        <source>Object</source>
        <translation>物件</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>警告</translation>
    </message>
    <message>
        <source>Recent runs</source>
        <translation>最近的執行</translation>
    </message>
    <message>
        <source>Run</source>
        <translation>執行</translation>
    </message>
    <message>
        <source>Status</source>
        <translation>狀態</translation>
    </message>
    <message>
        <source>Package</source>
        <translation>套件</translation>
    </message>
    <message>
        <source>Download</source>
        <translation>下載</translation>
    </message>
    <message>
        <source>No export has been run yet.</source>
        <translation>尚未執行任何匯出。</translation>
    </message>
    <message>
        <source>A run id is 16 hexadecimal digits.</source>
        <translation>執行 ID 為 16 位十六進位數字。</translation>
    </message>
    <message>
        <source>Choose a rule file from [Dataset] RuleFiles[].</source>
        <translation>請從 [Dataset] RuleFiles[] 中選擇規則檔案。</translation>
    </message>
    <message>
        <source>The export did not start.</source>
        <translation>匯出未啟動。</translation>
    </message>
    <message>
        <source>There is no export run %run.</source>
        <translation>沒有匯出執行 %run。</translation>
    </message>
</context>
<context>
    <name>extension/mcp/log</name>
    <message>
        <source>What the MCP server wrote to its log, newest first. Every completed write is an AUDIT line; they are highlighted.</source>
        <translation>MCP 伺服器寫入其日誌的內容，最新的在前。每次完成的寫入都是一行 AUDIT，並會醒目提示。</translation>
    </message>
    <message>
        <source>Info</source>
        <translation>資訊</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>警告</translation>
    </message>
    <message>
        <source>Errors</source>
        <translation>錯誤</translation>
    </message>
    <message>
        <source>AUDIT lines</source>
        <translation>AUDIT 行</translation>
    </message>
    <message>
        <source>The server has not written a log yet. It does so on its first start.</source>
        <translation>伺服器尚未寫入日誌，將在第一次啟動時寫入。</translation>
    </message>
    <message>
        <source>The log exists but cannot be read by the web server.</source>
        <translation>日誌存在，但 Web 伺服器無法讀取。</translation>
    </message>
    <message>
        <source>The web server cannot write to the log, so servers started from the console, the settings page or the self-test run without logging. A server started from the command line logs as usual.</source>
        <translation>Web 伺服器無法寫入日誌，因此從主控台、設定頁面或自我測試啟動的伺服器不會記錄日誌。從命令列啟動的伺服器則照常記錄。</translation>
    </message>
    <message>
        <source>The log is large; only its end is read ([AdminSettings] LogReadBytes in expmcp.ini).</source>
        <translation>日誌很大，只讀取其結尾部分（expmcp.ini 中的 [AdminSettings] LogReadBytes）。</translation>
    </message>
    <message>
        <source>Lowest level</source>
        <translation>最低層級</translation>
    </message>
    <message>
        <source>Search</source>
        <translation>搜尋</translation>
    </message>
    <message>
        <source>AUDIT</source>
        <translation>AUDIT</translation>
    </message>
    <message>
        <source>Only AUDIT lines</source>
        <translation>僅 AUDIT 行</translation>
    </message>
    <message>
        <source>Show</source>
        <translation>顯示</translation>
    </message>
    <message>
        <source>Entries %first to %last of %total, newest first</source>
        <translation>第 %first 至 %last 筆，共 %total 筆，最新的在前</translation>
    </message>
    <message>
        <source>No entry matches.</source>
        <translation>沒有符合的項目。</translation>
    </message>
    <message>
        <source>Newer</source>
        <translation>較新</translation>
    </message>
    <message>
        <source>Older</source>
        <translation>較舊</translation>
    </message>
</context>
<context>
    <name>extension/mcp/selftest</name>
    <message>
        <source>Runs the protocol probe of the extension (tests/probe_stdio.php) against the live kernel: it starts the server read-only and checks it against the tool contract tests/acceptance-cases.json: the handshake, the registered tools, every case of the contract and that the write gate is closed. Tools the contract excludes from positive cases are listed as skipped, with the reason. It takes a few seconds and runs at low priority.</source>
        <translation>對執行中的核心執行擴充功能的通訊協定探測 (tests/probe_stdio.php)：它會以唯讀方式啟動伺服器，並依據工具合約 tests/acceptance-cases.json 進行檢查，包括交握、已註冊的工具、合約的每個案例，以及寫入閘門是否關閉。合約排除於正向案例之外的工具會列為已略過，並附上原因。這需要幾秒鐘，並以低優先順序執行。</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>執行自我測試</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to test.</source>
        <translation>允許清單是空的，因此沒有可測試的網站存取。</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>結果</translation>
    </message>
    <message>
        <source>Last result</source>
        <translation>上次結果</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>已通過</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>失敗</translation>
    </message>
    <message>
        <source>Timed out</source>
        <translation>已逾時</translation>
    </message>
    <message>
        <source>Checks passed</source>
        <translation>通過的檢查</translation>
    </message>
    <message>
        <source>Checks failed</source>
        <translation>失敗的檢查</translation>
    </message>
    <message>
        <source>Checks skipped</source>
        <translation>略過的檢查</translation>
    </message>
    <message>
        <source>Duration</source>
        <translation>持續時間</translation>
    </message>
    <message>
        <source>Exit code: %code</source>
        <translation>結束代碼：%code</translation>
    </message>
    <message>
        <source>The probe or the PHP command line binary is missing.</source>
        <translation>缺少探測程式或 PHP 命令列執行檔。</translation>
    </message>
</context>
<context>
    <name>extension/mcp/settings</name>
    <message>
        <source>expmcp.ini as the server itself resolves it on each allowed siteaccess, with the file every value comes from. The values are read by the server tool exp_ini_resolve, started for that siteaccess.</source>
        <translation>expmcp.ini 在每個允許的網站存取上，由伺服器本身解析出的結果，並附上每個值的來源檔案。這些值由伺服器工具 exp_ini_resolve 針對該網站存取啟動後讀取。</translation>
    </message>
    <message>
        <source>Resolve again</source>
        <translation>重新解析</translation>
    </message>
    <message>
        <source>The values below come from expmcp.ini only. On this siteaccess these settings are still taken from an old ezmcp.ini and apply as well:</source>
        <translation>下列的值僅來自 expmcp.ini。在此網站存取上，這些設定仍會從舊的 ezmcp.ini 取得並同樣生效：</translation>
    </message>
    <message>
        <source>Resolving starts the server for each siteaccess and needs the policy mcp/console. Shown is what was resolved last.</source>
        <translation>解析時會為每個網站存取啟動伺服器，並需要原則 mcp/console。顯示的是上次解析的結果。</translation>
    </message>
    <message>
        <source>Not resolved yet</source>
        <translation>尚未解析</translation>
    </message>
    <message>
        <source>outdated</source>
        <translation>已過期</translation>
    </message>
    <message>
        <source>A result is kept for %seconds seconds, or until an INI file changes.</source>
        <translation>結果會保留 %seconds 秒，或直到 INI 檔案變更為止。</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to resolve the settings for.</source>
        <translation>允許清單是空的，因此沒有可解析設定的網站存取。</translation>
    </message>
    <message>
        <source>Siteaccess %siteaccess</source>
        <translation>網站存取 %siteaccess</translation>
    </message>
    <message>
        <source>Resolved</source>
        <translation>已解析</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>失敗</translation>
    </message>
    <message>
        <source>kept from %time</source>
        <translation>保留自 %time</translation>
    </message>
    <message>
        <source>just now, %ms ms</source>
        <translation>剛才，%ms 毫秒</translation>
    </message>
    <message>
        <source>Setting</source>
        <translation>設定</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>值</translation>
    </message>
    <message>
        <source>Defined in</source>
        <translation>定義於</translation>
    </message>
    <message>
        <source>empty list</source>
        <translation>空清單</translation>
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
        <translation>唯讀</translation>
    </message>
    <message>
        <source>required</source>
        <translation>必填</translation>
    </message>
    <message>
        <source>Every tool the server registers, with the description and the input schema the AI client receives. The list is read from the server and its tool classes, so it always matches the installed version.</source>
        <translation>伺服器註冊的每個工具，以及 AI 用戶端收到的描述與輸入結構描述。清單從伺服器及其工具類別讀取，因此永遠與已安裝的版本一致。</translation>
    </message>
    <message>
        <source>Registered on %siteaccess, %time</source>
        <translation>已在 %siteaccess 上註冊，%time</translation>
    </message>
    <message>
        <source>Which tools a running server really registers is shown here after the console, the settings page or the self-test has started it once.</source>
        <translation>執行中的伺服器實際註冊了哪些工具，會在主控台、設定頁面或自我測試啟動過一次之後顯示於此。</translation>
    </message>
    <message>
        <source>Write, gated</source>
        <translation>寫入，需通過閘門</translation>
    </message>
    <message>
        <source>registered on %siteaccess</source>
        <translation>已在 %siteaccess 上註冊</translation>
    </message>
    <message>
        <source>absent on %siteaccess (gate closed)</source>
        <translation>在 %siteaccess 上不存在（閘門已關閉）</translation>
    </message>
    <message>
        <source>missing on %siteaccess</source>
        <translation>在 %siteaccess 上缺少</translation>
    </message>
    <message>
        <source>Run in the console</source>
        <translation>在主控台中執行</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>類別</translation>
    </message>
    <message>
        <source>Argument</source>
        <translation>引數</translation>
    </message>
    <message>
        <source>Type</source>
        <translation>類型</translation>
    </message>
    <message>
        <source>Description</source>
        <translation>描述</translation>
    </message>
    <message>
        <source>One of</source>
        <translation>其中之一</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>預設</translation>
    </message>
    <message>
        <source>No arguments.</source>
        <translation>沒有引數。</translation>
    </message>
    <message>
        <source>Input schema as JSON</source>
        <translation>JSON 格式的輸入結構描述</translation>
    </message>
    <message>
        <source>%count tools, %active registered by %profile</source>
        <translation>%count 個工具，%profile 註冊了 %active 個</translation>
    </message>
    <message>
        <source>A server registers one profile: [Tools] Profile in expmcp.ini, or the --profile option of the server. [Tools] Enabled[] adds tools to it, Disabled[] removes them. Write tools also need the write gate, the generated tools [Services] Enabled.</source>
        <translation>伺服器只註冊一個設定檔：expmcp.ini 中的 [Tools] Profile，或伺服器的 --profile 選項。[Tools] Enabled[] 會為其加入工具，Disabled[] 則會移除。寫入工具另外需要寫入閘門，而產生的工具需要 [Services] Enabled。</translation>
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
        <translation>產生的服務工具</translation>
    </message>
    <message>
        <source>Generated service tools, read</source>
        <translation>產生的服務工具，讀取</translation>
    </message>
    <message>
        <source>Generated service tools, write</source>
        <translation>產生的服務工具，寫入</translation>
    </message>
    <message>
        <source>Native read-only tools</source>
        <translation>原生唯讀工具</translation>
    </message>
    <message>
        <source>Native tools</source>
        <translation>原生工具</translation>
    </message>
    <message>
        <source>Native write tools, behind the write gate</source>
        <translation>原生寫入工具，需通過寫入閘門</translation>
    </message>
    <message>
        <source>One tool per expservices service, exp_svc_&lt;domain&gt;_&lt;method&gt;. Read services run as [Services] ServiceUserLogin; write services only behind the write gate and when listed in [Services] AllowedWriteServices[].</source>
        <translation>每個 expservices 服務對應一個工具，名稱為 exp_svc_&lt;domain&gt;_&lt;method&gt;。讀取服務以 [Services] ServiceUserLogin 的身分執行；寫入服務僅在通過寫入閘門且列於 [Services] AllowedWriteServices[] 時才會執行。</translation>
    </message>
    <message>
        <source>Profile</source>
        <translation>個人資料</translation>
    </message>
    <message>
        <source>Profiles</source>
        <translation>設定檔</translation>
    </message>
    <message>
        <source>Read</source>
        <translation>讀取</translation>
    </message>
    <message>
        <source>Registered by the profile %profile</source>
        <translation>由設定檔 %profile 註冊</translation>
    </message>
    <message>
        <source>The extension expservices is not active, so there are no generated tools.</source>
        <translation>擴充功能 expservices 未啟用，因此沒有產生的工具。</translation>
    </message>
    <message>
        <source>Write</source>
        <translation>撰寫</translation>
    </message>
    <message>
        <source>[Services] Enabled is not true: no generated tool is registered.</source>
        <translation>[Services] Enabled 不是 true：不會註冊任何產生的工具。</translation>
    </message>
    <message>
        <source>configured</source>
        <translation>已設定</translation>
    </message>
    <message>
        <source>in profile %profile</source>
        <translation>位於設定檔 %profile</translation>
    </message>
    <message>
        <source>not registered: %reason</source>
        <translation>未註冊：%reason</translation>
    </message>
    <message>
        <source>registered</source>
        <translation>已註冊</translation>
    </message>
    <message>
        <source>shown</source>
        <translation>顯示</translation>
    </message>
</context>
</TS>
