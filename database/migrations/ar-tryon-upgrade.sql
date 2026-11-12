-- Run on the salon database in XAMPP MariaDB. Safe to repeat.
ALTER TABLE saved_designs ADD COLUMN IF NOT EXISTS design_json MEDIUMTEXT NULL AFTER preview_path;
-- The supplied Phase 3 schema already uses VARCHAR(40), which accepts all finishes.
-- Convert older ENUM schemas only; do not shorten an existing VARCHAR.
SET @finish_upgrade = IF((SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='saved_designs' AND COLUMN_NAME='nail_finish')='enum',
 'ALTER TABLE saved_designs MODIFY nail_finish VARCHAR(40) NOT NULL DEFAULT ''glossy''','SELECT 1');
PREPARE ar_finish_change FROM @finish_upgrade;
EXECUTE ar_finish_change;
DEALLOCATE PREPARE ar_finish_change;
