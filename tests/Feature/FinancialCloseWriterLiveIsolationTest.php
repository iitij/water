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
        $deny($runtime, 'INSERT INTO subscribers (id) VALUES (1)');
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

    public function test_close_execution_boundary_rejects_other_accounts_and_binds_transaction(): void
    {
        if (getenv('FINANCIAL_REVIEW_ISOLATION_QA') !== '1') {
            $this->markTestSkipped('Requires disposable MySQL close isolation fixture.');
        }
        $db = app('db');
        $default = $db->getDefaultConnection();
        $base = array_replace(config('database.connections.mysql'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'unix_socket' => '',
            'database' => 'reviewqa', 'timezone' => '+00:00',
        ]);
        $settings = [
            'database.financial_close_worker' => true,
            'database.financial_close_worker_identity' => 'water_close@%',
            'database.financial_runtime_identity' => 'water_runtime@%',
            'database.financial_review_worker_identity' => 'water_review@%',
            'database.financial_review_worker' => false,
            'database.financial_trigger_metadata_routine' => true,
        ];
        $previous = [];
        foreach ($settings as $key => $value) $previous[$key] = config($key);
        config($settings);
        foreach (['close', 'runtime', 'review'] as $name) {
            config(['database.connections.close_boundary_'.$name => array_replace($base, [
                'username' => 'water_'.$name, 'password' => 'disposable_'.$name.'_qa',
            ])]);
        }
        $boundary = app(\App\Services\FinancialCloseExecutionBoundary::class);
        $coordinator = new \App\Services\FinancialCloseCoordinator(new \App\Support\FinancialClosePolicy(),
            new class implements \App\Services\FinancialCloseProofSource {
                public function authorize(string $scope, string $capability, int $actorId): bool
                { throw new \LogicException('Wrong account reached business authorization.'); }
                public function evidence(string $action, array $period, int $actorId): array
                { throw new \LogicException('Wrong account reached evidence.'); }
            });
        try {
            foreach (['runtime', 'review'] as $name) {
                $db->setDefaultConnection('close_boundary_'.$name);
                try {
                    $coordinator->execute('water', '2026-11', 'freeze', 1, [
                        'uuid' => '11111111-1111-4111-8111-111111111111', 'version' => 0,
                        'reason' => 'QA only',
                    ], new \DateTimeImmutable('2026-12-01T00:00:00+03:00'));
                    $this->fail('Wrong account passed coordinator preflight.');
                } catch (\DomainException $e) {
                    $this->assertSame('close_worker_privileges_unverified', $e->getMessage());
                }
                $this->assertSame(0, $db->transactionLevel());
            }
            $db->setDefaultConnection('close_boundary_close');
            $identity = $boundary->enter();
            config(['database.financial_close_worker' => false]);
            try {
                $boundary->enter();
                $this->fail('Configured close identity bypassed worker flag.');
            } catch (\DomainException $e) {
                $this->assertSame('close_worker_process_required', $e->getMessage());
            }
            config(['database.financial_close_worker' => true, 'database.financial_review_worker' => true]);
            try {
                $boundary->enter();
                $this->fail('Conflicting worker flags accepted.');
            } catch (\DomainException $e) {
                $this->assertSame('close_worker_process_required', $e->getMessage());
            }
            config(['database.financial_review_worker' => false]);
            $this->assertSame($db->connection()->getPdo(), $identity[1]);
            try {
                $identity[0]->transaction(function () use ($db, $boundary, $identity): void {
                    $boundary->assertLocked($identity);
                    $identity[0]->table('financial_scopes')->where('id', 1)->lockForUpdate()->sole();
                    $identity[0]->table('financial_scopes')->where('id', 1)->update(['fence_epoch' => 1]);
                    $db->setDefaultConnection('close_boundary_runtime');
                    $boundary->assertLocked($identity);
                    $this->fail('Changed connection passed close boundary.');
                });
                $this->fail('Expected connection change rejection.');
            } catch (\DomainException $e) {
                $this->assertSame('close_worker_connection_changed', $e->getMessage());
            }
            $db->setDefaultConnection('close_boundary_close');
            $this->assertSame(0, $identity[0]->transactionLevel());
            $this->assertSame(0, (int) $identity[0]->table('financial_scopes')->value('fence_epoch'));
            $this->assertSame('OPEN', $identity[0]->table('financial_periods')->value('state'));
            $this->assertSame(0, $identity[0]->table('financial_close_commands')->count());
            $this->assertSame(0, $identity[0]->table('financial_period_closures')->count());
            $this->assertSame($identity[1], $boundary->enter()[1]);
        } finally {
            $db->setDefaultConnection($default);
            foreach (['close', 'runtime', 'review'] as $name) $db->purge('close_boundary_'.$name);
            config($previous);
        }
    }

    public function test_writer_privilege_diagnostics_do_not_attest_unobserved_accounts(): void
    {
        if (getenv('FINANCIAL_REVIEW_ISOLATION_QA') !== '1') {
            $this->markTestSkipped('Requires disposable MySQL close isolation fixture.');
        }
        $db = app('db');
        $default = $db->getDefaultConnection();
        $closePairs = [];
        $closePublicKeys = [];
        foreach (['runtime', 'review', 'close'] as $role) {
            $pair = sodium_crypto_sign_keypair();
            $closePairs[$role] = $pair;
            $closePublicKeys[$role] = sodium_crypto_sign_publickey($pair);
        }
        $settings = ['database.financial_runtime_identity' => 'water_runtime@%',
            'database.financial_review_worker_identity' => 'water_review@%',
            'database.financial_close_worker_identity' => 'water_close@%',
            'database.financial_trigger_metadata_routine' => true,
            'database.financial_close_worker' => false,
            'database.financial_review_worker' => false,
            'financial_candidate.close_privilege_public_keys' => []];
        $previous = [];
        foreach ($settings as $key => $value) $previous[$key] = config($key);
        config($settings);
        foreach (['close', 'runtime', 'review'] as $role) {
            config(['database.connections.diagnostic_'.$role => array_replace(config('database.connections.mysql'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'unix_socket' => '',
                'database' => 'reviewqa', 'timezone' => '+00:00',
                'username' => 'water_'.$role, 'password' => 'disposable_'.$role.'_qa',
            ])]);
        }
        $diagnostic = app(\App\Services\FinancialWriterCoverageDiagnostic::class);
        try {
            // Preflight --close must fail closed when pinned trust roots are missing, incomplete, or duplicated.
            $db->setDefaultConnection('diagnostic_close');
            config(['database.financial_close_worker' => true, 'database.financial_review_worker' => false]);
            $exit = \Illuminate\Support\Facades\Artisan::call('financial:database-preflight', ['--close' => true]);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('close_privilege_trust_roots_unconfigured', \Illuminate\Support\Facades\Artisan::output());

            config(['financial_candidate.close_privilege_public_keys' => ['close' => $closePublicKeys['close']]]);
            $exit = \Illuminate\Support\Facades\Artisan::call('financial:database-preflight', ['--close' => true]);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('close_privilege_trust_roots_unconfigured', \Illuminate\Support\Facades\Artisan::output());

            config(['financial_candidate.close_privilege_public_keys' => array_replace($closePublicKeys, [
                'review' => $closePublicKeys['runtime'],
            ])]);
            $exit = \Illuminate\Support\Facades\Artisan::call('financial:database-preflight', ['--close' => true]);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('close_privilege_trust_roots_not_distinct', \Illuminate\Support\Facades\Artisan::output());

            config(['financial_candidate.close_privilege_public_keys' => array_replace($closePublicKeys, [
                'runtime' => 'short-key',
            ])]);
            $exit = \Illuminate\Support\Facades\Artisan::call('financial:database-preflight', ['--close' => true]);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('close_privilege_trust_roots_unconfigured', \Illuminate\Support\Facades\Artisan::output());

            config(['financial_candidate.close_privilege_public_keys' => $closePublicKeys]);
            foreach (['close', 'runtime', 'review'] as $role) {
                config(['database.financial_close_worker' => $role === 'close',
                    'database.financial_review_worker' => $role === 'review']);
                $db->setDefaultConnection('diagnostic_'.$role);
                $report = $diagnostic->inspectConnectionPrivileges();
                $this->assertSame($role, $report['observed_role']);
                $this->assertTrue($report[$role]['accepted'], json_encode($report));
                foreach (['review', 'close'] as $target) {
                    $this->artisan('financial:database-preflight', ['--'.$target => true])
                        ->assertExitCode($role === $target ? 0 : 1);
                }
                foreach (array_diff(['close', 'runtime', 'review'], [$role]) as $other) {
                    $this->assertFalse($report[$other]['accepted']);
                    $this->assertSame([$other.'_account_not_observed'], $report[$other]['issues']);
                }
            }
            // A matching configured worker with the wrong actual PDO must fail.
            config(['database.financial_close_worker' => false, 'database.financial_review_worker' => true]);
            $db->setDefaultConnection('diagnostic_runtime');
            $this->artisan('financial:database-preflight', ['--review' => true])->assertExitCode(1);
            $db->setDefaultConnection('diagnostic_review');
            $this->artisan('financial:database-preflight', ['--review' => true, '--close' => true])->assertExitCode(1);
            $previousHttpFlag = config('database.financial_http_write_worker');
            try {
                config(['database.financial_http_write_worker' => true]);
                $this->artisan('financial:database-preflight', ['--review' => true])->assertExitCode(1);
            } finally {
                config(['database.financial_http_write_worker' => $previousHttpFlag]);
            }
            config(['database.financial_close_worker' => false, 'database.financial_review_worker' => false]);
            $db->setDefaultConnection('diagnostic_close');
            $report = $diagnostic->inspectConnectionPrivileges();
            $this->assertFalse($report['runtime']['accepted']);
            $this->assertSame(['runtime_identity_mismatch'], $report['runtime']['issues']);
            config(['database.financial_close_worker' => true, 'database.financial_review_worker' => true]);
            $report = $diagnostic->inspectConnectionPrivileges();
            $this->assertSame('conflicting_worker_configuration', $report['observed_role']);
            foreach (['close', 'runtime', 'review'] as $role) $this->assertFalse($report[$role]['accepted']);
        } finally {
            $db->setDefaultConnection($default);
            foreach (['close', 'runtime', 'review'] as $role) $db->purge('diagnostic_'.$role);
            config($previous);
        }
    }

    public function test_partial_mysql_fixture_signs_rejection_without_consuming_challenge(): void
    {
        if (getenv('FINANCIAL_REVIEW_ISOLATION_QA') !== '1') {
            $this->markTestSkipped('Requires disposable MySQL close isolation fixture.');
        }
        $db = app('db');
        $default = $db->getDefaultConnection();
        $settings = ['database.financial_runtime_identity' => 'water_runtime@%',
            'database.financial_review_worker_identity' => 'water_review@%',
            'database.financial_close_worker_identity' => 'water_close@%',
            'database.financial_trigger_metadata_routine' => true,
            'database.financial_close_worker' => false, 'database.financial_review_worker' => false];
        $previous = [];
        foreach ($settings as $key => $value) $previous[$key] = config($key);
        config($settings);
        $path = tempnam(sys_get_temp_dir(), 'water_privilege_qa_');
        $this->assertNotFalse($path);
        $store = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $journal = new \App\Services\FinancialPrivilegeChallengeJournal($store);
        $second = new \App\Services\FinancialPrivilegeChallengeJournal($other);
        $capture = app(\App\Services\FinancialPrivilegeEvidenceCapture::class);
        try {
            foreach (['runtime', 'review', 'close'] as $role) {
                config(['database.connections.evidence_'.$role => array_replace(config('database.connections.mysql'), [
                    'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'unix_socket' => '',
                    'database' => 'reviewqa', 'timezone' => '+00:00',
                    'username' => 'water_'.$role, 'password' => 'disposable_'.$role.'_qa',
                ])]);
            }
            $db->setDefaultConnection('evidence_runtime');
            $context = ['deployment' => 'disposable_qa', 'revision' => str_repeat('a', 40),
                'database' => 'reviewqa', 'server_uuid' => (string) $db->connection()->getPdo()
                    ->query('SELECT @@GLOBAL.server_uuid')->fetchColumn()];
            $context['challenge'] = $journal->issue($context, time());
            $keys = $identities = $envelopes = [];
            foreach (['runtime', 'review', 'close'] as $role) {
                config(['database.financial_close_worker' => $role === 'close',
                    'database.financial_review_worker' => $role === 'review']);
                $db->setDefaultConnection('evidence_'.$role);
                $pair = sodium_crypto_sign_keypair();
                $keys[$role] = sodium_crypto_sign_publickey($pair);
                $identities[$role] = 'water_'.$role.'@%';
                $e = $capture->capture($context['deployment'], $context['revision'], $context['challenge'],
                    sodium_crypto_sign_secretkey($pair));
                $this->assertSame($identities[$role], $e['observation']['identity']);
                // This fixture proves real account isolation, not the full
                // financial schema. It must never attest operational readiness.
                $policy = app(\App\Services\FinancialWriterCoverageDiagnostic::class)->inspectConnectionPrivileges();
                $this->assertTrue($policy[$role]['accepted'], json_encode($policy));
                $this->assertContains(false, app(\App\Services\FinancialGuardInventory::class)->inspect());
                $this->assertFalse($e['observation']['accepted'], json_encode($e));
                $envelopes[] = $e;
            }
            $db->setDefaultConnection('evidence_runtime');
            config(['database.financial_close_worker' => false, 'database.financial_review_worker' => false]);
            $negativePair = sodium_crypto_sign_keypair();
            $negative = fn () => $capture->capture($context['deployment'], $context['revision'],
                $context['challenge'], sodium_crypto_sign_secretkey($negativePair));
            config(['database.financial_trigger_metadata_routine' => false]);
            $this->assertFalse($negative()['observation']['accepted']);
            config(['database.financial_trigger_metadata_routine' => true,
                'database.financial_close_worker_identity' => 'water_runtime@localhost']);
            $this->assertFalse($negative()['observation']['accepted']);
            config(['database.financial_close_worker_identity' => 'water_close@%']);
            $db->connection()->getPdo()->exec("SET SESSION time_zone = '+03:00'");
            try {
                $this->assertFalse($negative()['observation']['accepted']);
            } finally {
                $db->connection()->getPdo()->exec("SET SESSION time_zone = '+00:00'");
            }
            $this->assertFalse($negative()['observation']['accepted']);
            $db->setDefaultConnection('evidence_close');
            config(['database.financial_close_worker' => true]);
            $wrong = $envelopes;
            $wrong[0]['observation']['accepted'] = true;
            $tampered = $journal->consume($wrong, $context, $identities, $keys, time());
            $this->assertFalse($tampered['challenge_consumed']);
            $this->assertContains('privilege_evidence_signature_invalid', $tampered['issues']);
            foreach ([$journal, $second] as $verifier) {
                $result = $verifier->consume($envelopes, $context, $identities, $keys, time());
                $this->assertFalse($result['bundle_verified'], json_encode($result));
                $this->assertFalse($result['challenge_consumed']);
                $this->assertFalse($result['closure_authorized']);
                $this->assertContains('privilege_evidence_policy_rejected', $result['issues']);
            }
            // Successful capture and one-time consumption are covered with
            // real migrated tables and guards in FinancialFullSchemaIsolationTest.
            $this->assertSame(0, (int) $store->query('SELECT COUNT(*) FROM privilege_challenges WHERE consumed_at IS NOT NULL')->fetchColumn());
            $this->assertSame(0, (int) $db->table('financial_close_commands')->count());
            $this->assertSame(0, (int) $db->table('financial_period_closures')->count());
        } finally {
            $db->setDefaultConnection($default);
            foreach (['runtime', 'review', 'close'] as $role) $db->purge('evidence_'.$role);
            config($previous);
            unset($journal, $second, $store, $other);
            unlink($path);
        }
    }
}
