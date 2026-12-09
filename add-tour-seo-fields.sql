-- Add SEO fields to tours table
-- Run: docker exec -i aventra-mysql mysql -uaventra_user -paventra_password aventra_db < add-tour-seo-fields.sql

ALTER TABLE `tours`
  ADD COLUMN `seo_title` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `description`,
  ADD COLUMN `seo_description` text COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seo_title`,
  ADD COLUMN `seo_keywords` varchar(512) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seo_description`;
