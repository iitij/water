<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\FinancialCloseWriterPrivileges;
use PDO;
use PDOException;
use Tests\TestCase;

/** Disposable grant fixture only, not a real closure authorization test. */
final class FinancialCloseWriterLiveIsolationTest extends TestCase
{
    public function test_third_mysql_account_can_only_write_close_controls_and_roll_back(): void
    {
        if (getenv('FINANCIAL_REVIEW_ISOLATION_QA') !== '1') {
            $this->markTestSkipped('Requires disposable MySQL close isolation fixture.');
        }
        $dsn = 'mysql:host=127.0.0.1;port=3306;dbname=reviewqa;charset=utf8mb4';
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $close = new PDO($dsn, 'water_close', 'disposable_close_qa', $options);
        $runtime = new PDO($dsn, 'water_runtime', 'disposable_runtime_qa', $options);
        $review = new PDO($dsn, 'water_review', 'disposable_review_qa', $options);
        $policy = app(FinancialCloseWriterPrivileges::class);
        foreach ([$close, $runtime, $review] as $pdo) {
            $report = $policy->evaluate('reviewqa', (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn(),
                'water_close@%', 'water_runtime@%', 'water_review@%',
                $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN),
                $pdo->query('SELECT CURRENT_ROLE()')->fetchColumn());
            $this->assertSame($pdo === $close, $report['accepted'], json_encode($report));
        }
        $deny = function (PDO $pdo, string $sql): void {
            try {
                $pdo->exec($sql);
                $this->fail('Unexpected direct DML permission.');
            } catch (PDOException $error) {
                $this->assertSame(1142, (int) ($error->errorInfo[1] ?? 0));
            }
        };
        foreach ([$runtime, $review] as $pdo) {
            $deny($pdo, 'UPDATE financial_scopes SET fence_epoch = 1 WHERE id = 1');
            $deny($pdo, "UPDATE financial_periods SET state = 'FROZEN' WHERE id = 1");
            $deny($pdo, "INSERT INTO financial_close_commands VALUES (1, 1, 'freeze')");
            $deny($pdo, 'INSERT INTO financial_period_closures VALUES (1, 1)');
        }
        foreach (['financial_carry_terms', 'financial_carry_reviews', 'custody_recoverable_proposals',
            'custody_recoverable_approvals', 'treasury_postings', 'users', 'subscribers'] as $table) {
            $deny($close, "INSERT INTO {$table} (id) VALUES (1)");
            $deny($close, "UPDATE {$table} SET id = 2 WHERE id = 1");
            $deny($close, "DELETE FROM {$table} WHERE id = 1");
        }
        $deny($close, "UPDATE financial_close_commands SET action = 'abort' WHERE id = 1");
        $deny($close, 'DELETE FROM financial_period_closures WHERE id = 1');
        $deny($close, 'DELETE FROM financial_periods WHERE id = 1');
        $close->beginTransaction();
        try {
            $this->assertSame(1, (int) $close->query('SELECT id FROM financial_scopes WHERE id = 1 FOR UPDATE')->fetchColumn());
            $this->assertSame(1, $close->exec('UPDATE financial_scopes SET fence_epoch = 1 WHERE id = 1'));
            $this->assertSame(1, $close->exec("UPDATE financial_periods SET state = 'FROZEN' WHERE id = 1"));
            $this->assertSame(1, $close->exec("INSERT INTO financial_close_commands VALUES (1, 1, 'freeze')"));
            $this->assertSame(1, $close->exec('INSERT INTO financial_period_closures VALUES (1, 1)'));
        } finally {
            $close->rollBack();
        }
        $this->assertSame(0, (int) $runtime->query('SELECT fence_epoch FROM financial_scopes WHERE id = 1')->fetchColumn());
        $this->assertSame('OPEN', $runtime->query('SELECT state FROM financial_periods WHERE id = 1')->fetchColumn());
        $this->assertSame(0, (int) $runtime->query('SELECT COUNT(*) FROM financial_close_commands')->fetchColumn());
        $this->assertSame(0, (int) $runtime->query('SELECT COUNT(*) FROM financial_period_closures')->fetchColumn());
    }
}
