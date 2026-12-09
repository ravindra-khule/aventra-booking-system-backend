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
 * POST /api/guides-create.php
 * Create a new guide
 * Body: { name, title?, category?, bio?, photoUrl?, email?, phone?, languages?, status? }
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/people-helpers.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);

    if (!$body || empty($body['name'])) {
        sendJSON(['success' => false, 'error' => 'Guide name is required'], 400);
    }

    $name = $body['name'];
    $title = $body['title'] ?? null;
    $category = $body['category'] ?? null;
    $bio = $body['bio'] ?? null;
    $photoUrl = $body['photoUrl'] ?? $body['photo_url'] ?? null;
    $email = $body['email'] ?? null;
    $phone = $body['phone'] ?? null;
    $languages = $body['languages'] ?? null;
    if (is_array($languages)) {
        $languages = implode(',', $languages);
    }
    $status = in_array($body['status'] ?? 'active', ['active', 'inactive'], true) ? $body['status'] : 'active';

    $conn = getDB();

    $sql = "INSERT INTO guides (name, title, category, bio, photo_url, email, phone, languages, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        sendJSON(['success' => false, 'error' => 'Query prepare failed'], 500);
    }

    $stmt->bind_param('sssssssss', $name, $title, $category, $bio, $photoUrl, $email, $phone, $languages, $status);

    if (!$stmt->execute()) {
        sendJSON(['success' => false, 'error' => 'Failed to create guide: ' . $stmt->error], 500);
    }

    $guideId = $stmt->insert_id;
    $stmt->close();

    $getStmt = $conn->prepare("SELECT * FROM guides WHERE id = ?");
    $getStmt->bind_param('i', $guideId);
    $getStmt->execute();
    $row = $getStmt->get_result()->fetch_assoc();
    $getStmt->close();
    $conn->close();

    sendJSON([
        'success' => true,
        'message' => 'Guide created successfully',
        'data' => formatGuideRow($row)
    ], 201);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
