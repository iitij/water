<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use PDO;

/** Dedicated verifier-side durable challenge journal. Not the application's
 * database or a worker's credential store. Provision and protect externally.
 * The journal must never be reset while an issued challenge can still be used.
 */
final class FinancialPrivilegeChallengeJournal
{
    public function __construct(private readonly PDO $store)
    {
        if ($store->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            || $store->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || $store->inTransaction()) {
            throw new DomainException('privilege_challenge_store_invalid');
        }
        $main = $store->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
        if (! array_filter($main, static fn (array $row): bool =>
            $row['name'] === 'main' && is_string($row['file']) && $row['file'] !== '')) {
            throw new DomainException('privilege_challenge_store_not_durable');
        }
        $store->exec('PRAGMA busy_timeout = 5000');
        $store->exec('PRAGMA synchronous = FULL');
        $this->requireDurableJournal();
        $store->exec('CREATE TABLE IF NOT EXISTS privilege_challenges (
            challenge TEXT PRIMARY KEY NOT NULL, context_hash TEXT NOT NULL,
            issued_at INTEGER NOT NULL, consumed_at INTEGER NULL
        )');
    }

    /** Only the separate verifier issues challenges, using its trusted clock. */
    public function issue(array $context, int $now): string
    {
        $this->outsideTransaction();
        $hash = $this->contextHash($context);
        if ($now <= 0) throw new DomainException('privilege_challenge_time_invalid');
        $challenge = bin2hex(random_bytes(32));
        $statement = $this->store->prepare('INSERT INTO privilege_challenges
            (challenge, context_hash, issued_at) VALUES (?, ?, ?)');
        $statement->execute([$challenge, $hash, $now]);
        return $challenge;
    }

    /** Verify first, then atomically consume exactly once. A valid bundle alone
     * is not proof of current privileges or authority for a financial close. */
    public function consume(array $envelopes, array $context, array $identities, array $keys, int $now): array
    {
        $this->outsideTransaction();
        $challenge = $context['challenge'] ?? null;
        if (! is_string($challenge) || ! preg_match('/\A[0-9a-f]{64}\z/', $challenge)) {
            return $this->rejected('privilege_challenge_invalid');
        }
        unset($context['challenge']);
        $hash = $this->contextHash($context);
        $statement = $this->store->prepare('SELECT context_hash, issued_at, consumed_at
            FROM privilege_challenges WHERE challenge = ?');
        $statement->execute([$challenge]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if (! $row || ! hash_equals($row['context_hash'], $hash)) {
            return $this->rejected('privilege_challenge_unknown_or_context_mismatch');
        }
        if ($row['consumed_at'] !== null) return $this->rejected('privilege_challenge_already_consumed');
        $issued = (int) $row['issued_at'];
        if ($now < $issued || $now - $issued > 300) return $this->rejected('privilege_challenge_expired');
        $result = app(FinancialPrivilegeEvidenceBundle::class)->verify(
            $envelopes, $context + ['challenge' => $challenge], $identities, $keys, $now);
        if (! $result['bundle_verified']) return $result + ['challenge_consumed' => false];
        foreach ($envelopes as $envelope) {
            if ($envelope['observation']['observed_at'] < $issued) {
                return $this->rejected('privilege_evidence_predates_challenge');
            }
        }
        $update = $this->store->prepare('UPDATE privilege_challenges SET consumed_at = ?
            WHERE challenge = ? AND context_hash = ? AND issued_at = ? AND consumed_at IS NULL');
        $update->execute([$now, $challenge, $hash, $issued]);
        if ($update->rowCount() !== 1) return $this->rejected('privilege_challenge_already_consumed');
        return $result + ['challenge_consumed' => true];
    }

    private function contextHash(array $context): string
    {
        ksort($context, SORT_STRING);
        $expected = ['database', 'deployment', 'revision', 'server_uuid'];
        if (array_key_exists('close_intent_hash', $context)) {
            if (! is_string($context['close_intent_hash']) || ! preg_match('/\A[0-9a-f]{64}\z/', $context['close_intent_hash'])) {
                throw new DomainException('privilege_challenge_context_invalid');
            }
            array_unshift($expected, 'close_intent_hash');
        }
        if (array_keys($context) !== $expected) {
            throw new DomainException('privilege_challenge_context_invalid');
        }
        foreach ($context as $value) {
            if (! is_string($value) || $value === '') throw new DomainException('privilege_challenge_context_invalid');
        }
        return hash('sha256', "water.financial.challenge.v1\n".json_encode($context, JSON_THROW_ON_ERROR));
    }

    private function outsideTransaction(): void
    {
        if ($this->store->inTransaction()) throw new DomainException('privilege_challenge_outer_transaction_forbidden');
        $this->requireDurableJournal();
    }

    /** A file-backed database is insufficient if rollback journaling or
     * synchronous writes have been disabled. Recheck at each operation. */
    private function requireDurableJournal(): void
    {
        $mode = $this->store->query('PRAGMA main.journal_mode')->fetchColumn();
        $sync = $this->store->query('PRAGMA main.synchronous')->fetchColumn();
        if (! in_array($mode, ['delete', 'truncate', 'persist', 'wal'], true)
            || ! in_array((string) $sync, ['2', '3'], true)) {
            throw new DomainException('privilege_challenge_store_not_durable');
        }
    }

    private function rejected(string $issue): array
    {
        return ['bundle_verified' => false, 'challenge_consumed' => false, 'issues' => [$issue],
            'exclusive_entrypoints_verified' => false, 'closure_authorized' => false];
    }
}
