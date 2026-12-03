<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\SignedMinor;
use DomainException;

/** Compare persisted snapshot rows to independently replayed diagnostic rows.
 * Journal structure must already be verified by the locked journal reader.
 * This does not certify the missing sectors or authorize a close.
 */
final class FinancialCloseSnapshotComparison
{
    public function inspect(array $state, array $candidate, ?string $manifestHash): array
    {
        $snapshot = $state['state'] === 'CLOSED' ? ($state['closure']['snapshot'] ?? null)
            : ($state['attempt']['prepared']['snapshot'] ?? null);
        $base = ['snapshot_present' => is_array($snapshot), 'snapshot_rows_matched' => false,
            'manifest_matched' => false, 'matched_rows' => [], 'issues' => [],
            'uncovered_sectors' => ['recoverable'], 'closure_authorized' => false];
        if (! is_array($snapshot)) {
            $base['issues'][] = ['code' => 'snapshot_comparison_snapshot_missing'];
            return $base;
        }
        if ($candidate['matched'] !== true) {
            $base['issues'][] = ['code' => 'snapshot_comparison_candidate_unverified'];
            return $base;
        }
        $base['manifest_matched'] = is_string($manifestHash)
            && preg_match('/\A[0-9a-f]{64}\z/', $manifestHash) === 1
            && ($snapshot['manifest_hash'] ?? null) === $manifestHash;
        if (! $base['manifest_matched']) $base['issues'][] = ['code' => 'snapshot_comparison_manifest_mismatch'];
        $recoverableMatched = ($candidate['recoverable_candidate_rows_matched'] ?? false) === true;
        $index = static function (array $rows, bool $persisted) use (&$base, $recoverableMatched): array {
            $indexed = [];
            foreach ($rows as $row) {
                $sector = $row['sector'];
                $key = $sector.':'.$row['key'];
                if ($sector === 'recoverable' && ! $recoverableMatched) {
                    $base['issues'][] = ['code' => 'snapshot_comparison_recoverable_unverified', 'row' => $key];
                    continue;
                }
                if (! in_array($sector, ['allocation', 'bank', 'cash', 'custody', 'liability', 'recoverable', 'subscriber', 'transit'], true)
                    || isset($indexed[$key])) {
                    $base['issues'][] = ['code' => 'snapshot_comparison_row_identity', 'row' => $key];
                    continue;
                }
                try {
                    $fields = ['opening', 'movement', 'closing'];
                    if ($sector === 'allocation') array_push($fields, 'allocated', 'surplus');
                    $normalized = [];
                    foreach ($fields as $field) {
                        if (! array_key_exists($field, $row)
                            || ($persisted ? ! is_string($row[$field]) : ! is_int($row[$field]))) {
                            throw new DomainException('snapshot_comparison_field_type');
                        }
                        $normalized[$field] = SignedMinor::parse($row[$field]);
                    }
                    if (! is_string($row['source_hash'] ?? null)
                        || ! preg_match('/\A[0-9a-f]{64}\z/', $row['source_hash'])) {
                        throw new DomainException('snapshot_comparison_source_hash');
                    }
                    $normalized['source_hash'] = $row['source_hash'];
                    $indexed[$key] = $normalized;
                } catch (DomainException|\InvalidArgumentException|\OverflowException $error) {
                    $base['issues'][] = ['code' => 'snapshot_comparison_row_invalid', 'row' => $key];
                }
            }
            ksort($indexed, SORT_STRING);
            return $indexed;
        };
        $actual = $index($candidate['rows'], false);
        $saved = $index($snapshot['rows'], true);
        foreach ($actual as $key => $row) {
            if (! isset($saved[$key])) {
                $base['issues'][] = ['code' => 'snapshot_comparison_saved_row_missing', 'row' => $key];
                continue;
            }
            $different = [];
            foreach ($row as $field => $value) {
                if ($saved[$key][$field] !== $value) $different[] = $field;
            }
            if ($different !== []) {
                $base['issues'][] = ['code' => 'snapshot_comparison_row_mismatch', 'row' => $key, 'fields' => $different];
            } else {
                $base['matched_rows'][] = $key;
            }
            unset($saved[$key]);
        }
        foreach (array_keys($saved) as $key) {
            $base['issues'][] = ['code' => 'snapshot_comparison_unmatched_saved_row', 'row' => $key];
        }
        $base['snapshot_rows_matched'] = ! array_filter($base['issues'],
            static fn (array $issue): bool => $issue['code'] !== 'snapshot_comparison_manifest_mismatch');
        return $base;
    }


