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
 * POST /api/team-members-create.php
 * Create a new team member
 * Body: { name, role?, category?, bio?, photoUrl?, email?, displayOrder?, status? }
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/people-helpers.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);

    if (!$body || empty($body['name'])) {
        sendJSON(['success' => false, 'error' => 'Member name is required'], 400);
    }

    $name = $body['name'];
    $role = $body['role'] ?? null;
    $category = $body['category'] ?? null;
    $bio = $body['bio'] ?? null;
    $photoUrl = $body['photoUrl'] ?? $body['photo_url'] ?? null;
    $email = $body['email'] ?? null;
    $displayOrder = isset($body['displayOrder']) ? (int) $body['displayOrder'] : (isset($body['display_order']) ? (int) $body['display_order'] : 0);
    $status = in_array($body['status'] ?? 'active', ['active', 'inactive'], true) ? $body['status'] : 'active';

    $conn = getDB();

    $sql = "INSERT INTO team_members (name, role, category, bio, photo_url, email, display_order, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        sendJSON(['success' => false, 'error' => 'Query prepare failed'], 500);
    }

    $stmt->bind_param('ssssssis', $name, $role, $category, $bio, $photoUrl, $email, $displayOrder, $status);

    if (!$stmt->execute()) {
        sendJSON(['success' => false, 'error' => 'Failed to create team member: ' . $stmt->error], 500);
    }

    $memberId = $stmt->insert_id;
    $stmt->close();

    $getStmt = $conn->prepare("SELECT * FROM team_members WHERE id = ?");
    $getStmt->bind_param('i', $memberId);
    $getStmt->execute();
    $row = $getStmt->get_result()->fetch_assoc();
    $getStmt->close();
    $conn->close();

    sendJSON([
        'success' => true,
        'message' => 'Team member created successfully',
        'data' => formatTeamMemberRow($row)
    ], 201);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
