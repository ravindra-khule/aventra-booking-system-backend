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
 * GET /api/invoices-list.php
 *
 * Lists invoices for admin invoice management.
 * Invoices are materialized on demand: any booking that is confirmed,
 * completed, or has a recorded payment (partial/paid) is guaranteed an
 * invoice row so the list reflects every invoice that should exist.
 * Cancelled and unpaid pending bookings without an invoice are skipped.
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

    $conn = getDB();
    ensureInvoicesTable($conn);

    // Bookings eligible for an invoice + bookings that already have one
    $res = $conn->query(
        "SELECT b.id
         FROM bookings b
         LEFT JOIN invoices i ON i.booking_id = b.id
         WHERE b.deleted_at IS NULL
           AND (i.id IS NOT NULL
                OR b.status IN ('confirmed', 'completed')
                OR b.payment_status IN ('partial', 'paid'))
         ORDER BY b.booking_date DESC
         LIMIT 500"
    );

    $invoices = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $inv = getInvoiceForBooking($conn, (int) $row['id']);
            if ($inv) {
                $invoices[] = $inv;
            }
        }
        $res->free();
    }

    $conn->close();

    sendJSON([
        'success' => true,
        'data' => $invoices,
        'total' => count($invoices),
    ]);

} catch (Throwable $e) {
    if (function_exists('debugLog')) {
        debugLog('INVOICES_LIST_ERROR', ['error' => $e->getMessage()]);
    }
    sendJSON(['success' => false, 'error' => $e->getMessage()], 500);
}
?>
