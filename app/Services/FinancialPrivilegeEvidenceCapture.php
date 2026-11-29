<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Staging/CI observation of one actual account. No raw grants or credentials exported. */
final class FinancialPrivilegeEvidenceCapture
{
    public function capture(string $deployment, string $revision, string $challenge, string $secretKey, ?string $closeIntentHash = null): array
    {
        if (! app()->environment(['testing', 'staging']) || DB::getDriverName() !== 'mysql'
            || DB::transactionLevel() !== 0) {
            throw new DomainException('privilege_evidence_capture_environment_invalid');
        }
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $read = static fn (): array => [
            'identity' => (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn(),
            'database' => (string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
            'server_uuid' => (string) $pdo->query('SELECT @@GLOBAL.server_uuid')->fetchColumn(),
        ];
        $before = $read();
        $report = app(FinancialWriterCoverageDiagnostic::class)->inspectConnectionPrivileges();
        $role = $report['observed_role'];
        if (! in_array($role, FinancialPrivilegeEvidenceBundle::ROLES, true)
            || DB::connection() !== $connection || $connection->getPdo() !== $pdo || $read() !== $before) {
            throw new DomainException('privilege_evidence_capture_identity_unverified');
        }
        $policy = $report[$role];
        $accepted = ($policy['accepted'] ?? false) === true;
        if ($role === 'runtime') {
            $accepted = $accepted && ($policy['close_control_write_isolated'] ?? false) === true
                && ($policy['review_document_write_isolated'] ?? false) === true
                && ($policy['authority_write_isolated'] ?? false) === true
                && ($policy['append_only_write_isolated'] ?? false) === true
                && ($policy['posting_manifest_accepted'] ?? false) === true;
        }
        // The runtime must observe the same UTC/metadata prerequisites as
        // both privileged workers; a partial grant match is not enough.
        $identities = array_map(static fn (string $role) => config('database.financial_'.
            ($role === 'runtime' ? 'runtime_identity' : $role.'_worker_identity')),
            FinancialPrivilegeEvidenceBundle::ROLES);
        $valid = array_filter($identities, static fn ($identity): bool =>
            is_string($identity) && preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $identity) === 1);
        $accepted = $accepted && count($valid) === 3
            && count(array_unique(array_map(static fn ($identity) => explode('@', $identity, 2)[0], $valid))) === 3
            && $pdo->query('SELECT @@SESSION.time_zone')->fetchColumn() === '+00:00'
            && app(FinancialConnectionIntegrity::class)->active()
            && config('database.financial_trigger_metadata_routine') === true;
        if ($accepted) {
            try {
                // A metadata routine may exist even when an individual
                // protection has been removed or its definition changed.
                // Sign acceptance only after observing the full live inventory.
                $guards = app(FinancialGuardInventory::class)->inspect();
                $accepted = $guards !== [] && ! in_array(false, $guards, true);
            } catch (\Throwable) {
                $accepted = false;
            }
        }
        if (DB::connection() !== $connection || $connection->getPdo() !== $pdo
            || $read() !== $before || DB::transactionLevel() !== 0) {
            throw new DomainException('privilege_evidence_capture_identity_unverified');
        }
        $observation = $before + ['role' => $role, 'deployment' => $deployment,
            'revision' => $revision, 'challenge' => $challenge, 'observed_at' => time(), 'accepted' => $accepted];
        if ($closeIntentHash !== null) $observation['close_intent_hash'] = $closeIntentHash;
        return app(FinancialPrivilegeEvidenceBundle::class)->sign($observation, $secretKey);
    }
}
