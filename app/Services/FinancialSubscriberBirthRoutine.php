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
             IN p_phone VARCHAR(50), IN p_address TEXT, IN p_status VARCHAR(20), IN p_start DATE)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE scope_value VARCHAR(64) DEFAULT NULL;
                DECLARE square_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE actor_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE created_id BIGINT UNSIGNED;
                DECLARE recorded DATETIME;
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
                    SELECT scope_key INTO scope_value FROM financial_scopes WHERE scope_key = 'water'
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
                    SET recorded = UTC_TIMESTAMP();
                    INSERT INTO subscribers (name, phone, address, square_id, balance, status,
                        subscription_start_date, created_at, updated_at)
                    VALUES (p_name, p_phone, p_address, p_square, 0, p_status, p_start, recorded, recorded);
                    SET created_id = LAST_INSERT_ID();
                    RELEASE SAVEPOINT water_subscriber_birth;
                    SELECT created_id AS id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.str_replace('__USER_TYPE__', strtoupper(bin2hex(User::class)), $sql));
    }

    public function create(array $data, User $actor): Subscriber
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql'
            || config('database.financial_http_write_worker') !== true
            || (int) request()->user()?->id !== (int) $actor->id || $actor->isDisabled()) {
            throw new \DomainException('subscriber_birth_actor_invalid');
        }
        return DB::transaction(function () use ($data, $actor): Subscriber {
            $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?)');
            try {
                $statement->execute([(int) $actor->id, (int) $data['square_id'], $data['name'],
                    $data['phone'] ?? null, $data['address'] ?? null, $data['status'] ?? 'active',
                    isset($data['subscription_start_date']) ? Carbon::parse($data['subscription_start_date'])->toDateString() : null]);
                $id = (int) $statement->fetchColumn();
            } finally {
                $statement->closeCursor();
            }
            $subscriber = Subscriber::query()->findOrFail($id);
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
