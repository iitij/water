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
        $index = static function (array $rows, bool $persisted) use (&$base): array {
            $indexed = [];
            foreach ($rows as $row) {
                $sector = $row['sector'];
                $key = $sector.':'.$row['key'];
                if ($sector === 'recoverable') {
                    $base['issues'][] = ['code' => 'snapshot_comparison_recoverable_unverified', 'row' => $key];
                    continue;
                }
                if (! in_array($sector, ['allocation', 'bank', 'cash', 'custody', 'liability', 'subscriber', 'transit'], true)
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
}
