<?xml version="1.0" encoding="utf-8"?>
<!DOCTYPE TS>
<TS version="2.0" language="ko_KR">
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
        <translation>콘솔</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>사이트 액세스</translation>
    </message>
    <message>
        <source>Copied</source>
        <translation>복사됨</translation>
    </message>
    <message>
        <source>MCP server</source>
        <translation>MCP 서버</translation>
    </message>
    <message>
        <source>Log</source>
        <translation>로그</translation>
    </message>
    <message>
        <source>Copy</source>
        <translation>복사</translation>
    </message>
    <message>
        <source>Dashboard</source>
        <translation>대시보드</translation>
    </message>
    <message>
        <source>Tools</source>
        <translation>도구</translation>
    </message>
    <message>
        <source>Settings</source>
        <translation>설정</translation>
    </message>
    <message>
        <source>Self-test</source>
        <translation>자체 테스트</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess is not on the allowlist of expmcp.ini.</source>
        <translation>%siteaccess 사이트 액세스가 expmcp.ini의 허용 목록에 없습니다.</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess uses another database than this administration; its console and self-test run in its own administration.</source>
        <translation>%siteaccess 사이트 액세스는 이 관리 화면과 다른 데이터베이스를 사용합니다. 해당 콘솔과 자체 테스트는 해당 사이트 액세스의 관리 화면에서 실행됩니다.</translation>
    </message>
    <message>
        <source>The server process could not be started.</source>
        <translation>서버 프로세스를 시작할 수 없습니다.</translation>
    </message>
    <message>
        <source>No PHP command line binary was found. Set [AdminSettings] PhpBinary in expmcp.ini.</source>
        <translation>PHP 명령줄 실행 파일을 찾을 수 없습니다. expmcp.ini에서 [AdminSettings] PhpBinary를 설정하십시오.</translation>
    </message>
    <message>
        <source>The server script is missing.</source>
        <translation>서버 스크립트가 없습니다.</translation>
    </message>
    <message>
        <source>The server closed its input before the request was sent.</source>
        <translation>요청을 보내기 전에 서버가 입력을 닫았습니다.</translation>
    </message>
    <message>
        <source>No answer to %method within %seconds seconds.</source>
        <translation>%seconds초 안에 %method에 대한 응답이 없습니다.</translation>
    </message>
    <message>
        <source>The server ended before it answered %method.</source>
        <translation>서버가 %method에 응답하기 전에 종료되었습니다.</translation>
    </message>
    <message>
        <source>The server gave no usable answer to %method.</source>
        <translation>서버가 %method에 대해 사용할 수 있는 응답을 반환하지 않았습니다.</translation>
    </message>
    <message>
        <source>The form token extension (ezformtoken) is not active, so nothing is run.</source>
        <translation>양식 토큰 확장(ezformtoken)이 활성 상태가 아니므로 아무것도 실행되지 않습니다.</translation>
    </message>
    <message>
        <source>Dataset export</source>
        <translation>데이터 세트 내보내기</translation>
    </message>
</context>
<context>
    <name>extension/mcp/console</name>
    <message>
        <source>Run a read-only tool exactly as an AI client would: the server is started for the chosen siteaccess, answers the handshake and one tools/call, and stops again. Write tools are not available here; the server is started without --allow-write.</source>
        <translation>AI 클라이언트와 똑같은 방식으로 읽기 전용 도구를 실행합니다. 선택한 사이트 액세스에 대해 서버가 시작되고, 핸드셰이크와 tools/call 하나에 응답한 다음 다시 중지됩니다. 여기에서는 쓰기 도구를 사용할 수 없으며, 서버는 --allow-write 없이 시작됩니다.</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess.</source>
        <translation>허용 목록이 비어 있으므로 서버가 모든 사이트 액세스를 거부합니다.</translation>
    </message>
    <message>
        <source>Tool</source>
        <translation>도구</translation>
    </message>
    <message>
        <source>Arguments from</source>
        <translation>인수 입력 방식</translation>
    </message>
    <message>
        <source>The fields</source>
        <translation>필드</translation>
    </message>
    <message>
        <source>JSON</source>
        <translation>JSON</translation>
    </message>
    <message>
        <source>(not set)</source>
        <translation>(설정되지 않음)</translation>
    </message>
    <message>
        <source>Separate values with commas, or write a JSON list.</source>
        <translation>값을 쉼표로 구분하거나 JSON 목록으로 작성하십시오.</translation>
    </message>
    <message>
        <source>This tool takes no arguments.</source>
        <translation>이 도구는 인수를 받지 않습니다.</translation>
    </message>
    <message>
        <source>Arguments as JSON (used when JSON is chosen above)</source>
        <translation>JSON 형식의 인수(위에서 JSON을 선택한 경우 사용)</translation>
    </message>
    <message>
        <source>Run %tool</source>
        <translation>%tool 실행</translation>
    </message>
    <message>
        <source>Stops after %seconds seconds.</source>
        <translation>%seconds초 후 중지됩니다.</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>결과</translation>
    </message>
    <message>
        <source>No answer</source>
        <translation>응답 없음</translation>
    </message>
    <message>
        <source>Tool error</source>
        <translation>도구 오류</translation>
    </message>
    <message>
        <source>OK</source>
        <translation>확인</translation>
    </message>
    <message>
        <source>tools/call</source>
        <translation>tools/call</translation>
    </message>
    <message>
        <source>Start to stop</source>
        <translation>시작부터 중지까지</translation>
    </message>
    <message>
        <source>Answer</source>
        <translation>답변</translation>
    </message>
    <message>
        <source>Tools registered</source>
        <translation>등록된 도구</translation>
    </message>
    <message>
        <source>Copy the result</source>
        <translation>결과 복사</translation>
    </message>
    <message>
        <source>The answer is long; only its beginning is shown.</source>
        <translation>응답이 길어서 앞부분만 표시됩니다.</translation>
    </message>
    <message>
        <source>Request and process</source>
        <translation>요청 및 프로세스</translation>
    </message>
    <message>
        <source>Server %name %version, protocol %protocol</source>
        <translation>서버 %name %version, 프로토콜 %protocol</translation>
    </message>
    <message>
        <source>Command</source>
        <translation>명령</translation>
    </message>
    <message>
        <source>Standard error</source>
        <translation>표준 오류</translation>
    </message>
    <message>
        <source>Not a number.</source>
        <translation>숫자가 아닙니다.</translation>
    </message>
    <message>
        <source>Not a JSON list.</source>
        <translation>JSON 목록이 아닙니다.</translation>
    </message>
    <message>
        <source>Not a JSON object.</source>
        <translation>JSON 개체가 아닙니다.</translation>
    </message>
    <message>
        <source>There is no tool %tool.</source>
        <translation>%tool 도구가 없습니다.</translation>
    </message>
    <message>
        <source>%tool is a write tool. The console runs read-only tools only, and the server it starts has no write tools.</source>
        <translation>%tool은(는) 쓰기 도구입니다. 콘솔은 읽기 전용 도구만 실행하며, 콘솔이 시작하는 서버에는 쓰기 도구가 없습니다.</translation>
    </message>
    <message>
        <source>The arguments are not a JSON object.</source>
        <translation>인수가 JSON 개체가 아닙니다.</translation>
    </message>
    <message>
        <source>Some arguments are not valid.</source>
        <translation>일부 인수가 올바르지 않습니다.</translation>
    </message>
