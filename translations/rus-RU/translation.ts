<?xml version="1.0" encoding="utf-8"?>
<!DOCTYPE TS>
<TS version="2.0" language="ru_RU">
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
        <translation>Консоль</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>Доступ к сайту</translation>
    </message>
    <message>
        <source>Copied</source>
        <translation>Скопировано</translation>
    </message>
    <message>
        <source>MCP server</source>
        <translation>Сервер MCP</translation>
    </message>
    <message>
        <source>Log</source>
        <translation>Протокол</translation>
    </message>
    <message>
        <source>Copy</source>
        <translation>Копировать</translation>
    </message>
    <message>
        <source>Dashboard</source>
        <translation>Панель мониторинга</translation>
    </message>
    <message>
        <source>Tools</source>
        <translation>Инструменты</translation>
    </message>
    <message>
        <source>Settings</source>
        <translation>Параметры</translation>
    </message>
    <message>
        <source>Self-test</source>
        <translation>Самопроверка</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess is not on the allowlist of expmcp.ini.</source>
        <translation>Доступа к сайту %siteaccess нет в списке разрешенных в expmcp.ini.</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess uses another database than this administration; its console and self-test run in its own administration.</source>
        <translation>Доступ к сайту %siteaccess использует другую базу данных, чем этот интерфейс администратора; его консоль и самопроверка запускаются в его собственном интерфейсе администратора.</translation>
    </message>
    <message>
        <source>The server process could not be started.</source>
        <translation>Не удалось запустить процесс сервера.</translation>
    </message>
    <message>
        <source>No PHP command line binary was found. Set [AdminSettings] PhpBinary in expmcp.ini.</source>
        <translation>Исполняемый файл PHP для командной строки не найден. Укажите [AdminSettings] PhpBinary в expmcp.ini.</translation>
    </message>
    <message>
        <source>The server script is missing.</source>
        <translation>Скрипт сервера отсутствует.</translation>
    </message>
    <message>
        <source>The server closed its input before the request was sent.</source>
        <translation>Сервер закрыл свой ввод до отправки запроса.</translation>
    </message>
    <message>
        <source>No answer to %method within %seconds seconds.</source>
        <translation>Нет ответа на %method в течение %seconds с.</translation>
    </message>
    <message>
        <source>The server ended before it answered %method.</source>
        <translation>Сервер завершил работу, не ответив на %method.</translation>
    </message>
    <message>
        <source>The server gave no usable answer to %method.</source>
        <translation>Сервер не дал пригодного ответа на %method.</translation>
    </message>
    <message>
        <source>The form token extension (ezformtoken) is not active, so nothing is run.</source>
        <translation>Расширение токена формы (ezformtoken) не активно, поэтому ничего не запускается.</translation>
    </message>
    <message>
        <source>Dataset export</source>
        <translation>Экспорт набора данных</translation>
    </message>
</context>
<context>
    <name>extension/mcp/console</name>
    <message>
        <source>Run a read-only tool exactly as an AI client would: the server is started for the chosen siteaccess, answers the handshake and one tools/call, and stops again. Write tools are not available here; the server is started without --allow-write.</source>
        <translation>Запустить инструмент только для чтения точно так же, как это сделал бы ИИ-клиент: сервер запускается для выбранного доступа к сайту, отвечает на рукопожатие и один вызов tools/call и снова останавливается. Инструменты записи здесь недоступны: сервер запускается без --allow-write.</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess.</source>
        <translation>Список разрешенных пуст, поэтому сервер отклоняет любой доступ к сайту.</translation>
    </message>
    <message>
        <source>Tool</source>
        <translation>Инструмент</translation>
    </message>
    <message>
        <source>Arguments from</source>
        <translation>Аргументы из</translation>
    </message>
    <message>
        <source>The fields</source>
        <translation>Поля</translation>
    </message>
    <message>
        <source>JSON</source>
        <translation>JSON</translation>
    </message>
    <message>
        <source>(not set)</source>
        <translation>(не задано)</translation>
    </message>
    <message>
        <source>Separate values with commas, or write a JSON list.</source>
        <translation>Разделяйте значения запятыми или запишите список JSON.</translation>
    </message>
    <message>
        <source>This tool takes no arguments.</source>
        <translation>Этот инструмент не принимает аргументов.</translation>
    </message>
    <message>
        <source>Arguments as JSON (used when JSON is chosen above)</source>
        <translation>Аргументы в формате JSON (используются, если выше выбран JSON)</translation>
    </message>
    <message>
        <source>Run %tool</source>
        <translation>Запустить %tool</translation>
    </message>
    <message>
        <source>Stops after %seconds seconds.</source>
        <translation>Останавливается через %seconds с.</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>Результат</translation>
    </message>
    <message>
        <source>No answer</source>
        <translation>Нет ответа</translation>
    </message>
    <message>
        <source>Tool error</source>
        <translation>Ошибка инструмента</translation>
    </message>
    <message>
        <source>OK</source>
        <translation>ОК</translation>
    </message>
    <message>
        <source>tools/call</source>
        <translation>tools/call</translation>
    </message>
    <message>
        <source>Start to stop</source>
        <translation>От запуска до остановки</translation>
    </message>
    <message>
        <source>Answer</source>
        <translation>Ответ</translation>
    </message>
    <message>
        <source>Tools registered</source>
        <translation>Зарегистрировано инструментов</translation>
    </message>
    <message>
        <source>Copy the result</source>
        <translation>Скопировать результат</translation>
    </message>
    <message>
        <source>The answer is long; only its beginning is shown.</source>
        <translation>Ответ длинный; показано только его начало.</translation>
    </message>
    <message>
        <source>Request and process</source>
        <translation>Запрос и процесс</translation>
    </message>
    <message>
        <source>Server %name %version, protocol %protocol</source>
        <translation>Сервер %name %version, протокол %protocol</translation>
    </message>
    <message>
        <source>Command</source>
        <translation>Команда</translation>
    </message>
    <message>
        <source>Standard error</source>
        <translation>Стандартный поток ошибок</translation>
    </message>
    <message>
        <source>Not a number.</source>
        <translation>Не число.</translation>
    </message>
    <message>
        <source>Not a JSON list.</source>
        <translation>Не список JSON.</translation>
    </message>
    <message>
        <source>Not a JSON object.</source>
        <translation>Не объект JSON.</translation>
    </message>
    <message>
        <source>There is no tool %tool.</source>
        <translation>Инструмента %tool не существует.</translation>
    </message>
    <message>
        <source>%tool is a write tool. The console runs read-only tools only, and the server it starts has no write tools.</source>
        <translation>%tool — инструмент записи. Консоль запускает только инструменты для чтения, и у запускаемого ею сервера нет инструментов записи.</translation>
    </message>
    <message>
        <source>The arguments are not a JSON object.</source>
        <translation>Аргументы не являются объектом JSON.</translation>
    </message>
    <message>
        <source>Some arguments are not valid.</source>
        <translation>Некоторые аргументы недопустимы.</translation>
    </message>
