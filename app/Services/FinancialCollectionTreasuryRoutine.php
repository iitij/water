<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Treasury effects derived from an already linked collection decision.
 * The existing PHP writer owns the outer transaction, subscriber posting,
 * required audits, allocation and registry verification. This procedure
 * removes direct document INSERT, not the need for independent authorization
 * of the entire parent operation. */
final class FinancialCollectionTreasuryRoutine
{
    public const NAME = 'financial_append_collection_treasury';

    public function install(): void
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql') {
            throw new \LogicException('Collection treasury routine requires candidate MySQL.');
        }
        $paymentType = strtoupper(bin2hex(\App\Models\Payment::class));
        $sql = <<<'SQL'
            (IN p_kind VARCHAR(16), IN p_period BIGINT UNSIGNED, IN p_subject BIGINT UNSIGNED,
             IN p_destination BIGINT UNSIGNED, IN p_actor BIGINT UNSIGNED, IN p_reference VARCHAR(150),
             IN p_evidence TEXT, IN p_date DATE, IN p_recorded DATETIME,
             IN p_permit CHAR(64), IN p_payload LONGTEXT)
            MODIFIES SQL DATA SQL SECURITY DEFINER BEGIN
                DECLARE locked_scope VARCHAR(64) DEFAULT NULL;
                DECLARE locked_period BIGINT UNSIGNED DEFAULT NULL;
                DECLARE issuance_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE account_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE payment_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE review_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE claim_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE subscriber_value BIGINT UNSIGNED;
                DECLARE meter_value BIGINT UNSIGNED;
                DECLARE invoice_value BIGINT UNSIGNED;
                DECLARE payer_value BIGINT UNSIGNED;
                DECLARE method_value VARCHAR(32);
                DECLARE receipt_value VARCHAR(150);
                DECLARE instrument_value VARCHAR(150);
                DECLARE sync_value VARCHAR(64);
                DECLARE minor_value BIGINT;
                DECLARE payment_day DATE;
                DECLARE document_value BIGINT UNSIGNED;
                DECLARE posting_value BIGINT UNSIGNED;
                DECLARE match_value BIGINT UNSIGNED DEFAULT NULL;
                DECLARE opening_value DATE;
                DECLARE ledger_count BIGINT;
                DECLARE decision_payload JSON;
                DECLARE prior_payload JSON DEFAULT NULL;
                DECLARE signed_statement LONGTEXT DEFAULT NULL;
                DECLARE signed_document JSON DEFAULT NULL;
                SAVEPOINT water_collection_treasury;
                ROLLBACK TO SAVEPOINT water_collection_treasury;
                BEGIN
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION
                    BEGIN
                        ROLLBACK TO SAVEPOINT water_collection_treasury;
                        RELEASE SAVEPOINT water_collection_treasury;
                        RESIGNAL;
                    END;
                    IF NOT COALESCE(BINARY p_kind IN (BINARY 'bank', BINARY 'cash')
                        AND p_subject > 0 AND p_destination > 0 AND p_actor > 0
                        AND CHAR_LENGTH(TRIM(p_reference)) BETWEEN 3 AND 150
                        AND CHAR_LENGTH(TRIM(p_evidence)) BETWEEN 10 AND 2000
                        AND p_date IS NOT NULL AND p_recorded IS NOT NULL, 0)
                        OR @@SESSION.foreign_key_checks <> 1 OR @@SESSION.unique_checks <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury request invalid';
                    END IF;
                    SELECT scope_key INTO locked_scope FROM financial_scopes WHERE scope_key = 'water'
                        AND mode = 'ACTIVE' AND active_freeze_uuid IS NULL AND currency = 'YER'
                        AND timezone = 'Asia/Aden' AND calendar_version = 1 FOR UPDATE;
                    SELECT id INTO locked_period FROM financial_periods WHERE id = p_period AND scope_key = 'water'
                        AND state = 'OPEN' AND start_on = CONCAT(month, '-01')
                        AND next_on = DATE_ADD(start_on, INTERVAL 1 MONTH)
                        AND p_date >= start_on AND p_date < next_on
                        AND NOT EXISTS (SELECT 1 FROM financial_period_closures c WHERE c.period_id = p_period FOR UPDATE)
                        AND NOT EXISTS (SELECT 1 FROM financial_close_commands j WHERE j.period_id = p_period
                            AND j.action = 'approve' FOR UPDATE) FOR UPDATE;
                    SELECT id INTO issuance_id FROM payment_issuance_locks WHERE id = 1 FOR UPDATE;
                    IF locked_scope IS NULL OR locked_period IS NULL OR issuance_id IS NULL
                        OR NOT EXISTS (SELECT 1 FROM users WHERE id = p_actor AND disabled_at IS NULL FOR UPDATE)
                        OR NOT EXISTS (SELECT 1 FROM model_has_roles m JOIN roles r ON r.id = m.role_id
                            WHERE m.model_id = p_actor AND HEX(m.model_type) = '__USER_TYPE__'
                            AND BINARY r.name = BINARY 'super_admin' AND BINARY r.guard_name = BINARY 'web' FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury destination invalid';
                    END IF;
                    IF (p_permit IS NULL) <> (p_payload IS NULL) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Settlement permit binding missing';
                    END IF;
                    IF p_permit IS NOT NULL THEN
                        IF NOT COALESCE(REGEXP_LIKE(p_permit,'^[0-9a-f]{64} = p_subject;
                    ELSE
                        SELECT payment_id, id INTO payment_value, review_value FROM late_receipt_reviews
                            WHERE id = p_subject AND status = 'approved' AND settlement_method = 'separate_handover'
                            AND decided_by = p_actor AND payment_method = 'cash' AND decided_at IS NOT NULL
                            AND BINARY evidence_reference = BINARY p_reference AND BINARY evidence = BINARY p_evidence FOR UPDATE;
                    END IF;
                    SELECT subscriber_id, meter_id, invoice_id, user_id, payment_method, receipt_number,
                        reference_number, sync_uuid, amount * 100, DATE(payment_date)
                        INTO subscriber_value, meter_value, invoice_value, payer_value, method_value, receipt_value,
                        instrument_value, sync_value, minor_value, payment_day
                        FROM payments WHERE id = payment_value AND deleted_at IS NULL AND voided_at IS NULL
                        AND void_requested_at IS NULL AND cash_session_id IS NULL
                        AND amount > 0 AND amount * 100 <= 999999999999 FOR UPDATE;
                    IF subscriber_value IS NULL OR payer_value IS NULL OR payer_value = p_actor
                        OR payment_day <> p_date OR sync_value IS NULL
                        OR EXISTS (SELECT 1 FROM closed_cash_corrections WHERE payment_id = payment_value FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM payment_account_transfers WHERE payment_id = payment_value FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM transactions WHERE HEX(reference_type) = '__PAYMENT_TYPE__'
                            AND reference_id = payment_value AND type = 'payment_reversal' FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury payment invalid';
                    END IF;
                    SELECT COUNT(*) INTO ledger_count FROM transactions
                        WHERE HEX(reference_type) = '__PAYMENT_TYPE__' AND reference_id = payment_value AND type = 'payment'
                        AND deleted_at IS NULL AND subscriber_id = subscriber_value AND meter_id <=> meter_value
                        AND amount * 100 = minor_value FOR UPDATE;
                    IF ledger_count <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury ledger invalid';
                    END IF;
                    IF BINARY p_kind = BINARY 'bank' THEN
                        IF method_value NOT IN ('bank_transfer', 'check') OR instrument_value IS NULL
                            OR CHAR_LENGTH(TRIM(instrument_value)) < 1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury payment invalid';
                        END IF;
                        SELECT b.treasury_account_id, a.opening_on INTO account_value, opening_value
                            FROM bank_statement_lines l JOIN bank_statements b ON b.id = l.bank_statement_id
                            JOIN treasury_accounts a ON a.id = b.treasury_account_id AND a.channel = 'bank'
                            WHERE l.id = p_destination AND l.treasury_account_id = a.id AND b.imported_by <> p_actor
                            AND l.amount_minor = minor_value AND l.booked_on = p_date
                            AND p_date >= b.from_date AND p_date <= b.to_date FOR UPDATE;
                        SELECT id INTO claim_value FROM noncash_collection_claims
                            WHERE payment_id = payment_value AND status = 'cleared' AND decided_at IS NOT NULL
                            AND decided_by = p_actor AND submitted_by = payer_value AND subscriber_id = subscriber_value
                            AND invoice_id <=> invoice_value AND BINARY sync_uuid = BINARY sync_value
                            AND BINARY payment_method = BINARY method_value AND amount_minor = minor_value
                            AND BINARY instrument_reference = BINARY instrument_value AND instrument_on <= p_date
                            AND BINARY decision_evidence = BINARY p_evidence FOR UPDATE;
                        SELECT v.id INTO review_value FROM late_receipt_reviews v
                            JOIN cash_sessions c ON c.id = v.cash_session_id AND c.state = 'approved' AND c.user_id = v.collector_id
                            WHERE v.payment_id = payment_value AND v.status = 'approved' AND v.decided_at IS NOT NULL
                            AND v.settlement_method = 'verified_non_cash' AND v.decided_by = p_actor
                            AND v.collector_id = payer_value AND v.subscriber_id = subscriber_value AND v.invoice_id <=> invoice_value
                            AND BINARY v.sync_uuid = BINARY sync_value AND BINARY v.payment_method = BINARY method_value
                            AND v.amount * 100 = minor_value AND BINARY v.reference_number = BINARY instrument_value
                            AND v.payment_date <= p_date AND BINARY v.bank_clearance_reference = BINARY p_reference
                            AND BINARY v.evidence = BINARY p_evidence FOR UPDATE;
                        IF (claim_value IS NULL) = (review_value IS NULL) OR account_value IS NULL
                            OR opening_value > p_date
                            OR EXISTS (SELECT 1 FROM bank_statement_matches WHERE bank_statement_line_id = p_destination FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM treasury_bank_collections WHERE bank_statement_line_id = p_destination
                                OR payment_id = payment_value FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury bank decision invalid';
                        END IF;
                        IF p_permit IS NOT NULL THEN
                            IF NOT COALESCE(
                                JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.operation'))=IF(claim_value IS NULL,'late_bank','claim')
                                AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.source_id'))=CAST(COALESCE(claim_value,review_value) AS CHAR)
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.source_uuid'))=BINARY sync_value
                                AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.amount_minor'))=CAST(minor_value AS CHAR)
                                AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.line_id'))=CAST(p_destination AS CHAR)
                                AND EXISTS (SELECT 1 FROM bank_statement_lines l WHERE l.id=p_destination
                                    AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.destination_id'))=CAST(l.bank_statement_id AS CHAR))
                                AND ((claim_value IS NOT NULL AND BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.reference'))=BINARY p_reference)
                                    OR (review_value IS NOT NULL AND BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.bank_reference'))=BINARY p_reference
                                        AND EXISTS (SELECT 1 FROM late_receipt_reviews v WHERE v.id=review_value
                                            AND BINARY v.evidence_reference=BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.reference'))))),0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Settlement permit bank source mismatch';
                            END IF;
                            CALL financial_consume_operation_permit(p_permit,'collection_settlement',p_actor,p_period,SHA2(p_payload,256));
                        END IF;
                        INSERT INTO treasury_bank_collections (treasury_account_id, bank_statement_line_id,
                            payment_id, subscriber_id, receipt_number, payment_reference, payment_method, amount_minor,
                            cleared_on, reference, evidence, approved_by, created_at, updated_at)
                        VALUES (account_value, p_destination, payment_value, subscriber_value, receipt_value,
                            instrument_value, method_value, minor_value, p_date, p_reference, p_evidence, p_actor, p_recorded, p_recorded);
                        SET document_value = LAST_INSERT_ID();
                        INSERT INTO treasury_postings (treasury_account_id, treasury_bank_collection_id, kind, amount_minor,
                            effective_on, evidence_reference, posted_by, created_at, updated_at)
                        VALUES (account_value, document_value, 'bank_collection', minor_value, p_date, p_reference, p_actor, p_recorded, p_recorded);
                        SET posting_value = LAST_INSERT_ID();
                        INSERT INTO bank_statement_matches (bank_statement_line_id, treasury_posting_id, matched_by, evidence, created_at, updated_at)
                        VALUES (p_destination, posting_value, p_actor, p_evidence, p_recorded, p_recorded);
                        SET match_value = LAST_INSERT_ID();
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'treasury.bank_collection_confirmed','treasury_bank_collection',CAST(document_value AS CHAR),
                            JSON_OBJECT('treasury_account_id',account_value,'bank_statement_line_id',p_destination,
                                'payment_id',payment_value,'subscriber_id',subscriber_value,'receipt_number',receipt_value,
                                'payment_reference',instrument_value,'payment_method',method_value,'amount_minor',minor_value,
                                'cleared_on',CAST(p_date AS CHAR),'reference',p_reference,'evidence',p_evidence,'approved_by',p_actor,
                                'posting_id',posting_value,'match_id',match_value,'subscriber_posting_created',JSON_EXTRACT('false','$')),
                            'internal',p_recorded,p_recorded,p_recorded);
                        IF claim_value IS NOT NULL THEN
                            SELECT JSON_OBJECT('status',c.status,'payment_id',c.payment_id,'decided_by',c.decided_by,
                                    'decision_evidence',c.decision_evidence,'decided_at',CAST(c.decided_at AS CHAR),
                                    'updated_at',CAST(c.updated_at AS CHAR),'bank_collection_id',document_value)
                                INTO decision_payload FROM noncash_collection_claims c WHERE c.id = claim_value FOR UPDATE;
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'noncash_claim.cleared','noncash_collection_claim',CAST(claim_value AS CHAR),
                                decision_payload,'internal',p_recorded,p_recorded,p_recorded);
                        ELSE
                            SELECT JSON_OBJECT('id',v.id,'sync_uuid',v.sync_uuid,'cash_session_id',v.cash_session_id,
                                'collector_id',v.collector_id,'subscriber_id',v.subscriber_id,'invoice_id',v.invoice_id,
                                'submitted_meter_id',v.submitted_meter_id,'amount',CAST(v.amount AS CHAR),
                                'payment_date',CAST(v.payment_date AS CHAR),'payment_method',v.payment_method,
                                'reference_number',v.reference_number,'reason',v.reason,'notes',v.notes,'status','pending',
                                'payment_id',NULL,'decided_by',NULL,'decided_at',NULL,'settlement_method',NULL,
                                'evidence_reference',NULL,'bank_clearance_reference',NULL,'evidence',NULL,
                                'created_at',CAST(v.created_at AS CHAR),'updated_at',CAST(a.updated_at AS CHAR)),
                                JSON_OBJECT('status',v.status,'payment_id',v.payment_id,'decided_by',v.decided_by,
                                    'decided_at',CAST(v.decided_at AS CHAR),'settlement_method',v.settlement_method,
                                    'evidence_reference',v.evidence_reference,'bank_clearance_reference',v.bank_clearance_reference,
                                    'evidence',v.evidence,'updated_at',CAST(v.updated_at AS CHAR),
                                    'new_cash_movement',JSON_EXTRACT('false','$'),'bank_collection_id',document_value)
                                INTO prior_payload,decision_payload
                                FROM late_receipt_reviews v JOIN audit_events a ON a.event = 'late_receipt.submitted'
                                    AND a.entity_type = 'late_receipt_review' AND a.entity_id = CAST(v.id AS CHAR)
                                    AND a.actor_user_id = v.collector_id AND a.created_at = v.created_at
                                    AND a.updated_at >= v.created_at AND a.updated_at <= v.decided_at
                                WHERE v.id = review_value FOR UPDATE;
                            IF prior_payload IS NULL OR decision_payload IS NULL THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Late bank submission audit missing';
                            END IF;
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'late_receipt.approved','late_receipt_review',CAST(review_value AS CHAR),
                                prior_payload,decision_payload,'internal',p_recorded,p_recorded,p_recorded);
                        END IF;
                    ELSE
                        SELECT id, opening_on INTO account_value, opening_value FROM treasury_accounts
                            WHERE id = p_destination AND channel = 'cash' FOR UPDATE;
                        IF account_value IS NULL OR opening_value > p_date OR method_value <> 'cash'
                            OR NOT EXISTS (SELECT 1 FROM late_receipt_reviews v JOIN cash_sessions c ON c.id = v.cash_session_id
                                WHERE v.id = review_value AND v.collector_id = payer_value
                                AND c.state = 'approved' AND c.user_id = payer_value AND c.closed_at IS NOT NULL
                                AND DATE(DATE_ADD(c.closed_at, INTERVAL 3 HOUR)) <= p_date
                                AND v.subscriber_id = subscriber_value AND v.invoice_id <=> invoice_value
                                AND BINARY v.sync_uuid = BINARY sync_value AND v.amount * 100 = minor_value
                                AND v.payment_date = p_date AND (BINARY v.reference_number <=> BINARY instrument_value) FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM treasury_late_cash_receipts WHERE late_receipt_review_id = review_value FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury cash decision invalid';
                        END IF;
                        IF p_permit IS NOT NULL THEN
                            IF NOT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.operation'))='late_cash'
                                AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.source_id'))=CAST(review_value AS CHAR)
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.source_uuid'))=BINARY sync_value
                                AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.amount_minor'))=CAST(minor_value AS CHAR)
                                AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.destination_id'))=CAST(p_destination AS CHAR)
                                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.reference'))=BINARY p_reference,0) THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Settlement permit cash source mismatch';
                            END IF;
                            CALL financial_consume_operation_permit(p_permit,'collection_settlement',p_actor,p_period,SHA2(p_payload,256));
                        END IF;
                        INSERT INTO treasury_late_cash_receipts (late_receipt_review_id, treasury_account_id, amount_minor,
                            received_on, reference, evidence, received_by, created_at, updated_at)
                        VALUES (review_value, account_value, minor_value, p_date, p_reference, p_evidence, p_actor, p_recorded, p_recorded);
                        SET document_value = LAST_INSERT_ID();
                        INSERT INTO treasury_postings (treasury_account_id, treasury_late_cash_receipt_id, kind, amount_minor,
                            effective_on, evidence_reference, posted_by, created_at, updated_at)
                        VALUES (account_value, document_value, 'late_cash_receipt', minor_value, p_date, p_reference, p_actor, p_recorded, p_recorded);
                        SET posting_value = LAST_INSERT_ID();
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'treasury.late_cash_received','treasury_late_cash_receipt',CAST(document_value AS CHAR),
                            JSON_OBJECT('late_receipt_review_id',review_value,'treasury_account_id',account_value,
                                'amount_minor',minor_value,'received_on',CAST(p_date AS CHAR),'reference',p_reference,
                                'evidence',p_evidence,'received_by',p_actor,'payment_id',payment_value,'posting_id',posting_value,
                                'original_till_changed',JSON_EXTRACT('false','$')),
                            'internal',p_recorded,p_recorded,p_recorded);
                    END IF;
                    RELEASE SAVEPOINT water_collection_treasury;
                    SELECT document_value AS document_id, posting_value AS posting_id, match_value AS match_id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.strtr($sql, [
            '__PAYMENT_TYPE__' => $paymentType, '__USER_TYPE__' => strtoupper(bin2hex(\App\Models\User::class)),
        ]));
    }

    public function append(string $kind, int $subject, int $destination, int $actor,
        string $reference, string $evidence, string $date, ?array $authorization = null): array
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if ($context['effective_on'] !== $date) throw new \DomainException('collection_treasury_date_mismatch');
        if (config('financial_candidate.signed_collection_settlements') === true && $authorization === null) {
            throw new \DomainException('settlement_independent_permit_required');
        }
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$kind, $context['period_id'], $subject, $destination, $actor,
                $reference, $evidence, $date, now()->format('Y-m-d H:i:s'),
                $authorization['permit'] ?? null, $authorization['payload'] ?? null]);
            $row = $statement->fetch(\PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        if (! is_array($row) || (int) $row['document_id'] <= 0 || (int) $row['posting_id'] <= 0
            || ($kind === 'bank' && (int) $row['match_id'] <= 0)) {
            throw new \DomainException('collection_treasury_result_invalid');
        }
        return [(int) $row['document_id'], (int) $row['posting_id'], (int) $row['match_id']];
    }
}
,'c')
                            AND JSON_VALID(p_payload) AND JSON_LENGTH(p_payload)=4,0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Settlement permit binding invalid';
                        END IF;
                        SET signed_statement=JSON_UNQUOTE(JSON_EXTRACT(p_payload,'$[0]'));
                        IF NOT COALESCE(BINARY LEFT(signed_statement,CHAR_LENGTH(CONCAT('water.collection-settlement.v1',CHAR(10))))
                            =BINARY CONCAT('water.collection-settlement.v1',CHAR(10)),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Settlement permit binding invalid';
                        END IF;
                        SET signed_statement=SUBSTRING(signed_statement,CHAR_LENGTH(CONCAT('water.collection-settlement.v1',CHAR(10)))+1);
                        IF NOT COALESCE(JSON_VALID(signed_statement),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Settlement permit binding invalid';
                        END IF;
                        SET signed_document=JSON_EXTRACT(signed_statement,'$.document');
                        IF NOT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(signed_statement,'$.scope'))='water'
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_statement,'$.currency'))='YER'
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.actor_id'))=CAST(p_actor AS CHAR)
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.period_id'))=CAST(p_period AS CHAR)
                            AND JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.effective_on'))=CAST(p_date AS CHAR)
                            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(signed_document,'$.evidence_hash'))=BINARY SHA2(p_evidence,256),0) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Settlement permit context mismatch';
                        END IF;
                    END IF;
                    IF BINARY p_kind = BINARY 'bank' THEN
                        SET payment_value = p_subject;
                    ELSE
                        SELECT payment_id, id INTO payment_value, review_value FROM late_receipt_reviews
                            WHERE id = p_subject AND status = 'approved' AND settlement_method = 'separate_handover'
                            AND decided_by = p_actor AND payment_method = 'cash' AND decided_at IS NOT NULL
                            AND BINARY evidence_reference = BINARY p_reference AND BINARY evidence = BINARY p_evidence FOR UPDATE;
                    END IF;
                    SELECT subscriber_id, meter_id, invoice_id, user_id, payment_method, receipt_number,
                        reference_number, sync_uuid, amount * 100, DATE(payment_date)
                        INTO subscriber_value, meter_value, invoice_value, payer_value, method_value, receipt_value,
                        instrument_value, sync_value, minor_value, payment_day
                        FROM payments WHERE id = payment_value AND deleted_at IS NULL AND voided_at IS NULL
                        AND void_requested_at IS NULL AND cash_session_id IS NULL
                        AND amount > 0 AND amount * 100 <= 999999999999 FOR UPDATE;
                    IF subscriber_value IS NULL OR payer_value IS NULL OR payer_value = p_actor
                        OR payment_day <> p_date OR sync_value IS NULL
                        OR EXISTS (SELECT 1 FROM closed_cash_corrections WHERE payment_id = payment_value FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM payment_account_transfers WHERE payment_id = payment_value FOR UPDATE)
                        OR EXISTS (SELECT 1 FROM transactions WHERE HEX(reference_type) = '__PAYMENT_TYPE__'
                            AND reference_id = payment_value AND type = 'payment_reversal' FOR UPDATE) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury payment invalid';
                    END IF;
                    SELECT COUNT(*) INTO ledger_count FROM transactions
                        WHERE HEX(reference_type) = '__PAYMENT_TYPE__' AND reference_id = payment_value AND type = 'payment'
                        AND deleted_at IS NULL AND subscriber_id = subscriber_value AND meter_id <=> meter_value
                        AND amount * 100 = minor_value FOR UPDATE;
                    IF ledger_count <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury ledger invalid';
                    END IF;
                    IF BINARY p_kind = BINARY 'bank' THEN
                        IF method_value NOT IN ('bank_transfer', 'check') OR instrument_value IS NULL
                            OR CHAR_LENGTH(TRIM(instrument_value)) < 1 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury payment invalid';
                        END IF;
                        SELECT b.treasury_account_id, a.opening_on INTO account_value, opening_value
                            FROM bank_statement_lines l JOIN bank_statements b ON b.id = l.bank_statement_id
                            JOIN treasury_accounts a ON a.id = b.treasury_account_id AND a.channel = 'bank'
                            WHERE l.id = p_destination AND l.treasury_account_id = a.id AND b.imported_by <> p_actor
                            AND l.amount_minor = minor_value AND l.booked_on = p_date
                            AND p_date >= b.from_date AND p_date <= b.to_date FOR UPDATE;
                        SELECT id INTO claim_value FROM noncash_collection_claims
                            WHERE payment_id = payment_value AND status = 'cleared' AND decided_at IS NOT NULL
                            AND decided_by = p_actor AND submitted_by = payer_value AND subscriber_id = subscriber_value
                            AND invoice_id <=> invoice_value AND BINARY sync_uuid = BINARY sync_value
                            AND BINARY payment_method = BINARY method_value AND amount_minor = minor_value
                            AND BINARY instrument_reference = BINARY instrument_value AND instrument_on <= p_date
                            AND BINARY decision_evidence = BINARY p_evidence FOR UPDATE;
                        SELECT v.id INTO review_value FROM late_receipt_reviews v
                            JOIN cash_sessions c ON c.id = v.cash_session_id AND c.state = 'approved' AND c.user_id = v.collector_id
                            WHERE v.payment_id = payment_value AND v.status = 'approved' AND v.decided_at IS NOT NULL
                            AND v.settlement_method = 'verified_non_cash' AND v.decided_by = p_actor
                            AND v.collector_id = payer_value AND v.subscriber_id = subscriber_value AND v.invoice_id <=> invoice_value
                            AND BINARY v.sync_uuid = BINARY sync_value AND BINARY v.payment_method = BINARY method_value
                            AND v.amount * 100 = minor_value AND BINARY v.reference_number = BINARY instrument_value
                            AND v.payment_date <= p_date AND BINARY v.bank_clearance_reference = BINARY p_reference
                            AND BINARY v.evidence = BINARY p_evidence FOR UPDATE;
                        IF (claim_value IS NULL) = (review_value IS NULL) OR account_value IS NULL
                            OR opening_value > p_date
                            OR EXISTS (SELECT 1 FROM bank_statement_matches WHERE bank_statement_line_id = p_destination FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM treasury_bank_collections WHERE bank_statement_line_id = p_destination
                                OR payment_id = payment_value FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury bank decision invalid';
                        END IF;
                        INSERT INTO treasury_bank_collections (treasury_account_id, bank_statement_line_id,
                            payment_id, subscriber_id, receipt_number, payment_reference, payment_method, amount_minor,
                            cleared_on, reference, evidence, approved_by, created_at, updated_at)
                        VALUES (account_value, p_destination, payment_value, subscriber_value, receipt_value,
                            instrument_value, method_value, minor_value, p_date, p_reference, p_evidence, p_actor, p_recorded, p_recorded);
                        SET document_value = LAST_INSERT_ID();
                        INSERT INTO treasury_postings (treasury_account_id, treasury_bank_collection_id, kind, amount_minor,
                            effective_on, evidence_reference, posted_by, created_at, updated_at)
                        VALUES (account_value, document_value, 'bank_collection', minor_value, p_date, p_reference, p_actor, p_recorded, p_recorded);
                        SET posting_value = LAST_INSERT_ID();
                        INSERT INTO bank_statement_matches (bank_statement_line_id, treasury_posting_id, matched_by, evidence, created_at, updated_at)
                        VALUES (p_destination, posting_value, p_actor, p_evidence, p_recorded, p_recorded);
                        SET match_value = LAST_INSERT_ID();
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'treasury.bank_collection_confirmed','treasury_bank_collection',CAST(document_value AS CHAR),
                            JSON_OBJECT('treasury_account_id',account_value,'bank_statement_line_id',p_destination,
                                'payment_id',payment_value,'subscriber_id',subscriber_value,'receipt_number',receipt_value,
                                'payment_reference',instrument_value,'payment_method',method_value,'amount_minor',minor_value,
                                'cleared_on',CAST(p_date AS CHAR),'reference',p_reference,'evidence',p_evidence,'approved_by',p_actor,
                                'posting_id',posting_value,'match_id',match_value,'subscriber_posting_created',JSON_EXTRACT('false','$')),
                            'internal',p_recorded,p_recorded,p_recorded);
                        IF claim_value IS NOT NULL THEN
                            SELECT JSON_OBJECT('status',c.status,'payment_id',c.payment_id,'decided_by',c.decided_by,
                                    'decision_evidence',c.decision_evidence,'decided_at',CAST(c.decided_at AS CHAR),
                                    'updated_at',CAST(c.updated_at AS CHAR),'bank_collection_id',document_value)
                                INTO decision_payload FROM noncash_collection_claims c WHERE c.id = claim_value FOR UPDATE;
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'noncash_claim.cleared','noncash_collection_claim',CAST(claim_value AS CHAR),
                                decision_payload,'internal',p_recorded,p_recorded,p_recorded);
                        ELSE
                            SELECT JSON_OBJECT('id',v.id,'sync_uuid',v.sync_uuid,'cash_session_id',v.cash_session_id,
                                'collector_id',v.collector_id,'subscriber_id',v.subscriber_id,'invoice_id',v.invoice_id,
                                'submitted_meter_id',v.submitted_meter_id,'amount',CAST(v.amount AS CHAR),
                                'payment_date',CAST(v.payment_date AS CHAR),'payment_method',v.payment_method,
                                'reference_number',v.reference_number,'reason',v.reason,'notes',v.notes,'status','pending',
                                'payment_id',NULL,'decided_by',NULL,'decided_at',NULL,'settlement_method',NULL,
                                'evidence_reference',NULL,'bank_clearance_reference',NULL,'evidence',NULL,
                                'created_at',CAST(v.created_at AS CHAR),'updated_at',CAST(a.updated_at AS CHAR)),
                                JSON_OBJECT('status',v.status,'payment_id',v.payment_id,'decided_by',v.decided_by,
                                    'decided_at',CAST(v.decided_at AS CHAR),'settlement_method',v.settlement_method,
                                    'evidence_reference',v.evidence_reference,'bank_clearance_reference',v.bank_clearance_reference,
                                    'evidence',v.evidence,'updated_at',CAST(v.updated_at AS CHAR),
                                    'new_cash_movement',JSON_EXTRACT('false','$'),'bank_collection_id',document_value)
                                INTO prior_payload,decision_payload
                                FROM late_receipt_reviews v JOIN audit_events a ON a.event = 'late_receipt.submitted'
                                    AND a.entity_type = 'late_receipt_review' AND a.entity_id = CAST(v.id AS CHAR)
                                    AND a.actor_user_id = v.collector_id AND a.created_at = v.created_at
                                    AND a.updated_at >= v.created_at AND a.updated_at <= v.decided_at
                                WHERE v.id = review_value FOR UPDATE;
                            IF prior_payload IS NULL OR decision_payload IS NULL THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Late bank submission audit missing';
                            END IF;
                            INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`before`,`after`,source,occurred_at,created_at,updated_at)
                            VALUES (p_actor,'late_receipt.approved','late_receipt_review',CAST(review_value AS CHAR),
                                prior_payload,decision_payload,'internal',p_recorded,p_recorded,p_recorded);
                        END IF;
                    ELSE
                        SELECT id, opening_on INTO account_value, opening_value FROM treasury_accounts
                            WHERE id = p_destination AND channel = 'cash' FOR UPDATE;
                        IF account_value IS NULL OR opening_value > p_date OR method_value <> 'cash'
                            OR NOT EXISTS (SELECT 1 FROM late_receipt_reviews v JOIN cash_sessions c ON c.id = v.cash_session_id
                                WHERE v.id = review_value AND v.collector_id = payer_value
                                AND c.state = 'approved' AND c.user_id = payer_value AND c.closed_at IS NOT NULL
                                AND DATE(DATE_ADD(c.closed_at, INTERVAL 3 HOUR)) <= p_date
                                AND v.subscriber_id = subscriber_value AND v.invoice_id <=> invoice_value
                                AND BINARY v.sync_uuid = BINARY sync_value AND v.amount * 100 = minor_value
                                AND v.payment_date = p_date AND (BINARY v.reference_number <=> BINARY instrument_value) FOR UPDATE)
                            OR EXISTS (SELECT 1 FROM treasury_late_cash_receipts WHERE late_receipt_review_id = review_value FOR UPDATE) THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collection treasury cash decision invalid';
                        END IF;
                        INSERT INTO treasury_late_cash_receipts (late_receipt_review_id, treasury_account_id, amount_minor,
                            received_on, reference, evidence, received_by, created_at, updated_at)
                        VALUES (review_value, account_value, minor_value, p_date, p_reference, p_evidence, p_actor, p_recorded, p_recorded);
                        SET document_value = LAST_INSERT_ID();
                        INSERT INTO treasury_postings (treasury_account_id, treasury_late_cash_receipt_id, kind, amount_minor,
                            effective_on, evidence_reference, posted_by, created_at, updated_at)
                        VALUES (account_value, document_value, 'late_cash_receipt', minor_value, p_date, p_reference, p_actor, p_recorded, p_recorded);
                        SET posting_value = LAST_INSERT_ID();
                        INSERT INTO audit_events (actor_user_id,event,entity_type,entity_id,`after`,source,occurred_at,created_at,updated_at)
                        VALUES (p_actor,'treasury.late_cash_received','treasury_late_cash_receipt',CAST(document_value AS CHAR),
                            JSON_OBJECT('late_receipt_review_id',review_value,'treasury_account_id',account_value,
                                'amount_minor',minor_value,'received_on',CAST(p_date AS CHAR),'reference',p_reference,
                                'evidence',p_evidence,'received_by',p_actor,'payment_id',payment_value,'posting_id',posting_value,
                                'original_till_changed',JSON_EXTRACT('false','$')),
                            'internal',p_recorded,p_recorded,p_recorded);
                    END IF;
                    RELEASE SAVEPOINT water_collection_treasury;
                    SELECT document_value AS document_id, posting_value AS posting_id, match_value AS match_id;
                END;
            END
            SQL;
        DB::unprepared('CREATE PROCEDURE '.self::NAME.strtr($sql, [
            '__PAYMENT_TYPE__' => $paymentType, '__USER_TYPE__' => strtoupper(bin2hex(\App\Models\User::class)),
        ]));
    }

    public function append(string $kind, int $subject, int $destination, int $actor,
        string $reference, string $evidence, string $date): array
    {
        FinancialWriteGate::requireConfiguredRuntimeContext();
        $context = FinancialWriteGate::currentContext();
        if ($context['effective_on'] !== $date) throw new \DomainException('collection_treasury_date_mismatch');
        $statement = DB::connection()->getPdo()->prepare('CALL '.self::NAME.'(?, ?, ?, ?, ?, ?, ?, ?, ?)');
        try {
            $statement->execute([$kind, $context['period_id'], $subject, $destination, $actor,
                $reference, $evidence, $date, now()->format('Y-m-d H:i:s')]);
            $row = $statement->fetch(\PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        if (! is_array($row) || (int) $row['document_id'] <= 0 || (int) $row['posting_id'] <= 0
            || ($kind === 'bank' && (int) $row['match_id'] <= 0)) {
            throw new \DomainException('collection_treasury_result_invalid');
        }
        return [(int) $row['document_id'], (int) $row['posting_id'], (int) $row['match_id']];
    }
}
