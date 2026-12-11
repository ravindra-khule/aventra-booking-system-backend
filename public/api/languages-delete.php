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
 * DELETE /api/languages-delete.php
 * Remove a language and its translations.
 *
 * Body: { code }
 * The default language and the English fallback cannot be deleted.
 */

require_once __DIR__ . '/../../config.php';

try {
    if (!in_array($_SERVER['REQUEST_METHOD'], ['DELETE', 'POST'])) {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);
    $code = strtolower(trim($body['code'] ?? $_GET['code'] ?? ''));

    if ($code === '') {
        sendJSON(['success' => false, 'error' => 'code is required'], 400);
    }

    $conn = getDB();

    $check = $conn->prepare("SELECT id, is_default FROM languages WHERE code = ?");
    $check->bind_param('s', $code);
    $check->execute();
    $lang = $check->get_result()->fetch_assoc();
    $check->close();

    if (!$lang) {
        sendJSON(['success' => false, 'error' => "Language '$code' not found"], 404);
    }

    if ($code === 'en') {
        sendJSON(['success' => false, 'error' => "The English fallback language cannot be deleted"], 400);
    }

    if ($lang['is_default']) {
        sendJSON(['success' => false, 'error' => "The default language cannot be deleted. Set another language as default first."], 400);
    }

    $conn->begin_transaction();

    try {
        $delT = $conn->prepare("DELETE FROM language_translations WHERE language_code = ?");
        $delT->bind_param('s', $code);
        $delT->execute();
        $delT->close();

        $delL = $conn->prepare("DELETE FROM languages WHERE code = ?");
        $delL->bind_param('s', $code);
        $delL->execute();
        $delL->close();

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        throw $e;
    }

    $conn->close();

    sendJSON([
        'success' => true,
        'message' => "Language '$code' deleted successfully"
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
