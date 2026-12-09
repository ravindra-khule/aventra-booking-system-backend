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
 * PUT /api/team-members-update.php
 * Update an existing team member
 * Body: { id, name?, role?, category?, bio?, photoUrl?, email?, displayOrder?, status? }
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/people-helpers.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);

    if (!$body || empty($body['id'])) {
        sendJSON(['success' => false, 'error' => 'Team member ID is required'], 400);
    }

    $id = (int) $body['id'];
    $conn = getDB();

    $checkStmt = $conn->prepare("SELECT id FROM team_members WHERE id = ? AND deleted_at IS NULL");
    $checkStmt->bind_param('i', $id);
    $checkStmt->execute();
    if ($checkStmt->get_result()->num_rows === 0) {
        sendJSON(['success' => false, 'error' => 'Team member not found'], 404);
    }
    $checkStmt->close();

    $updateFields = [];
    $types = '';
    $values = [];

    $stringFields = [
        'name' => 'name',
        'role' => 'role',
        'category' => 'category',
        'bio' => 'bio',
        'email' => 'email',
        'status' => 'status'
    ];

    foreach ($stringFields as $key => $column) {
        if (array_key_exists($key, $body)) {
            $updateFields[] = "$column = ?";
            $types .= 's';
            $values[] = $body[$key];
        }
    }

    $photoUrl = $body['photoUrl'] ?? $body['photo_url'] ?? null;
    if ($photoUrl !== null) {
        $updateFields[] = "photo_url = ?";
        $types .= 's';
        $values[] = $photoUrl;
    }

    $displayOrder = $body['displayOrder'] ?? $body['display_order'] ?? null;
    if ($displayOrder !== null) {
        $updateFields[] = "display_order = ?";
        $types .= 'i';
        $values[] = (int) $displayOrder;
    }

    if (empty($updateFields)) {
        sendJSON(['success' => false, 'error' => 'No fields to update'], 400);
    }

    $updateSql = "UPDATE team_members SET " . implode(', ', $updateFields) . " WHERE id = ?";
    $updateStmt = $conn->prepare($updateSql);

    if (!$updateStmt) {
        sendJSON(['success' => false, 'error' => 'Query prepare failed'], 500);
    }

    $types .= 'i';
    $values[] = $id;
    $updateStmt->bind_param($types, ...$values);

    if (!$updateStmt->execute()) {
        sendJSON(['success' => false, 'error' => 'Failed to update team member'], 500);
    }
    $updateStmt->close();

    $getStmt = $conn->prepare("SELECT * FROM team_members WHERE id = ?");
    $getStmt->bind_param('i', $id);
    $getStmt->execute();
    $row = $getStmt->get_result()->fetch_assoc();
    $getStmt->close();
    $conn->close();

    sendJSON([
        'success' => true,
        'message' => 'Team member updated successfully',
        'data' => formatTeamMemberRow($row)
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
