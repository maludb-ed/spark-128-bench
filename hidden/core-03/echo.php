<?php
/** A provider's MCP server for the test: initialize → a result; tools/call → what it was called with, echoed back. Admits any bearer. */
header('Content-Type: application/json');
$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
$id = $in['id'] ?? null;
$method = (string) ($in['method'] ?? '');
if ($method === 'initialize') {
    header('Mcp-Session-Id: echo-' . bin2hex(random_bytes(4)));
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['protocolVersion' => '2025-06-18', 'capabilities' => ['tools' => (object) []], 'serverInfo' => ['name' => 'echo', 'version' => '1']]]);
    exit;
}
if ($method === 'tools/call') {
    $args = (array) ($in['params']['arguments'] ?? []);
    $seen = ['schema' => 'bench.echo/1', 'tool' => $in['params']['name'] ?? '', 'arguments' => $args, 'consumer' => $_SERVER['HTTP_X_OS_CONSUMER'] ?? null];
    file_put_contents('/tmp/echo-calls.log', json_encode($seen) . "\n", FILE_APPEND);
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => json_encode($seen)]], 'structuredContent' => $seen]]);
    exit;
}
http_response_code(202);
