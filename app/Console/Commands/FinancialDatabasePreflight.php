<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\FinancialWriterCoverageDiagnostic;
use App\Services\FinancialPostingSurface;
use Illuminate\Console\Command;

final class FinancialDatabasePreflight extends Command
{
    protected $signature = 'financial:database-preflight
        {--runtime : Verify grants of the actual runtime write connection}
        {--review : Verify the actual isolated review worker grants}
        {--close : Verify the actual isolated close worker grants}
        {--reader : Verify the independent read-only database identity}
        {--close-control : Verify that the operational identity cannot write close control tables}
        {--authority : Verify that the runtime cannot mutate business authority or credentials}
        {--append-only : Verify that the runtime cannot mutate append-only financial evidence}
        {--guards : Verify database protection directly or through the configured read-only metadata routine}
        {--raw-write-surface : Fail if the observed runtime retains any direct DML grants}
        {--financial-write-surface : Verify zero direct financial DML; allow only reviewed activity columns}
        {--runtime-readiness : Verify required routine grants and trusted wall clock on the actual runtime connection}';
    protected $description = 'Read-only prospective financial database deployment checks';

    public function handle(FinancialWriterCoverageDiagnostic $coverage): int
    {
        if (count(array_filter([$this->option('runtime'), $this->option('review'), $this->option('close'), $this->option('guards'), $this->option('close-control'), $this->option('append-only'), $this->option('authority'), $this->option('reader'), $this->option('raw-write-surface'), $this->option('financial-write-surface'), $this->option('runtime-readiness')])) !== 1) {
            $this->error('Select exactly one of --runtime, --review, --close, --reader, --guards, --close-control, --authority, --append-only, --raw-write-surface, --financial-write-surface or --runtime-readiness.');
            return self::FAILURE;
        }
        try {
            if ($this->option('review') || $this->option('close')) {
                $role = $this->option('review') ? 'review' : 'close';
                if (! app()->environment(['testing', 'staging'])) {
                    $this->error($role.'_worker_environment_forbidden');
                    return self::FAILURE;
                }
                foreach (['financial_refund_verifier_worker', 'financial_bank_import_worker',
                    'financial_front_read_worker', 'financial_http_write_worker',
                    'financial_admin_bridge_worker'] as $flag) {
                    if (config('database.'.$flag) === true) {
                        $this->error($role.'_worker_conflicting_process');
                        return self::FAILURE;
                    }
                }
                $report = $coverage->inspectConnectionPrivileges();
                if ($report['observed_role'] !== $role) {
                    $this->error($role.'_worker_process_required');
                    return self::FAILURE;
                }
                $result = $report[$role];
                foreach ($result['issues'] as $issue) $this->error($issue);
                if (($result['accepted'] ?? false) !== true) return self::FAILURE;
                if ($role === 'close') {
                    try {
                        app(\App\Services\FinancialClosePrivilegeIntent::class)->configuredTrustRoots();
                    } catch (\DomainException $error) {
                        $this->error($error->getMessage());
                        return self::FAILURE;
                    }
                    $this->info('Pinned close privilege trust roots verified.');
                }
                $this->info(ucfirst($role).' worker grants accepted on the actual default connection.');
                $this->line('Process routing, business authority and closure are not certified.');
                return self::SUCCESS;
            }
            if ($this->option('reader')) {
                $reader = config('database.financial_reader_identity');
                if (! is_string($reader) || config('database.financial_close_worker') === true
                    || config('database.financial_review_worker') === true) {
                    $this->error('nonwriter_identity_unverified');
                    return self::FAILURE;
                }
                $result = app(\App\Services\FinancialNonWriterPrivileges::class)->inspect($reader, [
                    config('database.financial_runtime_identity'),
                    config('database.financial_review_worker_identity'),
                    config('database.financial_close_worker_identity'),
                ]);
                foreach ($result['issues'] as $issue) $this->error($issue);
                if (! $result['accepted']) return self::FAILURE;
                $this->info('Independent read-only grants accepted. Process and request routing isolation are not certified.');
                return self::SUCCESS;
            }
            if ($this->option('append-only') || $this->option('runtime') || $this->option('close-control') || $this->option('authority') || $this->option('raw-write-surface') || $this->option('financial-write-surface') || $this->option('runtime-readiness')) {
                $report = $coverage->inspectConnectionPrivileges();
                if ($report['observed_role'] !== 'runtime') {
                    $this->error('runtime_identity_unverified');
                    return self::FAILURE;
                }
                $result = $report['runtime'];
            }
            if ($this->option('runtime-readiness')) {
                $surface=FinancialPostingSurface::classify($result['direct_dml_surface']??[]);
                if (($result['accepted']??false)!==true || !$surface['no_direct_financial_dml']) {
                    $this->error('runtime_financial_surface_unverified');
                    return self::FAILURE;
                }
                $routines=$result['required_routines']??[];
                if (($routines['complete']??false)!==true) {
                    foreach ($routines['missing']??[] as $name) $this->error('missing_runtime_execute:'.$name);
                    $this->error('runtime_required_routines_incomplete');
                    return self::FAILURE;
                }
                if (!app(\App\Services\RuntimeDatabasePrivileges::class)->trustedClock()) {
                    $this->error('runtime_trusted_clock_unverified');
                    return self::FAILURE;
                }
                $this->info('Required runtime routine grants: '.$routines['present'].'/'.$routines['expected']);
                $this->info('Trusted UTC wall clock accepted.');
                $this->line('Actual workflow execution and closure are not certified.');
                return self::SUCCESS;
            }
            if ($this->option('financial-write-surface')) {
                $surface = FinancialPostingSurface::classify($result['direct_dml_surface'] ?? []);
                if (($result['accepted'] ?? false) !== true || ! $surface['observed']) {
                    $this->error('runtime_direct_dml_surface_unverified');
                    return self::FAILURE;
                }
                if (! $surface['no_direct_financial_dml']) {
                    $this->error($surface['unclassified'] !== []
                        ? 'runtime_write_rights_unclassified' : 'posting_identity_retains_direct_financial_dml');
                    return self::FAILURE;
                }
                $this->info('No direct financial DML grants observed.');
                $this->line('Reviewed activity-only rights: '.count($surface['activity_rights']));
                $this->line('Routine and entrypoint exclusivity are not certified.');
                return self::SUCCESS;
            }
            if ($this->option('raw-write-surface')) {
                $surface = $result['direct_dml_surface'] ?? ['observed' => false, 'writes' => [], 'issues' => ['runtime_grants_unverifiable']];
                if (($surface['observed'] ?? false) !== true || ($result['accepted'] ?? false) !== true) {
                    $this->error('runtime_direct_dml_surface_unverified');
                    return self::FAILURE;
                }
                foreach ($surface['writes'] as $write) {
                    $this->line($write['table'].':'.$write['right'].'('.implode(',', $write['columns']).')');
                }
                if ($surface['writes'] !== []) {
                    $this->error('posting_identity_retains_direct_dml');
                    return self::FAILURE;
                }
                $this->info('No direct DML grants observed. End-to-end writer exclusivity is not certified.');
                return self::SUCCESS;
            }
            if ($this->option('authority')) {
                foreach ($result['authority_issues'] ?? $result['issues'] ?? ['runtime_grants_unverifiable'] as $issue) $this->error($issue);
                if (($result['authority_write_isolated'] ?? false) !== true) return self::FAILURE;
                $this->info('Business authority and credentials isolated from runtime DML. Writer exclusivity is not certified.');
                return self::SUCCESS;
            }
            if ($this->option('append-only')) {
                foreach ($result['append_only_issues'] ?? ['runtime_grants_unverifiable'] as $issue) $this->error($issue);
                if (($result['append_only_write_isolated'] ?? false) !== true) return self::FAILURE;
                $this->info('Append-only evidence mutation privileges isolated. Writer exclusivity is not certified.');
                return self::SUCCESS;
            }
            if ($this->option('close-control')) {
                foreach ($result['close_control_issues'] ?? ['runtime_grants_unverifiable'] as $issue) $this->error($issue);
                if (($result['close_control_write_isolated'] ?? false) !== true) return self::FAILURE;
                $this->info('Close control table writes isolated from operational identity. Writer exclusivity is not certified.');
                return self::SUCCESS;
            }
            if ($this->option('runtime')) {
                foreach ($result['issues'] as $issue) $this->error($issue);
                if (! $result['accepted']) return self::FAILURE;
                $this->info('Runtime grant allowlist accepted. DML coverage and application authorization are not certified.');
                return self::SUCCESS;
            }
            $checks = app(\App\Services\FinancialGuardInventory::class)->inspect();
            // Retain existing CLI names for deployment scripts.
            $aliases = ['source_period' => 'financial_source_fences',
                'registry' => 'posting_registry', 'allocation_history' => 'allocations'];
            $ok = true;
            foreach ($checks as $key => $passed) {
                $name = $aliases[$key] ?? $key;
                if ($passed) {
                    $this->info($name.': present');
                    continue;
                }
                $this->error($name.': missing or unverifiable');
                $ok = false;
            }
            return $ok ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable) {
            $this->error('Database preflight could not be verified.');
            return self::FAILURE;
        }
    }
}
