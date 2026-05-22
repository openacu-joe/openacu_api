<?php
// api_response.php — JSON envelope helpers
// All API responses use: { "ok": true, "data": {...} } or { "ok": false, "error": "...", "code": N }

function jsonOK(array $data = []): never {
    http_response_code(200);
    echo json_encode(
        ['ok' => true, 'data' => $data],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function jsonError(string $message, int $code = 400): never {
    http_response_code($code);
    echo json_encode(
        ['ok' => false, 'error' => $message, 'code' => $code],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}
