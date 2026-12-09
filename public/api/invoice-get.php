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
 * GET /api/invoice-get.php
 *
 * On-demand invoice generation for a booking.
 *
 *   ?id={bookingId|bookingReference}     Admin/UI access
 *   ?ref={bookingReference}&key={token}  Public link emailed to customers
 *   &format=json|html|pdf                Output format (default json)
 *
 * - json: invoice data object
 * - html: standalone printable invoice page (browser "Save as PDF")
 * - pdf:  downloadable invoice-*.pdf file
 */

require_once __DIR__ . '/../../config.php';
$__invPath = __DIR__ . '/../../lib/InvoiceService.php';
if (!is_file($__invPath)) {
    sendJSON(['success' => false, 'error' => 'InvoiceService library is not installed on the server'], 500);
}
require_once $__invPath;

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $id = isset($_GET['id']) ? trim((string) $_GET['id']) : null;
    $ref = isset($_GET['ref']) ? trim((string) $_GET['ref']) : null;
    $key = isset($_GET['key']) ? trim((string) $_GET['key']) : null;
    $format = strtolower(trim((string) ($_GET['format'] ?? 'json')));

    if (!$id && !$ref) {
        sendJSON(['success' => false, 'error' => 'Booking id or ref is required'], 400);
    }

    // Public access via emailed link requires the per-booking access key
    if (!$id && $ref) {
        if (!$key || !hash_equals(invoiceAccessKey($ref), $key)) {
            sendJSON(['success' => false, 'error' => 'Invalid or missing invoice access key'], 403);
        }
        $id = $ref;
    }

    if (!in_array($format, ['json', 'html', 'pdf'], true)) {
        sendJSON(['success' => false, 'error' => 'Invalid format (json|html|pdf)'], 400);
    }

    $conn = getDB();
    $invoice = getInvoiceForBooking($conn, $id);

    if (!$invoice) {
        $conn->close();
        sendJSON(['success' => false, 'error' => 'Booking not found'], 404);
    }

    if ($format === 'html') {
        $conn->close();
        header('Content-Type: text/html; charset=UTF-8');
        echo renderInvoiceHtmlDocument($invoice);
        exit;
    }

    if ($format === 'pdf') {
        $pdf = buildInvoicePdf($invoice);
        $conn->close();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $invoice['invoiceNumber'] . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    $conn->close();

    sendJSON([
        'success' => true,
        'data' => $invoice,
    ]);

} catch (Throwable $e) {
    if (function_exists('debugLog')) {
        debugLog('INVOICE_GET_ERROR', ['error' => $e->getMessage()]);
    }
    sendJSON(['success' => false, 'error' => $e->getMessage()], 500);
}
?>
