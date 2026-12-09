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
 * PUT /api/guides-update.php
 * Update an existing guide
 * Body: { id, name?, title?, category?, bio?, photoUrl?, email?, phone?, languages?, status? }
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/people-helpers.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);

    if (!$body || empty($body['id'])) {
        sendJSON(['success' => false, 'error' => 'Guide ID is required'], 400);
    }

    $id = (int) $body['id'];
    $conn = getDB();

    $checkStmt = $conn->prepare("SELECT id FROM guides WHERE id = ? AND deleted_at IS NULL");
    $checkStmt->bind_param('i', $id);
    $checkStmt->execute();
    if ($checkStmt->get_result()->num_rows === 0) {
        sendJSON(['success' => false, 'error' => 'Guide not found'], 404);
    }
    $checkStmt->close();

    $updateFields = [];
    $types = '';
    $values = [];

    $stringFields = [
        'name' => 'name',
        'title' => 'title',
        'category' => 'category',
        'bio' => 'bio',
        'email' => 'email',
        'phone' => 'phone',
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

    $languages = $body['languages'] ?? null;
    if ($languages !== null) {
        if (is_array($languages)) {
            $languages = implode(',', $languages);
        }
        $updateFields[] = "languages = ?";
        $types .= 's';
        $values[] = $languages;
    }

    if (empty($updateFields)) {
        sendJSON(['success' => false, 'error' => 'No fields to update'], 400);
    }

    $updateSql = "UPDATE guides SET " . implode(', ', $updateFields) . " WHERE id = ?";
    $updateStmt = $conn->prepare($updateSql);

    if (!$updateStmt) {
        sendJSON(['success' => false, 'error' => 'Query prepare failed'], 500);
    }

    $types .= 'i';
    $values[] = $id;
    $updateStmt->bind_param($types, ...$values);

    if (!$updateStmt->execute()) {
        sendJSON(['success' => false, 'error' => 'Failed to update guide'], 500);
    }
    $updateStmt->close();

    $getStmt = $conn->prepare("SELECT * FROM guides WHERE id = ?");
    $getStmt->bind_param('i', $id);
    $getStmt->execute();
    $row = $getStmt->get_result()->fetch_assoc();
    $getStmt->close();
    $conn->close();

    sendJSON([
        'success' => true,
        'message' => 'Guide updated successfully',
        'data' => formatGuideRow($row)
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