</context>
<context>
    <name>extension/mcp/dashboard</name>
    <message>
        <source>HTTP transport</source>
        <translation>Транспорт HTTP</translation>
    </message>
    <message>
        <source>On, with bearer token and Host/Origin check</source>
        <translation>Включен, с токеном-носителем и проверкой Host/Origin</translation>
    </message>
    <message>
        <source>On without a bearer token</source>
        <translation>Включен без токена-носителя</translation>
    </message>
    <message>
        <source>Off ([TransportSettings] AllowHttp=false)</source>
        <translation>Выключен ([TransportSettings] AllowHttp=false)</translation>
    </message>
    <message>
        <source>expmcp lets an AI client (any MCP client) inspect this installation through the Model Context Protocol: resolved settings, content, classes, templates, roles and logs. The client starts the server itself, on this machine, for one siteaccess.</source>
        <translation>expmcp позволяет ИИ-клиенту (любому клиенту MCP) просматривать эту установку через Model Context Protocol: итоговые параметры, содержимое, классы, шаблоны, роли и журналы. Клиент сам запускает сервер на этом компьютере для одного доступа к сайту.</translation>
    </message>
    <message>
        <source>Overview</source>
        <translation>Обзор</translation>
    </message>
    <message>
        <source>Missing</source>
        <translation>Отсутствует</translation>
    </message>
    <message>
        <source>Read-only tools</source>
        <translation>Инструменты только для чтения</translation>
    </message>
    <message>
        <source>Write tools (gated)</source>
        <translation>Инструменты записи (с защитой)</translation>
    </message>
    <message>
        <source>Allowed siteaccesses</source>
        <translation>Разрешенные доступы к сайту</translation>
    </message>
    <message>
        <source>%met of 3</source>
        <translation>%met из 3</translation>
    </message>
    <message>
        <source>Closed</source>
        <translation>Закрытые</translation>
    </message>
    <message>
        <source>Write gate conditions met</source>
        <translation>Выполнено условий защиты записи</translation>
    </message>
    <message>
        <source>Write gate</source>
        <translation>Допуск к записи</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>Пройдено</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>Не удалось</translation>
    </message>
    <message>
        <source>Last self-test</source>
        <translation>Последняя самопроверка</translation>
    </message>
    <message>
        <source>Server software</source>
        <translation>Серверное ПО</translation>
    </message>
    <message>
        <source>Installed</source>
        <translation>Установлено</translation>
    </message>
    <message>
        <source>Not installed</source>
        <translation>Не установлено</translation>
    </message>
    <message>
        <source>SDK</source>
        <translation>SDK</translation>
    </message>
    <message>
        <source>Autoloader</source>
        <translation>Автозагрузчик</translation>
    </message>
    <message>
        <source>%count packages</source>
        <translation>Пакетов: %count</translation>
    </message>
    <message>
        <source>None found. Run composer install in the installation root.</source>
        <translation>Не найдено. Выполните composer install в корневом каталоге установки.</translation>
    </message>
    <message>
        <source>Server</source>
        <translation>Сервер</translation>
    </message>
    <message>
        <source>Entry point</source>
        <translation>Точка входа</translation>
    </message>
    <message>
        <source>PHP binary</source>
        <translation>Исполняемый файл PHP</translation>
    </message>
    <message>
        <source>None found</source>
        <translation>Не найден</translation>
    </message>
    <message>
        <source>Transport</source>
        <translation>Транспорт</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>По умолчанию</translation>
    </message>
    <message>
        <source>the client starts the server and talks to it over stdin and stdout; no network port is opened.</source>
        <translation>клиент запускает сервер и обменивается с ним данными через stdin и stdout; сетевой порт не открывается.</translation>
    </message>
    <message>
        <source>streamable HTTP; keep it behind a reverse proxy that checks credentials.</source>
        <translation>потоковый HTTP; держите его за обратным прокси, который проверяет учетные данные.</translation>
    </message>
    <message>
        <source>HTTP host</source>
        <translation>Хост HTTP</translation>
    </message>
    <message>
        <source>HTTP port</source>
        <translation>Порт HTTP</translation>
    </message>
    <message>
        <source>HTTP path</source>
        <translation>Путь HTTP</translation>
    </message>
    <message>
        <source>Responses</source>
        <translation>Ответы</translation>
    </message>
    <message>
        <source>Plain JSON</source>
        <translation>Обычный JSON</translation>
    </message>
    <message>
        <source>with sessions</source>
        <translation>с сеансами</translation>
    </message>
    <message>
        <source>Siteaccesses</source>
        <translation>Доступы к сайту</translation>
    </message>
    <message>
        <source>The extension is active on %active of %total siteaccesses. The server only runs for a siteaccess on the allowlist ([Security] AllowedSiteAccesses), even for read-only tools.</source>
        <translation>Расширение активно в доступах к сайту: %active из %total. Сервер запускается только для доступа к сайту из списка разрешенных ([Security] AllowedSiteAccesses), даже для инструментов только для чтения.</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>Доступ к сайту</translation>
    </message>
    <message>
        <source>Extension</source>
        <translation>Расширение</translation>
    </message>
    <message>
        <source>Allowlist</source>
        <translation>Список разрешенных</translation>
    </message>
    <message>
        <source>this page</source>
        <translation>эта страница</translation>
    </message>
    <message>
        <source>Active everywhere</source>
        <translation>Активно везде</translation>
    </message>
    <message>
        <source>Access extension</source>
        <translation>Расширение доступа</translation>
    </message>
    <message>
        <source>Inactive</source>
        <translation>Неактивно</translation>
    </message>
    <message>
        <source>Allowed</source>
        <translation>Одобрено</translation>
    </message>
    <message>
        <source>Not allowed</source>
        <translation>Не одобрено</translation>
    </message>
    <message>
        <source>Siteaccesses where the extension is inactive and that are not allowed are not listed.</source>
        <translation>Доступы к сайту, где расширение неактивно и которые не разрешены, не показаны.</translation>
    </message>
    <message>
        <source>Can be opened with --allow-write</source>
        <translation>Можно открыть с помощью --allow-write</translation>
    </message>
    <message>
        <source>Write tools are registered only when all three conditions hold. Otherwise they do not exist for the client.</source>
        <translation>Инструменты записи регистрируются, только если выполнены все три условия. Иначе для клиента их не существует.</translation>
    </message>
    <message>
        <source>[Security] AllowWrite=true in expmcp.ini</source>
        <translation>[Security] AllowWrite=true в expmcp.ini</translation>
    </message>
    <message>
        <source>met</source>
        <translation>выполнено</translation>
    </message>
    <message>
        <source>not met</source>
        <translation>не выполнено</translation>
    </message>
    <message>
        <source>The --allow-write flag on the command line</source>
        <translation>Флаг --allow-write в командной строке</translation>
    </message>
    <message>
        <source>given per process</source>
        <translation>задается для каждого процесса</translation>
    </message>
    <message>
        <source>This admin never passes it.</source>
        <translation>Этот интерфейс администратора никогда его не передает.</translation>
    </message>
    <message>
        <source>The stdio transport</source>
        <translation>Транспорт stdio</translation>
    </message>
    <message>
        <source>met, the default is stdio</source>
        <translation>выполнено, по умолчанию используется stdio</translation>
    </message>
    <message>
        <source>default is %transport, which never carries writes</source>
        <translation>по умолчанию используется %transport, который никогда не передает запись</translation>
    </message>
    <message>
        <source>Write account</source>
        <translation>Учетная запись для записи</translation>
    </message>
    <message>
        <source>none</source>
        <translation>нет</translation>
    </message>
    <message>
        <source>A server started from the command line with --allow-write registers the write tools and acts as the write account, within its roles and policies. Servers started by this admin (console, settings, self-test) never do.</source>
        <translation>Сервер, запущенный из командной строки с --allow-write, регистрирует инструменты записи и действует от имени учетной записи для записи в рамках ее ролей и правил доступа. Серверы, запущенные этим интерфейсом администратора (консоль, параметры, самопроверка), так не работают никогда.</translation>
    </message>
    <message>
        <source>No log yet</source>
        <translation>Журнала пока нет</translation>
    </message>
    <message>
        <source>%count AUDIT</source>
        <translation>Записей AUDIT: %count</translation>
    </message>
    <message>
        <source>File</source>
        <translation>Файл</translation>
    </message>
    <message>
        <source>A server started by the web server cannot write to it; it runs, but does not log.</source>
        <translation>Сервер, запущенный веб-сервером, не может писать в него; он работает, но журнал не ведет.</translation>
    </message>
    <message>
        <source>Not writable for the web server</source>
        <translation>Недоступно для записи веб-серверу</translation>
    </message>
    <message>
        <source>Last write</source>
        <translation>Последняя запись</translation>
    </message>
    <message>
        <source>Entries</source>
        <translation>Записи</translation>
    </message>
    <message>
        <source>%info info, %warning warnings, %error errors</source>
        <translation>Информации: %info, предупреждений: %warning, ошибок: %error</translation>
    </message>
    <message>
        <source>Open the log</source>
        <translation>Открыть журнал</translation>
    </message>
    <message>
        <source>When</source>
        <translation>Когда</translation>
    </message>
    <message>
        <source>by the cronjob</source>
        <translation>по заданию cron</translation>
    </message>
    <message>
        <source>from the command line</source>
        <translation>из командной строки</translation>
    </message>
    <message>
        <source>from this admin</source>
        <translation>из этой панели администратора</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>Результат</translation>
    </message>
    <message>
        <source>%ok checks passed, %failed failed, in %seconds s</source>
        <translation>Пройдено проверок: %ok, не пройдено: %failed, время: %seconds с</translation>
    </message>
    <message>
        <source>No self-test has been run from this page yet.</source>
        <translation>С этой страницы самотестирование еще не запускалось.</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>Запустить самотестирование</translation>
    </message>
    <message>
        <source>Connect an MCP client</source>
        <translation>Подключение клиента MCP</translation>
    </message>
    <message>
        <source>Let your MCP client start the server with one of these commands, on this server and as a user who can read the installation. The server starts read-only over stdio and reports runtime state of the chosen siteaccess.</source>
        <translation>Пусть ваш клиент MCP запускает сервер одной из этих команд на этом сервере от имени пользователя, который может читать установку. Сервер запускается в режиме только для чтения через stdio и сообщает состояние выбранного доступа к сайту во время работы.</translation>
    </message>
    <message>
        <source>Each entry shows the command line and the same server as JSON client configuration. Where this configuration goes depends on the MCP client.</source>
        <translation>Для каждой записи показаны командная строка и тот же сервер в виде конфигурации клиента в формате JSON. Куда помещать эту конфигурацию, зависит от клиента MCP.</translation>
    </message>
    <message>
        <source>For write access, register a second server with --allow-write appended to the command. It acts as the write account %account, and every completed write is logged as an AUDIT line.</source>
        <translation>Для доступа на запись зарегистрируйте второй сервер, добавив к команде --allow-write. Он работает от имени учетной записи для записи %account, и каждая выполненная запись заносится в журнал как строка AUDIT.</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess. Add one to [Security] AllowedSiteAccesses in settings/override/expmcp.ini.append.php.</source>
        <translation>Список разрешенных пуст, поэтому сервер отклоняет любой доступ к сайту. Добавьте доступ в [Security] AllowedSiteAccesses в settings/override/expmcp.ini.append.php.</translation>
    </message>
    <message>
        <source>These settings still come from ezmcp.ini, the settings file of the extension before it was renamed to expmcp. Rename the files to expmcp.ini.append.php; until then they are read while [Compatibility] LegacySettings is enabled.</source>
        <translation>Эти параметры по-прежнему берутся из ezmcp.ini — файла параметров расширения до его переименования в expmcp. Переименуйте файлы в expmcp.ini.append.php; до тех пор они читаются, пока включен параметр [Compatibility] LegacySettings.</translation>
    </message>
    <message>
        <source>What to ask</source>
        <translation>О чем можно спросить</translation>
    </message>
    <message>
        <source>Which file sets SiteDesign for the admin siteaccess, and what does it resolve to?</source>
        <translation>Какой файл задает SiteDesign для административного доступа к сайту и во что он преобразуется?</translation>
    </message>
    <message>
        <source>Which template renders the full view of a folder, and which override wins?</source>
        <translation>Какой шаблон отображает полный вид папки и какое переопределение имеет приоритет?</translation>
    </message>
    <message>
        <source>Describe the attributes of the article class.</source>
        <translation>Опишите атрибуты класса article.</translation>
    </message>
    <message>
        <source>What is below node 2, two levels deep?</source>
        <translation>Что находится под узлом 2 на глубину два уровня?</translation>
    </message>
    <message>
        <source>Why may the Editors group not create a folder under the media library?</source>
        <translation>Почему группа Editors не может создать папку в медиатеке?</translation>
    </message>
    <message>
        <source>Show the last errors in var/log/error.log.</source>
        <translation>Покажите последние ошибки в var/log/error.log.</translation>
    </message>
    <message>
        <source>Try a tool in the console</source>
        <translation>Попробовать инструмент в консоли</translation>
    </message>
    <message>
        <source>All tools</source>
        <translation>Все инструменты</translation>
    </message>
    <message>
        <source>Generated service tools</source>
        <translation>Созданные инструменты служб</translation>
    </message>
    <message>
        <source>Generated service tools (off)</source>
        <translation>Созданные инструменты служб (выключены)</translation>
    </message>
    <message>
        <source>Profile %profile (%source). Read identity of the services: %user. Personal data redacted: %redact. Role write: %role.</source>
        <translation>Профиль %profile (%source). Учетная запись служб для чтения: %user. Персональные данные скрыты: %redact. Роль для записи: %role.</translation>
    </message>
    <message>
        <source>Profiles and tools</source>
        <translation>Профили и инструменты</translation>
    </message>
    <message>
        <source>Tool profile, %count tools</source>
        <translation>Профиль инструментов, инструментов: %count</translation>
    </message>
    <message>
        <source>allowed</source>
        <translation>разрешено</translation>
    </message>
    <message>
        <source>no</source>
        <translation>нет</translation>
    </message>
    <message>
        <source>refused</source>
        <translation>отклонено</translation>
    </message>
    <message>
        <source>yes</source>
        <translation>да</translation>
    </message>