    /**
     * Compare the conserved carry amounts with independently replayed sources.
     * The journal reader checks canonical structure. Its due date and owner
     * fields, however, do not prove that a real obligation has those terms.
     */
    public function inspectCarries(array $state, array $inventory): array
    {
        $snapshot = $state['state'] === 'CLOSED' ? ($state['closure']['snapshot'] ?? null)
            : ($state['attempt']['prepared']['snapshot'] ?? null);
        $base = ['snapshot_present' => is_array($snapshot), 'recorded_amounts_matched' => false,
            'matched_rows' => [], 'amount_issues' => [], 'term_issues' => [],
            'due_dates_verified' => false, 'owner_authority_verified' => false,
            'carry_evidence_verified' => false, 'closure_authorized' => false,
            'uncovered_sectors' => ['recoverable']];
        if (! is_array($snapshot) || ! is_array($snapshot['carries'] ?? null)
            || ! array_is_list($snapshot['carries'])) {
            $base['amount_issues'][] = ['code' => 'stored_carry_snapshot_missing'];
            return $base;
        }
        if (($inventory['recorded_sources_matched'] ?? false) !== true) {
            $base['amount_issues'][] = ['code' => 'stored_carry_sources_unverified'];
            return $base;
        }
        $expected = [];
        foreach ($inventory['rows'] as $row) {
            $key = $row['row'];
            if (isset($expected[$key]) || ! is_int($row['amount_minor']) || $row['amount_minor'] <= 0) {
                $base['amount_issues'][] = ['code' => 'stored_carry_source_identity_or_amount', 'row' => $key];
                continue;
            }
            $expected[$key] = $row['amount_minor'];
        }
        $actual = $ids = [];
        foreach ($snapshot['carries'] as $carry) {
            $key = $carry['row'];
            $id = $carry['id'];
            if (isset($ids[$id]) || ! is_string($carry['amount'] ?? null)) {
                $base['amount_issues'][] = ['code' => 'stored_carry_identity_or_amount', 'row' => $key];
                continue;
            }
            $ids[$id] = true;
            try {
                $amount = SignedMinor::parseUnsigned($carry['amount']);
                if ($amount <= 0) throw new DomainException('stored_carry_amount');
                $actual[$key] = SignedMinor::add($actual[$key] ?? 0, $amount);
            } catch (DomainException|\InvalidArgumentException|\OverflowException $error) {
                $base['amount_issues'][] = ['code' => 'stored_carry_identity_or_amount', 'row' => $key];
                continue;
            }
            // No production due-date or responsible-owner document exists in
            // this source inventory. A self-consistent saved date or digest
            // (including the source-row hash itself) is not such a document.
            $base['term_issues'][] = ['code' => 'stored_carry_due_date_unverified', 'id' => $id, 'row' => $key];
            $base['term_issues'][] = ['code' => 'stored_carry_owner_authority_unverified', 'id' => $id, 'row' => $key];
        }
        $keys = array_unique(array_merge(array_keys($expected), array_keys($actual)));
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            if (! isset($expected[$key])) {
                $base['amount_issues'][] = ['code' => 'stored_carry_unmatched_source', 'row' => $key];
            } elseif (! isset($actual[$key])) {
                $base['amount_issues'][] = ['code' => 'stored_carry_missing', 'row' => $key];
            } elseif ($expected[$key] !== $actual[$key]) {
                $base['amount_issues'][] = ['code' => 'stored_carry_amount_mismatch', 'row' => $key,
                    'expected_minor' => $expected[$key], 'actual_minor' => $actual[$key]];
            } else {
                $base['matched_rows'][] = $key;
            }
        }
        $base['recorded_amounts_matched'] = $base['amount_issues'] === [];
        return $base;
    }


    /** Compare journal terms with the persisted, independently reviewed
     * document candidates; external authenticity and authority remain separate.
     */
    public function inspectCarryTerms(array $state, array $evidence): array
    {
        $snapshot = $state['state'] === 'CLOSED' ? ($state['closure']['snapshot'] ?? null)
            : ($state['attempt']['prepared']['snapshot'] ?? null);
        $base = ['recorded_terms_matched' => false, 'matched_rows' => [], 'issues' => [],
            'external_documents_verified' => false, 'actor_authority_verified' => false,
            'carry_evidence_verified' => false, 'closure_authorized' => false];
        if (! is_array($snapshot) || ! is_array($snapshot['carries'] ?? null)
            || ! array_is_list($snapshot['carries']) || ($evidence['recorded_documents_matched'] ?? false) !== true) {
            $base['issues'][] = ['code' => 'stored_carry_terms_sources_unverified'];
            return $base;
        }
        $expected = [];
        foreach ($evidence['candidate_carries'] as $carry) {
            $key = $carry['sector'].':'.$carry['row_key'];
            if (isset($expected[$key])) {
                $base['issues'][] = ['code' => 'stored_carry_terms_duplicate', 'row' => $key];
                continue;
            }
            $expected[$key] = ['id' => $carry['id'], 'row' => $key, 'amount' => (string) $carry['amount'],
                'owner' => $carry['owner'], 'due_on' => $carry['due_on'], 'evidence_hash' => $carry['evidence_hash']];
        }
        foreach ($snapshot['carries'] as $saved) {
            $key = $saved['row'];
            if (! isset($expected[$key])) {
                $base['issues'][] = ['code' => 'stored_carry_terms_unmatched', 'row' => $key];
                continue;
            }
            $fields = [];
            foreach ($expected[$key] as $field => $value) {
                if (($saved[$field] ?? null) !== $value) $fields[] = $field;
            }
            if ($fields === []) {
                $base['matched_rows'][] = $key;
            } else {
                $base['issues'][] = ['code' => 'stored_carry_terms_mismatch', 'row' => $key, 'fields' => $fields];
            }
            unset($expected[$key]);
        }
        foreach (array_keys($expected) as $key) {
            $base['issues'][] = ['code' => 'stored_carry_terms_missing', 'row' => $key];
        }
        sort($base['matched_rows'], SORT_STRING);
        $base['recorded_terms_matched'] = $base['issues'] === [];
        return $base;
    }
}
