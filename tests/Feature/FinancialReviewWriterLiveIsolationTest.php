<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\FinancialReviewWriterPrivileges;
use App\Services\RuntimeDatabasePrivileges;
use PDO;
use PDOException;
use Tests\TestCase;

/** Only a disposable CI schema: tests actual grants and one-connection rollback,
 * not authorization of production review documents or the real schema triggers.
 */
final class FinancialReviewWriterLiveIsolationTest extends TestCase
{
    public function test_live_mysql_review_worker_and_runtime_privileges_are_separated(): void
    {
        if (getenv('FINANCIAL_REVIEW_ISOLATION_QA') !== '1') {
            $this->markTestSkipped('Requires explicitly provisioned disposable MySQL review isolation fixture.');
        }
        $dsn = 'mysql:host=127.0.0.1;port=3306;dbname=reviewqa;charset=utf8mb4';
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $runtime = new PDO($dsn, 'water_runtime', 'disposable_runtime_qa', $options);
        $worker = new PDO($dsn, 'water_review', 'disposable_review_qa', $options);
        $identity = static fn (PDO $pdo): string => (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn();
        $grants = static fn (PDO $pdo): array => $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame('water_runtime@%', $identity($runtime));
        $this->assertSame('water_review@%', $identity($worker));
        $runtimePolicy = app(RuntimeDatabasePrivileges::class);
        $this->assertTrue($runtimePolicy->evaluateReviewDocumentIsolation('reviewqa', $grants($runtime))['accepted']);
        $this->assertTrue($runtimePolicy->evaluateCloseControlIsolation('reviewqa', $grants($runtime))['accepted']);
        $result = app(FinancialReviewWriterPrivileges::class)->evaluate('reviewqa', $identity($worker),
            'water_review@%', 'water_runtime@%', $grants($worker), $worker->query('SELECT CURRENT_ROLE()')->fetchColumn());
        $this->assertTrue($result['accepted'], json_encode($result));
        $deny = function (PDO $pdo, string $sql): void {
            try {
                $pdo->exec($sql);
                $this->fail('Unexpected direct DML permission.');
            } catch (PDOException $error) {
                $this->assertSame(1142, (int) ($error->errorInfo[1] ?? 0));
            }
        };
        foreach (['financial_carry_terms', 'financial_carry_reviews', 'custody_recoverable_proposals',
            'custody_recoverable_approvals'] as $table) {
            $deny($runtime, "INSERT INTO {$table} (id) VALUES (1)");
            $deny($runtime, "UPDATE {$table} SET id = 2 WHERE id = 1");
            $deny($runtime, "DELETE FROM {$table} WHERE id = 1");
            $deny($worker, "UPDATE {$table} SET id = 2 WHERE id = 1");
            $deny($worker, "DELETE FROM {$table} WHERE id = 1");
        }
        foreach (['financial_scopes', 'financial_periods', 'financial_close_commands', 'financial_period_closures',
            'treasury_postings', 'users'] as $table) {
            $deny($worker, "INSERT INTO {$table} (id) VALUES (2)");
            $deny($worker, "UPDATE {$table} SET id = 2 WHERE id = 1");
            $deny($worker, "DELETE FROM {$table} WHERE id = 1");
        }
        $worker->beginTransaction();
        try {
            $this->assertSame(1, (int) $worker->query('SELECT id FROM financial_scopes WHERE id = 1 FOR UPDATE')->fetchColumn());
            $worker->exec('INSERT INTO financial_carry_terms (id) VALUES (1)');
            $worker->exec('INSERT INTO financial_carry_reviews (id) VALUES (1)');
            $this->assertSame(1, (int) $worker->query('SELECT COUNT(*) FROM financial_carry_reviews')->fetchColumn());
        } finally {
            $worker->rollBack();
        }
        $this->assertSame(0, (int) $runtime->query('SELECT COUNT(*) FROM financial_carry_terms')->fetchColumn());
        $this->assertSame(0, (int) $runtime->query('SELECT COUNT(*) FROM financial_carry_reviews')->fetchColumn());
    }

    public function test_restricted_default_pdo_is_bound_to_the_actual_financial_gate(): void
    {
        if (getenv('FINANCIAL_REVIEW_ISOLATION_QA') !== '1') {
            $this->markTestSkipped('Requires explicitly provisioned disposable MySQL review isolation fixture.');
        }
        $default = \Illuminate\Support\Facades\DB::getDefaultConnection();
        $base = config('database.connections.mysql');
        $worker = array_replace($base, ['url' => null, 'host' => '127.0.0.1', 'port' => 3306,
            'unix_socket' => '', 'database' => 'reviewqa', 'username' => 'water_review',
            'password' => 'disposable_review_qa', 'timezone' => '+00:00']);
        $runtime = array_replace($worker, ['username' => 'water_runtime', 'password' => 'disposable_runtime_qa']);
        config(['database.connections.review_worker_qa' => $worker,
            'database.connections.review_runtime_qa' => $runtime,
            'database.financial_review_worker' => true,
            'database.financial_review_worker_identity' => 'water_review@%',
            'database.financial_runtime_identity' => 'water_runtime@%',
            'database.financial_close_worker_identity' => 'water_close@%',
            'database.financial_close_worker' => false,
            'database.financial_trigger_metadata_routine' => true]);
        $boundary = app(\App\Services\FinancialReviewExecutionBoundary::class);
        $db = app('db');
        try {
            $db->setDefaultConnection('review_runtime_qa');
            try {
                $boundary->enter();
                $this->fail('Ordinary runtime unexpectedly passed review preflight.');
            } catch (\DomainException $e) {
                $this->assertSame('review_worker_privileges_unverified', $e->getMessage());
            }
            $db->setDefaultConnection('review_worker_qa');
            $report = app(FinancialReviewWriterPrivileges::class)->inspect('water_review@%', 'water_runtime@%');
            $this->assertTrue($report['accepted'], json_encode($report));
            $pdo = $boundary->enter();
            $reject = function (string $reason) use ($boundary): void {
                try {
                    $boundary->enter();
                    $this->fail('Conflicting or incomplete review configuration accepted.');
                } catch (\DomainException $e) {
                    $this->assertSame($reason, $e->getMessage());
                }
            };
            config(['database.financial_review_worker' => false]);
            $reject('review_worker_process_required');
            config(['database.financial_review_worker' => true, 'database.financial_close_worker' => true]);
            $reject('review_worker_process_required');
            config(['database.financial_close_worker' => false, 'database.financial_close_worker_identity' => null]);
            $reject('review_worker_privileges_unverified');
            config(['database.financial_close_worker_identity' => 'water_review@localhost']);
            $reject('review_worker_privileges_unverified');
            config(['database.financial_close_worker_identity' => 'water_close@%']);
            $this->assertSame($pdo, $boundary->enter());
            try {
                app(\App\Services\FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25',
                    new \DateTimeImmutable('2026-11-25T08:30:00Z'), function (array $context) use ($boundary, $pdo, $db) {
                        $boundary->assertLocked($pdo);
                        $this->assertSame(1, $context['period_id']);
                        $db->table('financial_carry_terms')->insert(['id' => 2]);
                        $db->table('financial_carry_reviews')->insert(['id' => 2]);
                        $boundary->assertLocked($pdo);
                        throw new \DomainException('qa_review_rollback');
                    });
                $this->fail('Expected rollback probe.');
            } catch (\DomainException $e) {
                $this->assertSame('qa_review_rollback', $e->getMessage());
            }
            $this->assertSame(0, $db->table('financial_carry_terms')->count());
            $this->assertSame(0, $db->table('financial_carry_reviews')->count());
            $this->assertSame(0, $db->transactionLevel());
            $this->assertSame($pdo, $boundary->enter());
        } finally {
            $db->setDefaultConnection($default);
            $db->purge('review_worker_qa');
            $db->purge('review_runtime_qa');
            config(['database.financial_review_worker' => false,
                'database.financial_close_worker' => false,
                'database.financial_review_worker_identity' => null,
                'database.financial_runtime_identity' => null,
                'database.financial_close_worker_identity' => null,
                'database.financial_trigger_metadata_routine' => false]);
        }
    }
}