</context>
<context>
    <name>extension/mcp/dashboard</name>
    <message>
        <source>HTTP transport</source>
        <translation>HTTP 전송</translation>
    </message>
    <message>
        <source>On, with bearer token and Host/Origin check</source>
        <translation>사용, 전달자 토큰 및 Host/Origin 검사 포함</translation>
    </message>
    <message>
        <source>On without a bearer token</source>
        <translation>사용, 전달자 토큰 없음</translation>
    </message>
    <message>
        <source>Off ([TransportSettings] AllowHttp=false)</source>
        <translation>사용 안 함([TransportSettings] AllowHttp=false)</translation>
    </message>
    <message>
        <source>expmcp lets an AI client (any MCP client) inspect this installation through the Model Context Protocol: resolved settings, content, classes, templates, roles and logs. The client starts the server itself, on this machine, for one siteaccess.</source>
        <translation>expmcp를 사용하면 AI 클라이언트(모든 MCP 클라이언트)가 Model Context Protocol을 통해 이 설치를 검사할 수 있습니다. 대상은 확인된 설정, 콘텐츠, 클래스, 템플릿, 역할 및 로그입니다. 클라이언트가 이 컴퓨터에서 하나의 사이트 액세스에 대해 서버를 직접 시작합니다.</translation>
    </message>
    <message>
        <source>Overview</source>
        <translation>개요</translation>
    </message>
    <message>
        <source>Missing</source>
        <translation>없음</translation>
    </message>
    <message>
        <source>Read-only tools</source>
        <translation>읽기 전용 도구</translation>
    </message>
    <message>
        <source>Write tools (gated)</source>
        <translation>쓰기 도구(제한됨)</translation>
    </message>
    <message>
        <source>Allowed siteaccesses</source>
        <translation>허용된 사이트 액세스</translation>
    </message>
    <message>
        <source>%met of 3</source>
        <translation>3개 중 %met개</translation>
    </message>
    <message>
        <source>Closed</source>
        <translation>닫힘</translation>
    </message>
    <message>
        <source>Write gate conditions met</source>
        <translation>충족된 쓰기 허용 조건</translation>
    </message>
    <message>
        <source>Write gate</source>
        <translation>쓰기 허용 조건</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>통과</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>실패</translation>
    </message>
    <message>
        <source>Last self-test</source>
        <translation>마지막 자체 테스트</translation>
    </message>
    <message>
        <source>Server software</source>
        <translation>서버 소프트웨어</translation>
    </message>
    <message>
        <source>Installed</source>
        <translation>설치됨</translation>
    </message>
    <message>
        <source>Not installed</source>
        <translation>설치되지 않음</translation>
    </message>
    <message>
        <source>SDK</source>
        <translation>SDK</translation>
    </message>
    <message>
        <source>Autoloader</source>
        <translation>자동 로더</translation>
    </message>
    <message>
        <source>%count packages</source>
        <translation>패키지 %count개</translation>
    </message>
    <message>
        <source>None found. Run composer install in the installation root.</source>
        <translation>찾을 수 없습니다. 설치 루트에서 composer install을 실행하십시오.</translation>
    </message>
    <message>
        <source>Server</source>
        <translation>서버</translation>
    </message>
    <message>
        <source>Entry point</source>
        <translation>진입점</translation>
    </message>
    <message>
        <source>PHP binary</source>
        <translation>PHP 실행 파일</translation>
    </message>
    <message>
        <source>None found</source>
        <translation>찾을 수 없음</translation>
    </message>
    <message>
        <source>Transport</source>
        <translation>전송 방식</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>기본값</translation>
    </message>
    <message>
        <source>the client starts the server and talks to it over stdin and stdout; no network port is opened.</source>
        <translation>클라이언트가 서버를 시작하고 stdin과 stdout을 통해 통신합니다. 네트워크 포트는 열리지 않습니다.</translation>
    </message>
    <message>
        <source>streamable HTTP; keep it behind a reverse proxy that checks credentials.</source>
        <translation>스트리밍 가능 HTTP입니다. 자격 증명을 확인하는 역방향 프록시 뒤에 두십시오.</translation>
    </message>
    <message>
        <source>HTTP host</source>
        <translation>HTTP 호스트</translation>
    </message>
    <message>
        <source>HTTP port</source>
        <translation>HTTP 포트</translation>
    </message>
    <message>
        <source>HTTP path</source>
        <translation>HTTP 경로</translation>
    </message>
    <message>
        <source>Responses</source>
        <translation>응답</translation>
    </message>
    <message>
        <source>Plain JSON</source>
        <translation>일반 JSON</translation>
    </message>
    <message>
        <source>with sessions</source>
        <translation>세션 사용</translation>
    </message>
    <message>
        <source>Siteaccesses</source>
        <translation>사이트 액세스</translation>
    </message>
    <message>
        <source>The extension is active on %active of %total siteaccesses. The server only runs for a siteaccess on the allowlist ([Security] AllowedSiteAccesses), even for read-only tools.</source>
        <translation>확장이 사이트 액세스 %total개 중 %active개에서 활성 상태입니다. 서버는 읽기 전용 도구의 경우에도 허용 목록([Security] AllowedSiteAccesses)에 있는 사이트 액세스에 대해서만 실행됩니다.</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>사이트 액세스</translation>
    </message>
    <message>
        <source>Extension</source>
        <translation>확장</translation>
    </message>
    <message>
        <source>Allowlist</source>
        <translation>허용 목록</translation>
    </message>
    <message>
        <source>this page</source>
        <translation>이 페이지</translation>
    </message>
    <message>
        <source>Active everywhere</source>
        <translation>모든 곳에서 활성</translation>
    </message>
    <message>
        <source>Access extension</source>
        <translation>액세스 확장</translation>
    </message>
    <message>
        <source>Inactive</source>
        <translation>비활성</translation>
    </message>
    <message>
        <source>Allowed</source>
        <translation>허용됨</translation>
    </message>
    <message>
        <source>Not allowed</source>
        <translation>허용되지 않음</translation>
    </message>
    <message>
        <source>Siteaccesses where the extension is inactive and that are not allowed are not listed.</source>
        <translation>확장이 비활성 상태이고 허용되지 않은 사이트 액세스는 나열되지 않습니다.</translation>
    </message>
    <message>
        <source>Can be opened with --allow-write</source>
        <translation>--allow-write로 열 수 있음</translation>
    </message>
    <message>
        <source>Write tools are registered only when all three conditions hold. Otherwise they do not exist for the client.</source>
        <translation>쓰기 도구는 세 가지 조건이 모두 충족될 때만 등록됩니다. 그렇지 않으면 클라이언트에 존재하지 않습니다.</translation>
    </message>
    <message>
        <source>[Security] AllowWrite=true in expmcp.ini</source>
        <translation>expmcp.ini의 [Security] AllowWrite=true</translation>
    </message>
    <message>
        <source>met</source>
        <translation>충족됨</translation>
    </message>
    <message>
        <source>not met</source>
        <translation>충족되지 않음</translation>
    </message>
    <message>
        <source>The --allow-write flag on the command line</source>
        <translation>명령줄의 --allow-write 플래그</translation>
    </message>
    <message>
        <source>given per process</source>
        <translation>프로세스별로 지정</translation>
    </message>
    <message>
        <source>This admin never passes it.</source>
        <translation>이 관리 화면은 이 플래그를 전달하지 않습니다.</translation>
    </message>
    <message>
        <source>The stdio transport</source>
        <translation>stdio 전송</translation>
    </message>
    <message>
        <source>met, the default is stdio</source>
        <translation>충족됨, 기본값은 stdio</translation>
    </message>
    <message>
        <source>default is %transport, which never carries writes</source>
        <translation>기본값은 %transport이며, 이 전송은 쓰기를 처리하지 않음</translation>
    </message>
    <message>
        <source>Write account</source>
        <translation>쓰기 계정</translation>
    </message>
    <message>
        <source>none</source>
        <translation>없음</translation>
    </message>
    <message>
        <source>A server started from the command line with --allow-write registers the write tools and acts as the write account, within its roles and policies. Servers started by this admin (console, settings, self-test) never do.</source>
        <translation>명령줄에서 --allow-write로 시작한 서버는 쓰기 도구를 등록하고 쓰기 계정으로서 해당 역할과 정책의 범위 안에서 작동합니다. 이 관리 화면에서 시작한 서버(콘솔, 설정, 자체 테스트)는 그렇게 하지 않습니다.</translation>
    </message>
    <message>
        <source>No log yet</source>
        <translation>아직 로그 없음</translation>
    </message>
    <message>
        <source>%count AUDIT</source>
        <translation>AUDIT %count개</translation>
    </message>
    <message>
        <source>File</source>
        <translation>파일</translation>
    </message>
    <message>
        <source>A server started by the web server cannot write to it; it runs, but does not log.</source>
        <translation>웹 서버가 시작한 서버는 이 로그에 쓸 수 없습니다. 서버는 실행되지만 로그를 기록하지 않습니다.</translation>
    </message>
    <message>
        <source>Not writable for the web server</source>
        <translation>웹 서버에서 쓸 수 없음</translation>
    </message>
    <message>
        <source>Last write</source>
        <translation>마지막 쓰기</translation>
    </message>
    <message>
        <source>Entries</source>
        <translation>항목</translation>
    </message>
    <message>
        <source>%info info, %warning warnings, %error errors</source>
        <translation>정보 %info개, 경고 %warning개, 오류 %error개</translation>
    </message>
    <message>
        <source>Open the log</source>
        <translation>로그 열기</translation>
    </message>
    <message>
        <source>When</source>
        <translation>시간</translation>
    </message>
    <message>
        <source>by the cronjob</source>
        <translation>크론 작업에서</translation>
    </message>
    <message>
        <source>from the command line</source>
        <translation>명령줄에서</translation>
    </message>
    <message>
        <source>from this admin</source>
        <translation>이 관리 화면에서</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>결과</translation>
    </message>
    <message>
        <source>%ok checks passed, %failed failed, in %seconds s</source>
        <translation>검사 %ok개 통과, %failed개 실패, %seconds s 소요</translation>
    </message>
    <message>
        <source>No self-test has been run from this page yet.</source>
        <translation>이 페이지에서 아직 자체 테스트를 실행하지 않았습니다.</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>자체 테스트 실행</translation>
    </message>
    <message>
        <source>Connect an MCP client</source>
        <translation>MCP 클라이언트 연결</translation>
    </message>
    <message>
        <source>Let your MCP client start the server with one of these commands, on this server and as a user who can read the installation. The server starts read-only over stdio and reports runtime state of the chosen siteaccess.</source>
        <translation>MCP 클라이언트가 이 서버에서, 설치를 읽을 수 있는 사용자로 다음 명령 중 하나를 사용하여 서버를 시작하도록 하십시오. 서버는 stdio를 통해 읽기 전용으로 시작되며 선택한 사이트 액세스의 런타임 상태를 보고합니다.</translation>
    </message>
    <message>
        <source>Each entry shows the command line and the same server as JSON client configuration. Where this configuration goes depends on the MCP client.</source>
        <translation>각 항목에는 명령줄과 같은 서버의 JSON 클라이언트 구성이 표시됩니다. 이 구성을 넣을 위치는 MCP 클라이언트에 따라 다릅니다.</translation>
    </message>
    <message>
        <source>For write access, register a second server with --allow-write appended to the command. It acts as the write account %account, and every completed write is logged as an AUDIT line.</source>
        <translation>쓰기 액세스가 필요하면 명령에 --allow-write를 덧붙인 두 번째 서버를 등록하십시오. 이 서버는 쓰기 계정 %account(으)로 작동하며, 완료된 모든 쓰기는 AUDIT 줄로 기록됩니다.</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess. Add one to [Security] AllowedSiteAccesses in settings/override/expmcp.ini.append.php.</source>
        <translation>허용 목록이 비어 있으므로 서버가 모든 사이트 액세스를 거부합니다. settings/override/expmcp.ini.append.php의 [Security] AllowedSiteAccesses에 사이트 액세스를 추가하십시오.</translation>
    </message>
    <message>
        <source>These settings still come from ezmcp.ini, the settings file of the extension before it was renamed to expmcp. Rename the files to expmcp.ini.append.php; until then they are read while [Compatibility] LegacySettings is enabled.</source>
        <translation>이 설정은 아직 expmcp로 이름이 바뀌기 전 확장의 설정 파일인 ezmcp.ini에서 가져오고 있습니다. 파일 이름을 expmcp.ini.append.php로 바꾸십시오. 그때까지는 [Compatibility] LegacySettings가 사용하도록 설정되어 있는 동안 이 파일을 읽습니다.</translation>
    </message>
    <message>
        <source>What to ask</source>
        <translation>질문 예시</translation>
    </message>
    <message>
        <source>Which file sets SiteDesign for the admin siteaccess, and what does it resolve to?</source>
        <translation>admin 사이트 액세스의 SiteDesign은 어느 파일에서 설정되며, 어떤 값으로 확인됩니까?</translation>
    </message>
    <message>
        <source>Which template renders the full view of a folder, and which override wins?</source>
        <translation>폴더의 전체 보기를 렌더링하는 템플릿은 무엇이며, 어느 재정의가 적용됩니까?</translation>
    </message>
    <message>
        <source>Describe the attributes of the article class.</source>
        <translation>article 클래스의 속성을 설명하십시오.</translation>
    </message>
    <message>
        <source>What is below node 2, two levels deep?</source>
        <translation>노드 2 아래 두 수준까지 무엇이 있습니까?</translation>
    </message>
    <message>
        <source>Why may the Editors group not create a folder under the media library?</source>
        <translation>Editors 그룹이 미디어 라이브러리 아래에 폴더를 만들 수 없는 이유는 무엇입니까?</translation>
    </message>
    <message>
        <source>Show the last errors in var/log/error.log.</source>
        <translation>var/log/error.log의 최근 오류를 표시하십시오.</translation>
    </message>
    <message>
        <source>Try a tool in the console</source>
        <translation>콘솔에서 도구 사용해 보기</translation>
    </message>
    <message>
        <source>All tools</source>
        <translation>모든 도구</translation>
    </message>
    <message>
        <source>Generated service tools</source>
        <translation>생성된 서비스 도구</translation>
    </message>
    <message>
        <source>Generated service tools (off)</source>
        <translation>생성된 서비스 도구(사용 안 함)</translation>
    </message>
    <message>
        <source>Profile %profile (%source). Read identity of the services: %user. Personal data redacted: %redact. Role write: %role.</source>
        <translation>프로필 %profile(%source). 서비스의 읽기 ID: %user. 개인 데이터 마스킹: %redact. 역할 쓰기: %role.</translation>
    </message>
    <message>
        <source>Profiles and tools</source>
        <translation>프로필 및 도구</translation>
    </message>
    <message>
        <source>Tool profile, %count tools</source>
        <translation>도구 프로필, 도구 %count개</translation>
    </message>
    <message>
        <source>allowed</source>
        <translation>허용됨</translation>
    </message>
    <message>
        <source>no</source>
        <translation>아니요</translation>
    </message>
    <message>
        <source>refused</source>
        <translation>거부됨</translation>
    </message>
    <message>
        <source>yes</source>
        <translation>예</translation>
    </message>
