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
 * PUT /api/languages-update.php
 * Update a language (rename, enable/disable, set default, reorder).
 *
 * Body: { code, name?, native_name?, is_enabled?, is_default?, sort_order? }
 */

require_once __DIR__ . '/../../config.php';

try {
    if (!in_array($_SERVER['REQUEST_METHOD'], ['PUT', 'POST'])) {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);

    if (!$body) {
        sendJSON(['success' => false, 'error' => 'Invalid JSON body'], 400);
    }

    $code = strtolower(trim($body['code'] ?? ''));
    if ($code === '') {
        sendJSON(['success' => false, 'error' => 'code is required'], 400);
    }

    $conn = getDB();

    // Fetch current row
    $check = $conn->prepare("SELECT id, is_default FROM languages WHERE code = ?");
    $check->bind_param('s', $code);
    $check->execute();
    $current = $check->get_result()->fetch_assoc();
    $check->close();

    if (!$current) {
        sendJSON(['success' => false, 'error' => "Language '$code' not found"], 404);
    }

    $fields = [];
    $types = '';
    $values = [];

    if (isset($body['name'])) {
        $fields[] = 'name = ?';
        $types .= 's';
        $values[] = trim($body['name']);
    }
    if (isset($body['native_name']) || isset($body['nativeName'])) {
        $fields[] = 'native_name = ?';
        $types .= 's';
        $values[] = trim($body['native_name'] ?? $body['nativeName']);
    }
    if (isset($body['is_enabled']) || isset($body['isEnabled'])) {
        $enabled = !empty($body['is_enabled'] ?? $body['isEnabled']) ? 1 : 0;
        // Disabling the default language also clears its default flag
        if (!$enabled && $current['is_default']) {
            $fields[] = 'is_default = 0';
        }
        $fields[] = 'is_enabled = ?';
        $types .= 'i';
        $values[] = $enabled;
    }
    if (isset($body['is_default']) || isset($body['isDefault'])) {
        $default = !empty($body['is_default'] ?? $body['isDefault']) ? 1 : 0;
        if ($default) {
            // Only one language can be default
            $conn->query("UPDATE languages SET is_default = 0 WHERE is_default = 1");
            // A default language must stay enabled
            $fields[] = 'is_enabled = 1';
        }
        $fields[] = 'is_default = ?';
        $types .= 'i';
        $values[] = $default;
    }
    if (isset($body['sort_order']) || isset($body['sortOrder'])) {
        $fields[] = 'sort_order = ?';
        $types .= 'i';
        $values[] = (int) ($body['sort_order'] ?? $body['sortOrder']);
    }

    if (empty($fields)) {
        sendJSON(['success' => false, 'error' => 'No updatable fields provided'], 400);
    }

    $sql = "UPDATE languages SET " . implode(', ', $fields) . " WHERE code = ?";
    $types .= 's';
    $values[] = $code;

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$values);

    if (!$stmt->execute()) {
        sendJSON(['success' => false, 'error' => 'Failed to update language: ' . $stmt->error], 400);
    }
    $stmt->close();

    // Return the updated row
    $fetch = $conn->prepare("SELECT id, code, name, native_name, is_enabled, is_default, sort_order FROM languages WHERE code = ?");
    $fetch->bind_param('s', $code);
    $fetch->execute();
    $updated = $fetch->get_result()->fetch_assoc();
    $fetch->close();
    $conn->close();

    sendJSON([
        'success' => true,
        'message' => 'Language updated successfully',
        'data' => [
            'id' => (int) $updated['id'],
            'code' => $updated['code'],
            'name' => $updated['name'],
            'native_name' => $updated['native_name'],
            'is_enabled' => (bool) $updated['is_enabled'],
            'is_default' => (bool) $updated['is_default'],
            'sort_order' => (int) $updated['sort_order'],
        ]
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
