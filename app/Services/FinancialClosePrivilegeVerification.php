<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use DateTimeImmutable;
use DomainException;

/**
 * Server-side, deployment-verifier supplied evidence for one command.
 * Never construct from HTTP payloads or worker-supplied trust roots.
 * This is an additional prerequisite, not a business proof source.
 */
final class FinancialClosePrivilegeVerification
{
    public function __construct(
        private readonly FinancialClosePrivilegeIntent $intent,
        private readonly FinancialPrivilegeChallengeJournal $journal,
        private readonly string $deployment,
        private readonly string $revision,
        private readonly string $challenge,
        private readonly array $envelopes,
        private readonly array $identities,
        private readonly array $publicKeys,
    ) {}

    public function requireLocked(int $periodId, string $action, int $actorId, array $command,
        DateTimeImmutable $now, array $identity): void
    {
        $actor = auth('sanctum')->user();
        if (! $actor instanceof User || (int) $actor->id !== $actorId) {
            throw new DomainException('close_privilege_verification_actor_mismatch');
        }
        $result = $this->intent->consumeLocked($actor, $periodId, $action, $command, $now,
            $this->deployment, $this->revision, $this->challenge, $this->envelopes,
            $this->identities, $this->publicKeys, $this->journal, $identity);
        if (($result['bundle_verified'] ?? false) !== true || ($result['challenge_consumed'] ?? false) !== true) {
            throw new DomainException('close_privilege_verification_rejected:'.implode(',', $result['issues'] ?? []));
        }
    }
}
