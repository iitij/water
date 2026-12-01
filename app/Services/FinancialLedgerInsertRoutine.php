<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAccountTransfer;
use App\Models\PaymentRefund;
use App\Models\Transaction;
use App\Models\TreasuryHeldCashCredit;
use Illuminate\Support\Facades\DB;

/** Restricted ledger insert: monetary values and ownership are derived from
 * persisted sources; existing ledger triggers still validate source identity.
 * An EXECUTE grant alone is not proof of business actor authorization. */
final class FinancialLedgerInsertRoutine
{
    public const NAME = 'financial_append_source_ledger';

    public function install(): void
    {
        if (DB::getDriverName() !== 'mysql') throw new \LogicException('Ledger routine requires MySQL.');
        $branches = [];
        foreach ([
            ['invoice', Invoice::class, 'invoices', 'subscriber_id', '-d.total_amount', true],
            ['invoice_reversal', Invoice::class, 'invoices', 'subscriber_id', 'd.total_amount', true],
            ['payment', Payment::class, 'payments', 'subscriber_id', 'd.amount', true],
            ['payment_reversal', Payment::class, 'payments', 'subscriber_id', '-d.amount', true],
            ['payment_transfer_in', PaymentAccountTransfer::class, 'payment_account_transfers', 'to_subscriber_id', 'd.amount', false],
            ['payment_refund', PaymentRefund::class, 'payment_refunds', 'subscriber_id', '-d.amount', false],
            ['held_cash_credit', TreasuryHeldCashCredit::class, 'treasury_held_cash_credits', 'subscriber_id', 'd.amount', false],
        ] as [$type, $class, $table, $owner, $amount, $meter]) {
            $hex = strtoupper(bin2hex($class));
            $provenance = $meter ? 'd.meter_id, d.retired_meter_id, d.retired_meter_code' : 'NULL, NULL, NULL';
            // Read and lock the source in a separate statement. An INSERT
            // SELECT would make the source unavailable to the ledger trigger's
            // locking read (MySQL error 1442).
            $branches[] = "WHEN BINARY p_type = BINARY '{$type}' THEN
                SELECT d.{$owner}, {$provenance}, {$amount},
                    CONVERT(UNHEX('{$hex}') USING utf8mb4)
                    INTO source_owner, source_meter, source_retired_meter, source_retired_code,
                        source_amount, source_class
                FROM {$table} d WHERE d.id = p_source FOR UPDATE;";
        }
        DB::unprepared('CREATE PROCEDURE financial_apply_source_ledger'."(IN p_type VARCHAR(32), IN p_source BIGINT UNSIGNED,
            IN p_description TEXT, IN p_recorded_at DATETIME, IN p_period BIGINT UNSIGNED)
            MODIFIES SQL DATA SQL SECURITY DEFINER
            BEGIN
                DECLARE active_scope VARCHAR(64) DEFAULT NULL;
                DECLARE open_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE source_owner BIGINT UNSIGNED DEFAULT NULL;
                DECLARE source_meter BIGINT UNSIGNED DEFAULT NULL;
                DECLARE source_retired_meter BIGINT UNSIGNED DEFAULT NULL;
                DECLARE source_retired_code TEXT DEFAULT NULL;
                DECLARE source_amount DECIMAL(65,2) DEFAULT NULL;
                DECLARE source_class VARCHAR(255) DEFAULT NULL;
                DECLARE existing_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE ledger_id_value BIGINT UNSIGNED;
                DECLARE refund_actor BIGINT UNSIGNED DEFAULT NULL;
                DECLARE refund_balance DECIMAL(65,0);
                DECLARE refund_payload JSON DEFAULT NULL;
                SAVEPOINT water_ledger_append;
                -- In autocommit mode the savepoint cannot survive the next
                -- statement. Verify it before reading or changing any source.
                BEGIN
                    DECLARE EXIT HANDLER FOR 1305
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append requires a caller transaction';
                    ROLLBACK TO SAVEPOINT water_ledger_append;
                END;
                BEGIN
                DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                    ROLLBACK TO SAVEPOINT water_ledger_append;
                    RELEASE SAVEPOINT water_ledger_append;
                    RESIGNAL;
                END;
                SELECT scope_key INTO active_scope FROM financial_scopes WHERE scope_key = 'water'
                    AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                    AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                IF active_scope IS NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append scope is not active';
                END IF;
                SELECT id INTO open_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                    AND state = 'OPEN'
                    AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                    AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period AND j.action = 'approve' FOR UPDATE)
                    FOR UPDATE;
                IF open_period IS NULL OR p_recorded_at IS NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append period or timestamp invalid';
                END IF;
                CASE ".implode(' ', $branches)."
                    ELSE SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append type unsupported';
                END CASE;
                IF source_owner IS NULL OR source_amount IS NULL OR source_class IS NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append source missing or already posted';
                END IF;
                SELECT id INTO existing_id FROM transactions
                    WHERE BINARY reference_type = BINARY source_class AND reference_id = p_source
                    AND BINARY type = BINARY p_type LIMIT 1 FOR UPDATE;
                IF existing_id IS NOT NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append source missing or already posted';
                END IF;
                IF BINARY p_type=BINARY 'payment_refund' THEN
                    SELECT recorded_by,JSON_OBJECT('payment_id',payment_id,'amount',CAST(amount AS CHAR),
                        'reference',disbursement_reference,'method',method,'disbursed_on',CAST(disbursed_on AS CHAR),
                        'reason',reason,'evidence',evidence)
                        INTO refund_actor,refund_payload FROM payment_refunds WHERE id=p_source FOR UPDATE;
                    SELECT COALESCE(SUM(amount*100),0) INTO refund_balance FROM transactions
                        WHERE subscriber_id=source_owner AND deleted_at IS NULL FOR UPDATE;
                    IF refund_actor IS NULL OR refund_payload IS NULL OR source_amount>=0
                        OR refund_balance+source_amount*100<0 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Refund ledger audit source invalid';
                    END IF;
                END IF;
                INSERT INTO transactions (subscriber_id, meter_id, retired_meter_id, retired_meter_code,
                    type, amount, description, reference_id, reference_type, created_at, updated_at)
                    VALUES (source_owner, source_meter, source_retired_meter, source_retired_code,
                        p_type, source_amount, p_description, p_source, source_class, p_recorded_at, p_recorded_at);
                IF ROW_COUNT() <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ledger append did not insert exactly one row';
                END IF;
                SET ledger_id_value=LAST_INSERT_ID();
                IF BINARY p_type=BINARY 'payment_refund' THEN
                    INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                    VALUES (refund_actor,'payment.refunded',source_class,CAST(p_source AS CHAR),
                        JSON_OBJECT('balance_minor',CAST(refund_balance AS SIGNED)),
                        JSON_SET(refund_payload,'$.balance_minor',CAST(refund_balance+source_amount*100 AS SIGNED),
                            '$.transaction_id',ledger_id_value,'$.cash_movement',JSON_EXTRACT('true','$')),
                        'internal',p_recorded_at,p_recorded_at,p_recorded_at);
                END IF;
                RELEASE SAVEPOINT water_ledger_append;
                SELECT ledger_id_value AS ledger_id;
                END;
            END");
        DB::unprepared('CREATE PROCEDURE '.self::NAME.<<<'SQL'
            (IN p_type VARCHAR(32), IN p_source BIGINT UNSIGNED, IN p_description TEXT,
             IN p_recorded_at DATETIME, IN p_period BIGINT UNSIGNED)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                -- Reversal and transfer ledger legs can only be created by their atomic parent.
                IF BINARY p_type IN (BINARY 'payment_reversal',BINARY 'payment_transfer_in') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receipt reversal requires atomic void or account transfer';
                END IF;
                IF BINARY p_type IN (BINARY 'invoice', BINARY 'invoice_reversal') THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice ledger requires atomic issuance or cancellation';
                END IF;
                IF BINARY p_type=BINARY 'payment_refund' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Refund ledger requires source operation';
                END IF;
                IF BINARY p_type=BINARY 'held_cash_credit' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Held credit ledger requires atomic source operation';
                END IF;
                CALL financial_apply_source_ledger(p_type,p_source,p_description,p_recorded_at,p_period);
            END
            SQL);
    }

    public function append(Transaction $expected): Transaction
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?)');
        try {
            $statement->execute([$expected->type, $expected->reference_id, $expected->description,
                $expected->freshTimestampString(), $context['period_id']]);
            $id = $statement->fetchColumn();
        } finally {
            $statement->closeCursor();
        }
        $actual = $id ? Transaction::query()->find($id) : null;
        if ($actual === null || (int) $actual->subscriber_id !== (int) $expected->subscriber_id
            || (int) ($actual->meter_id ?? 0) !== (int) ($expected->meter_id ?? 0)
            || (int) ($actual->retired_meter_id ?? 0) !== (int) ($expected->retired_meter_id ?? 0)
            || $actual->retired_meter_code !== $expected->retired_meter_code
            || $actual->type !== $expected->type || $actual->reference_type !== $expected->reference_type
            || (int) $actual->reference_id !== (int) $expected->reference_id
            || (string) $actual->amount !== (string) $expected->amount
            || $actual->description !== $expected->description) {
            throw new \DomainException('financial_ledger_insert_routine_mismatch');
        }
        return $actual;
    }
}
