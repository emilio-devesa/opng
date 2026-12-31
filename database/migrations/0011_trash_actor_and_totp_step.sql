-- 0011_trash_actor_and_totp_step.sql
--
-- entries.deleted_by records who moved a thread to the trash, so an author can
-- only restore their own deletions (SEC-32). It has no foreign key on purpose:
-- the value must survive the deletion of the moderator's account.
-- users.mfa_last_step stores the last accepted TOTP period (SEC-45).
-- idx_entries_date is dropped because idx_entries_cursor (date, id) covers it
-- (PERF-22). Both changes to `entries` share one ALTER, because its FULLTEXT
-- index makes every added column rebuild the table. Every step checks
-- information_schema first, so an interrupted migration can be re-run.

SET @column_deleted_by := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'entries'
      AND COLUMN_NAME = 'deleted_by'
);
SET @index_date := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'entries'
      AND INDEX_NAME = 'idx_entries_date'
);
SET @changes := CONCAT_WS(
    ', ',
    IF(@column_deleted_by = 0, 'ADD COLUMN deleted_by INT NULL AFTER deleted_at', NULL),
    IF(@index_date > 0, 'DROP INDEX idx_entries_date', NULL)
);
SET @sql := IF(@changes = '', 'DO 0', CONCAT('ALTER TABLE entries ', @changes));
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @column_last_step := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'mfa_last_step'
);
SET @sql := IF(
    @column_last_step = 0,
    'ALTER TABLE users ADD COLUMN mfa_last_step INT UNSIGNED NULL AFTER mfa_enrolled_at',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Threads that are already in the trash take their actor from the audit log.
UPDATE entries e
JOIN (
    SELECT target, MAX(id) AS id
    FROM audit_log
    WHERE action = 'entry.trash'
    GROUP BY target
) AS latest ON latest.target = COALESCE(e.root_id, e.id)
JOIN audit_log a ON a.id = latest.id
SET e.deleted_by = a.actor_id
WHERE e.deleted_at IS NOT NULL AND e.deleted_by IS NULL;
