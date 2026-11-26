<?xml version="1.0" encoding="utf-8"?>
<!DOCTYPE TS>
<TS version="2.0" language="he_IL">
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
        <translation>מסוף</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>גישת אתר</translation>
    </message>
    <message>
        <source>Copied</source>
        <translation>הועתק</translation>
    </message>
    <message>
        <source>MCP server</source>
        <translation>שרת MCP</translation>
    </message>
    <message>
        <source>Log</source>
        <translation>יומן</translation>
    </message>
    <message>
        <source>Copy</source>
        <translation>העתקה</translation>
    </message>
    <message>
        <source>Dashboard</source>
        <translation>לוח בקרה</translation>
    </message>
    <message>
        <source>Tools</source>
        <translation>כלים</translation>
    </message>
    <message>
        <source>Settings</source>
        <translation>הגדרות</translation>
    </message>
    <message>
        <source>Self-test</source>
        <translation>בדיקה עצמית</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess is not on the allowlist of expmcp.ini.</source>
        <translation>גישת האתר (siteaccess) %siteaccess אינה ברשימת ההיתרים של expmcp.ini.</translation>
    </message>
    <message>
        <source>The siteaccess %siteaccess uses another database than this administration; its console and self-test run in its own administration.</source>
        <translation>גישת האתר (siteaccess) %siteaccess משתמשת במסד נתונים אחר מזה של ממשק ניהול זה; המסוף והבדיקה העצמית שלה פועלים בממשק הניהול שלה.</translation>
    </message>
    <message>
        <source>The server process could not be started.</source>
        <translation>לא ניתן היה להפעיל את תהליך השרת.</translation>
    </message>
    <message>
        <source>No PHP command line binary was found. Set [AdminSettings] PhpBinary in expmcp.ini.</source>
        <translation>לא נמצא קובץ הפעלה של PHP לשורת הפקודה. יש להגדיר [AdminSettings] PhpBinary ב־expmcp.ini.</translation>
    </message>
    <message>
        <source>The server script is missing.</source>
        <translation>סקריפט השרת חסר.</translation>
    </message>
    <message>
        <source>The server closed its input before the request was sent.</source>
        <translation>השרת סגר את הקלט שלו לפני שהבקשה נשלחה.</translation>
    </message>
    <message>
        <source>No answer to %method within %seconds seconds.</source>
        <translation>לא התקבלה תשובה ל־%method תוך %seconds שניות.</translation>
    </message>
    <message>
        <source>The server ended before it answered %method.</source>
        <translation>השרת הסתיים לפני שענה ל־%method.</translation>
    </message>
    <message>
        <source>The server gave no usable answer to %method.</source>
        <translation>השרת לא נתן תשובה שמישה ל־%method.</translation>
    </message>
    <message>
        <source>The form token extension (ezformtoken) is not active, so nothing is run.</source>
        <translation>הרחבת אסימוני הטפסים (ezformtoken) אינה פעילה, ולכן דבר אינו מופעל.</translation>
    </message>
    <message>
        <source>Dataset export</source>
        <translation>ייצוא מערך נתונים</translation>
    </message>
</context>
<context>
    <name>extension/mcp/console</name>
    <message>
        <source>Run a read-only tool exactly as an AI client would: the server is started for the chosen siteaccess, answers the handshake and one tools/call, and stops again. Write tools are not available here; the server is started without --allow-write.</source>
        <translation>הפעלת כלי לקריאה בלבד בדיוק כפי שלקוח AI היה מפעיל אותו: השרת מופעל עבור גישת האתר שנבחרה, עונה ללחיצת היד ולקריאת tools/call אחת, ונעצר שוב. כלי כתיבה אינם זמינים כאן; השרת מופעל ללא --allow-write.</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess.</source>
        <translation>רשימת ההיתרים ריקה, ולכן השרת דוחה כל גישת אתר.</translation>
    </message>
    <message>
        <source>Tool</source>
        <translation>כלי</translation>
    </message>
    <message>
        <source>Arguments from</source>
        <translation>ארגומנטים מתוך</translation>
    </message>
    <message>
        <source>The fields</source>
        <translation>השדות</translation>
    </message>
    <message>
        <source>JSON</source>
        <translation>JSON</translation>
    </message>
    <message>
        <source>(not set)</source>
        <translation>(לא הוגדר)</translation>
    </message>
    <message>
        <source>Separate values with commas, or write a JSON list.</source>
        <translation>יש להפריד ערכים בפסיקים, או לכתוב רשימת JSON.</translation>
    </message>
    <message>
        <source>This tool takes no arguments.</source>
        <translation>כלי זה אינו מקבל ארגומנטים.</translation>
    </message>
    <message>
        <source>Arguments as JSON (used when JSON is chosen above)</source>
        <translation>ארגומנטים כ־JSON (בשימוש כאשר JSON נבחר למעלה)</translation>
    </message>
    <message>
        <source>Run %tool</source>
        <translation>הפעלת %tool</translation>
    </message>
    <message>
        <source>Stops after %seconds seconds.</source>
        <translation>נעצר לאחר %seconds שניות.</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>תוצאה</translation>
    </message>
    <message>
        <source>No answer</source>
        <translation>אין תשובה</translation>
    </message>
    <message>
        <source>Tool error</source>
        <translation>שגיאת כלי</translation>
    </message>
    <message>
        <source>OK</source>
        <translation>אישור</translation>
    </message>
    <message>
        <source>tools/call</source>
        <translation>tools/call</translation>
    </message>
    <message>
        <source>Start to stop</source>
        <translation>מהתחלה ועד עצירה</translation>
    </message>
    <message>
        <source>Answer</source>
        <translation>תשובה</translation>
    </message>
    <message>
        <source>Tools registered</source>
        <translation>כלים רשומים</translation>
    </message>
    <message>
        <source>Copy the result</source>
        <translation>העתקת התוצאה</translation>
    </message>
    <message>
        <source>The answer is long; only its beginning is shown.</source>
        <translation>התשובה ארוכה; מוצגת רק תחילתה.</translation>
    </message>
    <message>
        <source>Request and process</source>
        <translation>בקשה ותהליך</translation>
    </message>
    <message>
        <source>Server %name %version, protocol %protocol</source>
        <translation>שרת %name %version, פרוטוקול %protocol</translation>
    </message>
    <message>
        <source>Command</source>
        <translation>פקודה</translation>
    </message>
    <message>
        <source>Standard error</source>
        <translation>פלט שגיאה תקני</translation>
    </message>
    <message>
        <source>Not a number.</source>
        <translation>לא מספר.</translation>
    </message>
    <message>
        <source>Not a JSON list.</source>
        <translation>לא רשימת JSON.</translation>
    </message>
    <message>
        <source>Not a JSON object.</source>
        <translation>לא אובייקט JSON.</translation>
    </message>
    <message>
        <source>There is no tool %tool.</source>
        <translation>אין כלי %tool.</translation>
    </message>
    <message>
        <source>%tool is a write tool. The console runs read-only tools only, and the server it starts has no write tools.</source>
        <translation>%tool הוא כלי כתיבה. המסוף מפעיל כלים לקריאה בלבד, ולשרת שהוא מפעיל אין כלי כתיבה.</translation>
    </message>
    <message>
        <source>The arguments are not a JSON object.</source>
        <translation>הארגומנטים אינם אובייקט JSON.</translation>
    </message>
    <message>
        <source>Some arguments are not valid.</source>
        <translation>חלק מהארגומנטים אינם תקינים.</translation>
    </message>
