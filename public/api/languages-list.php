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
 * GET /api/languages-list.php
 * List configured UI languages.
 *
 * Default: only enabled languages (used by the frontend selector).
 * ?all=1 : every language including disabled ones (admin UI).
 */

require_once __DIR__ . '/../../config.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $all = isset($_GET['all']) && $_GET['all'] === '1';
    $conn = getDB();

    $sql = "SELECT id, code, name, native_name, is_enabled, is_default, sort_order, created_at, updated_at
            FROM languages";
    if (!$all) {
        $sql .= " WHERE is_enabled = 1";
    }
    $sql .= " ORDER BY sort_order ASC, id ASC";

    $result = $conn->query($sql);

    if (!$result) {
        sendJSON(['success' => false, 'error' => 'Query failed: ' . $conn->error], 500);
    }

    $languages = [];
    while ($row = $result->fetch_assoc()) {
        $languages[] = [
            'id' => (int) $row['id'],
            'code' => $row['code'],
            'name' => $row['name'],
            'native_name' => $row['native_name'],
            'is_enabled' => (bool) $row['is_enabled'],
            'is_default' => (bool) $row['is_default'],
            'sort_order' => (int) $row['sort_order'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    $conn->close();

    sendJSON([
        'success' => true,
        'data' => $languages,
        'total' => count($languages)
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
