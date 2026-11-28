<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Prospective accounting rules for an independently established shortage.
 * One recognition of the entire remaining enforceable amount is supported.
 * A count, collection proposal or staff identity alone never creates debt.
 * Caller must independently prove the source, legal entitlement, authority
 * and immutable recording timestamps; this class does not post anything.
 */
final class CustodyRecoverablePolicy
{
    public function reconcile(int $sessionId, int $collectorId, int $shortage, string $countOn,
        string $start, string $next, array $events): array
    {
        if (min($sessionId, $collectorId, $shortage) <= 0 || ! $this->date($countOn)
            || ! $this->date($start) || ! $this->date($next) || $start >= $next
            || $countOn >= $next || ! array_is_list($events)) {
            throw new DomainException('recoverable_source_invalid');
        }
        $remaining = $shortage;
        $receivable = 0;
        $opening = 0;
        $recognized = $recovered = $writtenOff = 0;
        $prior = $countOn;
        $recognition = null;
        $seen = [];
        foreach ($events as $event) {
            if (! is_array($event) || ! is_string($event['source'] ?? null)
                || ! preg_match('/\A[A-Za-z0-9:_-]{1,120}\z/', $event['source'])
                || isset($seen[$event['source']]) || ! is_int($event['minor'] ?? null)
                || $event['minor'] <= 0 || $event['minor'] > $remaining
                || ($event['session_id'] ?? null) !== $sessionId || ($event['collector_id'] ?? null) !== $collectorId
                || ! is_string($event['effective_on'] ?? null) || ! $this->date($event['effective_on'])
                || $event['effective_on'] < $prior || $event['effective_on'] >= $next
                || ! is_int($event['proposed_by'] ?? null) || $event['proposed_by'] <= 0
                || ! is_int($event['approved_by'] ?? null) || $event['approved_by'] <= 0
                || $event['approved_by'] === $event['proposed_by'] || $event['approved_by'] === $collectorId
                || ! $this->digest($event['evidence_hash'] ?? null)) {
                throw new DomainException('recoverable_event_invalid');
            }
            $prior = $event['effective_on'];
            $seen[$event['source']] = true;
            $during = $prior >= $start;
            $amount = $event['minor'];
            switch ($event['kind'] ?? null) {
                case 'recognize_receivable':
                    if ($recognition !== null || $amount !== $remaining || ($event['treasury_minor'] ?? null) !== 0
                        || $event['proposed_by'] === $collectorId
                        || ! is_string($event['due_on'] ?? null) || ! $this->date($event['due_on'])
                        || ! $this->digest($event['entitlement_hash'] ?? null)) {
                        throw new DomainException('recoverable_recognition_invalid');
                    }
                    $recognition = $event;
                    $receivable = $amount;
                    if ($during) $recognized = SignedMinor::add($recognized, $amount);
                    break;
                case 'cash_recovery':
                case 'confirmed_loss':
                    $cash = $event['kind'] === 'cash_recovery';
                    if (($event['treasury_minor'] ?? null) !== ($cash ? $amount : 0)) {
                        throw new DomainException('recoverable_cash_effect_mismatch');
                    }
                    // Existing settlements before recognition reduce only
                    // exposure. After recognition they extinguish the debt
                    // and the exposure together, not two separate assets.
                    $remaining = SignedMinor::subtract($remaining, $amount);
                    if ($recognition !== null) {
                        $receivable = SignedMinor::subtract($receivable, $amount);
                        if ($during) {
                            if ($cash) $recovered = SignedMinor::add($recovered, $amount);
                            else $writtenOff = SignedMinor::add($writtenOff, $amount);
                        }
                    }
                    break;
                default:
                    throw new DomainException('recoverable_event_unsupported');
            }
            if (! $during) $opening = $receivable;
        }
        $movement = SignedMinor::subtract(SignedMinor::subtract($recognized, $recovered), $writtenOff);
        if (min($receivable, $remaining) < 0 || $receivable > $remaining
            || SignedMinor::add($opening, $movement) !== $receivable) {
            throw new DomainException('recoverable_conservation');
        }
        return ['session_id' => $sessionId, 'collector_id' => $collectorId,
            'opening_minor' => $opening, 'recognized_minor' => $recognized,
            'recovered_receivable_minor' => $recovered, 'written_off_receivable_minor' => $writtenOff,
            'movement_minor' => $movement, 'closing_minor' => $receivable,
            'unrecognized_shortage_minor' => SignedMinor::subtract($remaining, $receivable),
            'unresolved_shortage_minor' => $remaining, 'recognition' => $recognition,
            'overdue_at_cutoff' => $receivable > 0 && $recognition['due_on'] < $next,
            'source_hash' => hash('sha256', json_encode(['format' => 1, 'session_id' => $sessionId,
                'collector_id' => $collectorId, 'shortage_minor' => $shortage, 'count_on' => $countOn,
                'start' => $start, 'next' => $next, 'events' => $events], JSON_THROW_ON_ERROR)),
            'persisted_recognition_verified' => false, 'entitlement_verified' => false, 'closure_authorized' => false];
    }

    private function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    private function date(string $value): bool
    {
        if (! preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $value)) return false;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Aden'));
        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