</context>
<context>
    <name>extension/mcp/dataset</name>
    <message>
        <source>Exports an anonymized dataset of this installation as a ZIP package: the content a rule file selects, with every attribute value replaced unless the rule file keeps it, plus classes, sections, states, languages and roles. The export only reads; it writes the package below the var directory. Start with a dry run: it selects and counts, and writes nothing.</source>
        <translation>이 설치의 익명화된 데이터 세트를 ZIP 패키지로 내보냅니다. 규칙 파일이 선택한 콘텐츠가 포함되며, 규칙 파일에서 유지하지 않는 한 모든 속성 값이 대체됩니다. 클래스, 섹션, 상태, 언어 및 역할도 포함됩니다. 내보내기는 읽기만 하며 패키지를 var 디렉터리 아래에 씁니다. 먼저 모의 실행으로 시작하십시오. 모의 실행은 선택하고 개수를 세기만 하고 아무것도 쓰지 않습니다.</translation>
    </message>
    <message>
        <source>The dataset export is off: [Dataset] AllowExport is not true in expmcp.ini.</source>
        <translation>데이터 세트 내보내기가 해제되어 있습니다. expmcp.ini에서 [Dataset] AllowExport가 true가 아닙니다.</translation>
    </message>
    <message>
        <source>New export</source>
        <translation>새 내보내기</translation>
    </message>
    <message>
        <source>A package with leak findings is never built from here. Dismiss a false positive in the rule file ([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[]); only an operator on the command line can override the scan.</source>
        <translation>유출 검사 결과가 있는 패키지는 여기에서 만들어지지 않습니다. 오탐지는 규칙 파일([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[])에서 제외하십시오. 스캔을 무시하는 것은 명령줄에서 운영자만 할 수 있습니다.</translation>
    </message>
    <message>
        <source>Rule file</source>
        <translation>규칙 파일</translation>
    </message>
    <message>
        <source>missing</source>
        <translation>없음</translation>
    </message>
    <message>
        <source>Dry run</source>
        <translation>모의 실행</translation>
    </message>
    <message>
        <source>Export</source>
        <translation>내보내기</translation>
    </message>
    <message>
        <source>Each request works for up to %seconds seconds; a longer run is continued with the Continue button. Packages are written to %dir and deleted after %hours hours.</source>
        <translation>각 요청은 최대 %seconds초 동안 작동하며, 더 긴 실행은 계속 단추로 이어서 진행합니다. 패키지는 %dir에 기록되며 %hours시간 후에 삭제됩니다.</translation>
    </message>
    <message>
        <source>No rule file is configured. List the rule files the export may use in [Dataset] RuleFiles[] of expmcp.ini.</source>
        <translation>구성된 규칙 파일이 없습니다. 내보내기에서 사용할 수 있는 규칙 파일을 expmcp.ini의 [Dataset] RuleFiles[]에 나열하십시오.</translation>
    </message>
    <message>
        <source>Run %run</source>
        <translation>실행 %run</translation>
    </message>
    <message>
        <source>In progress</source>
        <translation>진행 중</translation>
    </message>
    <message>
        <source>Package built</source>
        <translation>패키지 생성됨</translation>
    </message>
    <message>
        <source>Aborted</source>
        <translation>중단됨</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>실패</translation>
    </message>
    <message>
        <source>Mode</source>
        <translation>모드</translation>
    </message>
    <message>
        <source>leak findings allowed</source>
        <translation>유출 검사 결과 허용됨</translation>
    </message>
    <message>
        <source>Started from</source>
        <translation>시작 위치</translation>
    </message>
    <message>
        <source>Phase</source>
        <translation>단계</translation>
    </message>
    <message>
        <source>Last change</source>
        <translation>마지막 변경</translation>
    </message>
    <message>
        <source>%done of %total objects written, %percent% in all.</source>
        <translation>개체 %total개 중 %done개 작성됨, 전체 %percent%.</translation>
    </message>
    <message>
        <source>Continue</source>
        <translation>계속</translation>
    </message>
    <message>
        <source>Estimated size</source>
        <translation>예상 크기</translation>
    </message>
    <message>
        <source>Attributes in clear text</source>
        <translation>일반 텍스트 속성</translation>
    </message>
    <message>
        <source>Leak findings</source>
        <translation>유출 검사 결과</translation>
    </message>
    <message>
        <source>Cut relations</source>
        <translation>끊어진 관계</translation>
    </message>
    <message>
        <source>Rejected values</source>
        <translation>거부된 값</translation>
    </message>
    <message>
        <source>Download %file</source>
        <translation>%file 다운로드</translation>
    </message>
    <message>
        <source>The package %file is no longer in the package directory.</source>
        <translation>%file 패키지가 더 이상 패키지 디렉터리에 없습니다.</translation>
    </message>
    <message>
        <source>Counts</source>
        <translation>개수</translation>
    </message>
    <message>
        <source>Count</source>
        <translation>개수</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>값</translation>
    </message>
    <message>
        <source>Attributes exported in clear text</source>
        <translation>일반 텍스트로 내보낸 속성</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>클래스</translation>
    </message>
    <message>
        <source>Attribute</source>
        <translation>속성</translation>
    </message>
    <message>
        <source>Objects</source>
        <translation>개체</translation>
    </message>
    <message>
        <source>Reason</source>
        <translation>사유</translation>
    </message>
    <message>
        <source>Showing %shown of %total.</source>
        <translation>%total개 중 %shown개를 표시합니다.</translation>
    </message>
    <message>
        <source>None: every attribute value was replaced.</source>
        <translation>없음: 모든 속성 값이 대체되었습니다.</translation>
    </message>
    <message>
        <source>Location</source>
        <translation>위치</translation>
    </message>
    <message>
        <source>Kind</source>
        <translation>종류</translation>
    </message>
    <message>
        <source>Masked</source>
        <translation>마스킹됨</translation>
    </message>
    <message>
        <source>No leak findings.</source>
        <translation>유출 검사 결과가 없습니다.</translation>
    </message>
    <message>
        <source>From object</source>
        <translation>원본 개체</translation>
    </message>
    <message>
        <source>To object</source>
        <translation>대상 개체</translation>
    </message>
    <message>
        <source>Object</source>
        <translation>개체</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>경고</translation>
    </message>
    <message>
        <source>Recent runs</source>
        <translation>최근 실행</translation>
    </message>
    <message>
        <source>Run</source>
        <translation>실행</translation>
    </message>
    <message>
        <source>Status</source>
        <translation>상태</translation>
    </message>
    <message>
        <source>Package</source>
        <translation>패키지</translation>
    </message>
    <message>
        <source>Download</source>
        <translation>다운로드</translation>
    </message>
    <message>
        <source>No export has been run yet.</source>
        <translation>아직 실행된 내보내기가 없습니다.</translation>
    </message>
    <message>
        <source>A run id is 16 hexadecimal digits.</source>
        <translation>실행 ID는 16자리 16진수입니다.</translation>
    </message>
    <message>
        <source>Choose a rule file from [Dataset] RuleFiles[].</source>
        <translation>[Dataset] RuleFiles[]에서 규칙 파일을 선택하십시오.</translation>
    </message>
    <message>
        <source>The export did not start.</source>
        <translation>내보내기가 시작되지 않았습니다.</translation>
    </message>
    <message>
        <source>There is no export run %run.</source>
        <translation>내보내기 실행 %run이(가) 없습니다.</translation>
    </message>
</context>
<context>
    <name>extension/mcp/log</name>
    <message>
        <source>What the MCP server wrote to its log, newest first. Every completed write is an AUDIT line; they are highlighted.</source>
        <translation>MCP 서버가 로그에 기록한 내용이며 최신 항목이 먼저 표시됩니다. 완료된 모든 쓰기는 AUDIT 줄이며 강조 표시됩니다.</translation>
    </message>
    <message>
        <source>Info</source>
        <translation>정보</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>경고</translation>
    </message>
    <message>
        <source>Errors</source>
        <translation>오류</translation>
    </message>
    <message>
        <source>AUDIT lines</source>
        <translation>AUDIT 줄</translation>
    </message>
    <message>
        <source>The server has not written a log yet. It does so on its first start.</source>
        <translation>서버가 아직 로그를 기록하지 않았습니다. 처음 시작할 때 기록합니다.</translation>
    </message>
    <message>
        <source>The log exists but cannot be read by the web server.</source>
        <translation>로그가 있지만 웹 서버에서 읽을 수 없습니다.</translation>
    </message>
    <message>
        <source>The web server cannot write to the log, so servers started from the console, the settings page or the self-test run without logging. A server started from the command line logs as usual.</source>
        <translation>웹 서버가 로그에 쓸 수 없으므로 콘솔, 설정 페이지 또는 자체 테스트에서 시작한 서버는 로그 없이 실행됩니다. 명령줄에서 시작한 서버는 평소대로 로그를 기록합니다.</translation>
    </message>
    <message>
        <source>The log is large; only its end is read ([AdminSettings] LogReadBytes in expmcp.ini).</source>
        <translation>로그가 커서 끝부분만 읽습니다(expmcp.ini의 [AdminSettings] LogReadBytes).</translation>
    </message>
    <message>
        <source>Lowest level</source>
        <translation>최저 수준</translation>
    </message>
    <message>
        <source>Search</source>
        <translation>검색</translation>
    </message>
    <message>
        <source>AUDIT</source>
        <translation>AUDIT</translation>
    </message>
    <message>
        <source>Only AUDIT lines</source>
        <translation>AUDIT 줄만</translation>
    </message>
    <message>
        <source>Show</source>
        <translation>표시</translation>
    </message>
    <message>
        <source>Entries %first to %last of %total, newest first</source>
        <translation>전체 %total개 중 %first~%last번째 항목, 최신 항목 먼저</translation>
    </message>
    <message>
        <source>No entry matches.</source>
        <translation>일치하는 항목이 없습니다.</translation>
    </message>
    <message>
        <source>Newer</source>
        <translation>최신</translation>
    </message>
    <message>
        <source>Older</source>
        <translation>이전</translation>
    </message>
</context>
<context>
    <name>extension/mcp/selftest</name>
    <message>
        <source>Runs the protocol probe of the extension (tests/probe_stdio.php) against the live kernel: it starts the server read-only and checks it against the tool contract tests/acceptance-cases.json: the handshake, the registered tools, every case of the contract and that the write gate is closed. Tools the contract excludes from positive cases are listed as skipped, with the reason. It takes a few seconds and runs at low priority.</source>
        <translation>확장의 프로토콜 검사(tests/probe_stdio.php)를 실행 중인 커널에 대해 실행합니다. 서버를 읽기 전용으로 시작하고 도구 계약 tests/acceptance-cases.json에 따라 핸드셰이크, 등록된 도구, 계약의 모든 사례 및 쓰기 허용 조건이 닫혀 있는지를 검사합니다. 계약에서 긍정 사례에서 제외한 도구는 건너뜀으로 표시되며 이유가 함께 표시됩니다. 몇 초 정도 걸리며 낮은 우선순위로 실행됩니다.</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>자체 테스트 실행</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to test.</source>
        <translation>허용 목록이 비어 있으므로 테스트할 사이트 액세스가 없습니다.</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>결과</translation>
    </message>
    <message>
        <source>Last result</source>
        <translation>마지막 결과</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>통과</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>실패</translation>
    </message>
    <message>
        <source>Timed out</source>
        <translation>시간 초과</translation>
    </message>
    <message>
        <source>Checks passed</source>
        <translation>통과한 검사</translation>
    </message>
    <message>
        <source>Checks failed</source>
        <translation>실패한 검사</translation>
    </message>
    <message>
        <source>Checks skipped</source>
        <translation>건너뛴 검사</translation>
    </message>
    <message>
        <source>Duration</source>
        <translation>소요 시간</translation>
    </message>
    <message>
        <source>Exit code: %code</source>
        <translation>종료 코드: %code</translation>
    </message>
    <message>
        <source>The probe or the PHP command line binary is missing.</source>
        <translation>검사 스크립트 또는 PHP 명령줄 실행 파일이 없습니다.</translation>
    </message>
</context>
<context>
    <name>extension/mcp/settings</name>
    <message>
        <source>expmcp.ini as the server itself resolves it on each allowed siteaccess, with the file every value comes from. The values are read by the server tool exp_ini_resolve, started for that siteaccess.</source>
        <translation>허용된 각 사이트 액세스에서 서버 자체가 확인한 expmcp.ini이며, 각 값의 출처 파일이 함께 표시됩니다. 값은 해당 사이트 액세스에 대해 시작한 서버 도구 exp_ini_resolve가 읽습니다.</translation>
    </message>
    <message>
        <source>Resolve again</source>
        <translation>다시 확인</translation>
    </message>
    <message>
        <source>The values below come from expmcp.ini only. On this siteaccess these settings are still taken from an old ezmcp.ini and apply as well:</source>
        <translation>아래 값은 expmcp.ini에서만 가져온 것입니다. 이 사이트 액세스에서는 다음 설정을 여전히 이전 ezmcp.ini에서 가져오며 이 설정도 적용됩니다:</translation>
    </message>
    <message>
        <source>Resolving starts the server for each siteaccess and needs the policy mcp/console. Shown is what was resolved last.</source>
        <translation>확인하면 각 사이트 액세스에 대해 서버가 시작되며 mcp/console 정책이 필요합니다. 마지막으로 확인된 결과가 표시됩니다.</translation>
    </message>
    <message>
        <source>Not resolved yet</source>
        <translation>아직 확인되지 않음</translation>
    </message>
    <message>
        <source>outdated</source>
        <translation>오래됨</translation>
    </message>
    <message>
        <source>A result is kept for %seconds seconds, or until an INI file changes.</source>
        <translation>결과는 %seconds초 동안 또는 INI 파일이 변경될 때까지 보관됩니다.</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to resolve the settings for.</source>
        <translation>허용 목록이 비어 있으므로 설정을 확인할 사이트 액세스가 없습니다.</translation>
    </message>
    <message>
        <source>Siteaccess %siteaccess</source>
        <translation>사이트 액세스 %siteaccess</translation>
    </message>
    <message>
        <source>Resolved</source>
        <translation>확인됨</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>실패</translation>
    </message>
    <message>
        <source>kept from %time</source>
        <translation>%time부터 보관됨</translation>
    </message>
    <message>
        <source>just now, %ms ms</source>
        <translation>방금, %ms ms</translation>
    </message>
    <message>
        <source>Setting</source>
        <translation>설정</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>값</translation>
    </message>
    <message>
        <source>Defined in</source>
        <translation>정의 위치</translation>
    </message>
    <message>
        <source>empty list</source>
        <translation>빈 목록</translation>
    </message>
    <message>
        <source>empty</source>
        <translation>비어 있음</translation>
    </message>
</context>
<context>
    <name>extension/mcp/tools</name>
    <message>
        <source>Read-only</source>
        <translation>읽기 전용</translation>
    </message>
    <message>
        <source>required</source>
        <translation>필수</translation>
    </message>
    <message>
        <source>Every tool the server registers, with the description and the input schema the AI client receives. The list is read from the server and its tool classes, so it always matches the installed version.</source>
        <translation>서버가 등록하는 모든 도구와 AI 클라이언트가 받는 설명 및 입력 스키마입니다. 목록은 서버와 해당 도구 클래스에서 읽으므로 항상 설치된 버전과 일치합니다.</translation>
    </message>
    <message>
        <source>Registered on %siteaccess, %time</source>
        <translation>%siteaccess에 등록됨, %time</translation>
    </message>
    <message>
        <source>Which tools a running server really registers is shown here after the console, the settings page or the self-test has started it once.</source>
        <translation>실행 중인 서버가 실제로 등록하는 도구는 콘솔, 설정 페이지 또는 자체 테스트에서 서버를 한 번 시작한 후 여기에 표시됩니다.</translation>
    </message>
    <message>
        <source>Write, gated</source>
        <translation>쓰기, 제한됨</translation>
    </message>
    <message>
        <source>registered on %siteaccess</source>
        <translation>%siteaccess에 등록됨</translation>
    </message>
    <message>
        <source>absent on %siteaccess (gate closed)</source>
        <translation>%siteaccess에 없음(허용 조건 미충족)</translation>
    </message>
    <message>
        <source>missing on %siteaccess</source>
        <translation>%siteaccess에서 누락됨</translation>
    </message>
    <message>
        <source>Run in the console</source>
        <translation>콘솔에서 실행</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>클래스</translation>
    </message>
    <message>
        <source>Argument</source>
        <translation>인수</translation>
    </message>
    <message>
        <source>Type</source>
        <translation>유형</translation>
    </message>
    <message>
        <source>Description</source>
        <translation>설명</translation>
    </message>
    <message>
        <source>One of</source>
        <translation>다음 중 하나</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>기본값</translation>
    </message>
    <message>
        <source>No arguments.</source>
        <translation>인수가 없습니다.</translation>
    </message>
    <message>
        <source>Input schema as JSON</source>
        <translation>JSON 형식의 입력 스키마</translation>
    </message>
    <message>
        <source>%count tools, %active registered by %profile</source>
        <translation>도구 %count개, %profile에서 %active개 등록</translation>
    </message>
    <message>
        <source>A server registers one profile: [Tools] Profile in expmcp.ini, or the --profile option of the server. [Tools] Enabled[] adds tools to it, Disabled[] removes them. Write tools also need the write gate, the generated tools [Services] Enabled.</source>
        <translation>서버는 하나의 프로필을 등록합니다. expmcp.ini의 [Tools] Profile 또는 서버의 --profile 옵션으로 지정합니다. [Tools] Enabled[]는 도구를 추가하고 Disabled[]는 제거합니다. 쓰기 도구에는 쓰기 허용 조건도 필요하며, 생성된 도구에는 [Services] Enabled가 필요합니다.</translation>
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
        <translation>생성된 서비스 도구</translation>
    </message>
    <message>
        <source>Generated service tools, read</source>
        <translation>생성된 서비스 도구, 읽기</translation>
    </message>
    <message>
        <source>Generated service tools, write</source>
        <translation>생성된 서비스 도구, 쓰기</translation>
    </message>
    <message>
        <source>Native read-only tools</source>
        <translation>기본 제공 읽기 전용 도구</translation>
    </message>
    <message>
        <source>Native tools</source>
        <translation>기본 제공 도구</translation>
    </message>
    <message>
        <source>Native write tools, behind the write gate</source>
        <translation>쓰기 허용 조건이 적용되는 기본 제공 쓰기 도구</translation>
    </message>
    <message>
        <source>One tool per expservices service, exp_svc_&lt;domain&gt;_&lt;method&gt;. Read services run as [Services] ServiceUserLogin; write services only behind the write gate and when listed in [Services] AllowedWriteServices[].</source>
        <translation>expservices 서비스마다 도구 하나(exp_svc_&lt;domain&gt;_&lt;method&gt;)가 생성됩니다. 읽기 서비스는 [Services] ServiceUserLogin으로 실행되며, 쓰기 서비스는 쓰기 허용 조건을 충족하고 [Services] AllowedWriteServices[]에 나열된 경우에만 실행됩니다.</translation>
    </message>
    <message>
        <source>Profile</source>
        <translation>프로필</translation>
    </message>
    <message>
        <source>Profiles</source>
        <translation>프로필</translation>
    </message>
    <message>
        <source>Read</source>
        <translation>읽기</translation>
    </message>
    <message>
        <source>Registered by the profile %profile</source>
        <translation>%profile 프로필에서 등록됨</translation>
    </message>
    <message>
        <source>The extension expservices is not active, so there are no generated tools.</source>
        <translation>expservices 확장이 활성 상태가 아니므로 생성된 도구가 없습니다.</translation>
    </message>
    <message>
        <source>Write</source>
        <translation>작성</translation>
    </message>
    <message>
        <source>[Services] Enabled is not true: no generated tool is registered.</source>
        <translation>[Services] Enabled가 true가 아닙니다. 생성된 도구가 등록되지 않습니다.</translation>
    </message>
    <message>
        <source>configured</source>
        <translation>구성됨</translation>
    </message>
    <message>
        <source>in profile %profile</source>
        <translation>%profile 프로필에 포함</translation>
    </message>
    <message>
        <source>not registered: %reason</source>
        <translation>등록되지 않음: %reason</translation>
    </message>
    <message>
        <source>registered</source>
        <translation>등록됨</translation>
    </message>
    <message>
        <source>shown</source>
        <translation>표시됨</translation>
    </message>
</context>
</TS>