</context>
<context>
    <name>extension/mcp/dashboard</name>
    <message>
        <source>HTTP transport</source>
        <translation>תעבורת HTTP</translation>
    </message>
    <message>
        <source>On, with bearer token and Host/Origin check</source>
        <translation>פעיל, עם אסימון bearer ובדיקת Host/Origin</translation>
    </message>
    <message>
        <source>On without a bearer token</source>
        <translation>פעיל ללא אסימון bearer</translation>
    </message>
    <message>
        <source>Off ([TransportSettings] AllowHttp=false)</source>
        <translation>כבוי ([TransportSettings] AllowHttp=false)</translation>
    </message>
    <message>
        <source>expmcp lets an AI client (any MCP client) inspect this installation through the Model Context Protocol: resolved settings, content, classes, templates, roles and logs. The client starts the server itself, on this machine, for one siteaccess.</source>
        <translation>expmcp מאפשר ללקוח AI (כל לקוח MCP) לבחון התקנה זו באמצעות Model Context Protocol: הגדרות מפוענחות, תוכן, מחלקות, תבניות, תפקידים ויומנים. הלקוח מפעיל את השרת בעצמו, במחשב זה, עבור גישת אתר אחת.</translation>
    </message>
    <message>
        <source>Overview</source>
        <translation>סקירה כללית</translation>
    </message>
    <message>
        <source>Missing</source>
        <translation>חסר</translation>
    </message>
    <message>
        <source>Read-only tools</source>
        <translation>כלים לקריאה בלבד</translation>
    </message>
    <message>
        <source>Write tools (gated)</source>
        <translation>כלי כתיבה (מוגנים)</translation>
    </message>
    <message>
        <source>Allowed siteaccesses</source>
        <translation>גישות אתר מותרות</translation>
    </message>
    <message>
        <source>%met of 3</source>
        <translation>%met מתוך 3</translation>
    </message>
    <message>
        <source>Closed</source>
        <translation>סגור</translation>
    </message>
    <message>
        <source>Write gate conditions met</source>
        <translation>תנאי שער הכתיבה שמתקיימים</translation>
    </message>
    <message>
        <source>Write gate</source>
        <translation>שער כתיבה</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>עבר</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>נכשל</translation>
    </message>
    <message>
        <source>Last self-test</source>
        <translation>בדיקה עצמית אחרונה</translation>
    </message>
    <message>
        <source>Server software</source>
        <translation>תוכנת השרת</translation>
    </message>
    <message>
        <source>Installed</source>
        <translation>מותקן</translation>
    </message>
    <message>
        <source>Not installed</source>
        <translation>לא מותקן</translation>
    </message>
    <message>
        <source>SDK</source>
        <translation>SDK</translation>
    </message>
    <message>
        <source>Autoloader</source>
        <translation>טוען אוטומטי</translation>
    </message>
    <message>
        <source>%count packages</source>
        <translation>%count חבילות</translation>
    </message>
    <message>
        <source>None found. Run composer install in the installation root.</source>
        <translation>לא נמצא. יש להריץ composer install בתיקיית השורש של ההתקנה.</translation>
    </message>
    <message>
        <source>Server</source>
        <translation>שרת</translation>
    </message>
    <message>
        <source>Entry point</source>
        <translation>נקודת כניסה</translation>
    </message>
    <message>
        <source>PHP binary</source>
        <translation>קובץ הפעלה של PHP</translation>
    </message>
    <message>
        <source>None found</source>
        <translation>לא נמצא</translation>
    </message>
    <message>
        <source>Transport</source>
        <translation>העברה</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>ברירת מחדל</translation>
    </message>
    <message>
        <source>the client starts the server and talks to it over stdin and stdout; no network port is opened.</source>
        <translation>הלקוח מפעיל את השרת ומתקשר איתו דרך stdin ו־stdout; לא נפתחת שום יציאת רשת.</translation>
    </message>
    <message>
        <source>streamable HTTP; keep it behind a reverse proxy that checks credentials.</source>
        <translation>HTTP מוזרם; יש להציבו מאחורי reverse proxy שבודק פרטי גישה.</translation>
    </message>
    <message>
        <source>HTTP host</source>
        <translation>מארח HTTP</translation>
    </message>
    <message>
        <source>HTTP port</source>
        <translation>יציאת HTTP</translation>
    </message>
    <message>
        <source>HTTP path</source>
        <translation>נתיב HTTP</translation>
    </message>
    <message>
        <source>Responses</source>
        <translation>תגובות</translation>
    </message>
    <message>
        <source>Plain JSON</source>
        <translation>JSON פשוט</translation>
    </message>
    <message>
        <source>with sessions</source>
        <translation>עם הפעלות (sessions)</translation>
    </message>
    <message>
        <source>Siteaccesses</source>
        <translation>גישות אתר</translation>
    </message>
    <message>
        <source>The extension is active on %active of %total siteaccesses. The server only runs for a siteaccess on the allowlist ([Security] AllowedSiteAccesses), even for read-only tools.</source>
        <translation>ההרחבה פעילה ב־%active מתוך %total גישות אתר. השרת פועל רק עבור גישת אתר שברשימת ההיתרים ([Security] AllowedSiteAccesses), גם עבור כלים לקריאה בלבד.</translation>
    </message>
    <message>
        <source>Siteaccess</source>
        <translation>גישת אתר</translation>
    </message>
    <message>
        <source>Extension</source>
        <translation>הרחבה</translation>
    </message>
    <message>
        <source>Allowlist</source>
        <translation>רשימת היתרים</translation>
    </message>
    <message>
        <source>this page</source>
        <translation>דף זה</translation>
    </message>
    <message>
        <source>Active everywhere</source>
        <translation>פעיל בכל מקום</translation>
    </message>
    <message>
        <source>Access extension</source>
        <translation>הרחבת גישה</translation>
    </message>
    <message>
        <source>Inactive</source>
        <translation>לא פעיל</translation>
    </message>
    <message>
        <source>Allowed</source>
        <translation>מותר</translation>
    </message>
    <message>
        <source>Not allowed</source>
        <translation>אסור</translation>
    </message>
    <message>
        <source>Siteaccesses where the extension is inactive and that are not allowed are not listed.</source>
        <translation>גישות אתר שבהן ההרחבה אינה פעילה ושאינן מותרות אינן מוצגות ברשימה.</translation>
    </message>
    <message>
        <source>Can be opened with --allow-write</source>
        <translation>ניתן לפתיחה עם --allow-write</translation>
    </message>
    <message>
        <source>Write tools are registered only when all three conditions hold. Otherwise they do not exist for the client.</source>
        <translation>כלי הכתיבה נרשמים רק כאשר שלושת התנאים מתקיימים. אחרת הם אינם קיימים עבור הלקוח.</translation>
    </message>
    <message>
        <source>[Security] AllowWrite=true in expmcp.ini</source>
        <translation>[Security] AllowWrite=true ב־expmcp.ini</translation>
    </message>
    <message>
        <source>met</source>
        <translation>מתקיים</translation>
    </message>
    <message>
        <source>not met</source>
        <translation>לא מתקיים</translation>
    </message>
    <message>
        <source>The --allow-write flag on the command line</source>
        <translation>הדגל --allow-write בשורת הפקודה</translation>
    </message>
    <message>
        <source>given per process</source>
        <translation>ניתן לכל תהליך בנפרד</translation>
    </message>
    <message>
        <source>This admin never passes it.</source>
        <translation>ממשק ניהול זה לעולם אינו מעביר אותו.</translation>
    </message>
    <message>
        <source>The stdio transport</source>
        <translation>תעבורת stdio</translation>
    </message>
    <message>
        <source>met, the default is stdio</source>
        <translation>מתקיים, ברירת המחדל היא stdio</translation>
    </message>
    <message>
        <source>default is %transport, which never carries writes</source>
        <translation>ברירת המחדל היא %transport, שלעולם אינה מעבירה כתיבות</translation>
    </message>
    <message>
        <source>Write account</source>
        <translation>חשבון כתיבה</translation>
    </message>
    <message>
        <source>none</source>
        <translation>ללא</translation>
    </message>
    <message>
        <source>A server started from the command line with --allow-write registers the write tools and acts as the write account, within its roles and policies. Servers started by this admin (console, settings, self-test) never do.</source>
        <translation>שרת שהופעל משורת הפקודה עם --allow-write רושם את כלי הכתיבה ופועל כחשבון הכתיבה, במסגרת התפקידים והמדיניות שלו. שרתים שהופעלו מממשק ניהול זה (מסוף, הגדרות, בדיקה עצמית) לעולם אינם עושים זאת.</translation>
    </message>
    <message>
        <source>No log yet</source>
        <translation>עדיין אין יומן</translation>
    </message>
    <message>
        <source>%count AUDIT</source>
        <translation>%count רשומות AUDIT</translation>
    </message>
    <message>
        <source>File</source>
        <translation>קובץ</translation>
    </message>
    <message>
        <source>A server started by the web server cannot write to it; it runs, but does not log.</source>
        <translation>שרת שהופעל על ידי שרת האינטרנט אינו יכול לכתוב אליו; הוא פועל, אך אינו רושם ביומן.</translation>
    </message>
    <message>
        <source>Not writable for the web server</source>
        <translation>אינו ניתן לכתיבה עבור שרת האינטרנט</translation>
    </message>
    <message>
        <source>Last write</source>
        <translation>כתיבה אחרונה</translation>
    </message>
    <message>
        <source>Entries</source>
        <translation>רשומות</translation>
    </message>
    <message>
        <source>%info info, %warning warnings, %error errors</source>
        <translation>%info מידע, %warning אזהרות, %error שגיאות</translation>
    </message>
    <message>
        <source>Open the log</source>
        <translation>פתיחת היומן</translation>
    </message>
    <message>
        <source>When</source>
        <translation>מתי</translation>
    </message>
    <message>
        <source>by the cronjob</source>
        <translation>על ידי משימת ה־cron</translation>
    </message>
    <message>
        <source>from the command line</source>
        <translation>משורת הפקודה</translation>
    </message>
    <message>
        <source>from this admin</source>
        <translation>מממשק ניהול זה</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>תוצאה</translation>
    </message>
    <message>
        <source>%ok checks passed, %failed failed, in %seconds s</source>
        <translation>%ok בדיקות עברו, %failed נכשלו, תוך %seconds שנ&apos;</translation>
    </message>
    <message>
        <source>No self-test has been run from this page yet.</source>
        <translation>עדיין לא הורצה בדיקה עצמית מעמוד זה.</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>הרצת הבדיקה העצמית</translation>
    </message>
    <message>
        <source>Connect an MCP client</source>
        <translation>חיבור לקוח MCP</translation>
    </message>
    <message>
        <source>Let your MCP client start the server with one of these commands, on this server and as a user who can read the installation. The server starts read-only over stdio and reports runtime state of the chosen siteaccess.</source>
        <translation>יש לאפשר ללקוח ה־MCP להפעיל את השרת באחת מהפקודות האלה, בשרת זה ובתור משתמש שיכול לקרוא את ההתקנה. השרת מופעל לקריאה בלבד דרך stdio ומדווח על מצב זמן הריצה של גישת האתר שנבחרה.</translation>
    </message>
    <message>
        <source>Each entry shows the command line and the same server as JSON client configuration. Where this configuration goes depends on the MCP client.</source>
        <translation>כל רשומה מציגה את שורת הפקודה ואת אותו שרת כתצורת לקוח JSON. מיקום התצורה תלוי בלקוח ה־MCP.</translation>
    </message>
    <message>
        <source>For write access, register a second server with --allow-write appended to the command. It acts as the write account %account, and every completed write is logged as an AUDIT line.</source>
        <translation>לגישת כתיבה, יש לרשום שרת שני עם --allow-write בסוף הפקודה. הוא פועל כחשבון הכתיבה %account, וכל כתיבה שהושלמה נרשמת ביומן כשורת AUDIT.</translation>
    </message>
    <message>
        <source>The allowlist is empty, so the server refuses every siteaccess. Add one to [Security] AllowedSiteAccesses in settings/override/expmcp.ini.append.php.</source>
        <translation>רשימת ההיתרים ריקה, ולכן השרת דוחה כל גישת אתר. יש להוסיף אחת ל־[Security] AllowedSiteAccesses ב־settings/override/expmcp.ini.append.php.</translation>
    </message>
    <message>
        <source>These settings still come from ezmcp.ini, the settings file of the extension before it was renamed to expmcp. Rename the files to expmcp.ini.append.php; until then they are read while [Compatibility] LegacySettings is enabled.</source>
        <translation>הגדרות אלה עדיין מגיעות מ־ezmcp.ini, קובץ ההגדרות של ההרחבה לפני ששמה שונה ל־expmcp. יש לשנות את שמות הקבצים ל־expmcp.ini.append.php; עד אז הם נקראים כל עוד [Compatibility] LegacySettings מופעל.</translation>
    </message>
    <message>
        <source>What to ask</source>
        <translation>מה לשאול</translation>
    </message>
    <message>
        <source>Which file sets SiteDesign for the admin siteaccess, and what does it resolve to?</source>
        <translation>איזה קובץ מגדיר את SiteDesign עבור גישת האתר של הניהול, ולמה הוא מתפענח?</translation>
    </message>
    <message>
        <source>Which template renders the full view of a folder, and which override wins?</source>
        <translation>איזו תבנית מציגה את התצוגה המלאה של תיקייה, ואיזו דריסה גוברת?</translation>
    </message>
    <message>
        <source>Describe the attributes of the article class.</source>
        <translation>יש לתאר את המאפיינים של המחלקה article.</translation>
    </message>
    <message>
        <source>What is below node 2, two levels deep?</source>
        <translation>מה נמצא מתחת לצומת 2, בעומק שתי רמות?</translation>
    </message>
    <message>
        <source>Why may the Editors group not create a folder under the media library?</source>
        <translation>מדוע אסור לקבוצה Editors ליצור תיקייה תחת ספריית המדיה?</translation>
    </message>
    <message>
        <source>Show the last errors in var/log/error.log.</source>
        <translation>יש להציג את השגיאות האחרונות ב־var/log/error.log.</translation>
    </message>
    <message>
        <source>Try a tool in the console</source>
        <translation>ניסיון כלי במסוף</translation>
    </message>
    <message>
        <source>All tools</source>
        <translation>כל הכלים</translation>
    </message>
    <message>
        <source>Generated service tools</source>
        <translation>כלי שירות שנוצרו</translation>
    </message>
    <message>
        <source>Generated service tools (off)</source>
        <translation>כלי שירות שנוצרו (כבויים)</translation>
    </message>
    <message>
        <source>Profile %profile (%source). Read identity of the services: %user. Personal data redacted: %redact. Role write: %role.</source>
        <translation>פרופיל %profile (%source). זהות הקריאה של השירותים: %user. מידע אישי מוסתר: %redact. כתיבת תפקידים: %role.</translation>
    </message>
    <message>
        <source>Profiles and tools</source>
        <translation>פרופילים וכלים</translation>
    </message>
    <message>
        <source>Tool profile, %count tools</source>
        <translation>פרופיל כלים, %count כלים</translation>
    </message>
    <message>
        <source>allowed</source>
        <translation>מותר</translation>
    </message>
    <message>
        <source>no</source>
        <translation>לא</translation>
    </message>
    <message>
        <source>refused</source>
        <translation>נדחה</translation>
    </message>
    <message>
        <source>yes</source>
        <translation>כן</translation>
    </message>
