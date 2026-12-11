<?php
/**
 * Export languages + language_translations as a self-contained, re-runnable
 * SQL file for production import (e.g. Hostinger phpMyAdmin).
 *
 * Usage (inside the backend container):
 *   php export-languages-sql.php > prod-languages-export.sql
 * or against prod config:
 *   php export-languages-sql.php > /path/out.sql
 *
 * Every statement is idempotent: language rows and translation bundles are
 * upserted by their unique keys, so re-running refreshes data in place.
 */

require_once __DIR__ . '/config.php';

$conn = getDB();

echo "-- ============================================================\n";
echo "-- Languages + translations export (generated " . gmdate('Y-m-d\TH:i:s\Z') . ")\n";
echo "-- Idempotent: upserts by unique keys; safe to re-import.\n";
echo "-- ============================================================\n";
echo "SET NAMES utf8mb4;\n\n";

$rows = $conn->query(
    "SELECT code, name, native_name, is_enabled, is_default, sort_order
     FROM languages ORDER BY sort_order, id"
);
$values = [];
while ($row = $rows->fetch_assoc()) {
    $values[] = sprintf(
        "('%s', '%s', '%s', %d, %d, %d)",
        $conn->real_escape_string($row['code']),
        $conn->real_escape_string($row['name']),
        $conn->real_escape_string($row['native_name']),
        (int) $row['is_enabled'],
        (int) $row['is_default'],
        (int) $row['sort_order']
    );
}
echo "INSERT INTO `languages`\n";
echo "  (`code`, `name`, `native_name`, `is_enabled`, `is_default`, `sort_order`) VALUES\n";
echo implode(",\n", $values) . "\n";
echo "ON DUPLICATE KEY UPDATE\n";
echo "  `name` = VALUES(`name`),\n";
echo "  `native_name` = VALUES(`native_name`),\n";
echo "  `is_enabled` = VALUES(`is_enabled`),\n";
echo "  `is_default` = VALUES(`is_default`),\n";
echo "  `sort_order` = VALUES(`sort_order`);\n\n";

$rows = $conn->query(
    "SELECT language_code, namespace, translations FROM language_translations
     ORDER BY language_code, namespace"
);
while ($row = $rows->fetch_assoc()) {
    printf(
        "INSERT INTO `language_translations`\n" .
        "  (`language_code`, `namespace`, `translations`) VALUES ('%s', '%s', '%s')\n" .
        "ON DUPLICATE KEY UPDATE `translations` = VALUES(`translations`);\n",
        $conn->real_escape_string($row['language_code']),
        $conn->real_escape_string($row['namespace']),
        $conn->real_escape_string($row['translations'])
    );
}
$conn->close();
