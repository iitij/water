<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Candidate-only capability: a new zero-balance identity, never a historical
 * birth, arbitrary ID, opening balance or modification of an existing account. */
final class FinancialSubscriberBirthRoutine
{
    public const NAME = 'financial_create_subscriber';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Subscriber birth routine requires candidate MySQL.');
        }
        $sql = <<<'SQL'
            (IN p_actor BIGINT UNSIGNED, IN p_square BIGINT UNSIGNED, IN p_name VARCHAR(255),
             IN p_phone VARCHAR(50), IN p_address TEXT, IN p_status VARCHAR(20), IN p_start DATE,
             IN p_recorded DATETIME, IN p_permit CHAR(64), IN p_payload LONGTEXT)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE square_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE actor_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE created_id BIGINT UNSIGNED;
                DECLARE epoch_value BIGINT UNSIGNED;
                DECLARE period_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE version_value BIGINT UNSIGNED;
                DECLARE day_value DATE;
                DECLARE permit_doc JSON;
                DECLARE birth_uuid VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL;
                DECLARE birth_fingerprint CHAR(64) DEFAULT NULL;
                DECLARE replay_actor BIGINT UNSIGNED DEFAULT NULL;
                DECLARE replay_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE replay_fingerprint CHAR(64) DEFAULT NULL;
                DECLARE replayed BOOLEAN DEFAULT FALSE;
                SAVEPOINT water_subscriber_birth;
                ROLLBACK TO SAVEPOINT water_subscriber_birth;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        ROLLBACK TO SAVEPOINT water_subscriber_birth;
                        RELEASE SAVEPOINT water_subscriber_birth;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(p_actor > 0 AND p_square > 0 AND CHAR_LENGTH(TRIM(p_name)) > 0
                        AND BINARY p_status IN (BINARY 'active', BINARY 'inactive', BINARY 'suspended'), 0)
                        OR @@SESSION.time_zone <> '+00:00' OR @@SESSION.foreign_key_checks <> 1
                        OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Subscriber birth request invalid';
                    END IF;
                    SELECT scope_key,fence_epoch INTO scope_value,epoch_value FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO square_value FROM squares WHERE id = p_square FOR UPDATE;
                    SELECT id INTO actor_value FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE;
                    IF scope_value IS NULL OR square_value IS NULL OR actor_value IS NULL
                        OR NOT (
                            EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                                WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                                AND BINARY r.name IN (BINARY 'super_admin', BINARY 'admin')
                                AND BINARY r.guard_name = BINARY 'web' FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM model_has_roles m JOIN role_has_permissions rp ON rp.role_id = m.role_id
                                JOIN permissions q ON q.id = rp.permission_id
                                WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                                AND BINARY q.name IN (BINARY 'Create:Subscriber', BINARY 'create_subscriber')
                                AND BINARY q.guard_name = BINARY 'web' FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM model_has_permissions m JOIN permissions q ON q.id = m.permission_id
                                WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                                AND BINARY q.name IN (BINARY 'Create:Subscriber', BINARY 'create_subscriber')
                                AND BINARY q.guard_name = BINARY 'web' FOR UPDATE)
                            OR (EXISTS (SELECT 1 FROM users WHERE id = p_actor AND role IN ('super_admin', 'admin') FOR UPDATE)
                                AND NOT EXISTS (SELECT 1 FROM model_has_roles WHERE model_id = p_actor
                                    AND HEX(model_type) = '__USER_TYPE__' FOR UPDATE))
                        ) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Subscriber birth identity invalid';
                    END IF;
                    SET day_value=DATE(DATE_ADD(p_recorded,INTERVAL 3 HOUR));
                    SELECT id,version INTO period_value,version_value FROM financial_periods WHERE scope_key='water'
                        AND state='OPEN' AND start_on<=day_value AND next_on>day_value FOR UPDATE;
                    IF NOT COALESCE(period_value>0 AND JSON_VALID(p_payload),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Subscriber birth independent permit required';
                    END IF;
                    SET permit_doc=CAST(p_payload AS JSON);
                    SET birth_uuid=JSON_UNQUOTE(JSON_EXTRACT(permit_doc,'$.birth_uuid'));
                    IF NOT COALESCE(((birth_uuid IS NULL AND JSON_LENGTH(permit_doc)=9)
                        OR (JSON_LENGTH(permit_doc)=10 AND REGEXP_LIKE(birth_uuid,'^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$','c')))
                        AND JSON_CONTAINS(permit_doc,JSON_OBJECT(
                        'operation','subscriber_birth','scope','water','currency','YER','actor_id',p_actor,
                        'period_id',period_value,'period_version',version_value,'fence_epoch',epoch_value,
                        'effective_on',CAST(day_value AS CHAR)))
                        AND BINARY CAST(JSON_EXTRACT(permit_doc,'$.arguments') AS CHAR)=BINARY CAST(JSON_ARRAY(
                            p_square,p_name,p_phone,p_address,p_status,CAST(p_start AS CHAR)) AS CHAR),0) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Subscriber birth independent permit mismatch';
                    END IF;
                    SET birth_fingerprint=SHA2(CAST(JSON_ARRAY(p_square,p_name,p_phone,p_address,p_status,CAST(p_start AS CHAR)) AS CHAR),256);
                    IF birth_uuid IS NOT NULL THEN
                        SELECT actor_id,subscriber_birth_id,subscriber_birth_fingerprint
                            INTO replay_actor,replay_id,replay_fingerprint FROM financial_operation_permits
                            WHERE subscriber_birth_uuid=birth_uuid AND operation_type='subscriber_birth' AND consumed_at IS NOT NULL FOR UPDATE;
                    END IF;
                    IF replay_id IS NOT NULL THEN
                        IF NOT COALESCE(replay_actor=p_actor AND BINARY replay_fingerprint=BINARY birth_fingerprint,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Subscriber birth replay mismatch';
                        END IF;
                        SET created_id=replay_id;
                        SET replayed=TRUE;
                    ELSE
                        IF NOT COALESCE(REGEXP_LIKE(p_permit,'^[0-9a-f]{64}$','c'),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Subscriber birth independent permit required';
                        END IF;
                        CALL financial_consume_operation_permit(p_permit,'subscriber_birth',p_actor,period_value,SHA2(p_payload,256));
                        INSERT INTO subscribers (name, phone, address, square_id, balance, status,
                            subscription_start_date, created_at, updated_at)
                        VALUES (p_name, p_phone, p_address, p_square, 0, p_status, p_start, p_recorded, p_recorded);
                        SET created_id = LAST_INSERT_ID();
                        IF birth_uuid IS NOT NULL THEN
                            UPDATE financial_operation_permits SET subscriber_birth_uuid=birth_uuid,
                                subscriber_birth_id=created_id,subscriber_birth_fingerprint=birth_fingerprint
                                WHERE ticket_hash=SHA2(p_permit,256) AND operation_type='subscriber_birth'
                                AND consumed_at IS NOT NULL AND subscriber_birth_uuid IS NULL;
                            IF ROW_COUNT()<>1 THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Subscriber birth receipt missing';
                            END IF;
                        END IF;
                    END IF;
                    RELEASE SAVEPOINT water_subscriber_birth;
                    SELECT created_id AS id,replayed AS replayed;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.str_replace('__USER_TYPE__', strtoupper(bin2hex(User::class)), $sql));
    }

    public function create(array $data, User $actor,?string $permit=null): Subscriber
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql'
            || config('database.financial_http_write_worker') !== true
            || (int) request()->user()?->id !== (int) $actor->id || $actor->isDisabled()) {
            throw new \DomainException('subscriber_birth_actor_invalid');
        }
        $data=SubscriberBirthPermitIssuer::input($data);
        $known=isset($data['sync_uuid']) && DB::table('financial_operation_permits')
            ->where('subscriber_birth_uuid',$data['sync_uuid'])->exists();
        if (!$known) $permit??=app(ReadingInvoiceAuthorityClient::class)->subscriber($actor,$data);
        if ($permit!==null && !preg_match('/\A[0-9a-f]{64}\z/',$permit)) throw new \DomainException('subscriber_birth_permit_required');
        return DB::transaction(function () use ($data, $actor,$permit): Subscriber {
            $doc=app(SubscriberBirthPermitIssuer::class)->locked($actor,$data);
            $payload=CashRefundPermitIssuer::payload($doc);
            $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            try {
                $statement->execute([(int) $actor->id, (int) $data['square_id'], $data['name'],
                    $data['phone'] ?? null, $data['address'] ?? null, $data['status'] ?? 'active',
                    $data['subscription_start_date'],now()->utc()->format('Y-m-d H:i:s'),$permit,$payload]);
                $result=$statement->fetch(\PDO::FETCH_ASSOC);
                $id=(int)($result['id']??0);
                $replayed=(int)($result['replayed']??0)===1;
            } catch (\PDOException $error) {
                throw new \DomainException('subscriber_birth_permit_rejected',0,$error);
            } finally {
                $statement->closeCursor();
            }
            $subscriber = Subscriber::query()->findOrFail($id);
            if ($replayed) return $subscriber;
            if ((int) $subscriber->square_id !== (int) $data['square_id']
                || $subscriber->name !== $data['name'] || $subscriber->status !== ($data['status'] ?? 'active')
                || (string) $subscriber->balance !== '0.00' || $subscriber->created_at === null
                || $subscriber->transactions()->exists()) {
                throw new \DomainException('subscriber_birth_result_mismatch');
            }
            return $subscriber;
        });
    }
}