</context>
<context>
    <name>extension/mcp/dataset</name>
    <message>
        <source>Exports an anonymized dataset of this installation as a ZIP package: the content a rule file selects, with every attribute value replaced unless the rule file keeps it, plus classes, sections, states, languages and roles. The export only reads; it writes the package below the var directory. Start with a dry run: it selects and counts, and writes nothing.</source>
        <translation>Экспортирует анонимизированный набор данных этой установки в виде пакета ZIP: содержимое, выбранное файлом правил, где значение каждого атрибута заменено, если файл правил не сохраняет его, а также классы, секции, состояния, языки и роли. Экспорт только читает данные; пакет записывается в каталог var. Начните с пробного запуска: он выбирает и подсчитывает данные, ничего не записывая.</translation>
    </message>
    <message>
        <source>The dataset export is off: [Dataset] AllowExport is not true in expmcp.ini.</source>
        <translation>Экспорт набора данных выключен: [Dataset] AllowExport в expmcp.ini не равен true.</translation>
    </message>
    <message>
        <source>New export</source>
        <translation>Новый экспорт</translation>
    </message>
    <message>
        <source>A package with leak findings is never built from here. Dismiss a false positive in the rule file ([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[]); only an operator on the command line can override the scan.</source>
        <translation>Пакет с найденными утечками отсюда никогда не создается. Ложное срабатывание отклоните в файле правил ([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[]); обойти проверку может только оператор в командной строке.</translation>
    </message>
    <message>
        <source>Rule file</source>
        <translation>Файл правил</translation>
    </message>
    <message>
        <source>missing</source>
        <translation>отсутствует</translation>
    </message>
    <message>
        <source>Dry run</source>
        <translation>Пробный запуск</translation>
    </message>
    <message>
        <source>Export</source>
        <translation>Экспортировать</translation>
    </message>
    <message>
        <source>Each request works for up to %seconds seconds; a longer run is continued with the Continue button. Packages are written to %dir and deleted after %hours hours.</source>
        <translation>Каждый запрос работает не более %seconds с; более долгий запуск продолжается кнопкой «Продолжить». Пакеты записываются в %dir и удаляются через %hours ч.</translation>
    </message>
    <message>
        <source>No rule file is configured. List the rule files the export may use in [Dataset] RuleFiles[] of expmcp.ini.</source>
        <translation>Файл правил не настроен. Перечислите файлы правил, которые может использовать экспорт, в [Dataset] RuleFiles[] файла expmcp.ini.</translation>
    </message>
    <message>
        <source>Run %run</source>
        <translation>Запуск %run</translation>
    </message>
    <message>
        <source>In progress</source>
        <translation>Выполняется</translation>
    </message>
    <message>
        <source>Package built</source>
        <translation>Пакет создан</translation>
    </message>
    <message>
        <source>Aborted</source>
        <translation>Прервано</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>Не удалось</translation>
    </message>
    <message>
        <source>Mode</source>
        <translation>Тип</translation>
    </message>
    <message>
        <source>leak findings allowed</source>
        <translation>найденные утечки разрешены</translation>
    </message>
    <message>
        <source>Started from</source>
        <translation>Запущено из</translation>
    </message>
    <message>
        <source>Phase</source>
        <translation>Этап</translation>
    </message>
    <message>
        <source>Last change</source>
        <translation>Последнее изменение</translation>
    </message>
    <message>
        <source>%done of %total objects written, %percent% in all.</source>
        <translation>Записано объектов: %done из %total, всего %percent%.</translation>
    </message>
    <message>
        <source>Continue</source>
        <translation>Возобновить</translation>
    </message>
    <message>
        <source>Estimated size</source>
        <translation>Ориентировочный размер</translation>
    </message>
    <message>
        <source>Attributes in clear text</source>
        <translation>Атрибуты в открытом виде</translation>
    </message>
    <message>
        <source>Leak findings</source>
        <translation>Найденные утечки</translation>
    </message>
    <message>
        <source>Cut relations</source>
        <translation>Разорванные связи</translation>
    </message>
    <message>
        <source>Rejected values</source>
        <translation>Отклоненные значения</translation>
    </message>
    <message>
        <source>Download %file</source>
        <translation>Скачать %file</translation>
    </message>
    <message>
        <source>The package %file is no longer in the package directory.</source>
        <translation>Пакета %file больше нет в каталоге пакетов.</translation>
    </message>
    <message>
        <source>Counts</source>
        <translation>Счетчики</translation>
    </message>
    <message>
        <source>Count</source>
        <translation>Подсчет</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>Значение</translation>
    </message>
    <message>
        <source>Attributes exported in clear text</source>
        <translation>Атрибуты, экспортированные в открытом виде</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>Класс</translation>
    </message>
    <message>
        <source>Attribute</source>
        <translation>Атрибут</translation>
    </message>
    <message>
        <source>Objects</source>
        <translation>Объекты</translation>
    </message>
    <message>
        <source>Reason</source>
        <translation>Причина</translation>
    </message>
    <message>
        <source>Showing %shown of %total.</source>
        <translation>Показано: %shown из %total.</translation>
    </message>
    <message>
        <source>None: every attribute value was replaced.</source>
        <translation>Нет: значение каждого атрибута заменено.</translation>
    </message>
    <message>
        <source>Location</source>
        <translation>Место обнаружения</translation>
    </message>
    <message>
        <source>Kind</source>
        <translation>Тип</translation>
    </message>
    <message>
        <source>Masked</source>
        <translation>Скрыто</translation>
    </message>
    <message>
        <source>No leak findings.</source>
        <translation>Утечек не найдено.</translation>
    </message>
    <message>
        <source>From object</source>
        <translation>Из объекта</translation>
    </message>
    <message>
        <source>To object</source>
        <translation>В объект</translation>
    </message>
    <message>
        <source>Object</source>
        <translation>Объект</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>Предупреждения</translation>
    </message>
    <message>
        <source>Recent runs</source>
        <translation>Недавние запуски</translation>
    </message>
    <message>
        <source>Run</source>
        <translation>Запуск</translation>
    </message>
    <message>
        <source>Status</source>
        <translation>Статус</translation>
    </message>
    <message>
        <source>Package</source>
        <translation>Пакет</translation>
    </message>
    <message>
        <source>Download</source>
        <translation>Скачать</translation>
    </message>
    <message>
        <source>No export has been run yet.</source>
        <translation>Экспорт еще не запускался.</translation>
    </message>
    <message>
        <source>A run id is 16 hexadecimal digits.</source>
        <translation>Идентификатор запуска — 16 шестнадцатеричных цифр.</translation>
    </message>
    <message>
        <source>Choose a rule file from [Dataset] RuleFiles[].</source>
        <translation>Выберите файл правил из [Dataset] RuleFiles[].</translation>
    </message>
    <message>
        <source>The export did not start.</source>
        <translation>Экспорт не запустился.</translation>
    </message>
    <message>
        <source>There is no export run %run.</source>
        <translation>Запуска экспорта %run не существует.</translation>
    </message>
</context>
<context>
    <name>extension/mcp/log</name>
    <message>
        <source>What the MCP server wrote to its log, newest first. Every completed write is an AUDIT line; they are highlighted.</source>
        <translation>Что сервер MCP записал в свой журнал, сначала новые. Каждая выполненная запись — строка AUDIT; они выделены.</translation>
    </message>
    <message>
        <source>Info</source>
        <translation>Сведения</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>Предупреждения</translation>
    </message>
    <message>
        <source>Errors</source>
        <translation>Ошибки</translation>
    </message>
    <message>
        <source>AUDIT lines</source>
        <translation>Строки AUDIT</translation>
    </message>
    <message>
        <source>The server has not written a log yet. It does so on its first start.</source>
        <translation>Сервер еще не записывал журнал. Он начнет это делать при первом запуске.</translation>
    </message>
    <message>
        <source>The log exists but cannot be read by the web server.</source>
        <translation>Журнал существует, но веб-сервер не может его прочитать.</translation>
    </message>
    <message>
        <source>The web server cannot write to the log, so servers started from the console, the settings page or the self-test run without logging. A server started from the command line logs as usual.</source>
        <translation>Веб-сервер не может записывать в журнал, поэтому серверы, запущенные из консоли, со страницы параметров или самотестирования, работают без журналирования. Сервер, запущенный из командной строки, ведет журнал как обычно.</translation>
    </message>
    <message>
        <source>The log is large; only its end is read ([AdminSettings] LogReadBytes in expmcp.ini).</source>
        <translation>Журнал велик; читается только его конец ([AdminSettings] LogReadBytes в expmcp.ini).</translation>
    </message>
    <message>
        <source>Lowest level</source>
        <translation>Минимальный уровень</translation>
    </message>
    <message>
        <source>Search</source>
        <translation>Поиск</translation>
    </message>
    <message>
        <source>AUDIT</source>
        <translation>AUDIT</translation>
    </message>
    <message>
        <source>Only AUDIT lines</source>
        <translation>Только строки AUDIT</translation>
    </message>
    <message>
        <source>Show</source>
        <translation>Показать</translation>
    </message>
    <message>
        <source>Entries %first to %last of %total, newest first</source>
        <translation>Записи с %first по %last из %total, сначала новые</translation>
    </message>
    <message>
        <source>No entry matches.</source>
        <translation>Подходящих записей нет.</translation>
    </message>
    <message>
        <source>Newer</source>
        <translation>Более новые</translation>
    </message>
    <message>
        <source>Older</source>
        <translation>Более старые</translation>
    </message>
</context>
<context>
    <name>extension/mcp/selftest</name>
    <message>
        <source>Runs the protocol probe of the extension (tests/probe_stdio.php) against the live kernel: it starts the server read-only and checks it against the tool contract tests/acceptance-cases.json: the handshake, the registered tools, every case of the contract and that the write gate is closed. Tools the contract excludes from positive cases are listed as skipped, with the reason. It takes a few seconds and runs at low priority.</source>
        <translation>Запускает протокольную проверку расширения (tests/probe_stdio.php) на работающем ядре: она запускает сервер в режиме только для чтения и сверяет его с контрактом инструментов tests/acceptance-cases.json: подтверждение связи, зарегистрированные инструменты, каждый случай контракта и закрытость шлюза записи. Инструменты, которые контракт исключает из положительных случаев, перечислены как пропущенные с указанием причины. Проверка занимает несколько секунд и выполняется с низким приоритетом.</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>Запустить самотестирование</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to test.</source>
        <translation>Список разрешенных пуст, поэтому нет доступа к сайту для проверки.</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>Результат</translation>
    </message>
    <message>
        <source>Last result</source>
        <translation>Последний результат</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>Пройдено</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>Не удалось</translation>
    </message>
    <message>
        <source>Timed out</source>
        <translation>Превышено время ожидания</translation>
    </message>
    <message>
        <source>Checks passed</source>
        <translation>Проверок пройдено</translation>
    </message>
    <message>
        <source>Checks failed</source>
        <translation>Проверок не пройдено</translation>
    </message>
    <message>
        <source>Checks skipped</source>
        <translation>Проверок пропущено</translation>
    </message>
    <message>
        <source>Duration</source>
        <translation>Длительность</translation>
    </message>
    <message>
        <source>Exit code: %code</source>
        <translation>Код завершения: %code</translation>
    </message>
    <message>
        <source>The probe or the PHP command line binary is missing.</source>
        <translation>Отсутствует проверка или двоичный файл командной строки PHP.</translation>
    </message>
</context>
<context>
    <name>extension/mcp/settings</name>
    <message>
        <source>expmcp.ini as the server itself resolves it on each allowed siteaccess, with the file every value comes from. The values are read by the server tool exp_ini_resolve, started for that siteaccess.</source>
        <translation>expmcp.ini в том виде, как сам сервер разрешает его для каждого разрешенного доступа к сайту, с указанием файла, из которого взято каждое значение. Значения читает инструмент сервера exp_ini_resolve, запущенный для этого доступа к сайту.</translation>
    </message>
    <message>
        <source>Resolve again</source>
        <translation>Определить заново</translation>
    </message>
    <message>
        <source>The values below come from expmcp.ini only. On this siteaccess these settings are still taken from an old ezmcp.ini and apply as well:</source>
        <translation>Значения ниже взяты только из expmcp.ini. Для этого доступа к сайту эти параметры по-прежнему берутся и из старого ezmcp.ini и действуют наравне с ними:</translation>
    </message>
    <message>
        <source>Resolving starts the server for each siteaccess and needs the policy mcp/console. Shown is what was resolved last.</source>
        <translation>Определение запускает сервер для каждого доступа к сайту и требует правила доступа mcp/console. Показан результат последнего определения.</translation>
    </message>
    <message>
        <source>Not resolved yet</source>
        <translation>Еще не определено</translation>
    </message>
    <message>
        <source>outdated</source>
        <translation>устарело</translation>
    </message>
    <message>
        <source>A result is kept for %seconds seconds, or until an INI file changes.</source>
        <translation>Результат хранится %seconds с или до изменения файла INI.</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to resolve the settings for.</source>
        <translation>Список разрешенных пуст, поэтому нет доступа к сайту, для которого можно определить параметры.</translation>
    </message>
    <message>
        <source>Siteaccess %siteaccess</source>
        <translation>Доступ к сайту %siteaccess</translation>
    </message>
    <message>
        <source>Resolved</source>
        <translation>Разрешено в</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>Не удалось</translation>
    </message>
    <message>
        <source>kept from %time</source>
        <translation>сохранено с %time</translation>
    </message>
    <message>
        <source>just now, %ms ms</source>
        <translation>только что, %ms мс</translation>
    </message>
    <message>
        <source>Setting</source>
        <translation>Параметр</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>Значение</translation>
    </message>
    <message>
        <source>Defined in</source>
        <translation>Определена в</translation>
    </message>
    <message>
        <source>empty list</source>
        <translation>пустой список</translation>
    </message>
    <message>
        <source>empty</source>
        <translation>пусто</translation>
    </message>
</context>
<context>
    <name>extension/mcp/tools</name>
    <message>
        <source>Read-only</source>
        <translation>Только чтение</translation>
    </message>
    <message>
        <source>required</source>
        <translation>обязательно</translation>
    </message>
    <message>
        <source>Every tool the server registers, with the description and the input schema the AI client receives. The list is read from the server and its tool classes, so it always matches the installed version.</source>
        <translation>Каждый инструмент, который регистрирует сервер, с описанием и схемой входных данных, которую получает клиент ИИ. Список читается из сервера и классов его инструментов, поэтому всегда соответствует установленной версии.</translation>
    </message>
    <message>
        <source>Registered on %siteaccess, %time</source>
        <translation>Зарегистрировано в %siteaccess, %time</translation>
    </message>
    <message>
        <source>Which tools a running server really registers is shown here after the console, the settings page or the self-test has started it once.</source>
        <translation>Какие инструменты работающий сервер действительно регистрирует, показано здесь после того, как его однажды запустили консоль, страница параметров или самотестирование.</translation>
    </message>
    <message>
        <source>Write, gated</source>
        <translation>Запись, через шлюз</translation>
    </message>
    <message>
        <source>registered on %siteaccess</source>
        <translation>зарегистрировано в %siteaccess</translation>
    </message>
    <message>
        <source>absent on %siteaccess (gate closed)</source>
        <translation>отсутствует в %siteaccess (шлюз закрыт)</translation>
    </message>
    <message>
        <source>missing on %siteaccess</source>
        <translation>не найдено в %siteaccess</translation>
    </message>
    <message>
        <source>Run in the console</source>
        <translation>Выполнить в консоли</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>Класс</translation>
    </message>
    <message>
        <source>Argument</source>
        <translation>Аргумент</translation>
    </message>
    <message>
        <source>Type</source>
        <translation>Тип</translation>
    </message>
    <message>
        <source>Description</source>
        <translation>Описание</translation>
    </message>
    <message>
        <source>One of</source>
        <translation>Один из</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>По умолчанию</translation>
    </message>
    <message>
        <source>No arguments.</source>
        <translation>Аргументов нет.</translation>
    </message>
    <message>
        <source>Input schema as JSON</source>
        <translation>Схема входных данных в формате JSON</translation>
    </message>
    <message>
        <source>%count tools, %active registered by %profile</source>
        <translation>Инструментов: %count, зарегистрировано профилем %profile: %active</translation>
    </message>
    <message>
        <source>A server registers one profile: [Tools] Profile in expmcp.ini, or the --profile option of the server. [Tools] Enabled[] adds tools to it, Disabled[] removes them. Write tools also need the write gate, the generated tools [Services] Enabled.</source>
        <translation>Сервер регистрирует один профиль: [Tools] Profile в expmcp.ini или параметр --profile сервера. [Tools] Enabled[] добавляет в него инструменты, Disabled[] убирает. Инструментам записи нужен еще шлюз записи, а созданным инструментам — [Services] Enabled.</translation>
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
        <translation>Созданные инструменты служб</translation>
    </message>
    <message>
        <source>Generated service tools, read</source>
        <translation>Созданные инструменты служб, чтение</translation>
    </message>
    <message>
        <source>Generated service tools, write</source>
        <translation>Созданные инструменты служб, запись</translation>
    </message>
    <message>
        <source>Native read-only tools</source>
        <translation>Встроенные инструменты только для чтения</translation>
    </message>
    <message>
        <source>Native tools</source>
        <translation>Встроенные инструменты</translation>
    </message>
    <message>
        <source>Native write tools, behind the write gate</source>
        <translation>Встроенные инструменты записи, за шлюзом</translation>
    </message>
    <message>
        <source>One tool per expservices service, exp_svc_&lt;domain&gt;_&lt;method&gt;. Read services run as [Services] ServiceUserLogin; write services only behind the write gate and when listed in [Services] AllowedWriteServices[].</source>
        <translation>Один инструмент на каждую службу expservices, exp_svc_&lt;domain&gt;_&lt;method&gt;. Службы чтения работают от имени [Services] ServiceUserLogin; службы записи — только за шлюзом записи и если они указаны в [Services] AllowedWriteServices[].</translation>
    </message>
    <message>
        <source>Profile</source>
        <translation>Профиль</translation>
    </message>
    <message>
        <source>Profiles</source>
        <translation>Профили</translation>
    </message>
    <message>
        <source>Read</source>
        <translation>Читать</translation>
    </message>
    <message>
        <source>Registered by the profile %profile</source>
        <translation>Зарегистрировано профилем %profile</translation>
    </message>
    <message>
        <source>The extension expservices is not active, so there are no generated tools.</source>
        <translation>Расширение expservices не активно, поэтому созданных инструментов нет.</translation>
    </message>
    <message>
        <source>Write</source>
        <translation>Написать</translation>
    </message>
    <message>
        <source>[Services] Enabled is not true: no generated tool is registered.</source>
        <translation>[Services] Enabled не равен true: созданные инструменты не регистрируются.</translation>
    </message>
    <message>
        <source>configured</source>
        <translation>настроено</translation>
    </message>
    <message>
        <source>in profile %profile</source>
        <translation>в профиле %profile</translation>
    </message>
    <message>
        <source>not registered: %reason</source>
        <translation>не зарегистрировано: %reason</translation>
    </message>
    <message>
        <source>registered</source>
        <translation>зарегистрировано</translation>
    </message>
    <message>
        <source>shown</source>
        <translation>показываются</translation>
    </message>
</context>
</TS>
