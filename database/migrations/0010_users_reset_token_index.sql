-- 0010_users_reset_token_index.sql
--
-- Password-reset lookups filter by reset_token. Without an index, every
-- submitted reset form scans the users table. The index is non-unique because
-- reset_token is nullable and the application validates the token; the
-- information_schema guard keeps an interrupted migration re-runnable.

SET @index_reset_token := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND INDEX_NAME = 'idx_users_reset_token'
);
SET @sql := IF(
    @index_reset_token = 0,
    'ALTER TABLE users ADD INDEX idx_users_reset_token (reset_token)',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
