<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Staging-only authenticated bank import process. Its default PDO can
 * authenticate and issue permits, but cannot write financial documents.
 * The dedicated executor PDO can only call the atomic import procedure.
 * Deployment must keep both credentials out of other worker processes. */
final class FinancialBankImportBoundary
{
    public function admit(Request $request): void
    {
        abort_unless(app()->environment(['testing', 'staging']), 503);
        abort_unless($request->getRealMethod() === 'POST' && $request->method() === 'POST'
            && preg_match('/\Aapi\/treasury\/(?:accounts\/[1-9][0-9]*\/bank-statements|bank-statements\/[1-9][0-9]*\/(?:matches|fees))\z/', $request->path()) === 1, 403);
        $this->connections();
    }

    /** Both identities must be distinct and their actual grants verified.
     * No request parameter may select a connection, role or routine. */
    public function connections(): array
    {
        try {
            if (! app()->environment(['testing', 'staging'])
                || config('database.financial_bank_import_worker') !== true
                || config('database.financial_http_write_worker') === true
                || config('database.financial_front_read_worker') === true
                || config('database.financial_review_worker') === true
                || config('database.financial_close_worker') === true) {
                throw new \DomainException('bank_import_process_required');
            }
            $identity = config('database.financial_bank_authorizer_identity');
            $executorIdentity = config('database.financial_bank_executor_identity');
            $identities = [$identity, $executorIdentity, config('database.financial_runtime_identity'),
                config('database.financial_review_worker_identity'), config('database.financial_close_worker_identity')];
            foreach ($identities as $value) {
                if (! is_string($value) || ! preg_match('/\A[A-Za-z0-9_]+@[A-Za-z0-9_.:%-]+\z/', $value)) {
                    throw new \DomainException('bank_import_identity_invalid');
                }
            }
            if (count(array_unique(array_map(fn ($v) => explode('@', $v, 2)[0], $identities))) !== count($identities)) {
                throw new \DomainException('bank_import_identity_overlap');
            }
            $issuer = DB::connection();
            $name = config('database.financial_bank_executor_connection');
            if (! is_string($name) || $name === '' || $name === DB::getDefaultConnection()) {
                throw new \DomainException('bank_import_executor_connection_invalid');
            }
            $executor = DB::connection($name);
            $observe = static function (Connection $connection, string $expected): array {
                if ($connection->getDriverName() !== 'mysql' || $connection->transactionLevel() !== 0) {
                    throw new \DomainException('bank_import_connection_invalid');
                }
                $pdo = $connection->getPdo();
                if ($pdo->query('SELECT CURRENT_USER()')->fetchColumn() !== $expected
                    || ! app(RuntimeDatabasePrivileges::class)->noActiveRoles($pdo->query('SELECT CURRENT_ROLE()')->fetchColumn())
                    || $pdo->query('SELECT @@SESSION.time_zone')->fetchColumn() !== '+00:00'
                    || (int) $pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn() !== 1
                    || (int) $pdo->query('SELECT @@SESSION.unique_checks')->fetchColumn() !== 1) {
                    throw new \DomainException('bank_import_connection_identity_invalid');
                }
                return [(string) $pdo->query('SELECT DATABASE()')->fetchColumn(),
                    (string) $pdo->query('SELECT @@GLOBAL.server_uuid')->fetchColumn(),
                    $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN)];
            };
            [$db, $server, $issuerGrants] = $observe($issuer, $identity);
            [$executorDb, $executorServer, $executorGrants] = $observe($executor, $executorIdentity);
            if ($issuer === $executor || $db !== $executorDb || $server !== $executorServer
                || ! preg_match('/\A[A-Za-z0-9_]+\z/', $db)) {
                throw new \DomainException('bank_import_connection_destination_invalid');
            }
            $split = static function (array $grants, string $routine) use ($db): array {
                $remaining = []; $count = 0;
                $pattern = '/\AGRANT EXECUTE ON PROCEDURE \x60'.preg_quote($db, '/').'\x60\.\x60'
                    .preg_quote($routine, '/').'\x60 TO (?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)@(?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)\z/';
                foreach ($grants as $grant) {
                    if (is_string($grant) && preg_match($pattern, trim($grant))) $count++;
                    else $remaining[] = $grant;
                }
                if ($count !== 1) throw new \DomainException('bank_import_routine_grant_missing');
                return $remaining;
            };
            $readGrants = $split($issuerGrants, FinancialOperationPermit::ISSUE);
            if (! app(FinancialNonWriterPrivileges::class)->evaluate($db, $readGrants, true)['accepted']) {
                throw new \DomainException('bank_import_issuer_grants_invalid');
            }
            foreach ($split($split($split($executorGrants, FinancialAuthorizedBankImport::NAME), FinancialBankMatchRoutine::MANUAL), FinancialAuthorizedBankFee::NAME) as $grant) {
                if (! is_string($grant) || ! preg_match('/\AGRANT USAGE ON \*\.\* TO (?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)@(?:\x60[^\x60]+\x60|\x27[^\x27]+\x27)\z/', trim($grant))) {
                    throw new \DomainException('bank_import_executor_grants_invalid');
                }
            }
            return [$issuer, $executor];
        } catch (\Throwable) {
            // Never expose credentials, permit bytes, or PDO connection details.
            abort(503, 'Financial bank import process not verified.');
        }
    }

    public function match(User $actor, int $statement, int $line, int $posting, string $evidence, string $to): int
    {
        [, $executor] = $this->connections();
        $authenticated = request()->user();
        abort_unless($authenticated instanceof User && (int) $authenticated->id === (int) $actor->id
            && ! $authenticated->isCurrentlyDisabled(), 403);
        $fresh = User::query()->findOrFail($actor->id);
        abort_if($fresh->isDisabled(), 403);
        app(TreasuryRegisterService::class)->authorize($fresh);
        $period = DB::table('financial_periods')->where('scope_key', 'water')
            ->where('start_on', '<=', $to)->where('next_on', '>', $to)->where('state', 'OPEN')->first();
        if (! $period) throw new \DomainException('bank_match_period_not_open');
        $bytes = json_encode([$statement, $line, $posting, $evidence], JSON_THROW_ON_ERROR);
        try {
            $ticket = app(FinancialOperationPermit::class)->issue((int) $actor->id, (int) $period->id, 'bank_statement_match', $bytes);
            return app(FinancialBankMatchRoutine::class)->manual($executor, $ticket, (int) $actor->id, (int) $period->id, $bytes);
        } catch (\Throwable) {
            throw new \DomainException('bank_match_operation_rejected');
        }
    }

    public function fee(User $actor, int $statement, int $line, string $reference, string $reason,
        string $evidence, string $uuid, string $date): int
    {
        [, $executor] = $this->connections();
        $authenticated = request()->user();
        abort_unless($authenticated instanceof User && (int) $authenticated->id === (int) $actor->id
            && ! $authenticated->isCurrentlyDisabled(), 403);
        $fresh = User::query()->findOrFail($actor->id);
        abort_if($fresh->isDisabled(), 403);
        app(TreasuryRegisterService::class)->authorize($fresh);
        $period = DB::table('financial_periods')->where('scope_key', 'water')
            ->where('start_on', '<=', $date)->where('next_on', '>', $date)->where('state', 'OPEN')->first();
        if (! $period) throw new \DomainException('bank_fee_period_not_open');
        $bytes = json_encode([$statement, $line, $reference, $reason, $evidence, $uuid,
            now()->utc()->format('Y-m-d\TH:i:s.u\Z')], JSON_THROW_ON_ERROR);
        try {
            $ticket = app(FinancialOperationPermit::class)->issue((int) $actor->id, (int) $period->id, 'bank_fee_record', $bytes);
            return app(FinancialAuthorizedBankFee::class)->execute($executor, $ticket, (int) $actor->id, (int) $period->id, $bytes);
        } catch (\Throwable) {
            throw new \DomainException('bank_fee_operation_rejected');
        }
    }

    public function submit(User $actor, array $record, array $lines): int
    {
        [, $executor] = $this->connections();
        $authenticated = request()->user();
        abort_unless($authenticated instanceof User && $authenticated->exists
            && (int) $authenticated->id === (int) $actor->id
            && (int) $record['imported_by'] === (int) $actor->id && ! $authenticated->isCurrentlyDisabled(), 403);
        $fresh = User::query()->findOrFail($actor->id);
        abort_if($fresh->isDisabled(), 403);
        app(TreasuryRegisterService::class)->authorize($fresh);
        $period = DB::table('financial_periods')->where('scope_key', 'water')
            ->where('start_on', '<=', $record['to_date'])->where('next_on', '>', $record['to_date'])
            ->where('state', 'OPEN')->first();
        if (! $period) throw new \DomainException('bank_import_period_not_open');
        $bytes = json_encode([$record, $lines], JSON_THROW_ON_ERROR);
        try {
            $ticket = app(FinancialOperationPermit::class)->issue((int) $actor->id, (int) $period->id, 'bank_statement_import', $bytes);
            return app(FinancialAuthorizedBankImport::class)->execute($ticket, (int) $actor->id, (int) $period->id, $bytes, $executor);
        } catch (\Throwable) {
            // In particular, never attach a PDO exception that could contain a permit.
            throw new \DomainException('bank_import_operation_rejected');
        }
    }
}
