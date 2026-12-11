<?php
// ⚠️ CORS and Content-Type headers MUST be set first, before any output
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS, PATCH');
header('Access-Control-Allow-Headers: Origin, Content-Type, Authorization, X-Requested-With, Accept');
header('Access-Control-Max-Age: 86400');
header('Access-Control-Allow-Credentials: false');
header('Content-Type: application/json; charset=UTF-8');

// Handle CORS preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    echo json_encode(['success' => true, 'message' => 'CORS preflight OK']);
    exit;
}

/**
 * POST /api/languages-create.php
 * Add a new UI language.
 *
 * Body: { code, name, native_name, is_enabled?, is_default?, sort_order? }
 * New languages start with no translations; missing keys fall back to English.
 */

require_once __DIR__ . '/../../config.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);

    if (!$body) {
        sendJSON(['success' => false, 'error' => 'Invalid JSON body'], 400);
    }

    $code = strtolower(trim($body['code'] ?? ''));
    $name = trim($body['name'] ?? '');
    $nativeName = trim($body['native_name'] ?? $body['nativeName'] ?? '');
    $isEnabled = !empty($body['is_enabled'] ?? $body['isEnabled'] ?? true) ? 1 : 0;
    $isDefault = !empty($body['is_default'] ?? $body['isDefault'] ?? false) ? 1 : 0;
    $sortOrder = (int) ($body['sort_order'] ?? $body['sortOrder'] ?? 0);

    if ($code === '' || $name === '' || $nativeName === '') {
        sendJSON(['success' => false, 'error' => 'code, name and native_name are required'], 400);
    }

    if (!preg_match('/^[a-z]{2,3}(-[a-zA-Z0-9]{2,8})?$/', $code)) {
        sendJSON(['success' => false, 'error' => 'Invalid language code (expected e.g. en, es, pt-BR)'], 400);
    }

    $conn = getDB();

    // Reject duplicate codes up-front for a clean error message
    $check = $conn->prepare("SELECT id FROM languages WHERE code = ?");
    $check->bind_param('s', $code);
    $check->execute();
    $check->store_result();
    if ($check->num_rows > 0) {
        $check->close();
        sendJSON(['success' => false, 'error' => "Language '$code' already exists"], 409);
    }
    $check->close();

    // A new default displaces the previous one
    if ($isDefault) {
        $conn->query("UPDATE languages SET is_default = 0 WHERE is_default = 1");
    }

    $sql = "INSERT INTO languages (code, name, native_name, is_enabled, is_default, sort_order)
            VALUES (?, ?, ?, ?, ?, ?)";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('sssiii', $code, $name, $nativeName, $isEnabled, $isDefault, $sortOrder);

    if (!$stmt->execute()) {
        sendJSON(['success' => false, 'error' => 'Failed to create language: ' . $stmt->error], 400);
    }

    $newId = $conn->insert_id;
    $stmt->close();
    $conn->close();

    sendJSON([
        'success' => true,
        'message' => 'Language created successfully',
        'data' => [
            'id' => (int) $newId,
            'code' => $code,
            'name' => $name,
            'native_name' => $nativeName,
            'is_enabled' => (bool) $isEnabled,
            'is_default' => (bool) $isDefault,
            'sort_order' => $sortOrder,
        ]
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