</context>
<context>
    <name>extension/mcp/dataset</name>
    <message>
        <source>Exports an anonymized dataset of this installation as a ZIP package: the content a rule file selects, with every attribute value replaced unless the rule file keeps it, plus classes, sections, states, languages and roles. The export only reads; it writes the package below the var directory. Start with a dry run: it selects and counts, and writes nothing.</source>
        <translation>מייצא מערך נתונים מותמם של התקנה זו כחבילת ZIP: התוכן שקובץ הכללים בוחר, כאשר כל ערך מאפיין מוחלף אלא אם קובץ הכללים שומר אותו, ובנוסף מחלקות, מדורים, מצבים, שפות ותפקידים. הייצוא רק קורא; הוא כותב את החבילה מתחת לתיקיית var. יש להתחיל בהרצת ניסיון: היא בוחרת וסופרת, ואינה כותבת דבר.</translation>
    </message>
    <message>
        <source>The dataset export is off: [Dataset] AllowExport is not true in expmcp.ini.</source>
        <translation>ייצוא מערך הנתונים כבוי: [Dataset] AllowExport אינו true ב־expmcp.ini.</translation>
    </message>
    <message>
        <source>New export</source>
        <translation>ייצוא חדש</translation>
    </message>
    <message>
        <source>A package with leak findings is never built from here. Dismiss a false positive in the rule file ([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[]); only an operator on the command line can override the scan.</source>
        <translation>חבילה עם ממצאי דליפה לעולם אינה נבנית מכאן. יש לדחות תוצאה חיובית שגויה בקובץ הכללים ([Anonymize] LeakAllow[], LeakAllowLocation[], LeakAllowEmailDomain[]); רק מפעיל בשורת הפקודה יכול לעקוף את הסריקה.</translation>
    </message>
    <message>
        <source>Rule file</source>
        <translation>קובץ כללים</translation>
    </message>
    <message>
        <source>missing</source>
        <translation>חסר</translation>
    </message>
    <message>
        <source>Dry run</source>
        <translation>הרצת ניסיון</translation>
    </message>
    <message>
        <source>Export</source>
        <translation>ייצוא</translation>
    </message>
    <message>
        <source>Each request works for up to %seconds seconds; a longer run is continued with the Continue button. Packages are written to %dir and deleted after %hours hours.</source>
        <translation>כל בקשה פועלת עד %seconds שניות; הרצה ארוכה יותר ממשיכה באמצעות הכפתור &quot;המשך&quot;. החבילות נכתבות ל־%dir ונמחקות לאחר %hours שעות.</translation>
    </message>
    <message>
        <source>No rule file is configured. List the rule files the export may use in [Dataset] RuleFiles[] of expmcp.ini.</source>
        <translation>לא הוגדר קובץ כללים. יש לפרט את קובצי הכללים שהייצוא רשאי להשתמש בהם ב־[Dataset] RuleFiles[] של expmcp.ini.</translation>
    </message>
    <message>
        <source>Run %run</source>
        <translation>הרצה %run</translation>
    </message>
    <message>
        <source>In progress</source>
        <translation>בתהליך</translation>
    </message>
    <message>
        <source>Package built</source>
        <translation>החבילה נבנתה</translation>
    </message>
    <message>
        <source>Aborted</source>
        <translation>בוטל</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>נכשל</translation>
    </message>
    <message>
        <source>Mode</source>
        <translation>מצב</translation>
    </message>
    <message>
        <source>leak findings allowed</source>
        <translation>ממצאי דליפה מותרים</translation>
    </message>
    <message>
        <source>Started from</source>
        <translation>הופעל מ</translation>
    </message>
    <message>
        <source>Phase</source>
        <translation>שלב</translation>
    </message>
    <message>
        <source>Last change</source>
        <translation>שינוי אחרון</translation>
    </message>
    <message>
        <source>%done of %total objects written, %percent% in all.</source>
        <translation>נכתבו %done מתוך %total אובייקטים, %percent% בסך הכול.</translation>
    </message>
    <message>
        <source>Continue</source>
        <translation>המשך</translation>
    </message>
    <message>
        <source>Estimated size</source>
        <translation>גודל משוער</translation>
    </message>
    <message>
        <source>Attributes in clear text</source>
        <translation>מאפיינים בטקסט גלוי</translation>
    </message>
    <message>
        <source>Leak findings</source>
        <translation>ממצאי דליפה</translation>
    </message>
    <message>
        <source>Cut relations</source>
        <translation>קשרים שנחתכו</translation>
    </message>
    <message>
        <source>Rejected values</source>
        <translation>ערכים שנדחו</translation>
    </message>
    <message>
        <source>Download %file</source>
        <translation>הורדת %file</translation>
    </message>
    <message>
        <source>The package %file is no longer in the package directory.</source>
        <translation>החבילה %file כבר אינה בתיקיית החבילות.</translation>
    </message>
    <message>
        <source>Counts</source>
        <translation>ספירות</translation>
    </message>
    <message>
        <source>Count</source>
        <translation>מספר</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>ערך</translation>
    </message>
    <message>
        <source>Attributes exported in clear text</source>
        <translation>מאפיינים שיוצאו בטקסט גלוי</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>מחלקה</translation>
    </message>
    <message>
        <source>Attribute</source>
        <translation>מאפיין</translation>
    </message>
    <message>
        <source>Objects</source>
        <translation>אובייקטים</translation>
    </message>
    <message>
        <source>Reason</source>
        <translation>סיבה</translation>
    </message>
    <message>
        <source>Showing %shown of %total.</source>
        <translation>מוצגים %shown מתוך %total.</translation>
    </message>
    <message>
        <source>None: every attribute value was replaced.</source>
        <translation>אין: כל ערך מאפיין הוחלף.</translation>
    </message>
    <message>
        <source>Location</source>
        <translation>מיקום</translation>
    </message>
    <message>
        <source>Kind</source>
        <translation>סוג</translation>
    </message>
    <message>
        <source>Masked</source>
        <translation>מוסווה</translation>
    </message>
    <message>
        <source>No leak findings.</source>
        <translation>אין ממצאי דליפה.</translation>
    </message>
    <message>
        <source>From object</source>
        <translation>מאובייקט</translation>
    </message>
    <message>
        <source>To object</source>
        <translation>לאובייקט</translation>
    </message>
    <message>
        <source>Object</source>
        <translation>אובייקט</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>אזהרות</translation>
    </message>
    <message>
        <source>Recent runs</source>
        <translation>הרצות אחרונות</translation>
    </message>
    <message>
        <source>Run</source>
        <translation>הרצה</translation>
    </message>
    <message>
        <source>Status</source>
        <translation>מצב</translation>
    </message>
    <message>
        <source>Package</source>
        <translation>חבילה</translation>
    </message>
    <message>
        <source>Download</source>
        <translation>הורדה</translation>
    </message>
    <message>
        <source>No export has been run yet.</source>
        <translation>עדיין לא הורץ ייצוא.</translation>
    </message>
    <message>
        <source>A run id is 16 hexadecimal digits.</source>
        <translation>מזהה הרצה הוא 16 ספרות הקסדצימליות.</translation>
    </message>
    <message>
        <source>Choose a rule file from [Dataset] RuleFiles[].</source>
        <translation>יש לבחור קובץ כללים מתוך [Dataset] RuleFiles[].</translation>
    </message>
    <message>
        <source>The export did not start.</source>
        <translation>הייצוא לא התחיל.</translation>
    </message>
    <message>
        <source>There is no export run %run.</source>
        <translation>אין הרצת ייצוא %run.</translation>
    </message>
</context>
<context>
    <name>extension/mcp/log</name>
    <message>
        <source>What the MCP server wrote to its log, newest first. Every completed write is an AUDIT line; they are highlighted.</source>
        <translation>מה ששרת ה־MCP כתב ביומן שלו, מהחדש לישן. כל כתיבה שהושלמה היא שורת AUDIT; שורות אלה מודגשות.</translation>
    </message>
    <message>
        <source>Info</source>
        <translation>מידע</translation>
    </message>
    <message>
        <source>Warnings</source>
        <translation>אזהרות</translation>
    </message>
    <message>
        <source>Errors</source>
        <translation>שגיאות</translation>
    </message>
    <message>
        <source>AUDIT lines</source>
        <translation>שורות AUDIT</translation>
    </message>
    <message>
        <source>The server has not written a log yet. It does so on its first start.</source>
        <translation>השרת עדיין לא כתב יומן. הוא עושה זאת בהפעלתו הראשונה.</translation>
    </message>
    <message>
        <source>The log exists but cannot be read by the web server.</source>
        <translation>היומן קיים אך שרת האינטרנט אינו יכול לקרוא אותו.</translation>
    </message>
    <message>
        <source>The web server cannot write to the log, so servers started from the console, the settings page or the self-test run without logging. A server started from the command line logs as usual.</source>
        <translation>שרת האינטרנט אינו יכול לכתוב ליומן, ולכן שרתים שהופעלו מהמסוף, מעמוד ההגדרות או מהבדיקה העצמית פועלים ללא רישום ביומן. שרת שהופעל משורת הפקודה רושם ביומן כרגיל.</translation>
    </message>
    <message>
        <source>The log is large; only its end is read ([AdminSettings] LogReadBytes in expmcp.ini).</source>
        <translation>היומן גדול; רק סופו נקרא ([AdminSettings] LogReadBytes ב־expmcp.ini).</translation>
    </message>
    <message>
        <source>Lowest level</source>
        <translation>הרמה הנמוכה ביותר</translation>
    </message>
    <message>
        <source>Search</source>
        <translation>חיפוש</translation>
    </message>
    <message>
        <source>AUDIT</source>
        <translation>AUDIT</translation>
    </message>
    <message>
        <source>Only AUDIT lines</source>
        <translation>שורות AUDIT בלבד</translation>
    </message>
    <message>
        <source>Show</source>
        <translation>הצגה</translation>
    </message>
    <message>
        <source>Entries %first to %last of %total, newest first</source>
        <translation>רשומות %first עד %last מתוך %total, מהחדש לישן</translation>
    </message>
    <message>
        <source>No entry matches.</source>
        <translation>אין רשומה תואמת.</translation>
    </message>
    <message>
        <source>Newer</source>
        <translation>חדשים יותר</translation>
    </message>
    <message>
        <source>Older</source>
        <translation>ישנים יותר</translation>
    </message>
</context>
<context>
    <name>extension/mcp/selftest</name>
    <message>
        <source>Runs the protocol probe of the extension (tests/probe_stdio.php) against the live kernel: it starts the server read-only and checks it against the tool contract tests/acceptance-cases.json: the handshake, the registered tools, every case of the contract and that the write gate is closed. Tools the contract excludes from positive cases are listed as skipped, with the reason. It takes a few seconds and runs at low priority.</source>
        <translation>מריץ את בדיקת הפרוטוקול של ההרחבה (tests/probe_stdio.php) מול ליבת המערכת החיה: מפעיל את השרת לקריאה בלבד ובודק אותו מול חוזה הכלים tests/acceptance-cases.json: לחיצת היד, הכלים הרשומים, כל מקרה בחוזה ושער הכתיבה סגור. כלים שהחוזה מחריג ממקרים חיוביים מוצגים כמדולגים, עם הסיבה. הבדיקה נמשכת כמה שניות ורצה בעדיפות נמוכה.</translation>
    </message>
    <message>
        <source>Run the self-test</source>
        <translation>הרצת הבדיקה העצמית</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to test.</source>
        <translation>רשימת ההיתרים ריקה, ולכן אין גישת אתר לבדיקה.</translation>
    </message>
    <message>
        <source>Result</source>
        <translation>תוצאה</translation>
    </message>
    <message>
        <source>Last result</source>
        <translation>תוצאה אחרונה</translation>
    </message>
    <message>
        <source>Passed</source>
        <translation>עבר</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>נכשל</translation>
    </message>
    <message>
        <source>Timed out</source>
        <translation>פג תוקף</translation>
    </message>
    <message>
        <source>Checks passed</source>
        <translation>בדיקות שעברו</translation>
    </message>
    <message>
        <source>Checks failed</source>
        <translation>בדיקות שנכשלו</translation>
    </message>
    <message>
        <source>Checks skipped</source>
        <translation>בדיקות שדולגו</translation>
    </message>
    <message>
        <source>Duration</source>
        <translation>משך</translation>
    </message>
    <message>
        <source>Exit code: %code</source>
        <translation>קוד יציאה: %code</translation>
    </message>
    <message>
        <source>The probe or the PHP command line binary is missing.</source>
        <translation>הבדיקה או קובץ ההפעלה של PHP לשורת הפקודה חסרים.</translation>
    </message>
</context>
<context>
    <name>extension/mcp/settings</name>
    <message>
        <source>expmcp.ini as the server itself resolves it on each allowed siteaccess, with the file every value comes from. The values are read by the server tool exp_ini_resolve, started for that siteaccess.</source>
        <translation>expmcp.ini כפי שהשרת עצמו מפענח אותו בכל גישת אתר מותרת, עם הקובץ שממנו מגיע כל ערך. הערכים נקראים על ידי כלי השרת exp_ini_resolve, שמופעל עבור גישת אתר זו.</translation>
    </message>
    <message>
        <source>Resolve again</source>
        <translation>פענוח מחדש</translation>
    </message>
    <message>
        <source>The values below come from expmcp.ini only. On this siteaccess these settings are still taken from an old ezmcp.ini and apply as well:</source>
        <translation>הערכים שלהלן מגיעים מ־expmcp.ini בלבד. בגישת אתר זו הגדרות אלה עדיין נלקחות גם מ־ezmcp.ini ישן וחלות גם הן:</translation>
    </message>
    <message>
        <source>Resolving starts the server for each siteaccess and needs the policy mcp/console. Shown is what was resolved last.</source>
        <translation>הפענוח מפעיל את השרת עבור כל גישת אתר ודורש את המדיניות mcp/console. מוצג מה שפוענח לאחרונה.</translation>
    </message>
    <message>
        <source>Not resolved yet</source>
        <translation>עדיין לא פוענח</translation>
    </message>
    <message>
        <source>outdated</source>
        <translation>לא עדכני</translation>
    </message>
    <message>
        <source>A result is kept for %seconds seconds, or until an INI file changes.</source>
        <translation>תוצאה נשמרת למשך %seconds שניות, או עד שקובץ INI משתנה.</translation>
    </message>
    <message>
        <source>The allowlist is empty, so there is no siteaccess to resolve the settings for.</source>
        <translation>רשימת ההיתרים ריקה, ולכן אין גישת אתר שעבורה ניתן לפענח את ההגדרות.</translation>
    </message>
    <message>
        <source>Siteaccess %siteaccess</source>
        <translation>גישת אתר %siteaccess</translation>
    </message>
    <message>
        <source>Resolved</source>
        <translation>פוענח</translation>
    </message>
    <message>
        <source>Failed</source>
        <translation>נכשל</translation>
    </message>
    <message>
        <source>kept from %time</source>
        <translation>נשמר מ־%time</translation>
    </message>
    <message>
        <source>just now, %ms ms</source>
        <translation>זה עתה, %ms אלפיות שנייה</translation>
    </message>
    <message>
        <source>Setting</source>
        <translation>הגדרה</translation>
    </message>
    <message>
        <source>Value</source>
        <translation>ערך</translation>
    </message>
    <message>
        <source>Defined in</source>
        <translation>מוגדר ב־</translation>
    </message>
    <message>
        <source>empty list</source>
        <translation>רשימה ריקה</translation>
    </message>
    <message>
        <source>empty</source>
        <translation>ריקון</translation>
    </message>
</context>
<context>
    <name>extension/mcp/tools</name>
    <message>
        <source>Read-only</source>
        <translation>קריאה בלבד</translation>
    </message>
    <message>
        <source>required</source>
        <translation>נדרשת</translation>
    </message>
    <message>
        <source>Every tool the server registers, with the description and the input schema the AI client receives. The list is read from the server and its tool classes, so it always matches the installed version.</source>
        <translation>כל כלי שהשרת רושם, עם התיאור וסכמת הקלט שלקוח ה־AI מקבל. הרשימה נקראת מהשרת וממחלקות הכלים שלו, ולכן תמיד תואמת את הגרסה המותקנת.</translation>
    </message>
    <message>
        <source>Registered on %siteaccess, %time</source>
        <translation>נרשם ב־%siteaccess, %time</translation>
    </message>
    <message>
        <source>Which tools a running server really registers is shown here after the console, the settings page or the self-test has started it once.</source>
        <translation>אילו כלים שרת פועל רושם בפועל מוצג כאן לאחר שהמסוף, עמוד ההגדרות או הבדיקה העצמית הפעילו אותו פעם אחת.</translation>
    </message>
    <message>
        <source>Write, gated</source>
        <translation>כתיבה, מוגן</translation>
    </message>
    <message>
        <source>registered on %siteaccess</source>
        <translation>נרשם ב־%siteaccess</translation>
    </message>
    <message>
        <source>absent on %siteaccess (gate closed)</source>
        <translation>לא קיים ב־%siteaccess (השער סגור)</translation>
    </message>
    <message>
        <source>missing on %siteaccess</source>
        <translation>חסר ב־%siteaccess</translation>
    </message>
    <message>
        <source>Run in the console</source>
        <translation>הפעלה במסוף</translation>
    </message>
    <message>
        <source>Class</source>
        <translation>מחלקה</translation>
    </message>
    <message>
        <source>Argument</source>
        <translation>ארגומנט</translation>
    </message>
    <message>
        <source>Type</source>
        <translation>סוג</translation>
    </message>
    <message>
        <source>Description</source>
        <translation>תיאור</translation>
    </message>
    <message>
        <source>One of</source>
        <translation>אחד מתוך</translation>
    </message>
    <message>
        <source>Default</source>
        <translation>ברירת מחדל</translation>
    </message>
    <message>
        <source>No arguments.</source>
        <translation>אין ארגומנטים.</translation>
    </message>
    <message>
        <source>Input schema as JSON</source>
        <translation>סכמת קלט כ־JSON</translation>
    </message>
    <message>
        <source>%count tools, %active registered by %profile</source>
        <translation>%count כלים, %active נרשמו על ידי %profile</translation>
    </message>
    <message>
        <source>A server registers one profile: [Tools] Profile in expmcp.ini, or the --profile option of the server. [Tools] Enabled[] adds tools to it, Disabled[] removes them. Write tools also need the write gate, the generated tools [Services] Enabled.</source>
        <translation>שרת רושם פרופיל אחד: [Tools] Profile ב־expmcp.ini, או האפשרות --profile של השרת. [Tools] Enabled[] מוסיף לו כלים, Disabled[] מסיר אותם. כלי כתיבה זקוקים גם לשער הכתיבה, והכלים שנוצרו ל־[Services] Enabled.</translation>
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
        <translation>כלי שירות שנוצרו</translation>
    </message>
    <message>
        <source>Generated service tools, read</source>
        <translation>כלי שירות שנוצרו, קריאה</translation>
    </message>
    <message>
        <source>Generated service tools, write</source>
        <translation>כלי שירות שנוצרו, כתיבה</translation>
    </message>
    <message>
        <source>Native read-only tools</source>
        <translation>כלים מובנים לקריאה בלבד</translation>
    </message>
    <message>
        <source>Native tools</source>
        <translation>כלים מובנים</translation>
    </message>
    <message>
        <source>Native write tools, behind the write gate</source>
        <translation>כלי כתיבה מובנים, מאחורי שער הכתיבה</translation>
    </message>
    <message>
        <source>One tool per expservices service, exp_svc_&lt;domain&gt;_&lt;method&gt;. Read services run as [Services] ServiceUserLogin; write services only behind the write gate and when listed in [Services] AllowedWriteServices[].</source>
        <translation>כלי אחד לכל שירות של expservices, exp_svc_&lt;domain&gt;_&lt;method&gt;. שירותי קריאה פועלים בתור [Services] ServiceUserLogin; שירותי כתיבה רק מאחורי שער הכתיבה וכאשר הם מפורטים ב־[Services] AllowedWriteServices[].</translation>
    </message>
    <message>
        <source>Profile</source>
        <translation>פרופיל</translation>
    </message>
    <message>
        <source>Profiles</source>
        <translation>פרופילים</translation>
    </message>
    <message>
        <source>Read</source>
        <translation>נקרא</translation>
    </message>
    <message>
        <source>Registered by the profile %profile</source>
        <translation>נרשם על ידי הפרופיל %profile</translation>
    </message>
    <message>
        <source>The extension expservices is not active, so there are no generated tools.</source>
        <translation>ההרחבה expservices אינה פעילה, ולכן אין כלים שנוצרו.</translation>
    </message>
    <message>
        <source>Write</source>
        <translation>כתיבה</translation>
    </message>
    <message>
        <source>[Services] Enabled is not true: no generated tool is registered.</source>
        <translation>[Services] Enabled אינו true: אף כלי שנוצר אינו נרשם.</translation>
    </message>
    <message>
        <source>configured</source>
        <translation>מוגדר</translation>
    </message>
    <message>
        <source>in profile %profile</source>
        <translation>בפרופיל %profile</translation>
    </message>
    <message>
        <source>not registered: %reason</source>
        <translation>לא נרשם: %reason</translation>
    </message>
    <message>
        <source>registered</source>
        <translation>נרשם</translation>
    </message>
    <message>
        <source>shown</source>
        <translation>מוצגים</translation>
    </message>
</context>
</TS>
