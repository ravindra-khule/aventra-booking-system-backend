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
 * PUT /api/translations-update.php
 * Create or replace the translation bundle for a language + namespace.
 *
 * Body: { lang, namespace, translations: { ... } }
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

    $lang = strtolower(trim($body['lang'] ?? ''));
    $namespace = trim($body['namespace'] ?? '');
    $translations = $body['translations'] ?? null;

    if ($lang === '' || $namespace === '') {
        sendJSON(['success' => false, 'error' => 'lang and namespace are required'], 400);
    }

    if (!is_array($translations)) {
        sendJSON(['success' => false, 'error' => 'translations must be a JSON object'], 400);
    }

    $conn = getDB();

    // The language must exist first
    $check = $conn->prepare("SELECT id FROM languages WHERE code = ?");
    $check->bind_param('s', $lang);
    $check->execute();
    $check->store_result();
    if ($check->num_rows === 0) {
        $check->close();
        sendJSON(['success' => false, 'error' => "Language '$lang' does not exist"], 404);
    }
    $check->close();

    $json = json_encode($translations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        sendJSON(['success' => false, 'error' => 'Failed to encode translations as JSON'], 400);
    }

    $sql = "INSERT INTO language_translations (language_code, namespace, translations)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE translations = VALUES(translations)";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('sss', $lang, $namespace, $json);

    if (!$stmt->execute()) {
        sendJSON(['success' => false, 'error' => 'Failed to save translations: ' . $stmt->error], 400);
    }
    $stmt->close();
    $conn->close();

    sendJSON([
        'success' => true,
        'message' => 'Translations saved successfully',
        'data' => [
            'lang' => $lang,
            'namespace' => $namespace,
        ]
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
