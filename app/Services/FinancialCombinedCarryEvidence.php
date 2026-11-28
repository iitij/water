<?php

declare(strict_types=1);

namespace App\Services;

/** Diagnostic candidate carries for all four carry sectors.
 * The recoverable debtor is not proof of legal responsibility or entitlement.
 * An overdue due date must be preserved, never replaced to force a close.
 */
final class FinancialCombinedCarryEvidence
{
    public function inspect(array $inventory, array $terms, array $recoverable): array
    {
        $amounts = $inventory['rows'];
        $carries = $terms['candidate_carries'];
        $amountIssues = $termIssues = [];
        if (($recoverable['recorded_documents_matched'] ?? false) !== true) {
            $amountIssues[] = ['code' => 'recoverable_carry_sources_unverified'];
        } else {
            $seen = [];
            foreach ($recoverable['rows'] as $row) {
                $key = 'recoverable:'.$row['session_id'];
                if (isset($seen[$key]) || ($row['recorded_recognition_document_matched'] ?? false) !== true
                    || ! is_int($row['closing_minor']) || $row['closing_minor'] < 0) {
                    $amountIssues[] = ['code' => 'recoverable_carry_source_invalid', 'row' => $key];
                    continue;
                }
                $seen[$key] = true;
                if ($row['closing_minor'] === 0) continue;
                $recognition = $row['recognition'];
                $hash = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
                $amounts[] = ['row' => $key, 'amount_minor' => $row['closing_minor'],
                    'source_identity' => ['debtor_user_id' => $row['collector_id'], 'proposal_id' => $row['proposal_id'],
                        'approval_id' => $row['approval_id']], 'source_hash' => $hash,
                    'due_on' => $recognition['due_on'], 'due_date_evidence_hash' => $recognition['evidence_hash']];
                if ($row['overdue_at_cutoff']) {
                    $termIssues[] = ['code' => 'recoverable_carry_overdue_requires_disposition', 'row' => $key,
                        'due_on' => $recognition['due_on']];
                    continue;
                }
                $carries[] = ['id' => 'recoverable-'.$row['proposal_id'], 'sector' => 'recoverable',
                    'row_key' => (string) $row['session_id'], 'amount' => $row['closing_minor'],
                    'owner' => $row['collector_id'], 'due_on' => $recognition['due_on'], 'evidence_hash' => $hash];
            }
        }
        usort($amounts, static fn (array $a, array $b): int => strcmp($a['row'], $b['row']));
        usort($carries, static fn (array $a, array $b): int => strcmp($a['sector'].':'.$a['row_key'], $b['sector'].':'.$b['row_key']));
        $amountMatched = ($inventory['recorded_sources_matched'] ?? false) === true && $amountIssues === [];
        $termsMatched = $amountMatched && ($terms['recorded_documents_matched'] ?? false) === true && $termIssues === [];
        return ['amount_inventory' => ['recorded_sources_matched' => $amountMatched, 'rows' => $amounts, 'issues' => $amountIssues],
            'term_inventory' => ['recorded_documents_matched' => $termsMatched, 'candidate_carries' => $carries,
                'issues' => $termIssues], 'recoverable_entitlement_verified' => false,
            'external_documents_verified' => false, 'carry_evidence_verified' => false, 'closure_authorized' => false];
    }
}
