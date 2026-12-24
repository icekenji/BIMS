-- ============================================================
-- BIMS 1.2.0 → 1.3.0: Barangay Admins manage Secretary, Staff and Official
-- accounts (the limit to those roles is in app/Models/User.php).
-- For databases created before 1.3.0. Back up first, then run once:
--   mysql -u root bims < database/migrations/1.3.0.sql
-- ============================================================
SET NAMES utf8mb4;

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id FROM roles r JOIN permissions p ON p.perm_code IN ('user.manage', 'role.grant')
 WHERE r.role_code = 'barangay_admin';

INSERT IGNORE INTO schema_migrations (version) VALUES ('1.3.0');
