-- An unrecorded premium is unknown, not zero. Preserve source NULL values.
ALTER TABLE policies MODIFY COLUMN gross_cents BIGINT NULL;
