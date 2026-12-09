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
 * POST /api/invoice-send.php
 *
 * Generates (or regenerates) the invoice for a booking and emails it to
 * the customer address on the booking. The invoice PDF is attached and
 * the email includes a link to the printable online invoice.
 *
 * Body: { id | bookingId , to? }
 *   - id / bookingId: bookings.id or bookings.booking_reference
 *   - to (optional): override recipient address (defaults to customer email)
 */

require_once __DIR__ . '/../../config.php';
$__invPath = __DIR__ . '/../../lib/InvoiceService.php';
if (!is_file($__invPath)) {
    sendJSON(['success' => false, 'error' => 'InvoiceService library is not installed on the server'], 500);
}
require_once $__invPath;

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);
    if (!$body) {
        sendJSON(['success' => false, 'error' => 'Invalid JSON body'], 400);
    }

    $bookingKey = $body['bookingId'] ?? $body['id'] ?? null;
    $toOverride = isset($body['to']) ? trim((string) $body['to']) : null;

    if (!$bookingKey) {
        sendJSON(['success' => false, 'error' => 'Booking id is required'], 400);
    }
    if ($toOverride !== null && $toOverride !== '' && !filter_var($toOverride, FILTER_VALIDATE_EMAIL)) {
        sendJSON(['success' => false, 'error' => 'Invalid recipient email'], 400);
    }

    $conn = getDB();
    $result = sendInvoiceForBooking($conn, $bookingKey, $toOverride ?: null);
    $conn->close();

    if (!$result['success']) {
        $code = ($result['error'] ?? '') === 'Booking not found' ? 404 : 502;
        sendJSON(['success' => false, 'error' => $result['error'] ?? 'Failed to send invoice'], $code);
    }

    sendJSON([
        'success' => true,
        'message' => 'Invoice sent successfully',
        'data' => [
            'invoiceNumber' => $result['invoiceNumber'],
            'to' => $result['to'],
        ],
    ]);

} catch (Throwable $e) {
    if (function_exists('debugLog')) {
        debugLog('INVOICE_SEND_ERROR', ['error' => $e->getMessage()]);
    }
    sendJSON(['success' => false, 'error' => $e->getMessage()], 500);
}
?>
