<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Office\Mcp\OfficeMcpTools;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The office as an MCP server (Streamable HTTP, plain JSON answers, no sessions): what
 * Claude talks to once the owner added it as a custom connector.
 */
class McpController extends Controller
{
    /** The newest first; an older client gets the version it asked for. */
    public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(private OfficeMcpTools $tools) {}

    public function handle(Request $request): JsonResponse|Response
    {
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || $payload === []) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Send one JSON-RPC message as JSON.']], 400);
        }

        $user = $request->user();
        $batch = array_is_list($payload);
        $answers = array_values(array_filter(array_map(
            fn (mixed $message): ?array => is_array($message) ? $this->answer($message, $user) : $this->failure(null, -32600, 'Not a JSON-RPC message.'),
            $batch ? $payload : [$payload],
        )));

        if ($answers === []) {
            return response()->noContent(202);
        }

        return response()->json($batch ? $answers : $answers[0]);
    }

    /** No stream to listen to: every answer comes back on its POST. */
    public function stream(): Response
    {
        return response('', 405, ['Allow' => 'POST']);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null Null for a notification or a reply from Claude.
     */
    private function answer(array $message, User $user): ?array
    {
        $method = $message['method'] ?? null;
        if (! is_string($method)) {
            return null;
        }
        if (! array_key_exists('id', $message)) {
            return null;
        }
        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($method) {
            'initialize' => $this->result($id, [
                'protocolVersion' => in_array($params['protocolVersion'] ?? null, self::VERSIONS, true) ? $params['protocolVersion'] : self::VERSIONS[1],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'wanaan-office', 'title' => config('office.company.office_name'), 'version' => '1.0.0'],
                'instructions' => 'This is '.config('office.company.office_name').': '.config('office.company.name')."'s team of AI agents. "
                    .'You act as '.$user->name.'. Start with office_overview. Agents answer chat messages in the background: after send_message, read the chat again a minute later. '
                    .'Approving website changes and deciding IT requests stay on the office pages.',
            ]),
            'ping' => $this->result($id, (object) []),
            'tools/list' => $this->result($id, ['tools' => $this->tools->definitions()]),
            'tools/call' => $this->callTool($id, $params, $user),
            default => $this->failure($id, -32601, "Unknown method {$method}."),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callTool(mixed $id, array $params, User $user): array
    {
        $name = $params['name'] ?? null;
        if (! is_string($name) || ! $this->tools->exists($name)) {
            return $this->failure($id, -32602, 'Unknown tool.');
        }
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        return $this->result($id, $this->tools->call($name, $arguments, $user));
    }

    /** @return array<string, mixed> */
    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private function failure(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
