<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\FinancialCloseCoordinator;
use App\Services\FinancialCloseEvidenceDiagnostic;
use App\Services\FinancialCloseExecutionBoundary;
use App\Services\FinancialClosePrivilegeIntent;
use App\Services\FinancialClosePrivilegeVerification;
use App\Services\FinancialCloseReadinessProofSource;
use App\Services\FinancialPrivilegeChallengeJournal;
use App\Support\FinancialClosePolicy;
use DateTimeImmutable;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;

/** Isolated CLI entrypoint for period readiness inspection, challenge intent
 * preparation, and certified close transitions on the dedicated close PDO. */
final class FinancialClosePeriod extends Command
{
    protected $signature = 'financial:close
        {action : readiness|intent|freeze|prepare|approve|abort}
        {month : Accounting month in YYYY-MM format}
        {--actor= : Active super_admin user ID executing or inspecting the close}
        {--uuid= : Command UUID}
        {--attempt-uuid= : Active freeze attempt UUID for prepare, approve or abort}
        {--snapshot-hash= : Prepared canonical snapshot SHA-256 for approve}
        {--reason= : Audit reason for freeze or abort}
        {--period-version= : Expected period version counter}
        {--deployment= : Deployment identifier for privilege challenge intent}
        {--revision= : Git commit SHA-1 revision for privilege challenge intent}
        {--transition= : Expected close transition (freeze|prepare|approve) when generating intent}
        {--challenge= : One-use challenge hex issued by the verifier journal}
        {--challenge-db= : SQLite privilege challenge journal file path}
        {--bundle= : JSON file containing signed envelopes only; trust roots come from deployment config}';

    protected $description = 'Inspect close readiness or execute a certified period close transition on the isolated close worker';

