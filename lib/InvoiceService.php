<?php
/**
 * InvoiceService - Invoice generation, rendering and delivery.
 *
 * - Persists one invoice per booking in the `invoices` table so invoice
 *   numbers are stable and generation is idempotent.
 * - Builds invoice data from bookings + booking_items + tours + customers
 *   + promo_code_usages so booking/customer/payment details are always
 *   pulled from the live booking record.
 * - Renders a standalone printable HTML invoice, a real PDF (via SimplePdf)
 *   and an email body, and sends the invoice email via sendSmtpEmail().
 *
 * Entry points used elsewhere:
 *   getInvoiceForBooking($conn, $idOrRef)   -> invoice data array|null
 *   renderInvoiceHtmlDocument($inv)         -> printable HTML page
 *   buildInvoicePdf($inv)                   -> raw PDF bytes
 *   sendInvoiceForBooking($conn, $idOrRef)  -> ['success'=>bool, ...]
 */

require_once __DIR__ . '/MailService.php';
require_once __DIR__ . '/SimplePdf.php';
require_once __DIR__ . '/BookingNotifier.php';

/**
 * Ensure the invoices table exists (same lazy-migration style as
 * ensureScheduledEmailsTable in BookingNotifier).
 */
function ensureInvoicesTable($conn) {
    return $conn->query(
        "CREATE TABLE IF NOT EXISTS invoices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            booking_id INT NOT NULL,
            invoice_number VARCHAR(40) NOT NULL,
            issue_date DATE NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'ISSUED',
            currency VARCHAR(8) NOT NULL DEFAULT 'SEK',
            subtotal DECIMAL(10,2) NOT NULL DEFAULT 0,
            discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            promo_code VARCHAR(60) NULL,
            total_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            paid_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            balance_due DECIMAL(10,2) NOT NULL DEFAULT 0,
            customer_name VARCHAR(255) NOT NULL DEFAULT '',
            customer_email VARCHAR(255) NOT NULL DEFAULT '',
            customer_phone VARCHAR(40) NULL,
            billing_address VARCHAR(512) NULL,
            sent_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_booking (booking_id),
            UNIQUE KEY uq_number (invoice_number)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

/**
 * Look up a booking row by numeric id or booking_reference.
 */
function findBookingForInvoice($conn, $idOrRef) {
    if (is_numeric($idOrRef)) {
        $stmt = $conn->prepare(
            "SELECT b.*, t.title AS tour_name, t.location AS tour_location, t.country AS tour_country,
                    t.price AS tour_unit_price, t.currency AS tour_currency, t.duration_days AS tour_duration
             FROM bookings b
             LEFT JOIN tours t ON t.id = b.tour_id
             WHERE b.id = ? AND b.deleted_at IS NULL
             LIMIT 1"
        );
        $id = (int) $idOrRef;
        $stmt->bind_param('i', $id);
    } else {
        $stmt = $conn->prepare(
            "SELECT b.*, t.title AS tour_name, t.location AS tour_location, t.country AS tour_country,
                    t.price AS tour_unit_price, t.currency AS tour_currency, t.duration_days AS tour_duration
             FROM bookings b
             LEFT JOIN tours t ON t.id = b.tour_id
             WHERE b.booking_reference = ? AND b.deleted_at IS NULL
             LIMIT 1"
        );
        $ref = (string) $idOrRef;
        $stmt->bind_param('s', $ref);
    }
    if (!$stmt) {
        return null;
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Read company + notification settings for invoice branding/sending.
 */
function getInvoiceCompanySettings($conn) {
    $s = [
        'company_name' => 'Aventra Booking',
        'company_email' => '',
        'company_phone' => '',
        'company_website' => '',
        'company_address' => '',
        'company_city' => '',
        'company_postal_code' => '',
        'company_country' => '',
        'company_vat_number' => '',
        'company_registration_number' => '',
        'company_bank_name' => '',
        'company_bank_account_number' => '',
        'company_bank_swift_code' => '',
        'client_notification_email' => '',
    ];

    $res = @$conn->query("SELECT category, `key`, `value` FROM settings WHERE category IN ('Company', 'Notification')");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $k = strtolower($row['category']) . '_' . $row['key'];
            if (array_key_exists($k, $s) && $row['value'] !== null && $row['value'] !== '') {
                $s[$k] = $row['value'];
            }
        }
        $res->free();
    }
    return $s;
}

/**
 * Build the complete invoice dataset for a booking and persist/sync the
 * invoices row. Returns null when the booking does not exist.
 *
 * @param mysqli $conn
 * @param int|string $idOrRef  bookings.id OR bookings.booking_reference
 */
function getInvoiceForBooking($conn, $idOrRef) {
    ensureInvoicesTable($conn);

    $booking = findBookingForInvoice($conn, $idOrRef);
    if (!$booking) {
        return null;
    }
    $bookingId = (int) $booking['id'];

    // --- Line items -----------------------------------------------------
    // Prefer the recorded booking_items; participants were stored at the
    // discounted per-person price, so rebuild the primary tour line from
    // the tour price and keep add-on lines as recorded.
    $items = [];
    $subtotal = 0.0;

    $guests = max(1, (int) $booking['number_of_people']);
    $tourUnit = isset($booking['tour_unit_price']) ? (float) $booking['tour_unit_price'] : 0.0;
    $tourName = $booking['tour_name'] ?: 'Tour booking';
    $tourLineTotal = round($tourUnit * $guests, 2);
    if ($tourLineTotal > 0) {
        $items[] = [
            'description' => $tourName . ' - ' . $guests . ' person(s)',
            'quantity'    => $guests,
            'unitPrice'   => $tourUnit,
            'amount'      => $tourLineTotal,
        ];
        $subtotal += $tourLineTotal;
    }

    $addonsTotal = 0.0;
    $itemStmt = $conn->prepare(
        "SELECT item_type, item_description, quantity, unit_price, subtotal
         FROM booking_items WHERE booking_id = ? AND item_type = 'addon' ORDER BY id"
    );
    if ($itemStmt) {
        $itemStmt->bind_param('i', $bookingId);
        $itemStmt->execute();
        $res = $itemStmt->get_result();
        while ($it = $res->fetch_assoc()) {
            $amount = (float) $it['subtotal'];
            $items[] = [
                'description' => $it['item_description'],
                'quantity'    => (int) $it['quantity'],
                'unitPrice'   => (float) $it['unit_price'],
                'amount'      => $amount,
            ];
            $addonsTotal += $amount;
        }
        $itemStmt->close();
    }
    $subtotal += $addonsTotal;

    // Fallback when no line data exists at all
    if (empty($items)) {
        $total = (float) $booking['total_price'];
        $items[] = [
            'description' => $tourName . ' - ' . $guests . ' person(s)',
            'quantity'    => $guests,
            'unitPrice'   => $guests > 0 ? round($total / $guests, 2) : $total,
            'amount'      => $total,
        ];
        $subtotal = $total;
    }

    // --- Promo discount --------------------------------------------------
    $discount = 0.0;
    $promoCode = null;
    $promoStmt = $conn->prepare(
        "SELECT p.code, u.discount_applied
         FROM promo_code_usages u
         JOIN promo_codes p ON p.id = u.promo_code_id
         WHERE u.booking_id = ? ORDER BY u.id DESC LIMIT 1"
    );
    if ($promoStmt) {
        $promoStmt->bind_param('i', $bookingId);
        $promoStmt->execute();
        $row = $promoStmt->get_result()->fetch_assoc();
        $promoStmt->close();
        if ($row) {
            $discount = (float) $row['discount_applied'];
            $promoCode = $row['code'];
        }
    }

    // --- Totals -----------------------------------------------------------
    $total = (float) $booking['total_price'];
    // If subtotal - discount doesn't reconcile with the stored total
    // (e.g. items missing), trust the booking's authoritative total.
    if ($subtotal - $discount > 0 && abs(($subtotal - $discount) - $total) > 0.02) {
        $subtotal = round($total + $discount, 2);
    }

    $paymentStatus = $booking['payment_status'] ?? 'pending';
    if ($paymentStatus === 'paid') {
        $paid = $total;
    } elseif ($paymentStatus === 'refunded') {
        $paid = 0.0;
    } else {
        $paid = (float) $booking['deposit_paid'];
    }
    $paid = min($paid, $total);
    $balance = max(0.0, round($total - $paid, 2));

    // --- Customer / billing ----------------------------------------------
    $billingAddress = '';
    if (!empty($booking['customer_id'])) {
        $cStmt = $conn->prepare(
            "SELECT address, zip_code, city, country FROM customers WHERE id = ? LIMIT 1"
        );
        if ($cStmt) {
            $cid = (int) $booking['customer_id'];
            $cStmt->bind_param('i', $cid);
            $cStmt->execute();
            $c = $cStmt->get_result()->fetch_assoc();
            $cStmt->close();
            if ($c) {
                $billingAddress = trim(implode(', ', array_filter([
                    $c['address'] ?? '',
                    trim(($c['zip_code'] ?? '') . ' ' . ($c['city'] ?? '')),
                    $c['country'] ?? '',
                ])));
            }
        }
    }

    $currency = $booking['tour_currency'] ?: 'SEK';

    // --- Persist / sync invoice row --------------------------------------
    $existing = null;
    $ex = $conn->prepare("SELECT id, invoice_number, issue_date, sent_at FROM invoices WHERE booking_id = ? LIMIT 1");
    if ($ex) {
        $ex->bind_param('i', $bookingId);
        $ex->execute();
        $existing = $ex->get_result()->fetch_assoc();
        $ex->close();
    }

    if (!$existing) {
        $invoiceNumber = 'INV-' . date('Y') . '-' . str_pad((string) $bookingId, 4, '0', STR_PAD_LEFT);
        // Extremely unlikely collision on unique key -> bump suffix
        $chk = $conn->prepare("SELECT id FROM invoices WHERE invoice_number = ?");
        if ($chk) {
            $suffix = 0;
            $candidate = $invoiceNumber;
            while (true) {
                $chk->bind_param('s', $candidate);
                $chk->execute();
                if ($chk->get_result()->num_rows === 0) {
                    break;
                }
                $suffix++;
                $candidate = $invoiceNumber . '-' . $suffix;
            }
            $chk->close();
            $invoiceNumber = $candidate;
        }
        $issueDate = date('Y-m-d');
        $status = 'ISSUED';
        $ins = $conn->prepare(
            "INSERT INTO invoices
             (booking_id, invoice_number, issue_date, status, currency,
              subtotal, discount_amount, promo_code, total_amount, paid_amount, balance_due,
              customer_name, customer_email, customer_phone, billing_address)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        if ($ins) {
            $ins->bind_param(
                'issssddsdddssss',
                $bookingId, $invoiceNumber, $issueDate, $status, $currency,
                $subtotal, $discount, $promoCode, $total, $paid, $balance,
                $booking['customer_name'], $booking['customer_email'],
                $booking['customer_phone'], $billingAddress
            );
            @$ins->execute();
            $ins->close();
        }
        $existing = ['invoice_number' => $invoiceNumber, 'issue_date' => $issueDate, 'sent_at' => null];
    } else {
        // Keep the stored snapshot in sync with the live booking data
        $upd = $conn->prepare(
            "UPDATE invoices SET currency = ?, subtotal = ?, discount_amount = ?, promo_code = ?,
             total_amount = ?, paid_amount = ?, balance_due = ?, customer_name = ?, customer_email = ?,
             customer_phone = ?, billing_address = ? WHERE booking_id = ?"
        );
        if ($upd) {
            $upd->bind_param(
                'sddsdddssssi',
                $currency, $subtotal, $discount, $promoCode, $total, $paid, $balance,
                $booking['customer_name'], $booking['customer_email'],
                $booking['customer_phone'], $billingAddress, $bookingId
            );
            @$upd->execute();
            $upd->close();
        }
    }

    return [
        'invoiceNumber' => $existing['invoice_number'],
        'issueDate'     => $existing['issue_date'],
        'sentAt'        => $existing['sent_at'] ?? null,
        'currency'      => $currency,
        'items'         => $items,
        'subtotal'      => $subtotal,
        'discount'      => $discount,
        'promoCode'     => $promoCode,
        'total'         => $total,
        'paid'          => $paid,
        'balance'       => $balance,
        'paymentStatus' => $paymentStatus,
        'bookingStatus' => $booking['status'],
        'customer'      => [
            'name'    => $booking['customer_name'],
            'email'   => $booking['customer_email'],
            'phone'   => $booking['customer_phone'],
            'address' => $billingAddress,
        ],
        'booking'       => [
            'id'            => $bookingId,
            'reference'     => $booking['booking_reference'],
            'tourName'      => $tourName,
            'tourLocation'  => $booking['tour_location'],
            'tourCountry'   => $booking['tour_country'],
            'tourDuration'  => (int) ($booking['tour_duration'] ?? 0),
            'guests'        => $guests,
            'bookingDate'   => $booking['booking_date'],
            'departureDate' => $booking['departure_date'],
            'returnDate'    => $booking['return_date'],
            'status'        => $booking['status'],
            'paymentStatus' => $paymentStatus,
        ],
        'company'       => getInvoiceCompanySettings($conn),
    ];
}

/** Money formatting shared by HTML and PDF renderers. */
function invoiceMoney($amount, $currency) {
    return number_format((float) $amount, 2, '.', ' ') . ' ' . $currency;
}

/**
 * URL that opens the printable invoice for a booking.
 * Used inside the invoice email so customers can view/save the invoice.
 */
function invoicePublicViewUrl($invoice) {
    $base = getenv('API_PUBLIC_URL') ?: getenv('BACKEND_URL') ?: '';
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $dir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/api'), '/');
        $base = $scheme . '://' . $host . $dir;
    } else {
        $base = rtrim($base, '/');
        // Allow configuring the API root without /api suffix
        if (substr($base, -4) !== '/api') {
            $base .= '/api';
        }
    }
    $ref = $invoice['booking']['reference'];
    $key = invoiceAccessKey($ref);
    return $base . '/invoice-get.php?ref=' . urlencode($ref) . '&key=' . $key . '&format=html';
}

/** Unguessable key for public invoice links (?ref=...&key=...). */
function invoiceAccessKey($bookingReference) {
    $secret = getenv('JWT_SECRET') ?: (defined('JWT_SECRET') ? JWT_SECRET : 'aventra');
    return substr(hash_hmac('sha256', 'invoice|' . $bookingReference, $secret), 0, 24);
}

/**
 * Standalone printable HTML invoice document (for ?format=html and print/PDF).
 */
function renderInvoiceHtmlDocument($inv) {
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $m = function ($a) use ($inv) { return invoiceMoney($a, $inv['currency']); };
    $c = $inv['company'];
    $b = $inv['booking'];

    $rows = '';
    foreach ($inv['items'] as $it) {
        $rows .= '<tr>'
            . '<td>' . $e($it['description']) . '</td>'
            . '<td class="num">' . (int) $it['quantity'] . '</td>'
            . '<td class="num">' . $e($m($it['unitPrice'])) . '</td>'
            . '<td class="num">' . $e($m($it['amount'])) . '</td>'
            . '</tr>';
    }

    $discountRow = $inv['discount'] > 0
        ? '<tr><td colspan="3" class="num">Discount' . ($inv['promoCode'] ? ' (' . $e($inv['promoCode']) . ')' : '') . '</td><td class="num">-' . $e($m($inv['discount'])) . '</td></tr>'
        : '';

    $companyLines = array_map($e, array_filter([
        $c['company_name'],
        trim($c['company_address'] . ' ' . $c['company_postal_code'] . ' ' . $c['company_city']),
        $c['company_country'],
        $c['company_vat_number'] ? 'VAT: ' . $c['company_vat_number'] : '',
        $c['company_email'],
        $c['company_phone'],
    ]));

    $payStatusLabel = strtoupper($inv['paymentStatus']);
    $payColor = $inv['paymentStatus'] === 'paid' ? '#15803d' : ($inv['paymentStatus'] === 'partial' ? '#b45309' : '#b91c1c');

    return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Invoice ' . $e($inv['invoiceNumber']) . '</title>'
        . '<style>
            * { box-sizing: border-box; }
            body { font-family: Arial, Helvetica, sans-serif; color: #111827; margin: 0; padding: 32px; }
            .invoice { max-width: 800px; margin: 0 auto; }
            .top { display: flex; justify-content: space-between; margin-bottom: 32px; }
            .muted { color: #6b7280; font-size: 13px; line-height: 1.5; }
            h1 { font-size: 28px; margin: 0 0 4px; letter-spacing: 1px; }
            h2 { font-size: 13px; text-transform: uppercase; color: #6b7280; margin: 0 0 8px; }
            .cols { display: flex; gap: 48px; margin-bottom: 28px; }
            .cols > div { flex: 1; }
            table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
            th { text-align: left; font-size: 12px; text-transform: uppercase; color: #6b7280; border-bottom: 2px solid #111827; padding: 8px 6px; }
            td { padding: 10px 6px; border-bottom: 1px solid #e5e7eb; font-size: 14px; }
            .num { text-align: right; }
            th.num { text-align: right; }
            .totals { width: 300px; margin-left: auto; margin-top: 16px; }
            .totals td { border: none; padding: 4px 6px; }
            .totals .grand td { font-weight: bold; font-size: 16px; border-top: 2px solid #111827; padding-top: 10px; }
            .status { display: inline-block; font-weight: bold; color: ' . $payColor . '; border: 1px solid ' . $payColor . '; border-radius: 4px; padding: 2px 10px; font-size: 12px; }
            .footer { margin-top: 48px; padding-top: 16px; border-top: 1px solid #e5e7eb; }
            .printbar { max-width: 800px; margin: 0 auto 16px; text-align: right; }
            .printbar button { padding: 8px 18px; font-size: 14px; cursor: pointer; }
            @media print { .printbar { display: none; } body { padding: 0; } }
        </style></head><body>'
        . '<div class="printbar"><button onclick="window.print()">Print / Save as PDF</button></div>'
        . '<div class="invoice">'
        . '<div class="top"><div><h1>INVOICE</h1>'
        . '<div class="muted">' . $e($inv['invoiceNumber']) . '<br>Issued: ' . $e($inv['issueDate']) . '</div></div>'
        . '<div class="muted" style="text-align:right">' . implode('<br>', $companyLines) . '</div></div>'
        . '<div class="cols">'
        . '<div><h2>Bill To</h2><strong>' . $e($inv['customer']['name']) . '</strong><div class="muted">'
        . $e($inv['customer']['email']) . '<br>' . $e($inv['customer']['phone'])
        . ($inv['customer']['address'] ? '<br>' . $e($inv['customer']['address']) : '')
        . '</div></div>'
        . '<div><h2>Booking</h2><div class="muted">'
        . 'Reference: <strong style="color:#111827">' . $e($b['reference']) . '</strong><br>'
        . $e($b['tourName'])
        . ($b['tourLocation'] ? ' &middot; ' . $e($b['tourLocation']) : '') . '<br>'
        . ($b['departureDate'] ? 'Departure: ' . $e($b['departureDate']) . '<br>' : '')
        . ($b['returnDate'] ? 'Return: ' . $e($b['returnDate']) . '<br>' : '')
        . 'Guests: ' . (int) $b['guests'] . '<br>'
        . 'Booking status: ' . $e(ucfirst($b['status']))
        . '</div></div>'
        . '<div><h2>Payment</h2><div class="muted">'
        . '<span class="status">' . $e($payStatusLabel) . '</span><br><br>'
        . 'Paid: ' . $e($m($inv['paid'])) . '<br>'
        . 'Balance due: ' . $e($m($inv['balance']))
        . '</div></div>'
        . '</div>'
        . '<table><thead><tr><th>Description</th><th class="num">Qty</th><th class="num">Unit price</th><th class="num">Amount</th></tr></thead>'
        . '<tbody>' . $rows . '</tbody></table>'
        . '<table class="totals"><tbody>'
        . '<tr><td class="num muted">Subtotal</td><td class="num">' . $e($m($inv['subtotal'])) . '</td></tr>'
        . $discountRow
        . '<tr class="grand"><td class="num">Total</td><td class="num">' . $e($m($inv['total'])) . '</td></tr>'
        . '<tr><td class="num muted">Paid</td><td class="num">-' . $e($m($inv['paid'])) . '</td></tr>'
        . '<tr><td class="num" style="font-weight:bold">Balance due</td><td class="num" style="font-weight:bold">' . $e($m($inv['balance'])) . '</td></tr>'
        . '</tbody></table>'
        . '<div class="footer muted">'
        . ($c['company_bank_account_number'] ? 'Bank: ' . $e($c['company_bank_name']) . ' ' . $e($c['company_bank_account_number'])
            . ($c['company_bank_swift_code'] ? ' &middot; SWIFT: ' . $e($c['company_bank_swift_code']) : '') . '<br>' : '')
        . 'Thank you for choosing ' . $e($c['company_name']) . '!'
        . '</div></div></body></html>';
}

/**
 * Email body for the invoice email (summary + link + key figures).
 * $context adjusts the intro line for the triggering event:
 *   'confirmed' | 'partial' | 'paid' | 'completed' | null
 */
function renderInvoiceEmailHtml($inv, $viewUrl, $context = null) {
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $m = function ($a) use ($inv) { return invoiceMoney($a, $inv['currency']); };
    $c = $inv['company'];
    $b = $inv['booking'];

    $intro = 'thank you for your booking. Your invoice is attached as a PDF and can also be viewed online.';
    if ($context === 'confirmed') {
        $intro = 'your booking has been confirmed. Please find your invoice attached as a PDF - it can also be viewed online.';
    } elseif ($context === 'partial') {
        $intro = 'we have received your payment. Your updated invoice is attached - it shows the amount paid and the remaining balance.';
    } elseif ($context === 'paid') {
        $intro = 'we have received your payment in full - thank you. Your paid invoice is attached.';
    } elseif ($context === 'completed') {
        $intro = 'your booking is complete and paid - thank you. Your final invoice is attached.';
    }

    return '<html><body style="font-family:Arial,Helvetica,sans-serif;color:#111827;margin:0;padding:0;background:#f3f4f6;">'
        . '<div style="max-width:600px;margin:0 auto;padding:24px;">'
        . '<div style="background:#ffffff;border-radius:8px;padding:32px;border:1px solid #e5e7eb;">'
        . '<h2 style="margin:0 0 8px;">Your invoice from ' . $e($c['company_name']) . '</h2>'
        . '<p style="color:#6b7280;margin:0 0 24px;">Hi ' . $e($inv['customer']['name']) . ', ' . $intro . '</p>'
        . '<table style="width:100%;border-collapse:collapse;margin-bottom:24px;">'
        . '<tr><td style="padding:8px 0;color:#6b7280;width:40%;">Invoice number</td><td style="padding:8px 0;font-weight:bold;">' . $e($inv['invoiceNumber']) . '</td></tr>'
        . '<tr><td style="padding:8px 0;color:#6b7280;">Booking reference</td><td style="padding:8px 0;font-weight:bold;">' . $e($b['reference']) . '</td></tr>'
        . '<tr><td style="padding:8px 0;color:#6b7280;">Tour</td><td style="padding:8px 0;">' . $e($b['tourName']) . '</td></tr>'
        . ($b['departureDate'] ? '<tr><td style="padding:8px 0;color:#6b7280;">Departure</td><td style="padding:8px 0;">' . $e($b['departureDate']) . '</td></tr>' : '')
        . '<tr><td style="padding:8px 0;color:#6b7280;">Total amount</td><td style="padding:8px 0;font-weight:bold;">' . $e($m($inv['total'])) . '</td></tr>'
        . '<tr><td style="padding:8px 0;color:#6b7280;">Amount paid</td><td style="padding:8px 0;color:#15803d;font-weight:bold;">' . $e($m($inv['paid'])) . '</td></tr>'
        . ($inv['balance'] > 0 ? '<tr><td style="padding:8px 0;color:#6b7280;">Balance due</td><td style="padding:8px 0;color:#b91c1c;font-weight:bold;">' . $e($m($inv['balance'])) . '</td></tr>' : '')
        . '</table>'
        . '<p style="text-align:center;margin:24px 0;"><a href="' . $e($viewUrl) . '" style="background:#2563eb;color:#ffffff;padding:12px 28px;border-radius:6px;text-decoration:none;font-weight:bold;display:inline-block;">View invoice online</a></p>'
        . '<p style="color:#6b7280;font-size:13px;">If the button does not work, open this link in your browser:<br><a href="' . $e($viewUrl) . '" style="color:#2563eb;word-break:break-all;">' . $e($viewUrl) . '</a></p>'
        . '</div>'
        . '<p style="color:#9ca3af;font-size:12px;text-align:center;margin-top:16px;">' . $e($c['company_name'])
        . ($c['company_email'] ? ' &middot; ' . $e($c['company_email']) : '')
        . ($c['company_phone'] ? ' &middot; ' . $e($c['company_phone']) : '')
        . '</p></div></body></html>';
}

/**
 * Generate the invoice as a real PDF (A4) using SimplePdf.
 */
function buildInvoicePdf($inv) {
    $pdf = new SimplePdf();
    $L = 50;                    // left margin
    $R = 545;                   // right edge
    $gray = [0.42, 0.45, 0.50];
    $dark = [0.07, 0.09, 0.15];
    $brand = [0.15, 0.39, 0.92];
    $y = 800;

    $c = $inv['company'];
    $b = $inv['booking'];
    $money = function ($a) use ($inv) {
        return number_format((float) $a, 2, '.', ' ') . ' ' . $inv['currency'];
    };

    // Header
    $pdf->text($L, $y, 'INVOICE', 26, true, $brand);
    $pdf->text($L, $y - 18, $inv['invoiceNumber'], 11, true, $dark);
    $pdf->text($L, $y - 32, 'Issued: ' . $inv['issueDate'], 9, false, $gray);

    $cy = $y;
    foreach (array_filter([
        $c['company_name'],
        trim($c['company_address'] . ' ' . $c['company_postal_code'] . ' ' . $c['company_city']),
        $c['company_country'],
        $c['company_vat_number'] ? 'VAT: ' . $c['company_vat_number'] : '',
        $c['company_email'],
        $c['company_phone'],
    ]) as $line) {
        $pdf->text(360, $cy, substr($line, 0, 45), 9, false, $gray);
        $cy -= 12;
    }

    $y -= 70;
    $pdf->line($L, $y, $R, $y, 1, [0.9, 0.91, 0.92]);
    $y -= 24;

    // Three columns: Bill To / Booking / Payment
    $pdf->text($L, $y, 'BILL TO', 8, true, $gray);
    $pdf->text(240, $y, 'BOOKING', 8, true, $gray);
    $pdf->text(420, $y, 'PAYMENT', 8, true, $gray);
    $y -= 15;

    $col1 = array_filter([
        $inv['customer']['name'],
        $inv['customer']['email'],
        $inv['customer']['phone'],
        $inv['customer']['address'],
    ]);
    $col2 = array_filter([
        'Ref: ' . $b['reference'],
        $b['tourName'],
        $b['tourLocation'],
        $b['departureDate'] ? 'Departure: ' . $b['departureDate'] : '',
        $b['returnDate'] ? 'Return: ' . $b['returnDate'] : '',
        'Guests: ' . $b['guests'],
        'Status: ' . ucfirst($b['status']),
    ]);
    $col3 = [
        strtoupper($inv['paymentStatus']),
        'Paid: ' . $money($inv['paid']),
        'Balance: ' . $money($inv['balance']),
    ];

    $y0 = $y;
    foreach ($col1 as $i => $t) $pdf->text($L, $y0 - $i * 12, substr($t, 0, 34), 9, $i === 0, $i === 0 ? $dark : $gray);
    foreach ($col2 as $i => $t) $pdf->text(240, $y0 - $i * 12, substr($t, 0, 32), 9, false, $gray);
    foreach ($col3 as $i => $t) $pdf->text(420, $y0 - $i * 12, substr($t, 0, 26), 9, $i === 0, $i === 0 ? $dark : $gray);

    $y = $y0 - max(count($col1), count($col2), count($col3)) * 12 - 24;

    // Items table header
    $pdf->rect($L, $y - 4, $R - $L, 18, [0.96, 0.97, 0.98]);
    $pdf->text($L + 4, $y + 1, 'DESCRIPTION', 8, true, $gray);
    $pdf->text(360, $y + 1, 'QTY', 8, true, $gray);
    $pdf->text(400, $y + 1, 'UNIT PRICE', 8, true, $gray);
    $pdf->text(480, $y + 1, 'AMOUNT', 8, true, $gray);
    $y -= 22;

    $newPageIfNeeded = function () use (&$y, $pdf, $L, $R, $gray) {
        if ($y < 140) {
            $pdf->addPage();
            $y = 780;
        }
    };

    foreach ($inv['items'] as $it) {
        $newPageIfNeeded();
        $pdf->text($L + 4, $y, substr($it['description'], 0, 58), 9, false, $dark);
        $pdf->text(360, $y, (string) (int) $it['quantity'], 9, false, $dark);
        $pdf->text(400, $y, $money($it['unitPrice']), 9, false, $dark);
        $pdf->text(480, $y, $money($it['amount']), 9, false, $dark);
        $y -= 10;
        $pdf->line($L, $y - 4, $R, $y - 4, 0.5, [0.92, 0.93, 0.94]);
        $y -= 8;
    }

    // Totals block (right aligned)
    $newPageIfNeeded();
    $y -= 8;
    $totals = [
        ['Subtotal', $money($inv['subtotal']), false],
        $inv['discount'] > 0 ? ['Discount' . ($inv['promoCode'] ? ' (' . $inv['promoCode'] . ')' : ''), '-' . $money($inv['discount']), false] : null,
        ['Total', $money($inv['total']), true],
        ['Paid', '-' . $money($inv['paid']), false],
        ['Balance due', $money($inv['balance']), true],
    ];
    foreach ($totals as $row) {
        if (!$row) continue;
        [$label, $val, $bold] = $row;
        $pdf->text(360, $y, $label, $bold ? 10 : 9, $bold, $bold ? $dark : $gray);
        $pdf->text(480, $y, $val, $bold ? 10 : 9, $bold, $dark);
        $y -= $bold ? 18 : 13;
    }

    // Footer
    $footerY = 60;
    $pdf->line($L, $footerY + 14, $R, $footerY + 14, 0.5, [0.9, 0.91, 0.92]);
    $foot = 'Thank you for choosing ' . $c['company_name'] . '!';
    if ($c['company_bank_account_number']) {
        $foot = 'Bank: ' . trim($c['company_bank_name'] . ' ' . $c['company_bank_account_number'])
            . ($c['company_bank_swift_code'] ? '  SWIFT: ' . $c['company_bank_swift_code'] : '') . '   |   ' . $foot;
    }
    $pdf->text($L, $footerY, substr($foot, 0, 105), 8, false, $gray);

    return $pdf->render();
}

/**
 * Whether an automatic invoice email is allowed for a trigger context.
 * Controlled by Notification settings:
 *   invoice_email_enabled   - master switch for auto invoice emails
 *   invoice_partial_enabled - allow sending on partial payments
 *   disabled_events         - 'invoice_sent' also disables all auto sends
 *
 * @param string $context 'confirmed' | 'partial' | 'paid' | 'completed'
 */
function invoiceAutoSendAllowed($conn, $context) {
    $ns = function_exists('getNotificationSettings') ? getNotificationSettings($conn) : [];
    $disabled = array_map('trim', explode(',', strtolower((string) ($ns['disabled_events'] ?? ''))));
    if (in_array('invoice_sent', $disabled, true)) {
        return false;
    }
    if (!notifySettingEnabled($ns['invoice_email_enabled'] ?? '1')) {
        return false;
    }
    if ($context === 'partial' && !notifySettingEnabled($ns['invoice_partial_enabled'] ?? '1')) {
        return false;
    }
    return true;
}

/**
 * Generate the invoice for a booking and email it to the customer
 * (or an explicit override address). PDF is attached; HTML body contains
 * the summary + a link to the printable invoice.
 *
 * @param string|null $context  Trigger context for the email intro
 *        ('confirmed' | 'partial' | 'paid' | 'completed')
 * @return array{success:bool, error?:string, to?:string, invoiceNumber?:string, alreadySent?:bool}
 */
function sendInvoiceForBooking($conn, $idOrRef, $toOverride = null, $context = null) {
    $inv = getInvoiceForBooking($conn, $idOrRef);
    if (!$inv) {
        return ['success' => false, 'error' => 'Booking not found'];
    }

    $to = trim($toOverride ?: $inv['customer']['email']);
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'error' => 'No valid customer email on the booking'];
    }

    $viewUrl = invoicePublicViewUrl($inv);
    $subject = 'Invoice ' . $inv['invoiceNumber'] . ' - ' . $inv['company']['company_name'];
    $html = renderInvoiceEmailHtml($inv, $viewUrl, $context);

    // Attach the invoice PDF
    $pdfBytes = null;
    try {
        $pdfBytes = buildInvoicePdf($inv);
    } catch (Throwable $e) {
        if (function_exists('debugLog')) {
            debugLog('INVOICE PDF BUILD FAILED', ['booking' => $idOrRef, 'error' => $e->getMessage()]);
        }
    }
    $attachments = [];
    if ($pdfBytes) {
        $attachments[] = [
            'filename'    => $inv['invoiceNumber'] . '.pdf',
            'contentType' => 'application/pdf',
            'data'        => $pdfBytes,
        ];
    }

    $result = sendSmtpEmail($conn, $to, $subject, $html, null, $attachments);
    if (!$result['success']) {
        return ['success' => false, 'error' => $result['error'] ?? 'Failed to send invoice email'];
    }

    // Mark invoice as sent
    $stmt = $conn->prepare("UPDATE invoices SET sent_at = NOW(), status = 'SENT' WHERE booking_id = ?");
    if ($stmt) {
        $bid = (int) $inv['booking']['id'];
        $stmt->bind_param('i', $bid);
        @$stmt->execute();
        $stmt->close();
    }

    if (function_exists('debugLog')) {
        debugLog('INVOICE SENT', [
            'booking' => $inv['booking']['id'],
            'invoice' => $inv['invoiceNumber'],
            'to'      => $to,
        ]);
    }

    return [
        'success'       => true,
        'to'            => $to,
        'invoiceNumber' => $inv['invoiceNumber'],
    ];
}
?>
