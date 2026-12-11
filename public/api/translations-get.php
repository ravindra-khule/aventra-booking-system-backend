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
 * GET /api/translations-get.php?lang=xx[&ns=yyy]
 * Fetch stored translation bundles for a language.
 *
 * Response data shape (no ns filter):
 *   { "common": {...}, "nav": {...}, ... }   – one i18next namespace per key
 * With ?ns=yyy: returns only that namespace's object.
 */

require_once __DIR__ . '/../../config.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $lang = strtolower(trim($_GET['lang'] ?? ''));
    $ns = trim($_GET['ns'] ?? '');

    if ($lang === '') {
        sendJSON(['success' => false, 'error' => 'lang is required'], 400);
    }

    $conn = getDB();

    if ($ns !== '') {
        $stmt = $conn->prepare(
            "SELECT translations FROM language_translations WHERE language_code = ? AND namespace = ?"
        );
        $stmt->bind_param('ss', $lang, $ns);
    } else {
        $stmt = $conn->prepare(
            "SELECT namespace, translations FROM language_translations WHERE language_code = ?"
        );
        $stmt->bind_param('s', $lang);
    }

    $stmt->execute();
    $result = $stmt->get_result();

    if ($ns !== '') {
        $row = $result->fetch_assoc();
        $data = $row ? json_decode($row['translations'], true) : new stdClass();
    } else {
        $data = new stdClass();
        while ($row = $result->fetch_assoc()) {
            $decoded = json_decode($row['translations'], true);
            $data->{$row['namespace']} = $decoded !== null ? $decoded : new stdClass();
        }
    }

    $stmt->close();
    $conn->close();

    sendJSON([
        'success' => true,
        'data' => $data
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
