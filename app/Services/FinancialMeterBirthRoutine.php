<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Meter;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class FinancialMeterBirthRoutine
{
    public const NAME='financial_create_meter';

    public function install(): void
    {
        if (!app()->environment(['testing','staging']) || DB::getDriverName()!=='mysql')
            throw new \LogicException('Meter birth requires candidate MySQL.');
        // Match the Laravel meter code column's case/accent-insensitive collation.
        // MySQL routine parameters inherit the schema default, not table collation.
        // Keep the unique index as the final guard; never use BINARY for code uniqueness.
        $sql=<<<'SQL'
            (IN p_actor BIGINT UNSIGNED, IN p_subscriber BIGINT UNSIGNED, IN p_code VARCHAR(50),
             IN p_path INT UNSIGNED, IN p_initial DECIMAL(12,2), IN p_installed DATE, IN p_status VARCHAR(20),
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
                SAVEPOINT water_meter_birth;
                ROLLBACK TO SAVEPOINT water_meter_birth;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_meter_birth;
                        RELEASE SAVEPOINT water_meter_birth;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_actor>0 AND p_subscriber>0 AND CHAR_LENGTH(TRIM(p_code))>0
                        AND p_initial>=0 AND p_installed IS NOT NULL AND p_recorded IS NOT NULL
                        AND BINARY p_status IN (BINARY 'active',BINARY 'inactive') AND JSON_VALID(p_payload),0)
                        OR @@SESSION.time_zone<>'+00:00' OR @@SESSION.foreign_key_checks<>1 OR @@SESSION.unique_checks<>1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter birth input invalid';
                    END IF;
                    SELECT scope_key,fence_epoch INTO scope_value,epoch_value FROM financial_scopes
                        WHERE scope_key='water' AND mode='ACTIVE' AND active_freeze_uuid IS NULL
                        AND currency='YER' AND timezone='Asia/Aden' AND calendar_version=1 FOR UPDATE;
                    SELECT square_id INTO square_value FROM subscribers WHERE id=p_subscriber AND deleted_at IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR square_value IS NULL
                        OR NOT EXISTS(SELECT 1 FROM squares WHERE id=square_value FOR UPDATE)
                        OR NOT EXISTS(SELECT 1 FROM users u JOIN model_has_roles m ON m.model_id=u.id
                            JOIN roles r ON r.id=m.role_id WHERE u.id=p_actor AND u.disabled_at IS NULL
                            AND HEX(m.model_type)='__USER_TYPE__' AND BINARY r.name=BINARY 'super_admin'
                            AND BINARY r.guard_name=BINARY 'web' FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter birth identity invalid';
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
                        AND JSON_CONTAINS(doc,JSON_OBJECT('operation','meter_birth','scope','water','currency','YER',
                            'actor_id',p_actor,'period_id',period_value,'period_version',version_value,'fence_epoch',epoch_value,
                            'effective_on',CAST(day_value AS CHAR)))
                        AND BINARY CAST(JSON_EXTRACT(doc,'$.arguments') AS CHAR)=BINARY CAST(JSON_ARRAY(
                            p_subscriber,p_code,p_path,CAST(p_initial AS CHAR),CAST(p_installed AS CHAR),p_status) AS CHAR),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter birth permit mismatch';
                    END IF;
                    SET fingerprint=SHA2(CAST(JSON_ARRAY(p_subscriber,p_code,p_path,CAST(p_initial AS CHAR),
                        CAST(p_installed AS CHAR),p_status) AS CHAR),256);
                    SELECT actor_id,meter_birth_id,meter_birth_fingerprint INTO replay_actor,replay_id,replay_hash
                        FROM financial_operation_permits WHERE meter_birth_uuid=birth_uuid AND operation_type='meter_birth'
                        AND consumed_at IS NOT NULL FOR UPDATE;
                    IF replay_id IS NOT NULL THEN
                        IF NOT COALESCE(replay_actor=p_actor AND BINARY replay_hash=BINARY fingerprint,0)
                            OR NOT EXISTS(SELECT 1 FROM meters WHERE id=replay_id AND subscriber_id=p_subscriber
                                AND deleted_at IS NULL AND removed_at IS NULL FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter birth replay mismatch';
                        END IF;
                        SET created_id=replay_id;
                    ELSE
                        IF p_installed<start_value OR p_installed>day_value
                            OR EXISTS(SELECT 1 FROM meters WHERE subscriber_id=p_subscriber
                                OR unique_code=CONVERT(p_code USING utf8mb4) COLLATE utf8mb4_unicode_ci FOR UPDATE)
                            OR (p_path IS NOT NULL AND EXISTS(SELECT 1 FROM meters m JOIN subscribers s ON s.id=m.subscriber_id
                                WHERE s.square_id=square_value AND m.path_number=p_path AND m.removed_at IS NULL
                                AND m.deleted_at IS NULL FOR UPDATE)) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter birth destination unavailable';
                        END IF;
                        CALL financial_consume_operation_permit(p_permit,'meter_birth',p_actor,period_value,SHA2(p_payload,256));
                        INSERT INTO meters(subscriber_id,unique_code,path_number,initial_reading,installed_at,status,balance,
                            removed_at,created_at,updated_at) VALUES(p_subscriber,p_code,p_path,p_initial,p_installed,p_status,0,
                            NULL,p_recorded,p_recorded);
                        SET created_id=LAST_INSERT_ID();
                        UPDATE financial_operation_permits SET meter_birth_uuid=birth_uuid,meter_birth_id=created_id,
                            meter_birth_fingerprint=fingerprint WHERE ticket_hash=SHA2(p_permit,256)
                            AND operation_type='meter_birth' AND consumed_at IS NOT NULL AND meter_birth_uuid IS NULL;
                        IF ROW_COUNT()<>1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Meter birth receipt missing';
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_meter_birth;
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
            || $actor->isDisabled()) throw new DomainException('meter_birth_actor');
        $data=MeterBirthPermitIssuer::input($input);
        if (!DB::table('financial_operation_permits')->where('meter_birth_uuid',$data['sync_uuid'])->exists())
            $permit??=app(ReadingInvoiceAuthorityClient::class)->meter($actor,$data);
        return DB::transaction(function() use($data,$actor,$permit):Meter {
            $doc=app(MeterBirthPermitIssuer::class)->locked($actor,$data);
            $payload=CashRefundPermitIssuer::payload($doc);
            $statement=DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?,?,?,?,?,?,?,?,?,?)');
            try {
                $statement->execute([(int)$actor->id,$data['subscriber_id'],$data['unique_code'],$data['path_number'],
                    $data['initial_reading'],$data['installed_at'],$data['status'],now()->utc()->format('Y-m-d H:i:s'),$permit,$payload]);
                $id=(int)$statement->fetchColumn();
            } catch (\PDOException $error) {
                throw new DomainException('meter_birth_permit_rejected',0,$error);
            } finally {
                $statement->closeCursor();
            }
            $meter=Meter::query()->findOrFail($id);
            if ((int)$meter->subscriber_id!==$data['subscriber_id'] || !$meter->isCurrent())
                throw new DomainException('meter_birth_result_mismatch');
            return $meter;
        });
    }
}
