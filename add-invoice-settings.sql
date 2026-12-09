-- Invoice email settings (Notification category)
-- Run once on existing installations:
--   mysql -u <user> -p <database> < add-invoice-settings.sql
--
-- invoice_email_enabled   - master switch for automatic invoice emails
-- invoice_partial_enabled - send invoice when a partial payment is received

INSERT IGNORE INTO settings (category, `key`, value, type, description, is_encrypted, is_public) VALUES
('Notification', 'invoice_email_enabled',   '1', 'boolean', 'Auto-send invoice emails to customers (booking created/confirmed, payment received, completed)', 0, 0),
('Notification', 'invoice_partial_enabled', '1', 'boolean', 'Send invoice when a partial payment is received', 0, 0);
