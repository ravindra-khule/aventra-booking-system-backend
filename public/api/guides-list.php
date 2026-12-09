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
 * GET /api/guides-list.php
 * Get all guides. Optional ?status=active to only return active guides.
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/people-helpers.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $conn = getDB();

    $where = "deleted_at IS NULL";
    if (isset($_GET['status']) && in_array($_GET['status'], ['active', 'inactive'], true)) {
        $status = $conn->real_escape_string($_GET['status']);
        $where .= " AND status = '$status'";
    }

    $sql = "SELECT * FROM guides WHERE $where ORDER BY name ASC";
    $result = $conn->query($sql);

    if (!$result) {
        sendJSON(['success' => false, 'error' => 'Query failed: ' . $conn->error], 500);
    }

    $guides = [];
    while ($row = $result->fetch_assoc()) {
        $guides[] = formatGuideRow($row);
    }

    $conn->close();

    sendJSON([
        'success' => true,
        'data' => $guides,
        'total' => count($guides)
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
