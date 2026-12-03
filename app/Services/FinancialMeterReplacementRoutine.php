<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Meter;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class FinancialMeterReplacementRoutine
{
    public const NAME='financial_replace_meter';

    public function install(): void
    {
        if (!app()->environment(['testing','staging']) || DB::getDriverName()!=='mysql')
            throw new \LogicException('Meter replacement requires candidate MySQL.');
        // Match the Laravel meter code column's case/accent-insensitive collation.
        // MySQL routine parameters inherit the schema default, not table collation.
        // Keep the unique index as the final guard; never use BINARY for code uniqueness.
        $sql=<<<'SQL'
            (IN p_actor BIGINT UNSIGNED, IN p_subscriber BIGINT UNSIGNED, IN p_code VARCHAR(50),
             IN p_path INT UNSIGNED, IN p_initial DECIMAL(12,2), IN p_installed DATE, IN p_status VARCHAR(20),
             IN p_old BIGINT UNSIGNED, IN p_removed DATE, IN p_reason VARCHAR(500),
             IN p_recorded DATETIME, IN p_permit CHAR(64), IN p_payload LONGTEXT)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE square_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE epoch_value BIGINT UNSIGNED;
                DECLARE period_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE version_value BIGINT UNSIGNED;
                DECLARE start_value DATE;
                DECLARE day_value DATE;
                DECLARE doc JSON;
                DECLARE birth_uuid VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin;
                DECLARE fingerprint CHAR(64);
                DECLARE replay_actor BIGINT UNSIGNED DEFAULT NULL;
                DECLARE replay_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE replay_hash CHAR(64) DEFAULT NULL;
                DECLARE created_id BIGINT UNSIGNED;
                DECLARE old_code VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL;
                DECLARE old_installed DATE;
                DECLARE issuance_lock BIGINT UNSIGNED DEFAULT NULL;
                DECLARE discarded BIGINT UNSIGNED DEFAULT 0;
                DECLARE has_history BOOLEAN DEFAULT FALSE;
                DECLARE account_before DECIMAL(65,2);
                DECLARE account_after DECIMAL(65,2);
                SAVEPOINT water_meter_replace;
                ROLLBACK TO SAVEPOINT water_meter_replace;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_meter_replace;
                        RELEASE SAVEPOINT water_meter_replace;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_actor>0 AND p_subscriber>0 AND CHAR_LENGTH(TRIM(p_code))>0
                        AND p_initial>=0 AND p_installed IS NOT NULL AND p_recorded IS NOT NULL
                        AND p_old>0 AND p_removed IS NOT NULL AND CHAR_LENGTH(TRIM(p_reason)) BETWEEN 3 AND 500
                        AND BINARY p_status IN (BINARY 'active',BINARY 'inactive') AND JSON_VALID(p_payload),0)
                        OR @@SESSION.time_zone<>'+00:00' OR @@SESSION.foreign_key_checks<>1 OR @@SESSION.unique_checks<>1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter replacement input invalid';
                    END IF;
                    SELECT scope_key,fence_epoch INTO scope_value,epoch_value FROM financial_scopes
                        WHERE scope_key='water' AND mode='ACTIVE' AND active_freeze_uuid IS NULL
                        AND currency='YER' AND timezone='Asia/Aden' AND calendar_version=1 FOR UPDATE;
                    SELECT id INTO issuance_lock FROM payment_issuance_locks WHERE id=1 FOR UPDATE;
                    SELECT square_id INTO square_value FROM subscribers WHERE id=p_subscriber AND deleted_at IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR issuance_lock IS NULL OR square_value IS NULL
                        OR NOT EXISTS(SELECT 1 FROM squares WHERE id=square_value FOR UPDATE)
                        OR NOT EXISTS(SELECT 1 FROM users u JOIN model_has_roles m ON m.model_id=u.id
                            JOIN roles r ON r.id=m.role_id WHERE u.id=p_actor AND u.disabled_at IS NULL
                            AND HEX(m.model_type)='__USER_TYPE__' AND BINARY r.name=BINARY 'super_admin'
                            AND BINARY r.guard_name=BINARY 'web' FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter replacement identity invalid';
                    END IF;
                    SET day_value=DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR));
                    SELECT id,version,start_on INTO period_value,version_value,start_value FROM financial_periods
                        WHERE scope_key='water' AND state='OPEN' AND start_on<=day_value AND next_on>day_value
                        AND NOT EXISTS(SELECT 1 FROM financial_period_closures c WHERE c.period_id=financial_periods.id FOR UPDATE)
                        AND NOT EXISTS(SELECT 1 FROM financial_close_commands j WHERE j.period_id=financial_periods.id AND j.action='approve' FOR UPDATE)
                        FOR UPDATE;
                    SET doc=CAST(p_payload AS JSON);
                    SET birth_uuid=JSON_UNQUOTE(JSON_EXTRACT(doc,'$.birth_uuid'));
                    IF NOT COALESCE(period_value>0 AND JSON_LENGTH(doc)=10
                        AND REGEXP_LIKE(birth_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$','c')
                        AND JSON_CONTAINS(doc,JSON_OBJECT('operation','meter_replace','scope','water','currency','YER',
                            'actor_id',p_actor,'period_id',period_value,'period_version',version_value,'fence_epoch',epoch_value,
                            'effective_on',CAST(day_value AS CHAR)))
                        AND BINARY CAST(JSON_EXTRACT(doc,'$.arguments') AS CHAR)=BINARY CAST(JSON_ARRAY(
                            p_subscriber,p_code,p_path,CAST(p_initial AS CHAR),CAST(p_installed AS CHAR),p_status,p_old,CAST(p_removed AS CHAR),p_reason) AS CHAR),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter replacement permit mismatch';
                    END IF;
                    SET fingerprint=SHA2(CAST(JSON_ARRAY(p_subscriber,p_code,p_path,CAST(p_initial AS CHAR),
                        CAST(p_installed AS CHAR),p_status,p_old,CAST(p_removed AS CHAR),p_reason) AS CHAR),256);
                    SELECT actor_id,meter_birth_id,meter_birth_fingerprint INTO replay_actor,replay_id,replay_hash
                        FROM financial_operation_permits WHERE meter_birth_uuid=birth_uuid AND operation_type='meter_replace'
                        AND consumed_at IS NOT NULL FOR UPDATE;
                    IF replay_id IS NOT NULL THEN
                        IF NOT COALESCE(replay_actor=p_actor AND BINARY replay_hash=BINARY fingerprint,0)
                            OR NOT EXISTS(SELECT 1 FROM meters WHERE id=replay_id AND subscriber_id=p_subscriber
                                AND deleted_at IS NULL AND removed_at IS NULL FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter replacement replay mismatch';
                        END IF;
                        SET created_id=replay_id;
                    ELSE
                        SELECT unique_code,installed_at INTO old_code,old_installed FROM meters
                            WHERE id=p_old AND subscriber_id=p_subscriber AND removed_at IS NULL AND deleted_at IS NULL FOR UPDATE;
                        IF old_code IS NULL OR p_removed<start_value OR p_removed>day_value
                            OR (old_installed IS NOT NULL AND p_removed<old_installed)
                            OR p_installed<p_removed OR p_installed>day_value
                            OR EXISTS(SELECT 1 FROM meters WHERE unique_code=CONVERT(p_code USING utf8mb4)
                                COLLATE utf8mb4_unicode_ci FOR UPDATE)
                            OR (p_path IS NOT NULL AND EXISTS(SELECT 1 FROM meters m JOIN subscribers s ON s.id=m.subscriber_id
                                WHERE s.square_id=square_value AND m.path_number=p_path AND m.id<>p_old
                                AND m.removed_at IS NULL AND m.deleted_at IS NULL FOR UPDATE)) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter replacement destination unavailable';
                        END IF;
                        IF EXISTS(SELECT 1 FROM late_receipt_reviews WHERE submitted_meter_id=p_old AND status='pending' FOR UPDATE)
                            OR EXISTS(SELECT 1 FROM invoices WHERE meter_id=p_old AND
                                (subscriber_id<>p_subscriber OR status='draft' OR retired_meter_id IS NOT NULL OR retired_meter_code IS NOT NULL) FOR UPDATE)
                            OR EXISTS(SELECT 1 FROM payments WHERE meter_id=p_old AND
                                (subscriber_id<>p_subscriber OR retired_meter_id IS NOT NULL OR retired_meter_code IS NOT NULL) FOR UPDATE)
                            OR EXISTS(SELECT 1 FROM transactions WHERE meter_id=p_old AND
                                (subscriber_id<>p_subscriber OR retired_meter_id IS NOT NULL OR retired_meter_code IS NOT NULL) FOR UPDATE)
                            OR EXISTS(SELECT 1 FROM readings r WHERE r.meter_id=p_old AND
                                (r.retired_meter_id IS NOT NULL OR r.retired_meter_code IS NOT NULL OR
                                NOT COALESCE((r.is_invoiced=0 AND r.invoice_id IS NULL AND NOT EXISTS(
                                    SELECT 1 FROM invoice_tariff_lines l WHERE l.reading_id=r.id FOR UPDATE))
                                OR (r.is_invoiced=1 AND EXISTS(SELECT 1 FROM invoices i WHERE i.id=r.invoice_id
                                    AND i.meter_id=p_old AND i.subscriber_id=p_subscriber FOR UPDATE)),0)) FOR UPDATE)
                            OR EXISTS(SELECT 1 FROM invoice_tariff_lines l JOIN invoices i ON i.id=l.invoice_id
                                LEFT JOIN readings r ON r.id=l.reading_id WHERE i.meter_id=p_old AND
                                NOT COALESCE(r.meter_id=p_old AND r.invoice_id=i.id AND r.is_invoiced=1,0) FOR UPDATE)
                            OR EXISTS(SELECT 1 FROM invoice_tariff_lines l JOIN readings r ON r.id=l.reading_id
                                WHERE r.meter_id=p_old AND NOT COALESCE(r.invoice_id=l.invoice_id AND r.is_invoiced=1,0) FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter replacement evidence conflict';
                        END IF;
                        SELECT COALESCE(SUM(amount),0) INTO account_before FROM transactions
                            WHERE subscriber_id=p_subscriber AND deleted_at IS NULL FOR UPDATE;
                        CALL financial_consume_operation_permit(p_permit,'meter_replace',p_actor,period_value,SHA2(p_payload,256));
                        SET has_history=EXISTS(SELECT 1 FROM invoices WHERE meter_id=p_old FOR UPDATE)
                            OR EXISTS(SELECT 1 FROM payments WHERE meter_id=p_old FOR UPDATE)
                            OR EXISTS(SELECT 1 FROM transactions WHERE meter_id=p_old FOR UPDATE);
                        DELETE FROM readings WHERE meter_id=p_old AND is_invoiced=0 AND invoice_id IS NULL;
                        SET discarded=ROW_COUNT();
                        UPDATE readings SET retired_meter_id=p_old,retired_meter_code=old_code,meter_id=NULL WHERE meter_id=p_old;
                        UPDATE invoices SET retired_meter_id=p_old,retired_meter_code=old_code,meter_id=NULL WHERE meter_id=p_old;
                        UPDATE payments SET retired_meter_id=p_old,retired_meter_code=old_code,meter_id=NULL WHERE meter_id=p_old;
                        UPDATE transactions SET retired_meter_id=p_old,retired_meter_code=old_code,meter_id=NULL WHERE meter_id=p_old;
                        IF has_history THEN
                            UPDATE reading_faults SET meter_id=NULL WHERE meter_id=p_old;
                            UPDATE route_visits SET meter_id=NULL WHERE meter_id=p_old;
                        ELSE
                            DELETE FROM reading_faults WHERE meter_id=p_old;
                            DELETE FROM route_visits WHERE meter_id=p_old;
                        END IF;
                        DELETE FROM meters WHERE id=p_old AND subscriber_id=p_subscriber;
                        IF ROW_COUNT()<>1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter replacement source missing';
                        END IF;
                        INSERT INTO meters(subscriber_id,unique_code,path_number,initial_reading,installed_at,status,balance,
                            removed_at,created_at,updated_at) VALUES(p_subscriber,p_code,p_path,p_initial,p_installed,p_status,0,
                            NULL,p_recorded,p_recorded);
                        SET created_id=LAST_INSERT_ID();
                        -- Relocated ledger rows now contribute to the general
                        -- subscriber cache rather than the removed meter cache.
                        CALL financial_refresh_subscriber_balance(p_subscriber,period_value);
                        SELECT COALESCE(SUM(amount),0) INTO account_after FROM transactions
                            WHERE subscriber_id=p_subscriber AND deleted_at IS NULL FOR UPDATE;
                        IF NOT COALESCE(account_before=account_after,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter replacement changed account balance';
                        END IF;
                        INSERT INTO audit_events(actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES(p_actor,'meter.replaced','meter',CAST(created_id AS CHAR),JSON_OBJECT(
                                'subscriber_id',p_subscriber,'old_meter_id',p_old,'old_meter_code',old_code,
                                'removed_at',CAST(p_removed AS CHAR),'reason',p_reason,'operation_uuid',birth_uuid,
                                'discarded_unbilled_readings',discarded,'financial_history_preserved',has_history),
                                'api',p_recorded,p_recorded,p_recorded);
                        UPDATE financial_operation_permits SET meter_birth_uuid=birth_uuid,meter_birth_id=created_id,
                            meter_birth_fingerprint=fingerprint WHERE ticket_hash=SHA2(p_permit,256)
                            AND operation_type='meter_replace' AND consumed_at IS NOT NULL AND meter_birth_uuid IS NULL;
                        IF ROW_COUNT()<>1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter replacement receipt missing';
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_meter_replace;
                    SELECT created_id AS id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.str_replace('__USER_TYPE__',strtoupper(bin2hex(User::class)),$sql));
    }

    public function create(array $input,User $actor,?string $permit=null): Meter
    {
        if (!app()->environment(['testing','staging']) || DB::getDriverName()!=='mysql'
            || config('database.financial_http_write_worker')!==true || (int)request()->user()?->id!==(int)$actor->id
            || $actor->isDisabled()) throw new DomainException('meter_replace_actor');
        $data=MeterReplacementPermitIssuer::input($input);
        if (!DB::table('financial_operation_permits')->where('meter_birth_uuid',$data['sync_uuid'])->exists())
            $permit??=app(ReadingInvoiceAuthorityClient::class)->meterReplacement($actor,$data);
        return DB::transaction(function() use($data,$actor,$permit):Meter {
            $doc=app(MeterReplacementPermitIssuer::class)->locked($actor,$data);
            $payload=CashRefundPermitIssuer::payload($doc);
            $obsolete=DB::table('readings')->where('meter_id',$data['old_meter_id'])->where('is_invoiced',false)
                ->whereNull('invoice_id')->lockForUpdate()->get();
            $statement=DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?,?,?,?,?,?,?,?,?,?,?,?,?)');
            try {
                $statement->execute([(int)$actor->id,$data['subscriber_id'],$data['unique_code'],$data['path_number'],
                    $data['initial_reading'],$data['installed_at'],$data['status'],$data['old_meter_id'],$data['removed_at'],$data['reason'],now()->utc()->format('Y-m-d H:i:s'),$permit,$payload]);
                $id=(int)$statement->fetchColumn();
            } catch (\PDOException $error) {
                throw new DomainException('meter_replace_permit_rejected',0,$error);
            } finally {
                $statement->closeCursor();
            }
            $meter=Meter::query()->findOrFail($id);
            if ((int)$meter->subscriber_id!==$data['subscriber_id'] || !$meter->isCurrent())
                throw new DomainException('meter_replace_result_mismatch');
            app(MeterDataPurger::class)->scheduleImageCleanup($obsolete,$data['old_meter_id']);
            return $meter;
        });
    }
}
