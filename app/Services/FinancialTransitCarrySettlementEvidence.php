<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Prove full settlement of a prior recorded transit carry, not a renewal,
 * partial payment, root opening, or authority to close. Called under scope lock. */
final class FinancialTransitCarrySettlementEvidence
{
    public function inspect(int $periodId, array $currentState, array $previousState): array
    {
        if (DB::transactionLevel() !== 1) throw new DomainException('transit_carry_settlement_requires_gate');
        $base = ['recorded_settlements_matched' => false, 'settled_carry_ids' => [],
            'retired_zero_rows' => [], 'issues' => [], 'closure_authorized' => false];
        try {
            DB::table('financial_scopes')->where('scope_key', 'water')->lockForUpdate()->sole();
            $current = DB::table('financial_periods')->where('scope_key', 'water')->where('id', $periodId)->lockForUpdate()->sole();
            $previous = DB::table('financial_periods')->where('scope_key', 'water')
                ->where('next_on', $current->start_on)->lockForUpdate()->sole();
            $reader = app(FinancialCloseJournalReader::class);
            if ($reader->inspect('water', $periodId)['state'] !== $currentState
                || $reader->inspect('water', (int) $previous->id)['state'] !== $previousState
                || $previousState['state'] !== 'CLOSED') {
                throw new DomainException('transit_carry_settlement_journal_mismatch');
            }
            $old = $previousState['closure']['snapshot'];
            $snapshot = $currentState['state'] === 'CLOSED' ? $currentState['closure']['snapshot']
                : $currentState['attempt']['prepared']['snapshot'];
            if ($snapshot['predecessor_hash'] !== $previousState['closure']['hash']) {
                throw new DomainException('transit_carry_settlement_predecessor_mismatch');
            }
            $source = app(FinancialOutstandingPeriodEvidence::class);
            $before = $source->inspect((int) $previous->id);
            $after = $source->inspect($periodId);
            if (! ($after['adjacent_carry']['recorded_adjacent_rollforward_verified'] ?? false)
                || ! ($before['transit']['recorded_rollforward_verified'] ?? false)
                || ! ($after['transit']['recorded_rollforward_verified'] ?? false)) {
                throw new DomainException('transit_carry_settlement_sources_unverified');
            }
            $terms = app(FinancialCarryTermsEvidence::class)->inspect((int) $previous->id, $before['carry_source_inventory']);
            if (! $terms['recorded_documents_matched']) throw new DomainException('transit_carry_settlement_terms_unverified');
            $priorTerms = collect($terms['candidate_carries'])->keyBy('id');
            $oldSources = collect($before['transit']['rows'])->keyBy('transfer_id');
            $newSources = collect($after['transit']['rows'])->keyBy('transfer_id');
            $priorRows = collect($old['rows'])->keyBy(fn ($r) => $r['sector'].':'.$r['key']);
            $nextRows = collect($snapshot['rows'])->keyBy(fn ($r) => $r['sector'].':'.$r['key']);
            $currentIds = collect($snapshot['carries'])->keyBy('id');
            $retired = [];
            foreach ($after['adjacent_carry']['retired_zero_source_hashes'] ?? [] as $key => $hash) {
                $row = $priorRows->get($key);
                if ($row && $row['closing'] === '0' && $row['source_hash'] === $hash && ! $nextRows->has($key)) {
                    $retired[] = $key;
                }
            }
            $settled = [];
            foreach ($old['carries'] as $carry) {
                if ($currentIds->has($carry['id']) || ! str_starts_with($carry['row'], 'transit:')) continue;
                $id = substr($carry['row'], strlen('transit:'));
                $term = $priorTerms->get($carry['id']);
                $priorSource = $oldSources->get($id);
                $receipt = $newSources->get($id);
                $saved = $priorRows->get($carry['row']);
                $next = $nextRows->get($carry['row']);
                if (! $term || ! $priorSource || ! $receipt || ! $saved || ! $next) continue;
                $amount = $priorSource['closing_minor'];
                if ($amount <= 0 || $term['sector'] !== 'transit' || $term['row_key'] !== $id
                    || (string) $amount !== $carry['amount'] || $term['amount'] !== $amount
                    || $term['owner'] !== $carry['owner'] || $term['due_on'] !== $carry['due_on']
                    || $term['evidence_hash'] !== $carry['evidence_hash']
                    || $saved['closing'] !== (string) $amount
                    || $saved['source_hash'] !== hash('sha256', json_encode($priorSource, JSON_THROW_ON_ERROR))
                    || $receipt['opening_minor'] !== $amount || $receipt['dispatched_minor'] !== 0
                    || $receipt['received_minor'] !== $amount || $receipt['closing_minor'] !== 0
                    || ! is_int($receipt['receipt_posting_id']) || $receipt['receipt_posting_id'] <= 0
                    || ! is_string($receipt['receipt_hash']) || $receipt['dispatch_hash'] !== $priorSource['dispatch_hash']
                    || $next['opening'] !== (string) $amount || $next['movement'] !== (string) -$amount
                    || $next['closing'] !== '0'
                    || $next['source_hash'] !== hash('sha256', json_encode($receipt, JSON_THROW_ON_ERROR))) continue;
                $settled[] = $carry['id'];
            }
            sort($settled, SORT_STRING);
            sort($retired, SORT_STRING);
            return array_replace($base, ['recorded_settlements_matched' => true,
                'settled_carry_ids' => $settled, 'retired_zero_rows' => $retired]);
        } catch (\Throwable $error) {
            return $base + ['failure' => $error instanceof DomainException ? $error->getMessage() : 'transit_carry_settlement_unverified'];
        }
    }
}
