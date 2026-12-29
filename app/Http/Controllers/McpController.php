<?php

namespace App\Http\Controllers;

use App\Mcp\McpServer;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * MCP endpoint (POST /api/mcp) for AI apps such as Claude.
 *
 * Sign-in is a personal token made with `php artisan mcp:token`. Only tokens
 * made for MCP work here (ability "mcp:read"); normal POS login tokens don't.
 */
class McpController extends Controller
{
    public const ABILITY = 'mcp:read';

    public function handle(Request $request): Response|JsonResponse
    {
        if (! $request->isMethod('post')) {
            return response('', 405, ['Allow' => 'POST']);
        }

        // Block browser pages on other sites from calling this (DNS rebinding).
        $origin = $request->headers->get('Origin');
        if ($origin !== null && parse_url($origin, PHP_URL_HOST) !== $request->getHost()) {
            return response()->json(McpServer::error(null, -32600, 'Origin not allowed.'), 403);
        }

        $user = $this->authenticate($request);
        if (! $user) {
            return response()->json(McpServer::error(null, -32001, 'Unauthorized: send "Authorization: Bearer <MCP token>".'), 401, [
                'WWW-Authenticate' => 'Bearer realm="SVA POS", error="invalid_token"',
            ]);
        }

        $message = json_decode($request->getContent(), true);
        if (! is_array($message)) {
            return response()->json(McpServer::error(null, -32700, 'Parse error: body must be JSON.'), 400);
        }

        // Clients before 2025-06-18 don't send this header.
        $version = $request->headers->get('MCP-Protocol-Version', '2025-03-26');
        $isBatch = array_is_list($message) && $message !== [];
        $first = $isBatch ? $message[0] : $message;
        $isInitialize = is_array($first) && ($first['method'] ?? null) === 'initialize';
        if (! $isInitialize && ! in_array($version, McpServer::SUPPORTED_VERSIONS, true)) {
            return response()->json(McpServer::error($first['id'] ?? null, -32600,
                'Unsupported MCP-Protocol-Version. This server uses initialize with: '.implode(', ', McpServer::SUPPORTED_VERSIONS).'.'), 400);
        }

        $server = new McpServer($user, $version);

        if ($isBatch) {
            $responses = [];
            foreach ($message as $item) {
                $reply = is_array($item) ? $server->handle($item) : McpServer::error(null, -32600, 'Invalid JSON-RPC request.');
                if ($reply !== null) {
                    $responses[] = $reply;
                }
            }

            return $responses === [] ? response('', 202) : response()->json($responses);
        }

        $reply = $server->handle($message);

        return $reply === null ? response('', 202) : response()->json($reply);
    }

    private function authenticate(Request $request): ?User
    {
        $plain = $request->bearerToken();
        if (! $plain) {
            return null;
        }

        $token = PersonalAccessToken::findToken($plain);
        if (! $token || ! in_array(self::ABILITY, $token->abilities ?? [], true)) {
            return null;
        }
        if ($token->expires_at && $token->expires_at->isPast()) {
            return null;
        }

        $user = $token->tokenable;
        if (! $user instanceof User) {
            return null;
        }

        $token->forceFill(['last_used_at' => now()])->save();

        return $user;
    }
}
