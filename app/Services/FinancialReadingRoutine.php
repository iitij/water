<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Models\Reading;
use App\Models\User;
use App\Support\ReadingQuantity;
use Illuminate\Support\Facades\DB;

/** Separate physical observation recording from financial link transitions.
 * Only the latter requires a financial posting gate. Parent writers retain
 * audit, registry, actor authentication and transaction-wide verification. */
final class FinancialReadingRoutine
{
    public const RECORD = 'financial_record_observation';
    public const LINK = 'financial_link_invoice_observations';
    public const IMAGE = 'financial_attach_observation_image';
    public const INTENT = 'financial_capture_observation_intent';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Observation routines require candidate MySQL.');
        }
        $authority = <<<'SQL'
            (EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web' FOR UPDATE)
                OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                    JOIN permissions q ON q.id = rp.permission_id WHERE m.model_id = p_actor
                    AND HEX(m.model_type) = '__USER_TYPE__' AND BINARY q.name = BINARY 'Create:Reading'
                    AND BINARY q.guard_name = BINARY 'web' FOR UPDATE)
                OR EXISTS (SELECT 1 FROM model_has_permissions m JOIN permissions q ON q.id = m.permission_id
                    WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                    AND BINARY q.name = BINARY 'Create:Reading' AND BINARY q.guard_name = BINARY 'web' FOR UPDATE))
            SQL;
        $record = <<<'SQL'
            (IN p_meter BIGINT UNSIGNED, IN p_actor BIGINT UNSIGNED, IN p_date DATE, IN p_observed DATE,
             IN p_current BIGINT, IN p_start DATE, IN p_end DATE, IN p_submitted_start DATE,
             IN p_submitted_end DATE, IN p_uuid CHAR(36), IN p_recorded DATETIME, IN p_notes TEXT,
             IN p_image VARCHAR(255), IN p_permit CHAR(64), IN p_payload LONGTEXT)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE subscriber_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE initial_value DECIMAL(12,2);
                DECLARE previous_value DECIMAL(12,2);
                DECLARE anchor_value DATE;
                DECLARE last_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE observed_id BIGINT UNSIGNED;
                DECLARE permit_doc JSON;
                DECLARE epoch_value BIGINT UNSIGNED;
                DECLARE period_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE version_value BIGINT UNSIGNED;
                DECLARE day_value DATE;
                SAVEPOINT water_observation;
                ROLLBACK TO SAVEPOINT water_observation;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_observation;
                        RELEASE SAVEPOINT water_observation;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_meter > 0 AND p_actor > 0 AND p_date IS NOT NULL AND p_observed IS NOT NULL
                        AND p_recorded IS NOT NULL AND p_observed <= DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                        AND p_current BETWEEN 0 AND 999999999999 AND p_end = p_observed AND p_start < p_end
                        AND REGEXP_LIKE(p_uuid, '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$','c'), 0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation request invalid';
                    END IF;
                    SELECT scope_key,fence_epoch INTO scope_value,epoch_value FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SET day_value=DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR));
                    SELECT id,version INTO period_value,version_value FROM financial_periods WHERE scope_key='water'
                        AND state='OPEN' AND start_on<=day_value AND next_on>day_value FOR UPDATE;
                    IF NOT COALESCE(period_value>0 AND REGEXP_LIKE(p_permit,'^[0-9a-f]{64}$','c') AND JSON_VALID(p_payload),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Observation independent permit required';
                    END IF;
                    SET permit_doc=CAST(p_payload AS JSON);
                    SELECT m.subscriber_id, m.initial_reading, DATE(COALESCE(m.installed_at, s.subscription_start_date))
                        INTO subscriber_value, initial_value, anchor_value FROM meters m JOIN subscribers s ON s.id = m.subscriber_id
                        WHERE m.id = p_meter AND m.removed_at IS NULL AND m.deleted_at IS NULL AND s.deleted_at IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR subscriber_value IS NULL
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR NOT __AUTHORITY__
                        OR EXISTS (SELECT 1 FROM readings WHERE BINARY sync_uuid = BINARY p_uuid FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation identity invalid';
                    END IF;
                    SET previous_value = initial_value;
                    SELECT id, current_reading, DATE(COALESCE(actual_reading_date, reading_date))
                        INTO last_id, previous_value, anchor_value FROM readings
                        WHERE meter_id = p_meter AND deleted_at IS NULL
                        ORDER BY COALESCE(actual_reading_date, reading_date) DESC, id DESC LIMIT 1 FOR UPDATE;
                    IF NOT COALESCE(anchor_value = p_start AND previous_value >= 0 AND p_current >= previous_value * 100, 0)
                        OR (last_id IS NOT NULL AND EXISTS (SELECT 1 FROM readings WHERE meter_id = p_meter
                            AND deleted_at IS NULL AND id <> last_id AND DATE(COALESCE(actual_reading_date, reading_date)) = anchor_value FOR UPDATE))
                        OR EXISTS (SELECT 1 FROM readings WHERE meter_id = p_meter AND deleted_at IS NULL
                            AND period_basis = 'observation' AND period_start < p_end AND period_end > p_start FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation chain invalid';
                    END IF;
                    IF NOT COALESCE(JSON_LENGTH(permit_doc)=9 AND JSON_CONTAINS(permit_doc,JSON_OBJECT(
                        'operation','reading_observation','scope','water','currency','YER','actor_id',p_actor,
                        'period_id',period_value,'period_version',version_value,'fence_epoch',epoch_value,
                        'effective_on',CAST(day_value AS CHAR)))
                        AND BINARY CAST(JSON_EXTRACT(permit_doc,'$.arguments') AS CHAR)=BINARY CAST(JSON_ARRAY(
                            p_meter,subscriber_value,CAST(previous_value*100 AS SIGNED),p_current,
                            CAST(p_date AS CHAR),CAST(p_observed AS CHAR),CAST(p_start AS CHAR),CAST(p_end AS CHAR),
                            CAST(p_submitted_start AS CHAR),CAST(p_submitted_end AS CHAR),p_uuid,p_notes,p_image) AS CHAR)
                        AND (p_image IS NULL OR REGEXP_LIKE(p_image,CONCAT('^readings/',p_uuid,'-[0-9a-f]{64}[.](jpg|png|webp|gif|bmp)$'),'c')),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Observation independent permit mismatch';
                    END IF;
                    CALL financial_consume_operation_permit(p_permit,'reading_observation',p_actor,period_value,SHA2(p_payload,256));
                    INSERT INTO readings (meter_id, created_by, reading_date, actual_reading_date, previous_reading,
                        current_reading, consumption_units, period_start, period_end, period_basis,
                        submitted_period_start, submitted_period_end, sync_uuid, is_invoiced, image_path, created_at, updated_at)
                    VALUES (p_meter, p_actor, p_date, p_observed, previous_value, p_current / 100.00,
                        p_current / 100.00 - previous_value, p_start, p_end, 'observation',
                        p_submitted_start, p_submitted_end, p_uuid, 0, p_image, p_recorded, p_recorded);
                    SET observed_id = LAST_INSERT_ID();
                    -- The observation and its automatic-issuance intent must
                    -- succeed or roll back together, including raw SQL calls.
                    CALL financial_capture_observation_intent(observed_id,p_actor,p_notes,p_recorded);
                    RELEASE SAVEPOINT water_observation;
                    SELECT observed_id AS id;
                END;
            END
            SQL;
        $image = <<<'SQL'
            (IN p_id BIGINT UNSIGNED, IN p_actor BIGINT UNSIGNED, IN p_path VARCHAR(255), IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE observed_id BIGINT UNSIGNED DEFAULT NULL;
                SAVEPOINT water_observation_image;
                ROLLBACK TO SAVEPOINT water_observation_image;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_observation_image;
                        RELEASE SAVEPOINT water_observation_image;
                        RESIGNAL;
                    END;
                    SELECT scope_key INTO scope_value FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL FOR UPDATE;
                    SELECT id INTO observed_id FROM readings WHERE id = p_id AND created_by = p_actor
                        AND deleted_at IS NULL AND image_path IS NULL AND is_invoiced = 0 AND invoice_id IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR observed_id IS NULL OR p_recorded IS NULL
                        OR NOT COALESCE(REGEXP_LIKE(p_path, '^readings/[A-Za-z0-9_-]+[.](jpg|jpeg|png|webp|gif|bmp)$','i'),0)
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR NOT __AUTHORITY__ THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation image invalid';
                    END IF;
                    UPDATE readings SET image_path = p_path, updated_at = p_recorded WHERE id = p_id;
                    RELEASE SAVEPOINT water_observation_image;
                END;
            END
            SQL;
        $link = <<<'SQL'
            (IN p_period BIGINT UNSIGNED, IN p_id BIGINT UNSIGNED, IN p_action VARCHAR(16), IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE period_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuer_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE meter_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE subscriber_value BIGINT UNSIGNED;
                DECLARE total_value DECIMAL(12,2);
                DECLARE status_value VARCHAR(32);
                DECLARE bill_value DATE;
                DECLARE void_value DATETIME;
                DECLARE expected_count BIGINT UNSIGNED;
                DECLARE actual_count BIGINT UNSIGNED DEFAULT 0;
                DECLARE last_detail_id BIGINT UNSIGNED DEFAULT 0;
                DECLARE detail_id BIGINT UNSIGNED;
                DECLARE reading_id_value BIGINT UNSIGNED;
                SAVEPOINT water_observation_link;
                ROLLBACK TO SAVEPOINT water_observation_link;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_observation_link;
                        RELEASE SAVEPOINT water_observation_link;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_id > 0 AND p_recorded IS NOT NULL
                        AND BINARY p_action IN (BINARY 'issue', BINARY 'cancel'),0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link request invalid';
                    END IF;
                    SELECT scope_key INTO scope_value FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO period_value FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month, '-01') AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                        AND DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR)) >= start_on
                        AND DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR)) < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
                    SELECT id INTO issuer_value FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    SELECT meter_id, subscriber_id, total_amount, status, bill_date, voided_at
                        INTO meter_value, subscriber_value, total_value, status_value, bill_value, void_value
                        FROM invoices WHERE id = p_id AND deleted_at IS NULL AND retired_meter_id IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR period_value IS NULL OR issuer_value IS NULL OR meter_value IS NULL
                        OR NOT EXISTS (SELECT 1 FROM meters WHERE id = meter_value AND subscriber_id = subscriber_value
                            AND deleted_at IS NULL AND removed_at IS NULL FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link source invalid';
                    END IF;
                    SELECT COUNT(*) INTO expected_count FROM invoice_tariff_lines WHERE invoice_id = p_id FOR UPDATE;
                    IF expected_count = 0 OR EXISTS (SELECT 1 FROM invoice_tariff_lines l LEFT JOIN readings r ON r.id = l.reading_id
                        WHERE l.invoice_id = p_id AND (r.id IS NULL OR r.deleted_at IS NOT NULL OR r.meter_id <> meter_value
                            OR r.period_start <> l.period_start OR r.period_end <> l.period_end OR r.consumption_units <> l.units) FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link details invalid';
                    END IF;
                    IF BINARY p_action = BINARY 'issue' THEN
                        IF status_value IN ('draft','cancelled') OR bill_value <> DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                            OR EXISTS (SELECT 1 FROM transactions WHERE HEX(reference_type) = '__INVOICE_TYPE__'
                                AND reference_id = p_id AND type = 'invoice' FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM invoice_tariff_lines l JOIN readings r ON r.id = l.reading_id
                                WHERE l.invoice_id = p_id AND (r.is_invoiced <> 0 OR r.invoice_id IS NOT NULL) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation issue link invalid';
                        END IF;

                    ELSE
                        IF status_value <> 'cancelled' OR void_value IS NULL
                            OR DATE(DATE_ADD(void_value, INTERVAL 3 HOUR)) <> DATE(DATE_ADD(p_recorded, INTERVAL 3 HOUR))
                            OR NOT EXISTS (SELECT 1 FROM transactions WHERE HEX(reference_type) = '__INVOICE_TYPE__'
                                AND reference_id = p_id AND type = 'invoice_reversal' AND deleted_at IS NULL
                                AND subscriber_id = subscriber_value AND meter_id = meter_value AND amount = total_value FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation cancellation link invalid';
                        END IF;

                    END IF;
                    -- Read detail identities separately. The reading UPDATE
                    -- triggers themselves lock tariff lines; MySQL forbids
                    -- reading those lines in the invoking UPDATE subquery.
                    WHILE actual_count < expected_count DO
                        SET detail_id = NULL;
                        SET reading_id_value = NULL;
                        SELECT id, reading_id INTO detail_id, reading_id_value FROM invoice_tariff_lines
                            WHERE invoice_id = p_id AND id > last_detail_id ORDER BY id LIMIT 1 FOR UPDATE;
                        IF detail_id IS NULL OR reading_id_value IS NULL THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link count mismatch';
                        END IF;
                        IF BINARY p_action = BINARY 'issue' THEN
                            UPDATE readings SET invoice_id = p_id, is_invoiced = 1, updated_at = p_recorded
                                WHERE id = reading_id_value AND meter_id = meter_value AND deleted_at IS NULL
                                AND is_invoiced = 0 AND invoice_id IS NULL;
                        ELSE
                            UPDATE readings SET invoice_id = NULL, is_invoiced = 0, updated_at = p_recorded
                                WHERE id = reading_id_value AND meter_id = meter_value AND invoice_id = p_id
                                AND is_invoiced = 1 AND deleted_at IS NULL;
                        END IF;
                        IF ROW_COUNT() <> 1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link count mismatch';
                        END IF;
                        SET last_detail_id = detail_id;
                        SET actual_count = actual_count + 1;
                    END WHILE;
                    IF actual_count <> expected_count THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Observation link count mismatch';
                    END IF;
                    RELEASE SAVEPOINT water_observation_link;
                END;
            END
            SQL;
        $intent = <<<'SQL'
            (IN p_id BIGINT UNSIGNED, IN p_actor BIGINT UNSIGNED, IN p_notes TEXT, IN p_recorded DATETIME)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64);
                DECLARE meter_value BIGINT UNSIGNED;
                DECLARE sync_value VARCHAR(36);
                DECLARE configured_value BOOLEAN DEFAULT FALSE;
                DECLARE eligible_value BOOLEAN DEFAULT FALSE;
                DECLARE digest_value CHAR(40);
                DECLARE uuid_value CHAR(36);
                DECLARE pending_value JSON;
                DECLARE next_id BIGINT UNSIGNED;
                DECLARE previous_id BIGINT UNSIGNED DEFAULT 0;
                DECLARE row_value JSON;
                DECLARE result_value BIGINT UNSIGNED;
                SAVEPOINT water_observation_intent;
                ROLLBACK TO SAVEPOINT water_observation_intent;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_observation_intent;
                        RELEASE SAVEPOINT water_observation_intent;
                        RESIGNAL;
                    END;
                    SELECT scope_key INTO scope_value FROM financial_scopes WHERE scope_key='water'
                        AND mode='ACTIVE' AND active_freeze_uuid IS NULL FOR UPDATE;
                    SELECT meter_id,sync_uuid INTO meter_value,sync_value FROM readings
                        WHERE id=p_id AND created_by=p_actor AND deleted_at IS NULL AND is_invoiced=0
                        AND invoice_id IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR meter_value IS NULL OR sync_value IS NULL OR p_recorded IS NULL
                        OR @@SESSION.foreign_key_checks<>1 OR @@SESSION.unique_checks<>1
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id=p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR NOT __AUTHORITY__
                        OR EXISTS (SELECT 1 FROM audit_events WHERE BINARY event=BINARY 'financial.reading_auto_invoice_intent'
                            AND HEX(entity_type)='__READING_TYPE__' AND BINARY entity_id=BINARY CAST(p_id AS CHAR) FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Observation intent invalid';
                    END IF;
                    SET configured_value=EXISTS(SELECT 1 FROM settings WHERE BINARY `key`=BINARY 'auto_issue_invoice_on_reading'
                        AND LOWER(TRIM(`value`)) IN ('1','true','on','yes') FOR UPDATE);
                    SET eligible_value=configured_value AND (EXISTS(SELECT 1 FROM model_has_roles m JOIN roles r ON r.id=m.role_id
                        WHERE m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__' AND BINARY r.name=BINARY 'super_admin'
                        AND BINARY r.guard_name=BINARY 'web')
                        OR EXISTS(SELECT 1 FROM permissions q WHERE BINARY q.name=BINARY 'Create:Invoice' AND BINARY q.guard_name=BINARY 'web'
                            AND (EXISTS(SELECT 1 FROM model_has_permissions m WHERE m.permission_id=q.id
                                AND m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__')
                                OR EXISTS(SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id=m.role_id
                                    WHERE rp.permission_id=q.id AND m.model_id=p_actor AND HEX(m.model_type)='__USER_TYPE__'))));
                    SET digest_value=SHA1(UNHEX(CONCAT('6ba7b8119dad11d180b400c04fd430c8',HEX(CONCAT('water:reading:auto:',p_id,':',sync_value)))));
                    SET uuid_value=CONCAT(SUBSTRING(digest_value,1,8),'-',SUBSTRING(digest_value,9,4),'-5',
                        SUBSTRING(digest_value,14,3),'-',LOWER(CONV((CONV(SUBSTRING(digest_value,17,1),16,10) & 3) | 8,10,16)),
                        SUBSTRING(digest_value,18,3),'-',SUBSTRING(digest_value,21,12));
                    SET pending_value=JSON_ARRAY();
                    IF eligible_value THEN
                        pending_loop: LOOP
                            SET next_id=NULL;
                            SELECT id,JSON_ARRAY(CAST(id AS SIGNED),CAST(current_reading AS CHAR),CAST(previous_reading AS CHAR),
                                COALESCE(CAST(reading_date AS CHAR),''),COALESCE(CAST(actual_reading_date AS CHAR),''),
                                COALESCE(CAST(period_start AS CHAR),''),COALESCE(CAST(period_end AS CHAR),''),period_basis)
                                INTO next_id,row_value FROM readings WHERE meter_id=meter_value AND deleted_at IS NULL
                                AND is_invoiced=0 AND id>previous_id ORDER BY id LIMIT 1 FOR UPDATE;
                            IF next_id IS NULL THEN LEAVE pending_loop; END IF;
                            SET pending_value=JSON_ARRAY_APPEND(pending_value,'$',row_value);
                            SET previous_id=next_id;
                        END LOOP;
                    END IF;
                    INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'financial.reading_auto_invoice_intent',CONVERT(UNHEX('__READING_TYPE__') USING utf8mb4),
                            CAST(p_id AS CHAR),JSON_OBJECT('meter_id',CAST(meter_value AS SIGNED),'operation_uuid',uuid_value,'notes',p_notes,
                                'configured',IF(configured_value,JSON_EXTRACT('true','$'),JSON_EXTRACT('false','$')),
                                'eligible',IF(eligible_value,JSON_EXTRACT('true','$'),JSON_EXTRACT('false','$')),'pending',pending_value),
                            'internal',p_recorded,p_recorded,p_recorded);
                    SET result_value=LAST_INSERT_ID();
                    RELEASE SAVEPOINT water_observation_intent;
                    SELECT result_value AS id;
                END;
            END
            SQL;
        foreach ([self::INTENT => $intent, self::RECORD => $record, self::IMAGE => $image, self::LINK => $link] as $name => $sql) {
            $sql = str_replace('__AUTHORITY__', $authority, $sql);
            DB::unprepared('CREATE PROCEDURE '.$name.strtr($sql, [
                '__USER_TYPE__' => strtoupper(bin2hex(User::class)), '__INVOICE_TYPE__' => strtoupper(bin2hex(Invoice::class)),
                '__READING_TYPE__' => strtoupper(bin2hex(Reading::class)),
            ]));
        }
    }

    public function record(array $data, User $actor,?string $notes=null,?string $image=null,?string $permit=null): Reading
    {
        if (DB::transactionLevel() < 1 || config('database.financial_http_write_worker') !== true
            || (int) request()->user()?->id !== (int) $actor->id || $actor->isDisabled()) {
            throw new \DomainException('observation_actor_invalid');
        }
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        abort_unless(! $actor->isDisabled() && ($actor->hasRole('super_admin') || $actor->can('Create:Reading')), 403);
        $current = ReadingQuantity::validated($data['current_reading'], 'current_reading');
        $previous = ReadingQuantity::validated($data['previous_reading'], 'previous_reading');
        if (!is_string($permit) || !preg_match('/\A[0-9a-f]{64}\z/',$permit)) {
            throw new \DomainException('observation_independent_permit_required');
        }
        $document=app(ReadingObservationPermitIssuer::class)->locked($actor,$data+['notes'=>$notes,'image_path'=>$image]);
        $payload=CashRefundPermitIssuer::payload($document);
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::RECORD.'(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$data['meter_id'], $actor->id, $data['reading_date'], $data['actual_reading_date'],
                $current, $data['period_start'], $data['period_end'], $data['submitted_period_start'],
                $data['submitted_period_end'], $data['sync_uuid'], now()->utc()->format('Y-m-d H:i:s'),$notes,$image,$permit,$payload]);
            $id=null;
            do {
                if ($statement->columnCount()>0) foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    // The parent returns the observation ID after the private
                    // intent routine returns its audit ID.
                    if (array_key_exists('id',$row)) $id=(int)$row['id'];
                }
            } while ($statement->nextRowset());
            if ($id===null || $id<=0) throw new \DomainException('observation_result_missing');
        } catch (\PDOException $error) {
            throw new \DomainException('observation_permit_rejected',0,$error);
        } finally {
            $statement->closeCursor();
        }
        $actual = Reading::query()->findOrFail($id);
        if ((int) $actual->created_by !== (int) $actor->id || (int) $actual->meter_id !== (int) $data['meter_id']
            || $actual->sync_uuid !== $data['sync_uuid'] || $actual->is_invoiced || $actual->invoice_id !== null
            || $actual->image_path!==$image || $actual->period_basis !== 'observation'
            || ReadingQuantity::hundredths($actual->previous_reading) !== $previous
            || ReadingQuantity::hundredths($actual->current_reading) !== $current
            || ReadingQuantity::hundredths($actual->consumption_units) !== $current - $previous) {
            throw new \DomainException('observation_result_mismatch');
        }
        return $actual;
    }

    public function captureIntent(Reading $reading, User $actor, ?string $notes): \App\Models\AuditEvent
    {
        if (DB::transactionLevel() < 1 || config('database.financial_http_write_worker') !== true
            || (int) request()->user()?->id !== (int) $actor->id) {
            throw new \DomainException('observation_actor_invalid');
        }
        // Only verify the proof persisted by the observation parent. Do
        // not independently create an intent for a previously saved row.
        $audit=\App\Models\AuditEvent::query()->where('event','financial.reading_auto_invoice_intent')
            ->where('entity_type',Reading::class)->where('entity_id',(string)$reading->id)->lockForUpdate()->sole();
        if ((int)$audit->actor_user_id!==(int)$actor->id
            || !array_key_exists('notes',$audit->after) || $audit->after['notes']!==$notes) {
            throw new \DomainException('observation_atomic_intent_mismatch');
        }
        return $audit;
    }

    public function image(Reading $reading, User $actor, string $path): void
    {
        if (DB::transactionLevel() < 1 || config('database.financial_http_write_worker') !== true
            || (int) request()->user()?->id !== (int) $actor->id) {
            throw new \DomainException('observation_actor_invalid');
        }
        // The image identity is fixed by the signed parent; no repair write.
        $reading->refresh();
        if ($reading->image_path !== $path) throw new \DomainException('observation_image_mismatch');
    }

    public function link(Invoice $invoice, GatedInvoiceTransferWriter $writer, string $action, array $readingIds): void
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if (! match ($action) {
            'issue' => $writer->allowsIssue((int) $invoice->subscriber_id, (int) $invoice->meter_id),
            'cancel' => $writer->allowsCancellation((int) $invoice->id, (int) $invoice->voided_by),
            default => false,
        }) throw new \DomainException('observation_link_writer_invalid');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::LINK.'(?, ?, ?, ?)');
        try {
            $statement->execute([$context['period_id'], $invoice->id, $action, now()->utc()->format('Y-m-d H:i:s')]);
        } finally {
            $statement->closeCursor();
        }
        $rows = Reading::query()->whereIn('id', $readingIds)->lockForUpdate()->get();
        if ($rows->count() !== count($readingIds)) throw new \DomainException('observation_link_mismatch');
        foreach ($rows as $row) {
            if ($action === 'issue' ? (! $row->is_invoiced || (int) $row->invoice_id !== (int) $invoice->id)
                : ($row->is_invoiced || $row->invoice_id !== null)) throw new \DomainException('observation_link_mismatch');
        }
    }
}
