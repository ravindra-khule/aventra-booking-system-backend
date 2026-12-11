<?php
/**
 * Setup: Dynamic Multi-Language Support
 *
 * Creates the `languages` and `language_translations` tables and
 * seeds the two existing languages (en, sv). If the generated
 * `language-translations-seed.sql` file is present next to this
 * script, it is applied as well to populate the initial
 * English + Swedish translation bundles.
 *
 * Run once:  php setup-languages.php   (or open in browser)
 * Safe to re-run: all statements are idempotent.
 */

require_once __DIR__ . '/config.php';

$cli = php_sapi_name() === 'cli';
$nl = $cli ? "\n" : "<br>\n";
if (!$cli) header('Content-Type: text/plain; charset=UTF-8');

echo "=== Dynamic Language Setup ==={$nl}";

$conn = getDB();

$statements = [
    "CREATE TABLE IF NOT EXISTS `languages` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `code` VARCHAR(10) NOT NULL,
        `name` VARCHAR(100) NOT NULL,
        `native_name` VARCHAR(100) NOT NULL,
        `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
        `is_default` TINYINT(1) NOT NULL DEFAULT 0,
        `sort_order` INT NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `unique_code` (`code`),
        INDEX `idx_enabled` (`is_enabled`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS `language_translations` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `language_code` VARCHAR(10) NOT NULL,
        `namespace` VARCHAR(50) NOT NULL,
        `translations` LONGTEXT NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `unique_lang_ns` (`language_code`, `namespace`),
        INDEX `idx_language` (`language_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "INSERT INTO `languages` (`code`, `name`, `native_name`, `is_enabled`, `is_default`, `sort_order`) VALUES
        ('en', 'English', 'English', 1, 1, 1),
        ('sv', 'Swedish', 'Svenska', 1, 0, 2)
     ON DUPLICATE KEY UPDATE `code` = `code`",
];

$ok = true;
foreach ($statements as $sql) {
    if ($conn->query($sql)) {
        echo "OK: " . substr(trim(preg_replace('/\s+/', ' ', $sql)), 0, 70) . "...{$nl}";
    } else {
        $ok = false;
        echo "FAILED: " . $conn->error . "{$nl}";
    }
}

// Apply the generated translation seed when present
$seedFile = __DIR__ . '/language-translations-seed.sql';
if (is_file($seedFile)) {
    echo "{$nl}Applying language-translations-seed.sql ...{$nl}";
    if ($conn->multi_query(file_get_contents($seedFile))) {
        do {
            if ($result = $conn->store_result()) {
                $result->free();
            }
        } while ($conn->more_results() && $conn->next_result());
        echo "OK: translation seed applied{$nl}";
    } else {
        $ok = false;
        echo "FAILED applying seed: " . $conn->error . "{$nl}";
    }
} else {
    echo "{$nl}Note: language-translations-seed.sql not found – tables created without seeded translations.{$nl}";
}

$conn->close();
echo "{$nl}=== " . ($ok ? "Done" : "Completed with errors") . " ==={$nl}";
?>
