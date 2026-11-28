<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Canonical terms for one recorded outstanding source. Pure document policy:
 * it does not authenticate actors, read immutable records, establish legal
 * entitlement or authorize financial close.
 */
final class FinancialCarryTermsPolicy
{
    public function proposal(array $row, int $responsibleUserId, string $dueOn, string $documentReference,
        string $documentHash, int $proposedBy, string $proposedOn): array
    {
        $key = $row['row'] ?? null;
        $amount = $row['amount_minor'] ?? null;
        $identity = $row['source_identity'] ?? null;
        $sourceHash = $row['source_hash'] ?? null;
        if (! is_string($key) || ! preg_match('/\A(?:custody|liability|transit):[A-Za-z0-9_-]{1,100}\z/', $key)
            || ! is_int($amount) || $amount <= 0 || ! is_array($identity)
            || ! $this->digest($sourceHash) || $responsibleUserId <= 0 || $proposedBy <= 0) {
            throw new DomainException('carry_terms_source_invalid');
        }
        [$sector, $id] = explode(':', $key, 2);
        $fields = match ($sector) {
            'custody' => ['collector_user_id'],
            'transit' => ['sender_user_id', 'from_account_id', 'to_account_id'],
            'liability' => str_starts_with($id, 'lot-') ? ['treasury_account_id']
                : ['liability_id', 'treasury_account_id', 'subscriber_id'],
        };
        if (count($fields) !== count($identity)) throw new DomainException('carry_terms_identity_invalid');
        $canonical = [];
        foreach ($fields as $field) {
            if (! is_int($identity[$field] ?? null) || $identity[$field] <= 0) {
                throw new DomainException('carry_terms_identity_invalid');
            }
            $canonical[$field] = $identity[$field];
        }
        $documentReference = trim($documentReference);
        if (! $this->date($dueOn) || ! $this->date($proposedOn)
            || mb_strlen($documentReference) < 1 || mb_strlen($documentReference) > 255
            || ! $this->digest($documentHash)) {
            throw new DomainException('carry_terms_document_invalid');
        }
        return ['format' => 1, 'row' => $key, 'amount_minor' => $amount,
            'source_identity' => $canonical, 'source_hash' => $sourceHash,
            'responsible_user_id' => $responsibleUserId, 'due_on' => $dueOn,
            'document_reference' => $documentReference, 'document_hash' => $documentHash,
            'proposed_by' => $proposedBy, 'proposed_on' => $proposedOn];
    }

    public function proposalHash(array $proposal): string
    {
        return hash('sha256', json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function inspect(array $row, array $proposal, array $approval, string $next): array
    {
        $base = ['document_terms_matched' => false, 'overdue_at_cutoff' => false,
            'persisted_document_verified' => false, 'actor_authority_verified' => false,
            'carry_evidence_verified' => false, 'closure_authorized' => false];
        if (! $this->date($next)) throw new DomainException('carry_terms_cutoff_invalid');
        try {
            foreach (['responsible_user_id', 'proposed_by'] as $field) {
                if (! is_int($proposal[$field] ?? null)) throw new DomainException('carry_terms_document_invalid');
            }
            foreach (['due_on', 'document_reference', 'document_hash', 'proposed_on'] as $field) {
                if (! is_string($proposal[$field] ?? null)) throw new DomainException('carry_terms_document_invalid');
            }
            $expected = $this->proposal($row, $proposal['responsible_user_id'], $proposal['due_on'],
                $proposal['document_reference'], $proposal['document_hash'], $proposal['proposed_by'], $proposal['proposed_on']);
            if ($proposal !== $expected) throw new DomainException('carry_terms_source_changed');
            $approvedBy = $approval['approved_by'] ?? null;
            $approvedOn = $approval['approved_on'] ?? null;
            if (! is_int($approvedBy) || $approvedBy <= 0 || $approvedBy === $proposal['proposed_by']
                || $approvedBy === $proposal['responsible_user_id']) {
                throw new DomainException('carry_terms_review_independence');
            }
            if (! is_string($approvedOn) || ! $this->date($approvedOn)
                || $approvedOn < $proposal['proposed_on'] || $approvedOn >= $next) {
                throw new DomainException('carry_terms_approval_cutoff');
            }
            if ($approval !== ['proposal_hash' => $this->proposalHash($proposal),
                'approved_by' => $approvedBy, 'approved_on' => $approvedOn]) {
                throw new DomainException('carry_terms_approval_changed');
            }
        } catch (DomainException $error) {
            return $base + ['issues' => [['code' => $error->getMessage()]]];
        }
        $base['document_terms_matched'] = true;
        // Preserve the actual date. Never roll an overdue document forward
        // to satisfy the existing close policy's minimum due-date condition.
        $base['overdue_at_cutoff'] = $proposal['due_on'] < $next;
        return $base + ['issues' => $base['overdue_at_cutoff']
            ? [['code' => 'carry_terms_overdue_requires_disposition']] : [],
            'terms_hash' => hash('sha256', json_encode([$proposal, $approval], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))];
    }

    private function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1;
    }

    private function date(string $value): bool
    {
        if (! preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $value)) return false;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Aden'));
        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }
}
