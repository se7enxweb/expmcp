<?php

declare(strict_types=1);

/**
 * Shared helpers of the server-frame tests (selection, security, schemas,
 * factory): an expmcp.ini with groups(), and the classes the unit bootstrap
 * does not load.
 */
final class ExpMcpTestSupport
{
    public static function load(): void
    {
        $dir = dirname(__DIR__, 3);
        foreach (['expmcpsettings', 'expmcptoolselection', 'expmcptooltable', 'expmcpwriteguard', 'expmcpservicecatalog'] as $class) {
            require_once $dir . '/classes/' . $class . '.php';
        }
        if (class_exists(\Mcp\Server\Server::class)) {
            foreach (['expmcppresenter', 'expmcpreferencehandler', 'expmcpservicetoolhandler', 'expmcpsdklogger',
                      'expmcphttpgate', 'expmcphttptransport', 'expmcpprincipal', 'expmcpprincipalregistry', 'expmcpserverfactory'] as $class) {
                require_once $dir . '/classes/' . $class . '.php';
            }
        }
    }

    /**
     * Runs $messages through $server as one client session (initialize
     * first) and returns every message the server sent, decoded, by id;
     * notifications and id-less errors under "_other".
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int|string, mixed>
     */
    public static function exchange(\Mcp\Server\Server $server, array $messages): array
    {
        $transport = new ExpMcpTestTransport(array_map(
            static fn(array $m): string => json_encode($m, JSON_THROW_ON_ERROR),
            $messages
        ));
        $server->run($transport);

        $byId = ['_other' => []];
        foreach ($transport->sent as $message) {
            if (isset($message['id'])) {
                $byId[$message['id']] = $message;
            } else {
                $byId['_other'][] = $message;
            }
        }

        return $byId;
    }

    public static function initialize(int $id, string $protocolVersion): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'initialize', 'params' => [
            'protocolVersion' => $protocolVersion,
            'capabilities'    => new stdClass(),
            'clientInfo'      => ['name' => 'phpunit', 'version' => '1'],
        ]];
    }

    public static function call(int $id, string $tool, array $arguments = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call',
                'params' => ['name' => $tool, 'arguments' => $arguments === [] ? new stdClass() : $arguments]];
    }

    /**
     * expmcp.ini as the extension ships it, with $override merged per block.
     */
    public static function ini(array $override = []): eZINI
    {
        $values = self::shippedIni();
        foreach ($override as $block => $settings) {
            $values[$block] = $settings + ($values[$block] ?? []);
        }

        return new class ('expmcp.ini', $values) extends eZINI {
            private array $groupValues;

            public function __construct(string $file, array $values)
            {
                parent::__construct($file, $values);
                $this->groupValues = $values;
            }

            public function groups()
            {
                return $this->groupValues;
            }
        };
    }

    /**
     * Parses settings/expmcp.ini.append.php the way eZINI does for the
     * parts used here: blocks, Key=Value, Key[]=Value, Key[] resets.
     */
    public static function shippedIni(): array
    {
        $text   = (string) file_get_contents(dirname(__DIR__, 3) . '/settings/expmcp.ini.append.php');
        $values = [];
        $block  = null;
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || str_starts_with($line, '<?php') || str_starts_with($line, '*/')) {
                continue;
            }
            if (preg_match('/^\[(.+)\]$/', $line, $m)) {
                $block = $m[1];
                $values[$block] ??= [];
                continue;
            }
            if ($block === null) {
                continue;
            }
            if (preg_match('/^(\w+)\[\]$/', $line, $m)) {
                $values[$block][$m[1]] = [];
                continue;
            }
            if (preg_match('/^(\w+)\[\]=(.*)$/', $line, $m)) {
                $values[$block][$m[1]][] = $m[2];
                continue;
            }
            if (preg_match('/^(\w+)=(.*)$/', $line, $m)) {
                $values[$block][$m[1]] = $m[2];
            }
        }

        return $values;
    }

    public static function stubIniAvailable(): bool
    {
        return method_exists('eZINI', 'reset');
    }
}

if (class_exists(\Mcp\Server\Transport\BaseTransport::class)) {
    /**
     * A transport that plays a list of client messages into the server and
     * records what comes back, the way the stdio transport does: an answer
     * sent directly and the session's outgoing queue after every message.
     */
    final class ExpMcpTestTransport extends \Mcp\Server\Transport\BaseTransport
    {
        /** @var list<array<string, mixed>> */
        public array $sent = [];

        /** @param list<string> $messages */
        public function __construct(private readonly array $messages)
        {
            parent::__construct();
        }

        public function send(string $data, array $context): void
        {
            $this->sent[] = json_decode($data, true);
        }

        public function listen(): mixed
        {
            foreach ($this->messages as $message) {
                $this->handleMessage($message, $this->sessionId);
                foreach ($this->getOutgoingMessages($this->sessionId) as $outgoing) {
                    $this->sent[] = json_decode($outgoing['message'], true);
                }
            }
            $this->handleSessionEnd($this->sessionId);

            return null;
        }
    }
}