    public function handle(
        FinancialClosePolicy $policy,
        FinancialCloseEvidenceDiagnostic $diagnostic,
        FinancialCloseReadinessProofSource $proof,
        FinancialClosePrivilegeIntent $intent,
    ): int {
        if (! app()->runningInConsole() || ! app()->environment(['testing', 'staging'])
            || DB::getDriverName() !== 'mysql') {
            $this->error('close_cli_environment_forbidden');
            return self::FAILURE;
        }
        $action = (string) $this->argument('action');
        $month = (string) $this->argument('month');
        if (! in_array($action, ['readiness', 'intent', 'freeze', 'prepare', 'approve', 'abort'], true)
            || preg_match('/\A[1-9][0-9]{3}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            $this->error('close_cli_arguments_invalid');
            return self::FAILURE;
        }
        $actorId = (int) ($this->option('actor') ?? 0);
        if ($actorId <= 0) {
            $this->error('close_actor_required');
            return self::FAILURE;
        }

        try {
            $boundary = app(FinancialCloseExecutionBoundary::class);
            $boundary->enter();
            $actor = User::query()->find($actorId);
            if (! $actor || $actor->isDisabled() || ! $actor->hasRole('super_admin')) {
                $this->error('close_unauthorized');
                return self::FAILURE;
            }
            $period = DB::table('financial_periods')->where('scope_key', 'water')
                ->where('month', $month)->first();
            if (! $period) {
                $this->error('close_period_missing_or_invalid');
                return self::FAILURE;
            }
            $now = now()->toDateTimeImmutable();
            auth('sanctum')->setUser($actor);

            if ($action === 'readiness') {
                $report = $diagnostic->inspect($actor, (int) $period->id, $now);
                $this->line(json_encode([
                    'scope' => 'water',
                    'month' => $month,
                    'period_id' => (int) $period->id,
                    'state' => $report['state'],
                    'period_ended' => $report['period_ended'],
                    'blockers' => $report['blockers'],
                    'readiness_inventory' => $report['readiness_inventory'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            }

            if ($action === 'intent') {
                $transition = (string) ($this->option('transition') ?? '');
                if (! in_array($transition, ['freeze', 'prepare', 'approve'], true)) {
                    $this->error('close_cli_transition_required');
                    return self::FAILURE;
                }
                $command = $this->commandPayload($transition);
                $deployment = (string) ($this->option('deployment') ?? '');
                $revision = (string) ($this->option('revision') ?? '');
                $context = $intent->context($actor, (int) $period->id, $transition, $command, $now, $deployment, $revision);
                $this->line(json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            }

            $command = $this->commandPayload($action);
            $verification = null;
            $journalPdo = null;
            if ($action !== 'abort') {
                [$verification, $journalPdo] = $this->buildVerification($intent);
            }
            try {
                $coordinator = new FinancialCloseCoordinator($policy, $proof, $verification);
                $result = $coordinator->execute('water', $month, $action, $actorId, $command, $now);
                $this->line(json_encode([
                    'replayed' => $result['replayed'],
                    'current_state' => $result['current_state'],
                    'version' => $result['result']['version'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            } finally {
                unset($verification, $journalPdo);
            }
        } catch (DomainException|\Throwable $error) {
            $this->error($error instanceof DomainException ? $error->getMessage() : 'close_cli_failed');
            return self::FAILURE;
        } finally {
            app('auth')->forgetGuards();
        }
    }

    private function commandPayload(string $action): array
    {
        $uuid = strtolower(trim((string) ($this->option('uuid') ?? '')));
        $versionOpt = $this->option('period-version');
        if ($versionOpt === null || preg_match('/\A(?:0|[1-9][0-9]*)\z/', (string) $versionOpt) !== 1) {
            throw new DomainException('close_command');
        }
        $version = (int) $versionOpt;
        return match ($action) {
            'freeze' => ['uuid' => $uuid, 'version' => $version, 'reason' => (string) ($this->option('reason') ?? '')],
            'prepare' => ['uuid' => $uuid, 'version' => $version,
                'attempt_uuid' => strtolower(trim((string) ($this->option('attempt-uuid') ?? '')))],
            'approve' => ['uuid' => $uuid, 'version' => $version,
                'attempt_uuid' => strtolower(trim((string) ($this->option('attempt-uuid') ?? ''))),
                'snapshot_hash' => strtolower(trim((string) ($this->option('snapshot-hash') ?? '')))],
            'abort' => ['uuid' => $uuid, 'version' => $version,
                'attempt_uuid' => strtolower(trim((string) ($this->option('attempt-uuid') ?? ''))),
                'reason' => (string) ($this->option('reason') ?? '')],
            default => throw new DomainException('close_action'),
        };
    }

    /** @return array{0: FinancialClosePrivilegeVerification, 1: PDO} */
    private function protectedEvidenceFile(string $path): string
    {
        if (is_link($path) || ! is_file($path)) {
            throw new DomainException('close_privilege_evidence_file_unprotected');
        }
        $realPath = realpath($path);
        $applicationRoot = realpath(base_path());
        if (! is_string($realPath) || ! is_string($applicationRoot)) {
            throw new DomainException('close_privilege_evidence_file_unprotected');
        }
        $rootPrefix = rtrim($applicationRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if ($realPath === $applicationRoot || str_starts_with($realPath, $rootPrefix)) {
            throw new DomainException('close_privilege_evidence_file_unprotected');
        }
        $permissions = fileperms($realPath);
        if (! is_int($permissions) || ($permissions & 0777) !== 0600) {
            throw new DomainException('close_privilege_evidence_file_unprotected');
        }
        return $realPath;
    }

    private function buildVerification(FinancialClosePrivilegeIntent $intent): array
    {
        $deployment = (string) ($this->option('deployment') ?? '');
        $revision = (string) ($this->option('revision') ?? '');
        $challenge = strtolower(trim((string) ($this->option('challenge') ?? '')));
        $challengeDb = (string) ($this->option('challenge-db') ?? '');
        $bundlePath = (string) ($this->option('bundle') ?? '');
        if ($challengeDb === '' || $bundlePath === '') {
            throw new DomainException('close_privilege_verification_required');
        }
        // The verifier journal and signed bundle are provisioned files, not
        // application artifacts. Never accept a journal or proof stored under
        // the application tree, a symlink, or a group/world-readable file.
        $challengeDb = $this->protectedEvidenceFile($challengeDb);
        $bundlePath = $this->protectedEvidenceFile($bundlePath);
        $challengeStat = stat($challengeDb);
        $bundleStat = stat($bundlePath);
        if (! is_array($challengeStat) || ! is_array($bundleStat)
            || ($challengeStat['dev'] === $bundleStat['dev'] && $challengeStat['ino'] === $bundleStat['ino'])) {
            throw new DomainException('close_privilege_evidence_file_unprotected');
        }
        $raw = file_get_contents($bundlePath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded) || array_keys($decoded) !== ['envelopes']
            || ! is_array($decoded['envelopes'])) {
            throw new DomainException('close_privilege_bundle_invalid');
        }
        $trust = $intent->configuredTrustRoots();
        $pdo = new PDO('sqlite:'.$challengeDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $journal = new FinancialPrivilegeChallengeJournal($pdo);
        return [new FinancialClosePrivilegeVerification(
            $intent, $journal, $deployment, $revision, $challenge,
            $decoded['envelopes'], $trust['identities'], $trust['public_keys'],
        ), $pdo];
    }
}
