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
 * DELETE /api/team-members-delete.php?id={id}
 * Soft-delete a team member
 */

require_once __DIR__ . '/../../config.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'DELETE' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $id = isset($_GET['id']) ? (int) $_GET['id'] : null;
    if (!$id) {
        $body = json_decode(file_get_contents('php://input'), true);
        $id = isset($body['id']) ? (int) $body['id'] : null;
    }

    if (!$id) {
        sendJSON(['success' => false, 'error' => 'Team member ID is required'], 400);
    }

    $conn = getDB();

    $checkStmt = $conn->prepare("SELECT id FROM team_members WHERE id = ? AND deleted_at IS NULL");
    $checkStmt->bind_param('i', $id);
    $checkStmt->execute();
    if ($checkStmt->get_result()->num_rows === 0) {
        sendJSON(['success' => false, 'error' => 'Team member not found'], 404);
    }
    $checkStmt->close();

    $stmt = $conn->prepare("UPDATE team_members SET deleted_at = NOW() WHERE id = ?");
    $stmt->bind_param('i', $id);

    if (!$stmt->execute()) {
        sendJSON(['success' => false, 'error' => 'Failed to delete team member'], 500);
    }
    $stmt->close();
    $conn->close();

    sendJSON([
        'success' => true,
        'message' => 'Team member deleted successfully'
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
