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
 * DELETE /api/bookings-delete.php
 * Delete a booking (soft delete - mark as deleted)
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../lib/AuthMiddleware.php';

// Deleting records is restricted to Super Admin only
AuthMiddleware::verifyTokenWithRole(['SUPER_ADMIN']);

// Email notifications are best-effort: a missing notifier must never break bookings.
$__notifierPath = __DIR__ . '/../../lib/BookingNotifier.php';
if (is_file($__notifierPath)) {
    require_once $__notifierPath;
}

try {
    // Get the request method
    $method = $_SERVER['REQUEST_METHOD'];
    
    // Get JSON body once
    $body = json_decode(file_get_contents('php://input'), true);
    
    if (!$body) {
        sendJSON(['success' => false, 'error' => 'Invalid JSON body'], 400);
    }
    
    // Support both DELETE and POST with _method=DELETE for compatibility
    if ($method === 'POST' && isset($body['_method'])) {
        $method = $body['_method'];
    }
    
    if ($method !== 'DELETE' && $method !== 'POST') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }
    
    $id = $body['id'] ?? null;
    
    if (!$id) {
        sendJSON(['success' => false, 'error' => 'Booking ID is required'], 400);
    }
    
    $conn = getDB();
    $conn->begin_transaction();
    
    // Check if booking exists
    $checkSql = "SELECT id, status, tour_id, number_of_people FROM bookings WHERE id = ? AND deleted_at IS NULL";
    $checkStmt = $conn->prepare($checkSql);
    $checkStmt->bind_param('i', $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();
    
    if ($checkResult->num_rows === 0) {
        $conn->rollback();
        sendJSON(['success' => false, 'error' => 'Booking not found'], 404);
    }
    $booking = $checkResult->fetch_assoc();
    $checkStmt->close();
    
    // Soft delete the booking (mark as deleted)
    $deleteSql = "UPDATE bookings SET deleted_at = NOW(), status = 'cancelled', updated_at = NOW() WHERE id = ?";
    $deleteStmt = $conn->prepare($deleteSql);
    
    if (!$deleteStmt) {
        sendJSON(['success' => false, 'error' => 'Query prepare failed'], 500);
    }
    
    $deleteStmt->bind_param('i', $id);
    
    if (!$deleteStmt->execute()) {
        $conn->rollback();
        sendJSON(['success' => false, 'error' => 'Failed to delete booking'], 500);
    }
    
    $deleteStmt->close();
    
    // Restore tour spots if the booking was still holding them
    if (!in_array($booking['status'], ['cancelled', 'refunded'])) {
        $restoreSql = "UPDATE tours SET available_spots = LEAST(max_capacity, available_spots + ?) WHERE id = ?";
        $restoreStmt = $conn->prepare($restoreSql);
        $restoreStmt->bind_param('ii', $booking['number_of_people'], $booking['tour_id']);
        $restoreStmt->execute();
        $restoreStmt->close();
    }
    
    $conn->commit();
    
    // Fire lifecycle notifications (best-effort - never break the delete response)
    $emailsSent = 0;
    if (function_exists('notifyBookingEvent')) {
        try {
            $notifySummary = notifyBookingEvent($conn, 'booking_cancelled_client', $id);
            $emailsSent = $notifySummary['sent'] ?? 0;
            cancelBookingReminders($conn, $id);
        } catch (Throwable $e) {
            if (function_exists('debugLog')) {
                debugLog('BOOKING_DELETE_NOTIFY_FAILED', ['booking' => $id, 'error' => $e->getMessage()]);
            }
        }
    }
    
    $conn->close();
    
    sendJSON([
        'success' => true,
        'message' => 'Booking deleted successfully',
        'data' => ['emailsSent' => $emailsSent]
    ]);
    
} catch (Throwable $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
