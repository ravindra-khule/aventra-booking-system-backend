-- ============================================================
-- Dynamic Multi-Language Support
-- ============================================================
-- Adds the tables required to manage UI languages and their
-- translations from the backend (Admin > Settings > Languages).
--
-- languages              – one row per available UI language
-- language_translations  – i18next resource bundle (JSON) per
--                          language + namespace
--
-- After running this file, import language-translations-seed.sql
-- to populate the initial English + Swedish translations
-- (generated from the frontend locale files).
-- ============================================================

CREATE TABLE IF NOT EXISTS `languages` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `code` VARCHAR(10) NOT NULL COMMENT 'ISO language code, e.g. en, sv, es, pt-BR',
  `name` VARCHAR(100) NOT NULL COMMENT 'English display name, e.g. Spanish',
  `native_name` VARCHAR(100) NOT NULL COMMENT 'Name in the language itself, e.g. Español',
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Shown in the frontend language selector',
  `is_default` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Fallback/default UI language',
  `sort_order` INT NOT NULL DEFAULT 0 COMMENT 'Ordering in the language selector',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_code` (`code`),
  INDEX `idx_enabled` (`is_enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `language_translations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `language_code` VARCHAR(10) NOT NULL,
  `namespace` VARCHAR(50) NOT NULL COMMENT 'i18next namespace: common, nav, home, tourDetails, booking, myPages, waitlist, admin, footer, demoLogin, settings',
  `translations` LONGTEXT NOT NULL COMMENT 'JSON object of translation key/value pairs',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_lang_ns` (`language_code`, `namespace`),
  INDEX `idx_language` (`language_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed the two existing languages. English stays the technical
-- fallback (matches i18next fallbackLng) and is marked default.
INSERT INTO `languages` (`code`, `name`, `native_name`, `is_enabled`, `is_default`, `sort_order`) VALUES
  ('en', 'English', 'English', 1, 1, 1),
  ('sv', 'Swedish', 'Svenska', 1, 0, 2)
ON DUPLICATE KEY UPDATE `code` = `code`;
