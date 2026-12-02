-- Read on a consistent snapshot of staging with a SELECT-only account.
-- Nonzero counts block the corresponding migration; this report never deletes
-- or rewrites rows. An already-applied migration cannot reveal its prior effects.
-- Requires the migrations ledger and the historical meters schema.
START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;

WITH meter_counts AS (
    SELECT subscriber_id, COUNT(*) AS total_rows,
           SUM(removed_at IS NULL AND deleted_at IS NULL) AS current_rows
    FROM meters
    GROUP BY subscriber_id
), impacts AS (
    SELECT '2026_11_12_230000_enforce_one_current_meter_per_subscriber' AS migration,
           COALESCE(SUM(GREATEST(CAST(current_rows AS SIGNED) - 1, 0)), 0) AS target_rows
    FROM meter_counts
    UNION ALL
    SELECT '2026_11_14_010000_enforce_one_meter_record_per_subscriber',
           COALESCE(SUM(total_rows - IF(current_rows > 0, 1, 0)), 0)
    FROM meter_counts
)
SELECT migration,
       EXISTS (SELECT 1 FROM migrations m WHERE m.migration = impacts.migration) AS applied,
       IF(EXISTS (SELECT 1 FROM migrations m WHERE m.migration = impacts.migration),
          0, target_rows) AS rows_requiring_owner_decision,
       CASE
           WHEN EXISTS (SELECT 1 FROM migrations m WHERE m.migration = impacts.migration)
               THEN 'already_applied_prior_effects_unknown'
           WHEN target_rows > 0
               THEN 'blocked_no_data_deletion'
           ELSE 'eligible_no_data_dml'
       END AS migration_action
FROM impacts
ORDER BY migration;

COMMIT;
