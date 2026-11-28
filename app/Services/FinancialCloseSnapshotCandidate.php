<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\SignedMinor;
use DomainException;

/**
 * Assemble a snapshot-shaped candidate from reconciled recorded sources.
 * This is a diagnostic projection, not a trusted proof or an authorization.
 * Independent openings, external carry authority and writer exclusivity
 * must still be established before using a candidate for an actual close.
 */
final class FinancialCloseSnapshotCandidate
{
    private const SECTORS = ['allocation', 'bank', 'cash', 'custody', 'liability', 'recoverable', 'subscriber', 'transit'];
    private const CARRY = ['custody', 'liability', 'recoverable', 'transit'];

    public function inspect(array $report): array
    {
        $base = ['recorded_snapshot_matched' => false, 'snapshot' => null,
            'candidate_hash' => null, 'independent_opening_verified' => false,
            'carry_evidence_verified' => false, 'closure_authorized' => false];
        try {
            $candidate = $report['candidate_snapshot_rows'] ?? [];
            $manifest = $report['cutoff_evidence_manifest'] ?? [];
            $combined = $report['combined_carry_evidence'] ?? [];
            $amounts = $combined['amount_inventory'] ?? [];
            $terms = $combined['term_inventory'] ?? [];
            $this->need(($report['period_ended'] ?? false) === true
                && ($candidate['matched'] ?? false) === true
                && ($candidate['recoverable_candidate_rows_matched'] ?? false) === true
                && ($manifest['all_listed_sectors_matched'] ?? false) === true
                && ($manifest['registry']['recorded_movements_matched'] ?? false) === true
                && ($manifest['settlement_evidence_matched'] ?? false) === true
                && ($amounts['recorded_sources_matched'] ?? false) === true
                && ($terms['recorded_documents_matched'] ?? false) === true,
                'snapshot_candidate_sources_unmatched');
            $manifestHash = $manifest['manifest_hash'] ?? null;
            unset($manifest['manifest_hash']);
            $this->need(is_string($manifestHash) && hash_equals($manifestHash,
                hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR))), 'snapshot_candidate_manifest_mismatch');
            $rows = $candidate['rows'] ?? null;
            $carries = $terms['candidate_carries'] ?? null;
            $this->need(is_array($rows) && array_is_list($rows) && is_array($carries) && array_is_list($carries)
                && ($candidate['rows_hash'] ?? null) === hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)),
                'snapshot_candidate_rows_hash_mismatch');
            $indexed = [];
            $carryBalances = [];
            foreach ($rows as $row) {
                $sector = $row['sector'];
                $key = $sector.':'.$row['key'];
                $this->need(in_array($sector, self::SECTORS, true) && ! isset($indexed[$key])
                    && preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $row['key']) === 1
                    && preg_match('/\A[0-9a-f]{64}\z/', $row['source_hash']) === 1, 'snapshot_candidate_row_identity');
                foreach (['opening', 'movement', 'closing'] as $field) {
                    $this->need(is_int($row[$field] ?? null), 'snapshot_candidate_row_amount');
                }
                $this->need(SignedMinor::add($row['opening'], $row['movement']) === $row['closing']
                    && (in_array($sector, ['subscriber', 'bank'], true) || min($row['opening'], $row['closing']) >= 0),
                    'snapshot_candidate_row_conservation');
                if ($sector === 'allocation') {
                    $this->need(is_int($row['allocated'] ?? null) && is_int($row['surplus'] ?? null)
                        && min($row['allocated'], $row['surplus']) >= 0
                        && SignedMinor::add($row['allocated'], $row['surplus']) === $row['closing'],
                        'snapshot_candidate_allocation_conservation');
                }
                $indexed[$key] = $row;
                if (in_array($sector, self::CARRY, true) && $row['closing'] > 0) {
                    $carryBalances[$key] = $row['closing'];
                }
            }
            $amountIndex = [];
            foreach ($amounts['rows'] as $row) {
                $key = $row['row'];
                $this->need(! isset($amountIndex[$key]) && is_int($row['amount_minor']) && $row['amount_minor'] > 0,
                    'snapshot_candidate_carry_source_identity');
                $amountIndex[$key] = $row['amount_minor'];
            }
            $carryIndex = $ids = [];
            foreach ($carries as $carry) {
                $key = $carry['sector'].':'.$carry['row_key'];
                $this->need(! isset($carryIndex[$key])
                    && ! isset($ids[$carry['id']]) && is_int($carry['amount']) && $carry['amount'] > 0
                    && is_int($carry['owner']) && $carry['owner'] > 0
                    && preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $carry['id']) === 1
                    && preg_match('/\A[0-9a-f]{64}\z/', $carry['evidence_hash']) === 1,
                    'snapshot_candidate_carry_terms_invalid');
                $due = \DateTimeImmutable::createFromFormat('!Y-m-d', $carry['due_on'], new \DateTimeZone('Asia/Aden'));
                $this->need($due !== false && $due->format('Y-m-d') === $carry['due_on']
                    && $carry['due_on'] >= $manifest['next_on'], 'snapshot_candidate_carry_overdue');
                $carryIndex[$key] = $carry['amount'];
                $ids[$carry['id']] = true;
            }
            ksort($carryBalances, SORT_STRING);
            ksort($amountIndex, SORT_STRING);
            ksort($carryIndex, SORT_STRING);
            $this->need($carryBalances === $amountIndex && $amountIndex === $carryIndex,
                'snapshot_candidate_carry_conservation');
            ksort($indexed, SORT_STRING);
            usort($carries, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
            $snapshot = ['manifest_hash' => $manifestHash, 'coverage' => array_fill_keys(self::SECTORS, true),
                'rows' => array_values($indexed), 'carries' => $carries];
            return array_replace($base, ['recorded_snapshot_matched' => true, 'snapshot' => $snapshot,
                'candidate_hash' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)), 'issues' => []]);
        } catch (DomainException $error) {
            return $base + ['issues' => [$error->getMessage()]];
        } catch (\Throwable) {
            return $base + ['issues' => ['snapshot_candidate_invalid']];
        }
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) throw new DomainException($reason);
    }
}
