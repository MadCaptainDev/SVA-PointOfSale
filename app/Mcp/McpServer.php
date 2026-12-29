<?php

namespace App\Mcp;

use App\Models\User;
use InvalidArgumentException;
use Throwable;

/**
 * A small, stateless Model Context Protocol server (JSON-RPC 2.0 over
 * Streamable HTTP, JSON responses only). It speaks the initialize-based
 * protocol versions 2025-03-26 to 2025-11-25, which current AI apps support.
 *
 * No sessions are kept: every request is authenticated on its own.
 */
class McpServer
{
    public const SERVER_NAME = 'sva-pos';

    public const SERVER_VERSION = '1.0.0';

    /** Newest first. */
    public const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    private const INSTRUCTIONS = 'Read-only access to the SVA shop POS: sales, purchases, products, stock and customer dues. '
        .'Amounts are in Indian rupees. GST and Non-GST bills are separate books: report them separately and never add them together unless the user asks. '
        .'Dates are YYYY-MM-DD in shop time (India). Pass explicit from/to dates for anything other than today.';

    public function __construct(private User $user, private string $protocolVersion)
    {
    }

    /**
     * Handle one JSON-RPC message. Returns the response, or null for a notification.
     */
    public function handle(array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $isNotification = ! array_key_exists('id', $message);

        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($method)) {
            return $isNotification ? null : self::error($id, -32600, 'Invalid JSON-RPC request.');
        }
        if ($isNotification) {
            // notifications/initialized, notifications/cancelled: nothing to do.
            return null;
        }

        $params = $message['params'] ?? [];
        if (! is_array($params)) {
            return self::error($id, -32602, 'params must be an object.');
        }

        try {
            return match ($method) {
                'initialize' => self::result($id, $this->initialize($params)),
                'ping' => self::result($id, (object) []),
                'tools/list' => self::result($id, ['tools' => (new PosTools($this->user))->definitions()]),
                'tools/call' => $this->callTool($id, $params),
                'resources/list' => self::result($id, ['resources' => []]),
                'resources/templates/list' => self::result($id, ['resourceTemplates' => []]),
                'prompts/list' => self::result($id, ['prompts' => []]),
                default => self::error($id, -32601, "Method not found: $method"),
            };
        } catch (Throwable $e) {
            report($e);

            return self::error($id, -32603, 'Internal error.');
        }
    }

    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        $version = in_array($requested, self::SUPPORTED_VERSIONS, true) ? $requested : self::SUPPORTED_VERSIONS[0];

        return [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => [
                'name' => self::SERVER_NAME,
                'title' => 'SVA POS',
                'version' => self::SERVER_VERSION,
            ],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    private function callTool($id, array $params): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        $tools = new PosTools($this->user);

        if (! is_string($name) || ! $tools->exists($name)) {
            return self::error($id, -32602, 'Unknown tool: '.(is_string($name) ? $name : '(none)'));
        }
        if (! is_array($args)) {
            return self::error($id, -32602, 'arguments must be an object.');
        }
        if (! $tools->canCall($name)) {
            return self::result($id, $this->toolError('Your POS login does not have permission for this. Ask the shop admin to give your role access.'));
        }

        try {
            $data = $tools->call($name, $args);
        } catch (InvalidArgumentException $e) {
            return self::result($id, $this->toolError($e->getMessage()));
        }

        $result = [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)]],
            'isError' => false,
        ];
        // structuredContent was added in 2025-06-18.
        if ($this->protocolVersion !== '2025-03-26') {
            $result['structuredContent'] = (object) $data;
        }

        return self::result($id, $result);
    }

    private function toolError(string $message): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }

    public static function result($id, $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    public static function error($id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
