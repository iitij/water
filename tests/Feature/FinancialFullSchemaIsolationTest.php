<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\FinancialCloseCoordinator;
use App\Services\FinancialCloseProofSource;
use App\Services\FinancialGuardInventory;
use App\Services\FinancialTriggerMetadata;
use App\Services\FinancialWriteGate;
use App\Services\FinancialWriterCoverageDiagnostic;
use App\Support\FinancialClosePolicy;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Tests\TestCase;

/** Full migrated schema, real restricted accounts, synthetic proof only. */
final class FinancialFullSchemaIsolationTest extends TestCase
{
    public function test_restricted_workers_share_real_guards_and_close_coordinator_journal(): void
    {
        if (! app()->environment('testing') || getenv('WATER_QA_FULL_SCHEMA_ISOLATION') !== '1'
            || DB::getDriverName() !== 'mysql' || DB::getDatabaseName() !== 'water_test') {
            $this->markTestSkipped('Requires disposable full-schema isolation fixture.');
        }
        $db = app('db');
        $admin = $db->getDefaultConnection();
        $this->assertTrue(app(FinancialTriggerMetadata::class)->deploymentVerified());
        app(FinancialTriggerMetadata::class)->install();
        $this->assertTrue(app(FinancialTriggerMetadata::class)->deploymentVerified());
        $expected = app(FinancialGuardInventory::class)->inspect();
        $this->assertNotEmpty($expected);
        $this->assertNotContains(false, $expected, json_encode($expected));
        $this->assertDatabaseCount('financial_scopes', 0);
        DB::table('financial_scopes')->insert(['scope_key' => 'water', 'currency' => 'YER',
            'timezone' => 'Asia/Aden', 'mode' => 'ACTIVE', 'calendar_version' => 1, 'fence_epoch' => 10]);
        DB::table('financial_periods')->insert(['scope_key' => 'water', 'month' => '2026-11',
            'start_on' => '2026-11-01', 'next_on' => '2026-12-01', 'state' => 'OPEN', 'version' => 0]);
        $postingNow = new DateTimeImmutable('2026-11-25T08:30:00Z');
        $this->travelTo(\Carbon\Carbon::instance($postingNow));
        $actor = \App\Models\User::factory()->create(['role' => 'admin']);
        $actor->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
        $collector = \App\Models\User::factory()->create(['role' => 'admin']);
        $collector->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
        $receiver = \App\Models\User::factory()->create(['role' => 'admin']);
        $receiver->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
        $shortCollector = \App\Models\User::factory()->create(['role' => 'admin']);
        $shortCollector->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
        $surplusCollector = \App\Models\User::factory()->create(['role' => 'admin']);
        $surplusCollector->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
        $subscriber = \App\Models\Subscriber::create(['name' => 'Synthetic full schema subscriber',
            'square_id' => \App\Models\Square::create(['name' => 'Synthetic full schema square'])->id, 'status' => 'active']);
        \App\Models\Tariff::create(['name' => 'Synthetic tariff', 'unit_price' => '0.10', 'is_active' => true]);
        $meter = \App\Models\Meter::create(['subscriber_id' => $subscriber->id, 'unique_code' => 'QA-FULL-SCHEMA-METER']);
        $this->createMeasuredReading(['meter_id' => $meter->id, 'reading_date' => '2026-11-24',
            'period_start' => '2026-11-01', 'period_end' => '2026-11-24', 'previous_reading' => 0, 'current_reading' => 1]);
        $device = \App\Models\Device::create(['device_uuid' => 'qa-full-schema-front',
            'user_id' => $actor->id, 'last_seen_at' => $postingNow]);
        $issued = $actor->createToken('qa-front-activity');
        $token = $issued->accessToken;
        $treasuryReceiverToken = $receiver->createToken('qa-treasury-receiver')->plainTextToken;
        $collectorToken = $collector->createToken('qa-custody-collector')->plainTextToken;
        $surplusToken = $surplusCollector->createToken('qa-surplus-collector')->plainTextToken;
        $heldShortToken = $shortCollector->createToken('qa-held-shortage-collector')->plainTextToken;
        // Prove the independent authorization capability before giving any
        // atomic business routine permission to consume it. No runtime or
        // public route is enabled by this test.
        config(['database.connections.full_authorizer' => array_replace(config('database.connections.'.$admin), [
            'url' => null, 'username' => 'water_full_authorizer', 'password' => 'disposable_full_authorizer', 'timezone' => '+00:00',
        ])]);
        $permitPeriod = (int) DB::table('financial_periods')->where('month', '2026-11')->sole()->id;
        $permitPayload = '{"account":17,"reference":"QA-PERMIT","lines":[]}';
        $permitHash = hash('sha256', $permitPayload);
        $callPermit = static function (string $routine, array $args): void {
            $statement = DB::connection()->getPdo()->prepare('CALL '.$routine.'(?, ?, ?, ?, ?)');
            try {
                $statement->execute($args);
            } finally {
                $statement->closeCursor();
            }
        };
        try {
            $db->setDefaultConnection('full_authorizer');
            $ticket = app(\App\Services\FinancialOperationPermit::class)->issue((int) $actor->id,
                $permitPeriod, 'bank_statement_import', $permitPayload);
            $args = [$ticket, 'bank_statement_import', (int) $actor->id, $permitPeriod, $permitHash];
            try {
                DB::transaction(fn () => $callPermit('financial_consume_operation_permit', $args));
                $this->fail('Issuer could consume a permit.');
            } catch (\PDOException $error) {
                $this->assertSame(1370, (int) $error->errorInfo[1]);
            }
            $db->setDefaultConnection($admin);
            $this->assertDatabaseHas('financial_operation_permits', [
                'ticket_hash' => hash('sha256', $ticket), 'payload_hash' => $permitHash, 'consumed_at' => null,
            ]);
            foreach ([array_replace($args, [2 => (int) $collector->id]),
                array_replace($args, [4 => str_repeat('0', 64)])] as $wrong) {
                try {
                    DB::transaction(fn () => $callPermit('financial_consume_operation_permit', $wrong));
                    $this->fail('Mismatched permit consumed.');
                } catch (\PDOException $error) {
                    $this->assertSame(1644, (int) $error->errorInfo[1]);
                    $this->assertSame('Financial permit missing, expired, used or mismatched', $error->errorInfo[2]);
                }
            }
            DB::beginTransaction();
            try {
                $callPermit('financial_consume_operation_permit', $args);
                $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash', hash('sha256', $ticket))->sole()->consumed_at);
            } finally {
                DB::rollBack();
            }
            $this->assertDatabaseHas('financial_operation_permits', ['ticket_hash' => hash('sha256', $ticket), 'consumed_at' => null]);
            DB::transaction(fn () => $callPermit('financial_consume_operation_permit', $args));
            try {
                DB::transaction(fn () => $callPermit('financial_consume_operation_permit', $args));
                $this->fail('Used permit replayed.');
            } catch (\PDOException $error) {
                $this->assertSame(1644, (int) $error->errorInfo[1]);
                $this->assertSame('Financial permit missing, expired, used or mismatched', $error->errorInfo[2]);
            }
        } finally {
            $db->setDefaultConnection($admin);
            $db->purge('full_authorizer');
        }
        // The dedicated source verifier must not share the bank permit authority.
        config(['database.connections.full_refund_verifier' => array_replace(config('database.connections.'.$admin), [
            'url' => null, 'username' => 'water_full_refund_verifier', 'password' => 'disposable_full_refund_verifier', 'timezone' => '+00:00',
        ])]);
        $sourceTicket = bin2hex(random_bytes(32));
        $sourceArgs = [$sourceTicket, 'refund_source_attestation', (int) $actor->id, $permitPeriod, $permitHash];
        try {
            $db->setDefaultConnection('full_authorizer');
            try {
                DB::transaction(fn () => $callPermit('financial_issue_refund_source_permit', $sourceArgs));
                $this->fail('Bank authorizer could issue a source permit.');
            } catch (\PDOException $error) {
                $this->assertSame(1370, (int) $error->errorInfo[1]);
            }
            try {
                DB::transaction(fn () => $callPermit('financial_issue_operation_permit', $sourceArgs));
                $this->fail('Bank permit routine accepted source authority.');
            } catch (\PDOException $error) {
                $this->assertSame(1644, (int) $error->errorInfo[1]);
            }
            $db->setDefaultConnection('full_refund_verifier');
            $verifierSettings = [
                'database.financial_refund_verifier_worker' => true,
                'database.financial_refund_verifier_identity' => 'water_full_refund_verifier@%',
                'database.financial_runtime_identity' => 'water_full_runtime@%',
                'database.financial_review_worker_identity' => 'water_full_review@%',
                'database.financial_close_worker_identity' => 'water_full_close@%',
                'database.financial_bank_authorizer_identity' => 'water_full_authorizer@%',
                'database.financial_bank_executor_identity' => 'water_full_bank_executor@%',
            ];
            $priorVerifierSettings = [];
            foreach ($verifierSettings as $key => $value) $priorVerifierSettings[$key] = config($key);
            config($verifierSettings);
            try {
                $issuer = app(\App\Services\RefundSourcePermitIssuer::class);
                $connection = $issuer->enter();
                $sourceTicket = DB::transaction(fn () => $issuer->issueLocked($connection, (int) $actor->id, $permitPeriod, $permitPayload));
                $sourceArgs[0] = $sourceTicket;
                [$birthTicket,$birthPayload]=DB::transaction(function () use ($issuer,$connection,$actor,$subscriber): array {
                    $document=app(\App\Services\SubscriberBirthPermitIssuer::class)->locked($actor,[
                        'square_id'=>$subscriber->square_id,'name'=>'QA isolated subscriber birth','status'=>'active',
                        'sync_uuid'=>'7df766a1-6be4-4c48-866b-134a39e74d42'],$connection);
                    $payload=\App\Services\CashRefundPermitIssuer::payload($document);
                    return [$issuer->issueLocked($connection,(int)$actor->id,$document['period_id'],$payload,'subscriber_birth'),$payload];
                });
            } finally {
                config($priorVerifierSettings);
            }
            foreach (['financial_issue_operation_permit', 'financial_consume_operation_permit'] as $routine) {
                try {
                    DB::transaction(fn () => $callPermit($routine, $sourceArgs));
                    $this->fail('Source verifier obtained other permit authority.');
                } catch (\PDOException $error) {
                    $this->assertSame(1370, (int) $error->errorInfo[1]);
                }
            }
            $db->setDefaultConnection($admin);
            $this->assertDatabaseHas('financial_operation_permits', [
                'ticket_hash' => hash('sha256', $sourceTicket), 'operation_type' => 'refund_source_attestation', 'consumed_at' => null,
            ]);
            foreach ([array_replace($sourceArgs, [1 => 'bank_statement_import']),
                array_replace($sourceArgs, [4 => str_repeat('0', 64)])] as $wrong) {
                try {
                    DB::transaction(fn () => $callPermit('financial_consume_operation_permit', $wrong));
                    $this->fail('Source permit accepted a different operation or payload.');
                } catch (\PDOException $error) {
                    $this->assertSame(1644, (int) $error->errorInfo[1]);
                }
            }
            DB::beginTransaction();
            try {
                $callPermit('financial_consume_operation_permit', $sourceArgs);
                $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash', hash('sha256', $sourceTicket))->sole()->consumed_at);
            } finally {
                DB::rollBack();
            }
            $this->assertDatabaseHas('financial_operation_permits', ['ticket_hash' => hash('sha256', $sourceTicket), 'consumed_at' => null]);
            DB::transaction(fn () => $callPermit('financial_consume_operation_permit', $sourceArgs));
            try {
                DB::transaction(fn () => $callPermit('financial_consume_operation_permit', $sourceArgs));
                $this->fail('Source permit replayed.');
            } catch (\PDOException $error) {
                $this->assertSame(1644, (int) $error->errorInfo[1]);
            }
        } finally {
            $db->setDefaultConnection($admin);
            $db->purge('full_refund_verifier');
            $db->purge('full_authorizer');
        }
        $settings = ['database.financial_runtime_identity' => 'water_full_runtime@%',
            'database.financial_reader_identity' => 'water_full_reader@%',
            'database.financial_review_worker_identity' => 'water_full_review@%',
            'database.financial_close_worker_identity' => 'water_full_close@%',
            'database.financial_trigger_metadata_routine' => true,
            'database.financial_close_worker' => false, 'database.financial_review_worker' => false];
        $previous = [];
        foreach ($settings as $key => $value) $previous[$key] = config($key);
        config($settings);
        foreach (['runtime', 'review', 'close', 'reader', 'front'] as $role) {
            config(['database.connections.full_'.$role => array_replace(config('database.connections.'.$admin), [
                'url' => null, 'username' => 'water_full_'.$role, 'password' => 'disposable_full_'.$role,
                'timezone' => '+00:00',
            ])]);
        }
        $use = static function (string $role) use ($db): void {
            $db->setDefaultConnection('full_'.$role);
            config(['database.financial_close_worker' => $role === 'close',
                'database.financial_review_worker' => $role === 'review']);
        };
        $deny = function (string $sql): void {
            try {
                DB::unprepared($sql);
                $this->fail('Prohibited DML accepted: '.$sql);
            } catch (QueryException $error) {
                $this->assertContains((int) ($error->errorInfo[1] ?? 0), [1142, 1143], $sql);
            }
        };
        $now = new DateTimeImmutable('2026-12-01T00:00:00+03:00');
        try {
            $use('runtime');
            foreach (['financial_issue_operation_permit', 'financial_consume_operation_permit', 'financial_issue_refund_source_permit'] as $routine) {
                try {
                    DB::transaction(fn () => $callPermit($routine, $args));
                    $this->fail('Posting identity gained direct permit routine access.');
                } catch (\PDOException $error) {
                    $this->assertSame(1370, (int) $error->errorInfo[1]);
                }
            }
            $deny('INSERT INTO financial_operation_permits (ticket_hash) SELECT ticket_hash FROM financial_operation_permits WHERE 1 = 0');
            $deny('UPDATE financial_operation_permits SET consumed_at = NULL WHERE 1 = 0');
            $deny('DELETE FROM financial_operation_permits WHERE 1 = 0');
            $use('reader');
            $readerPolicy = app(\App\Services\FinancialNonWriterPrivileges::class);
            $writers = ['water_full_runtime@%', 'water_full_review@%', 'water_full_close@%'];
            $this->assertSame(['accepted' => true, 'issues' => []], $readerPolicy->inspect('water_full_reader@%', $writers));
            $this->artisan('financial:database-preflight', ['--reader' => true])->assertExitCode(0);
            $this->artisan('financial:database-preflight', ['--runtime' => true, '--reader' => true])->assertExitCode(1);
            $this->assertFalse($readerPolicy->inspect('water_full_runtime@%', $writers)['accepted']);
            $this->assertDatabaseCount('financial_scopes', 1);
            // Exercise all base tables, not just a short list of financial
            // tables: the reader must not possess any direct mutation right.
            $tables = DB::select("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'");
            $this->assertNotEmpty($tables);
            foreach ($tables as $table) {
                $name = $table->TABLE_NAME;
                $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_]+\z/', $name);
                $column = DB::selectOne('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION LIMIT 1', [$name])->COLUMN_NAME;
                $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_]+\z/', $column);
                $name = chr(96).$name.chr(96);
                $column = chr(96).$column.chr(96);
                $deny("INSERT INTO {$name} ({$column}) SELECT {$column} FROM {$name} WHERE 1 = 0");
                $deny("UPDATE {$name} SET {$column} = {$column} WHERE 1 = 0");
                $deny("DELETE FROM {$name} WHERE 1 = 0");
            }
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    fn () => $this->fail('Read-only identity reached financial mutation callback.'));
                $this->fail('Read-only identity entered financial gate.');
            } catch (DomainException $error) {
                $this->assertSame('financial_gate_writer_identity_unverified', $error->getMessage());
            }
            $this->assertSame(0, DB::transactionLevel());
            $use('front');
            $this->assertSame(['accepted' => true, 'issues' => []],
                $readerPolicy->inspect('water_full_front@%', $writers, true));
            $this->assertFalse($readerPolicy->inspect('water_full_front@%', $writers)['accepted']);
            $this->assertSame(1, DB::table('devices')->where('id', $device->id)
                ->update(['last_seen_at' => '2026-11-25 09:00:00', 'updated_at' => '2026-11-25 09:00:00']));
            $this->assertSame(1, DB::table('personal_access_tokens')->where('id', $token->id)
                ->update(['last_used_at' => '2026-11-25 09:00:00', 'updated_at' => '2026-11-25 09:00:00']));
            // Exercise the actual API middleware and Sanctum, not merely
            // a hand-written timestamp UPDATE. The reader cannot elevate.
            $this->getJson('/api/me', ['Authorization' => 'Bearer '.$issued->plainTextToken,
                'X-Device-Id' => $device->device_uuid])->assertOk()->assertJsonPath('user.id', $actor->id);
            $this->assertDatabaseHas('devices', ['id' => $device->id,
                'last_seen_at' => '2026-11-25 08:30:00', 'revoked_at' => null]);
            $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->id,
                'last_used_at' => '2026-11-25 08:30:00']);
            app('auth')->forgetGuards();
            // In bound mode, an unspecified HTTP role cannot dispatch any
            // route, even when the real PDO has posting rights and a token.
            config(['database.financial_test_http_process_boundary' => true]);
            try {
                $headers = ['Authorization' => 'Bearer '.$issued->plainTextToken,
                    'X-Device-Id' => $device->device_uuid];
                $use('runtime');
                $this->getJson('/api/me', $headers)->assertStatus(503);
                $this->postJson('/api/payments', [], $headers)->assertStatus(503);
                $this->getJson('/admin', $headers)->assertStatus(503);
                foreach (['review', 'close'] as $role) {
                    $use($role);
                    $this->getJson('/api/me', $headers)->assertStatus(503);
                    $this->postJson('/api/payments', [], $headers)->assertStatus(503);
                }
                $use('runtime');
                config(['database.financial_front_read_worker' => true,
                    'database.financial_front_read_identity' => 'water_full_front@%',
                    'database.financial_http_write_worker' => true]);
                $this->postJson('/api/payments', [], $headers)->assertStatus(503);
                config(['database.financial_http_write_worker' => false]);
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                        fn () => $this->fail('Reader role entered gate on runtime PDO.'));
                    $this->fail('Reader process reached gate.');
                } catch (DomainException $error) {
                    $this->assertSame('financial_gate_writer_identity_unverified', $error->getMessage());
                }
                $this->assertSame(0, DB::transactionLevel());
            } finally {
                config(['database.financial_test_http_process_boundary' => false,
                    'database.financial_front_read_worker' => false,
                    'database.financial_front_read_identity' => null,
                    'database.financial_http_write_worker' => false]);
                $use('front');
                app('auth')->forgetGuards();
            }
            // Opt-in front worker must admit only reviewed reads and reject
            // other requests before dispatch, even with a valid user token.
            config(['database.financial_front_read_worker' => true,
                'database.financial_front_read_identity' => 'water_full_front@%']);
            try {
                $headers = ['Authorization' => 'Bearer '.$issued->plainTextToken,
                    'X-Device-Id' => $device->device_uuid];
                $this->getJson('/api/me', $headers)->assertOk()->assertJsonPath('user.id', $actor->id);
                $this->getJson('/api/transactions', $headers)->assertOk();
                $this->postJson('/api/payments', [], $headers)->assertForbidden();
                $this->postJson('/api/refresh', [], $headers)->assertForbidden();
                $this->getJson('/api/settings', $headers)->assertForbidden();
                $this->getJson('/admin', $headers)->assertForbidden();
                $this->postJson('/api/me', ['_method' => 'GET'], $headers)->assertForbidden();
                // Wrong PDO is rejected even for allowed reads. Do not
                // silently switch to a writer account when a read fails.
                $use('runtime');
                $this->getJson('/api/me', $headers)->assertStatus(503);
            } finally {
                config(['database.financial_front_read_worker' => false,
                    'database.financial_front_read_identity' => null]);
                $use('front');
                app('auth')->forgetGuards();
            }
            $deny('UPDATE devices SET revoked_at = NULL WHERE 1 = 0');
            $deny('UPDATE devices SET user_id = user_id WHERE 1 = 0');
            $deny('UPDATE personal_access_tokens SET abilities = abilities WHERE 1 = 0');
            $deny('UPDATE personal_access_tokens SET token = token WHERE 1 = 0');
            $deny('DELETE FROM personal_access_tokens WHERE 1 = 0');
            $deny('DELETE FROM devices WHERE 1 = 0');
            $deny('UPDATE users SET role = role WHERE 1 = 0');
            $deny('UPDATE invoices SET total_amount = total_amount WHERE 1 = 0');
            $deny('INSERT INTO financial_posting_operations (operation_uuid) SELECT operation_uuid FROM financial_posting_operations WHERE 1 = 0');
            $deny('UPDATE subscribers SET balance = balance WHERE 1 = 0');
            $deny('INSERT INTO subscribers (id) SELECT id FROM subscribers WHERE 1 = 0');
            try {
                DB::statement('CALL financial_create_subscriber(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$actor->id, $subscriber->square_id, 'QA denied front birth', null, null, 'active', null,
                        $postingNow->format('Y-m-d H:i:s'),null,null]);
                $this->fail('Front identity gained subscriber birth procedure access.');
            } catch (QueryException $error) {
                $this->assertSame(1370, (int) $error->errorInfo[1]);
            }
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    fn () => $this->fail('Front-read identity reached financial mutation callback.'));
                $this->fail('Front-read identity entered financial gate.');
            } catch (DomainException $error) {
                $this->assertSame('financial_gate_writer_identity_unverified', $error->getMessage());
            }
            $this->assertSame(0, DB::transactionLevel());
            foreach (['runtime', 'review', 'close'] as $role) {
                $use($role);
                $this->artisan('financial:database-preflight', ['--reader' => true])->assertExitCode(1);
                $report = app(FinancialWriterCoverageDiagnostic::class)->inspectConnectionPrivileges();
                $this->assertSame($role, $report['observed_role']);
                foreach (['--runtime', '--close-control', '--authority'] as $option) {
                    $this->artisan('financial:database-preflight', [$option => true])
                        ->assertExitCode($role === 'runtime' ? 0 : 1);
                }
                if ($role === 'runtime') {
                    $birthBefore = DB::table('subscribers')->orderBy('id')->get()->all();
                    DB::beginTransaction();
                    try {
                        $birthArgs=[(int)$actor->id,(int)$subscriber->square_id,'QA isolated subscriber birth',
                            null,null,'active',null,$postingNow->format('Y-m-d H:i:s'),$birthTicket,$birthPayload];
                        foreach ([array_replace($birthArgs,[0=>0]),array_replace($birthArgs,[8=>null]),
                            array_replace($birthArgs,[2=>'Altered subscriber identity']),$birthArgs] as $index=>$args) {
                            $statement=DB::connection()->getPdo()->prepare('CALL financial_create_subscriber(?,?,?,?,?,?,?,?,?,?)');
                            try {
                                $statement->execute($args);
                                if ($index!==3) $this->fail('Unauthorized subscriber birth accepted.');
                                $birthId=(int)$statement->fetchColumn();
                            } catch (\PDOException $error) {
                                if ($index===3) throw $error;
                                $this->assertSame(1644,(int)$error->errorInfo[1]);
                                $this->assertEquals($birthBefore,DB::table('subscribers')->orderBy('id')->get()->all());
                                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$birthTicket),'consumed_at'=>null]);
                            } finally {
                                $statement->closeCursor();
                            }
                        }
                        $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$birthTicket))->sole()->consumed_at);
                        $birth = \App\Models\Subscriber::query()->findOrFail($birthId);
                        $this->assertSame('0.00', (string) $birth->balance);
                        $this->assertSame((int) $subscriber->square_id, (int) $birth->square_id);
                        $this->assertSame('QA isolated subscriber birth', $birth->name);
                        $this->assertNotNull($birth->created_at);
                        $this->assertFalse($birth->transactions()->exists());
                        $this->assertDatabaseHas('financial_operation_permits',[
                            'subscriber_birth_uuid'=>'7df766a1-6be4-4c48-866b-134a39e74d42','subscriber_birth_id'=>$birthId]);
                        $replay=DB::connection()->getPdo()->prepare('CALL financial_create_subscriber(?,?,?,?,?,?,?,?,?,?)');
                        try {
                            $replay->execute(array_replace($birthArgs,[8=>null]));
                            $row=$replay->fetch(\PDO::FETCH_ASSOC);
                            $this->assertSame($birthId,(int)$row['id']);
                            $this->assertSame(1,(int)$row['replayed']);
                        } finally {
                            $replay->closeCursor();
                        }
                        $modified=json_decode($birthPayload,true,512,JSON_THROW_ON_ERROR);
                        $modified['arguments'][1]='Altered replay identity';
                        $replay=DB::connection()->getPdo()->prepare('CALL financial_create_subscriber(?,?,?,?,?,?,?,?,?,?)');
                        try {
                            $replay->execute(array_replace($birthArgs,[2=>'Altered replay identity',8=>null,
                                9=>\App\Services\CashRefundPermitIssuer::payload($modified)]));
                            $this->fail('Altered subscriber replay accepted.');
                        } catch (\PDOException $error) {
                            $this->assertSame(1644,(int)$error->errorInfo[1]);
                            $this->assertSame('Subscriber birth replay mismatch',$error->errorInfo[2]);
                        } finally {
                            $replay->closeCursor();
                        }
                        $this->assertSame(count($birthBefore)+1,DB::table('subscribers')->count());
                    } finally {
                        DB::rollBack();
                    }
                    $this->assertEquals($birthBefore, DB::table('subscribers')->orderBy('id')->get()->all());
                    $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$birthTicket),'consumed_at'=>null]);
                    $identity = config('database.financial_runtime_identity');
                    try {
                        foreach ([null, 'different_runtime@%'] as $invalidIdentity) {
                            config(['database.financial_runtime_identity' => $invalidIdentity]);
                            $inventory = DB::transaction(fn () => app(FinancialWriterCoverageDiagnostic::class)->inspect());
                            $this->assertFalse($inventory['runtime_grant_allowlist_accepted']);
                            $this->assertSame('runtime_grants_unverifiable', $inventory['raw_sql_exclusivity_blocker']);
                            $this->assertFalse($inventory['raw_sql_exclusivity_verified']);
                            $this->assertFalse($inventory['closure_authorized']);
                            $this->assertFalse($inventory['runtime_close_control_write_isolated']);
                            $this->assertFalse($inventory['runtime_review_document_write_isolated']);
                            $this->assertFalse($inventory['runtime_append_only_write_isolated']);
                            $this->assertFalse($inventory['runtime_authority_write_isolated']);
                            $this->assertContains($invalidIdentity === null ? 'runtime_identity_missing' : 'runtime_identity_mismatch',
                                $inventory['runtime_grant_issues']);
                            foreach (['--runtime', '--close-control', '--authority'] as $option) {
                                $this->artisan('financial:database-preflight', [$option => true])->assertExitCode(1);
                            }
                        }
                    } finally {
                        config(['database.financial_runtime_identity' => $identity]);
                    }
                }
                $this->assertTrue($report[$role]['accepted'], json_encode($report));
                $this->artisan('financial:database-preflight', ['--append-only' => true])
                    ->assertExitCode($role === 'runtime' ? 0 : 1);
                if ($role === 'runtime') {
                    $this->assertTrue($report[$role]['posting_manifest_accepted'], json_encode($report));
                    $this->assertSame([], $report[$role]['posting_manifest_issues']);
                    $deny('UPDATE squares SET id = id WHERE 1 = 0');
                    $deny('INSERT INTO meters (id) SELECT id FROM meters WHERE 1 = 0');
                    $deny('INSERT INTO payments (id) SELECT id FROM payments WHERE 1 = 0');
                    $deny('INSERT INTO invoices (id) SELECT id FROM invoices WHERE 1 = 0');
                    $deny('INSERT INTO readings (id) SELECT id FROM readings WHERE 1 = 0');
                    $deny('UPDATE readings SET invoice_id = invoice_id WHERE 1 = 0');
                    $deny('UPDATE readings SET image_path = image_path WHERE 1 = 0');
                    $deny('UPDATE invoices SET amount_paid = amount_paid WHERE 1 = 0');
                    $deny('UPDATE invoices SET status = status WHERE 1 = 0');
                    $deny('INSERT INTO invoice_items (id) SELECT id FROM invoice_items WHERE 1 = 0');
                    $deny('INSERT INTO invoice_tariff_lines (id) SELECT id FROM invoice_tariff_lines WHERE 1 = 0');
                    $deny('UPDATE payments SET void_requested_at = void_requested_at WHERE 1 = 0');
                    $deny('UPDATE payments SET voided_at = voided_at WHERE 1 = 0');
                    foreach (['id', 'subscriber_id', 'initial_reading', 'unique_code', 'removed_at', 'balance', 'updated_at'] as $column) {
                        $deny("UPDATE meters SET {$column} = {$column} WHERE 1 = 0");
                    }
                    foreach (['id', 'name', 'square_id', 'subscription_start_date', 'balance', 'updated_at'] as $column) {
                        $deny("UPDATE subscribers SET {$column} = {$column} WHERE 1 = 0");
                    }
                    foreach (['period', 'kind', 'last_number'] as $column) {
                        $deny("UPDATE document_sequences SET {$column} = {$column} WHERE 1 = 0");
                    }
                    $deny('INSERT INTO document_sequences (kind, period, last_number) SELECT kind, period, last_number FROM document_sequences WHERE 1 = 0');
                    foreach (['id', 'user_id', 'square_id', 'session_date', 'opening_amount', 'opened_at', 'opening_notes', 'created_at'] as $column) {
                        $deny("UPDATE cash_sessions SET {$column} = {$column} WHERE 1 = 0");
                    }
                    foreach (['noncash_collection_claims', 'late_receipt_reviews'] as $evidenceTable) {
                        $deny("INSERT INTO {$evidenceTable} (id) SELECT id FROM {$evidenceTable} WHERE 1 = 0");
                        foreach (['id', 'sync_uuid', 'subscriber_id', 'invoice_id', 'payment_method', 'notes', 'created_at',
                            'status', 'payment_id', 'decided_by', 'decided_at', 'updated_at'] as $column) {
                            $deny("UPDATE {$evidenceTable} SET {$column} = {$column} WHERE 1 = 0");
                        }
                    }
                    $deny('UPDATE noncash_collection_claims SET amount_minor = amount_minor WHERE 1 = 0');
                    $deny('UPDATE late_receipt_reviews SET amount = amount WHERE 1 = 0');
                    foreach (['invoices' => ['id', 'subscriber_id', 'meter_id', 'bill_number', 'bill_date', 'billing_period_start', 'billing_period_end', 'total_amount', 'consumption_fee', 'notes', 'retired_meter_id', 'deleted_at'],
                        'payments' => ['id', 'subscriber_id', 'meter_id', 'invoice_id', 'user_id', 'receipt_number', 'amount', 'payment_date', 'payment_method', 'reference_number', 'sync_uuid', 'cash_session_id', 'notes', 'retired_meter_id', 'deleted_at']] as $documentTable => $immutableColumns) {
                        foreach ($immutableColumns as $column) {
                            $deny("UPDATE {$documentTable} SET {$column} = {$column} WHERE 1 = 0");
                        }
                    }
                    foreach (['id', 'meter_id', 'reading_date', 'actual_reading_date', 'previous_reading', 'current_reading',
                        'consumption_units', 'created_by', 'period_start', 'period_end', 'period_basis', 'submitted_period_start',
                        'submitted_period_end', 'sync_uuid', 'retired_meter_id', 'retired_meter_code', 'deleted_at', 'created_at'] as $column) {
                        $deny("UPDATE readings SET {$column} = {$column} WHERE 1 = 0");
                    }
                    $deny('INSERT INTO cash_sessions (id) SELECT id FROM cash_sessions WHERE 1 = 0');
                    $deny('UPDATE cash_sessions SET state = state WHERE 1 = 0');
                    $deny('INSERT INTO cash_session_fundings (id) SELECT id FROM cash_session_fundings WHERE 1 = 0');
                    $deny('UPDATE transactions SET id = id WHERE 1 = 0');
                    $deny('INSERT INTO treasury_accounts (id) SELECT id FROM treasury_accounts WHERE 1 = 0');
                    $deny('INSERT INTO treasury_transfers (id) SELECT id FROM treasury_transfers WHERE 1 = 0');
                    $deny('INSERT INTO treasury_transfer_receipts (id) SELECT id FROM treasury_transfer_receipts WHERE 1 = 0');
                    $deny('INSERT INTO cash_handovers (id) SELECT id FROM cash_handovers WHERE 1 = 0');
                    foreach (['custody_shortage_recoveries','treasury_cash_counts','treasury_cash_count_reviews','treasury_cash_adjustments'] as $table) {
                        $deny("INSERT INTO {$table} (id) SELECT id FROM {$table} WHERE 1 = 0");
                    }
                    foreach (['treasury_held_cash_liabilities' => 'id', 'treasury_held_cash_assignments' => 'operation_uuid',
                        'treasury_held_cash_payout_authorizations' => 'operation_uuid', 'treasury_held_cash_payout_cancellations' => 'operation_uuid',
                        'treasury_held_cash_payouts' => 'operation_uuid', 'treasury_held_cash_credits' => 'id'] as $table => $column) {
                        $deny("INSERT INTO {$table} ({$column}) SELECT {$column} FROM {$table} WHERE 1 = 0");
                    }
                    $deny('INSERT INTO treasury_postings (id) SELECT id FROM treasury_postings WHERE 1 = 0');
                    $deny('INSERT INTO transactions (id) SELECT id FROM transactions WHERE 1 = 0');
                    $deny('INSERT INTO payment_refunds (id) SELECT id FROM payment_refunds WHERE 1 = 0');
                    $deny('INSERT INTO payment_account_transfers (id) SELECT id FROM payment_account_transfers WHERE 1 = 0');
                    $this->assertTrue($report[$role]['append_only_write_isolated'], json_encode($report));
                    foreach (['financial_posting_operations', 'financial_posting_events', 'treasury_postings',
                        'payment_allocation_revisions', 'payment_allocations', 'cash_session_fundings', 'cash_handovers',
                        'treasury_transfer_receipts', 'custody_shortage_recoveries',
                        'treasury_held_cash_liabilities', 'treasury_held_cash_assignments',
                        'treasury_held_cash_payout_authorizations', 'treasury_held_cash_payout_cancellations',
                        'treasury_held_cash_payouts', 'treasury_held_cash_credits',
                        'held_cash_release_proposals', 'held_cash_release_withdrawals',
                        'held_cash_release_journal', 'held_cash_shadow_reinstatements',
                        'payment_refunds', 'payment_account_transfers',
                        'invoice_items', 'invoice_tariff_lines', 'audit_events', 'treasury_transfers', 'treasury_cash_counts', 'treasury_cash_count_reviews', 'treasury_cash_adjustments', 'bank_statements', 'bank_statement_lines', 'bank_statement_matches', 'treasury_bank_fees',
                        'treasury_bank_collections', 'treasury_late_cash_receipts', 'treasury_accounts'] as $table) {
                        $column = match ($table) {
                            'financial_posting_operations', 'treasury_held_cash_assignments',
                            'treasury_held_cash_payout_authorizations', 'treasury_held_cash_payout_cancellations',
                            'treasury_held_cash_payouts', 'held_cash_release_proposals' => 'operation_uuid',
                            'held_cash_release_withdrawals' => 'proposal_uuid',
                            'invoice_tariff_lines' => 'invoice_id',
                            default => 'id',
                        };
                        $deny("UPDATE {$table} SET {$column} = {$column} WHERE 1 = 0");
                        $deny("DELETE FROM {$table} WHERE 1 = 0");
                    }
                    $this->assertTrue($report[$role]['authority_write_isolated'], json_encode($report));
                    foreach (['users' => 'id', 'roles' => 'id', 'permissions' => 'id',
                        'model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id',
                        'role_has_permissions' => 'role_id', 'personal_access_tokens' => 'id',
                        'devices' => 'id', 'settings' => 'id', 'tariffs' => 'id'] as $table => $column) {
                        $deny("INSERT INTO {$table} ({$column}) SELECT {$column} FROM {$table} WHERE 1 = 0");
                        $deny("UPDATE {$table} SET {$column} = {$column} WHERE 1 = 0");
                        $deny("DELETE FROM {$table} WHERE 1 = 0");
                    }
                    $deny('DELETE FROM transactions WHERE 1 = 0');
                    foreach (['invoices', 'payments', 'cash_sessions', 'late_receipt_reviews',
                        'noncash_collection_claims'] as $table) {
                        $deny("DELETE FROM {$table} WHERE 1 = 0");
                    }
                }
                $this->assertSame($expected, app(FinancialGuardInventory::class)->inspect());
                if ($role !== 'close') {
                    $deny('UPDATE financial_scopes SET fence_epoch = fence_epoch WHERE 1 = 0');
                    $deny('UPDATE financial_periods SET version = version WHERE 1 = 0');
                    $deny('INSERT INTO financial_close_commands (command_uuid) SELECT command_uuid FROM financial_close_commands WHERE 1 = 0');
                    $deny('INSERT INTO financial_period_closures (period_id) SELECT period_id FROM financial_period_closures WHERE 1 = 0');
                }
                if ($role !== 'review') {
                    foreach (['financial_carry_terms', 'financial_carry_reviews',
                        'custody_recoverable_proposals', 'custody_recoverable_approvals'] as $table) {
                        $deny("DELETE FROM {$table} WHERE 1 = 0");
                        $deny("INSERT INTO {$table} (id) SELECT id FROM {$table} WHERE 1 = 0");
                    }
                }
                if ($role !== 'runtime') {
                    $deny('UPDATE subscribers SET id = id WHERE 1 = 0');
                    $deny('DELETE FROM treasury_postings WHERE 1 = 0');
                }
            }

            $proof = new class implements FinancialCloseProofSource {
                public ?array $recordedSnapshot = null;
                public ?string $predecessorHash = null;
                public function authorize(string $scope, string $capability, int $actorId): bool
                { return $scope === 'water' && in_array($actorId, [1, 2, 3], true); }
                public function evidence(string $action, array $period, int $actorId): array
                {
                    $h = $this->predecessorHash ?? str_repeat('a', 64);
                    $m = $this->recordedSnapshot['manifest_hash'] ?? str_repeat('b', 64);
                    return ['facts' => ['predecessor_verified' => true, 'predecessor_hash' => $h,
                        'writers_drained' => true, 'coverage_verified' => true,
                        'no_unexplained_variance' => true, 'carry_evidence_verified' => true,
                        'manifest_hash' => $m, 'snapshot_verified' => true,
                        'snapshot_hash' => $period['attempt']['prepared']['hash'] ?? null,
                        'persisted_effects_verified' => true],
                        'snapshot' => $this->recordedSnapshot ?? ['manifest_hash' => $m,
                            'coverage' => array_fill_keys(['allocation', 'bank', 'cash', 'custody',
                                'liability', 'recoverable', 'subscriber', 'transit'], true),
                            'rows' => [
                                ['sector' => 'subscriber', 'key' => 'S1', 'opening' => -10025,
                                    'movement' => 0, 'closing' => -10025, 'source_hash' => $h],
                                ['sector' => 'subscriber', 'key' => 'S2', 'opening' => 10025,
                                    'movement' => 0, 'closing' => 10025, 'source_hash' => $h],
                            ], 'carries' => []]];
                }
            };
            $coordinator = new FinancialCloseCoordinator(new FinancialClosePolicy(), $proof);
            $uuid = '11111111-1111-4111-8111-111111111111';
            $freeze = ['uuid' => $uuid, 'version' => 0, 'reason' => 'Synthetic full schema QA'];
            $use('runtime');
            app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25',
                new DateTimeImmutable('2026-11-25T08:30:00Z'), function (array $context): void {
                    $this->assertSame(10, $context['epoch']);
                });
            // Actual restricted workers may never register synthetic or
            // unsupported source/leg families, even with a live gate.
            foreach ([
                ['source_type' => 'unsupported_source', 'leg' => 'subscriber'],
                ['source_type' => 'ledger_transaction', 'leg' => 'treasury'],
                ['source_type' => 'held_cash_payout', 'leg' => 'unidentified_liability'],
            ] as $unsupported) {
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                        fn (array $context) => app(\App\Services\FinancialPostingRegistry::class)->record(
                            $context, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', [
                                $unsupported + ['source_id' => '1', 'amount_minor' => 100,
                                    'currency' => 'YER', 'source_hash' => str_repeat('a', 64)],
                            ], $postingNow));
                    $this->fail('Unsupported registry source family accepted by real worker.');
                } catch (DomainException $error) {
                    $this->assertSame('posting_source_family_unverified', $error->getMessage());
                }
                $this->assertDatabaseCount('financial_posting_operations', 0);
                $this->assertDatabaseCount('financial_posting_events', 0);
                $this->assertSame(0, DB::transactionLevel());
            }
            // A close worker cannot masquerade as a posting worker even
            // if its caller disables the close flag or swaps the default PDO.
            $probeGate = app(FinancialWriteGate::class);
            $probe = fn () => $probeGate->withinOpenPeriod('water', '2026-11-25', $postingNow,
                fn () => $this->fail('Wrong account admitted to writer gate.'));
            $use('close');
            try {
                $probe();
                $this->fail('Close process entered writer gate.');
            } catch (DomainException $error) {
                $this->assertSame('financial_gate_close_worker_forbidden', $error->getMessage());
            }
            config(['database.financial_close_worker' => false]);
            try {
                $probe();
                $this->fail('Close identity masqueraded as runtime.');
            } catch (DomainException $error) {
                $this->assertSame('financial_gate_writer_identity_unverified', $error->getMessage());
            }
            $use('runtime');
            // Missing, malformed and aliased identities cannot authorize a
            // real runtime account. Only disposable testing may be unbound.
            $identityKeys = ['database.financial_runtime_identity', 'database.financial_review_worker_identity',
                'database.financial_close_worker_identity'];
            $identityConfig = array_intersect_key($settings, array_flip($identityKeys));
            $originalEnvironment = app()->environment();
            try {
                foreach ([
                    ['database.financial_review_worker_identity' => null],
                    ['database.financial_close_worker_identity' => 'water_full_runtime@localhost'],
                    ['database.financial_runtime_identity' => false],
                    array_fill_keys($identityKeys, null),
                ] as $invalid) {
                    config(array_replace($identityConfig, $invalid));
                    app()->instance('env', 'staging');
                    try {
                        $probe();
                        $this->fail('Incomplete or aliased writer identities accepted.');
                    } catch (DomainException $error) {
                        $this->assertSame('financial_gate_writer_identity_unverified', $error->getMessage());
                    }
                    $this->assertSame(0, DB::transactionLevel());
                }
            } finally {
                config($identityConfig);
                app()->instance('env', $originalEnvironment);
            }
            $beforeProbeBalance = DB::table('subscribers')->where('id', $subscriber->id)->sole();
            try {
                DB::statement("SET SESSION time_zone = '+03:00'");
                $utcReport = app(\App\Services\RuntimeDatabasePrivileges::class)->inspect();
                $this->assertFalse($utcReport['accepted']);
                $this->assertContains('runtime_utc_session_required', $utcReport['issues']);
                $this->artisan('financial:database-preflight', ['--append-only' => true])->assertExitCode(1);
                try {
                    $probe();
                    $this->fail('Non-UTC runtime entered the financial gate.');
                } catch (DomainException $error) {
                    $this->assertSame('financial_gate_writer_identity_unverified', $error->getMessage());
                }
                $this->assertSame(0, DB::transactionLevel());
            } finally {
                DB::statement("SET SESSION time_zone = '+00:00'");
            }
            try {
                $probeGate->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function () use ($subscriber): void {
                        app(\App\Services\TransactionService::class)->updateSubscriberBalance($subscriber);
                        DB::statement("SET SESSION time_zone = '+03:00'");
                    });
                $this->fail('Session timezone drift was accepted at commit.');
            } catch (DomainException $error) {
                $this->assertSame('financial_gate_writer_identity_unverified', $error->getMessage());
            } finally {
                DB::statement("SET SESSION time_zone = '+00:00'");
            }
            $this->assertEquals($beforeProbeBalance, DB::table('subscribers')->where('id', $subscriber->id)->sole());
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseCount('financial_posting_operations', 0);

            try {
                $probeGate->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function () use ($subscriber, $use): void {
                        app(\App\Services\TransactionService::class)->updateSubscriberBalance($subscriber);
                        $use('close');
                    });
                $this->fail('Connection substitution accepted.');
            } catch (DomainException $error) {
                $this->assertSame('financial_gate_transaction_changed', $error->getMessage());
            } finally {
                $use('runtime');
            }
            $this->assertEquals($beforeProbeBalance, DB::table('subscribers')->where('id', $subscriber->id)->sole());
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseCount('financial_posting_operations', 0);
            $deny('UPDATE tariff_catalog_locks SET marker = marker WHERE id = 1');
            $invoiceWriter = app(\App\Services\GatedInvoiceTransferWriter::class);
            $receiptWriter = app(\App\Services\GatedCashReceiptWriter::class);
            $invoiceUuid = '66666666-6666-4666-8666-666666666666';
            $receiptUuid = '77777777-7777-4777-8777-777777777777';
            $invoiceBefore = DB::table('invoices')->count();
            $detailsBefore = DB::table('invoice_tariff_lines')->count();
            $itemsBefore = DB::table('invoice_items')->count();
            $numbersBefore = DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all();
            $issuePeriod = (int) DB::table('financial_periods')->where('month','2026-11')->sole()->id;
            $beforeIssueLedger = DB::table('transactions')->count();
            $beforeIssueRegistry = DB::table('financial_posting_operations')->count();
            $beforeIssueReadings = DB::table('readings')->orderBy('id')->get()->all();
            $issueSettings = array_replace($verifierSettings, [
                'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                'database.financial_front_read_worker'=>false,
            ]);
            $issuePrior=[];
            foreach ($issueSettings as $key=>$value) $issuePrior[$key]=config($key);
            try {
                $db->setDefaultConnection('full_refund_verifier');
                config($issueSettings);
                app('auth')->forgetGuards();
                $issuerActor=\App\Models\User::findOrFail($actor->id);
                $this->actingAs($issuerActor,'sanctum');
                $issuer=app(\App\Services\InvoiceIssuePermitIssuer::class);
                $args=[$issuerActor,(int) $subscriber->id,(int) $meter->id,$invoiceUuid,null,null,null];
                $connection=app(\App\Services\RefundSourcePermitIssuer::class)->enter();
                $document=DB::transaction(fn ()=>$issuer->locked(...[...$args,$connection]));
                $issueAuthority=['permit'=>$issuer->prepare(...$args),
                    'payload'=>\App\Services\InvoiceIssuePermitIssuer::payload($document)];
                $this->assertSame(10,$document['total_minor']);
                $this->assertNotEmpty($document['tariff_lines']);
                try {
                    $issuer->prepare(...array_replace($args,[5=>[PHP_INT_MAX]]));
                    $this->fail('Independent issuer accepted a different reading set.');
                } catch (DomainException $error) {
                    $this->assertSame('invoice_issue_permit_readings',$error->getMessage());
                }
            } finally {
                $use('runtime');
                $db->purge('full_refund_verifier');
                config($issuePrior);
                app('auth')->forgetGuards();
            }
            DB::beginTransaction();
            try {
                $month='202611';
                $last=(int) (DB::table('document_sequences')->where('kind','INV')->where('period',$month)->value('last_number') ?? 0);
                $number='INV-'.$month.'-'.str_pad((string) ($last+1),4,'0',STR_PAD_LEFT);
                $ids = \App\Models\Reading::query()->where('meter_id',$meter->id)->where('is_invoiced',false)
                    ->orderBy('period_start')->orderBy('period_end')->orderBy('id')->pluck('id')->map(fn ($id)=>(int) $id)->all();
                $stmt=DB::connection()->getPdo()->prepare('CALL financial_issue_invoice_document(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $result=null;
                $rawArgs=[$issuePeriod,$subscriber->id,$meter->id,$number,'2026-11-25',null,
                    json_encode($ids,JSON_THROW_ON_ERROR),$postingNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                    $actor->id,$invoiceUuid,'null',null,$issueAuthority['permit'],$issueAuthority['payload']];
                foreach ([[12=>null,13=>null],[12=>str_repeat('0',64)]] as $invalid) {
                    try {
                        $stmt->execute(array_replace($rawArgs,$invalid));
                        $this->fail('Raw invoice issuance accepted missing or forged authority.');
                    } catch (\PDOException $error) {
                        $this->assertSame(1644,(int) $error->errorInfo[1]);
                    } finally {
                        $stmt->closeCursor();
                    }
                    $this->assertDatabaseCount('invoices',$invoiceBefore);
                    $this->assertEquals($numbersBefore,DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all());
                    $this->assertEquals($beforeIssueReadings,DB::table('readings')->orderBy('id')->get()->all());
                }
                try {
                    $stmt->execute(array_replace($rawArgs,[5=>'Changed invoice notes']));
                    $this->fail('Altered invoice issue request accepted.');
                } catch (\PDOException $error) {
                    $this->assertSame(1644,(int) $error->errorInfo[1]);
                    $this->assertSame('Invoice issuance independent permit mismatch',$error->errorInfo[2]);
                } finally {
                    $stmt->closeCursor();
                }
                $this->assertDatabaseCount('invoices',$invoiceBefore);
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$issueAuthority['permit']),'consumed_at'=>null]);
                try {
                    $stmt->execute($rawArgs);
                    do {
                        if ($stmt->columnCount()>0) foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                            if (isset($row['atomic_invoice_id'])) $result=$row;
                        }
                    } while ($stmt->nextRowset());
                } finally {
                    $stmt->closeCursor();
                }
                $this->assertGreaterThan(0,(int) ($result['atomic_invoice_id'] ?? 0));
                $this->assertDatabaseHas('financial_posting_operations',['operation_uuid'=>$invoiceUuid]);
                $this->assertDatabaseHas('transactions',['reference_type'=>\App\Models\Invoice::class,
                    'reference_id'=>$result['atomic_invoice_id'],'type'=>'invoice','amount'=>'-0.10']);
                $this->assertSame(count($ids),DB::table('readings')->where('invoice_id',$result['atomic_invoice_id'])->where('is_invoiced',true)->count());
                $this->assertDatabaseHas('audit_events',['event'=>'financial.invoice_issued','entity_id'=>(string) $result['atomic_invoice_id']]);
            } finally {
                DB::rollBack();
            }
            $this->assertDatabaseCount('transactions',$beforeIssueLedger);
            $this->assertDatabaseCount('financial_posting_operations',$beforeIssueRegistry);
            $this->assertEquals($beforeIssueReadings,DB::table('readings')->orderBy('id')->get()->all());
            $this->assertDatabaseCount('invoices', $invoiceBefore);
            $this->assertDatabaseCount('invoice_tariff_lines', $detailsBefore);
            $this->assertDatabaseCount('invoice_items', $itemsBefore);
            $this->assertEquals($numbersBefore, DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all());
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$issueAuthority['permit']),'consumed_at'=>null]);
            $invoice = $invoiceWriter->issue($actor, (int) $subscriber->id, (int) $meter->id, $invoiceUuid, $postingNow,
                permit:$issueAuthority['permit']);
            $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$issueAuthority['permit']))->sole()->consumed_at);
            $this->assertTrue($invoice['registry_created']);
            $this->assertSame('0.10', $invoice['invoice']->total_amount);
            // Create one receipt through the actual dedicated HTTP writer
            // and replay through a different supported entrypoint.
            // A different privileged account must not substitute for the
            // authenticated actor, and an absent HTTP actor must be rejected.
            $resolver = request()->getUserResolver();
            config(['database.financial_http_write_worker' => true]);
            try {
                request()->setUserResolver(fn () => $actor);
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function () use ($actor, $collector): void {
                        $this->assertSame($actor->id, \App\Services\FinancialActorBoundary::lock($actor)->id);
                        try {
                            \App\Services\FinancialActorBoundary::lock($collector);
                            $this->fail('Authenticated actor substituted by another privileged account.');
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                            $this->assertSame(403, $error->getStatusCode());
                        }
                    });
                request()->setUserResolver(fn () => null);
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function () use ($actor): void {
                        try {
                            \App\Services\FinancialActorBoundary::lock($actor);
                            $this->fail('Unauthenticated HTTP financial actor accepted.');
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                            $this->assertSame(403, $error->getStatusCode());
                        }
                    });
                $this->assertSame(0, DB::transactionLevel());
            } finally {
                request()->setUserResolver($resolver);
                config(['database.financial_http_write_worker' => false]);
            }
            config(['database.financial_http_write_worker' => true]);
            app('auth')->forgetGuards();
            try {
                $headers = ['Authorization' => 'Bearer '.$issued->plainTextToken,
                    'X-Device-Id' => $device->device_uuid];
                $payload = ['subscriber_id' => $subscriber->id, 'invoice_id' => $invoice['invoice']->id, 'amount' => '0.04',
                    'payment_method' => 'cash', 'payment_date' => '2026-11-25', 'sync_uuid' => $receiptUuid];
                $this->getJson('/api/me', $headers)->assertForbidden();
                $this->postJson('/api/refresh', [], $headers)->assertForbidden();
                $this->postJson('/api/payments', array_replace($payload, ['sync_uuid' => null]), $headers)->assertUnprocessable();
                $this->assertDatabaseCount('payments', 0);
                $use('front');
                $this->postJson('/api/payments', $payload, $headers)->assertStatus(503);
                $use('runtime');
                $issueCashPermit = function (\App\Models\User $payer, array $requestData) use ($db, $use, $verifierSettings,$actor,$issued,$device): array {
                    $settings = array_replace($verifierSettings, [
                        'database.financial_http_write_worker' => false,
                        'database.financial_close_worker' => false,
                        'database.financial_review_worker' => false,
                        'database.financial_bank_import_worker' => false,
                        'database.financial_front_read_worker' => false,
                    ]);
                    $prior = [];
                    foreach ($settings as $key => $value) $prior[$key] = config($key);
                    try {
                        $db->setDefaultConnection('full_refund_verifier');
                        config($settings);
                        app('auth')->forgetGuards();
                        $payer = \App\Models\User::findOrFail($payer->id);
                        $this->actingAs($payer, 'sanctum');
                        $issuer = app(\App\Services\OrdinaryCashReceiptPermitIssuer::class);
                        $arguments = [$payer, (int) $requestData['subscriber_id'], (string) $requestData['amount'],
                            $requestData['sync_uuid'], $requestData['payment_date'] ?? now('Asia/Aden')->toDateString(),
                            isset($requestData['cash_session_id']) ? (int) $requestData['cash_session_id'] : null,
                            isset($requestData['invoice_id']) ? (int) $requestData['invoice_id'] : null,
                            isset($requestData['meter_id']) ? (int) $requestData['meter_id'] : null,
                            $requestData['reference_number'] ?? null, $requestData['reason'] ?? null,
                            $requestData['notes'] ?? null, (bool) ($requestData['deferred_sync'] ?? false)];
                        $connection = app(\App\Services\RefundSourcePermitIssuer::class)->enter();
                        $document = DB::transaction(fn () => $issuer->locked(...[...$arguments, $connection]));
                        // The ordinary application actor has an existing
                        // bearer token. Exercise the real isolated HTTP issuer
                        // for this actor, without substituting a forged actor ID.
                        if ((int)$payer->id===(int)$actor->id) {
                            $authorityHeaders=['Authorization'=>'Bearer '.$issued->plainTextToken,'X-Device-Id'=>$device->device_uuid];
                            $authorityRequest=['financial_request'=>['operation'=>'cash_receipt','arguments'=>[
                                'subscriber_id'=>$arguments[1],'amount'=>$arguments[2],'uuid'=>$arguments[3],'day'=>$arguments[4],
                                'session_id'=>$arguments[5],'invoice_id'=>$arguments[6],'meter_id'=>$arguments[7],
                                'reference'=>$arguments[8],'reason'=>$arguments[9],'notes'=>$arguments[10],'deferred'=>$arguments[11],
                            ]]];
                            $endpoint='/api/financial-authority/reading-invoice';
                            $this->postJson($endpoint,$authorityRequest,['Authorization'=>'Bearer 1|invalid'])->assertUnauthorized();
                            $bad=$authorityRequest;
                            $bad['financial_request']['arguments']['actor_id']=$payer->id;
                            $this->postJson($endpoint,$bad,$authorityHeaders)->assertStatus(409);
                            $reply=$this->postJson($endpoint,$authorityRequest,$authorityHeaders)->assertOk()
                                ->assertJsonPath('operation','cash_receipt')->assertJsonPath('operation_uuid',$arguments[3])->json();
                            $ticket=$reply['permit'];
                        } else {
                            $ticket=$issuer->prepare(...$arguments);
                        }
                        return ['permit'=>$ticket,'payload'=>\App\Services\OrdinaryCashReceiptPermitIssuer::payload($document)];
                    } finally {
                        $use('runtime');
                        $db->purge('full_refund_verifier');
                        config($prior);
                        app('auth')->forgetGuards();
                    }
                };
                $issueVoidPermit = function (\App\Models\User $approver, int $receiptId, string $uuid, string $reason,
                    ?string $notes, ?int $requestId) use ($db, $use, $verifierSettings): array {
                    $settings = array_replace($verifierSettings, [
                        'database.financial_http_write_worker' => false,
                        'database.financial_close_worker' => false,
                        'database.financial_review_worker' => false,
                        'database.financial_bank_import_worker' => false,
                        'database.financial_front_read_worker' => false,
                    ]);
                    $prior = [];
                    foreach ($settings as $key => $value) $prior[$key] = config($key);
                    try {
                        $db->setDefaultConnection('full_refund_verifier');
                        config($settings);
                        app('auth')->forgetGuards();
                        $approver = \App\Models\User::findOrFail($approver->id);
                        $this->actingAs($approver, 'sanctum');
                        $issuer = app(\App\Services\ReceiptVoidPermitIssuer::class);
                        $args = [$approver, $receiptId, $uuid, $reason, $notes, $requestId];
                        $connection = app(\App\Services\RefundSourcePermitIssuer::class)->enter();
                        $document = DB::transaction(fn () => $issuer->locked(...[...$args, $connection]));
                        return ['permit' => $issuer->prepare(...$args),
                            'payload' => \App\Services\ReceiptVoidPermitIssuer::payload($document)];
                    } finally {
                        $use('runtime');
                        $db->purge('full_refund_verifier');
                        config($prior);
                        app('auth')->forgetGuards();
                    }
                };
                $cashReceiptPermit = $issueCashPermit($actor, $payload)['permit'];
                $priorCashPermitFlag = config('financial_candidate.independent_cash_receipts');
                config(['financial_candidate.independent_cash_receipts' => true]);
                try {
                    foreach (['/api/payments', '/api/subscribers/'.$subscriber->id.'/collect-payment',
                        '/api/invoices/pay', '/api/invoices/'.$invoice['invoice']->id.'/pay'] as $cashPath) {
                        $this->postJson($cashPath, $payload, $headers)->assertStatus(409);
                    }
                    $this->postJson('/api/payments', $payload + ['cash_permit' => str_repeat('0', 64)], $headers)->assertStatus(409);
                    $this->postJson('/api/payments', array_replace($payload, ['amount' => '0.05', 'cash_permit' => $cashReceiptPermit]), $headers)->assertStatus(409);
                    $this->assertDatabaseCount('payments', 0);
                    $this->assertDatabaseCount('financial_posting_operations', 1);
                    $this->assertDatabaseHas('financial_operation_permits', [
                        'ticket_hash' => hash('sha256', $cashReceiptPermit), 'consumed_at' => null, 'settlement_receipt_id' => null,
                    ]);
                    $receiptId = $this->postJson('/api/payments', $payload + ['cash_permit' => $cashReceiptPermit], $headers)
                        ->assertCreated()->json('payment.id');
                    $this->assertDatabaseHas('financial_operation_permits', [
                        'ticket_hash' => hash('sha256', $cashReceiptPermit), 'operation_type' => 'cash_receipt',
                        'settlement_receipt_id' => $receiptId, 'settlement_kind' => 'cash_receipt',
                    ]);
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash', hash('sha256', $cashReceiptPermit))->sole()->consumed_at);
                } finally {
                    config(['financial_candidate.independent_cash_receipts' => $priorCashPermitFlag]);
                }
                $this->postJson('/api/subscribers/'.$subscriber->id.'/collect-payment', $payload, $headers)
                    ->assertCreated()->assertJsonPath('payment.id', $receiptId);
                $this->postJson('/api/invoices/pay', $payload, $headers)
                    ->assertCreated()->assertJsonPath('payment.id', $receiptId);
                $this->postJson('/api/invoices/'.$invoice['invoice']->id.'/pay', $payload, $headers)
                    ->assertCreated()->assertJsonPath('payment.id', $receiptId);
                $this->postJson('/api/invoices/'.$invoice['invoice']->id.'/pay', array_replace($payload, ['amount' => '0.05']), $headers)
                    ->assertStatus(409);
                $this->postJson('/api/invoices', [], $headers)->assertForbidden();
                $this->patchJson('/api/invoices/'.$invoice['invoice']->id, ['total_amount' => '0.01'], $headers)->assertForbidden();
                $this->assertDatabaseCount('payments', 1);
                $this->assertDatabaseHas('financial_posting_operations', ['operation_uuid' => $receiptUuid]);
                $this->assertDatabaseCount('financial_posting_operations', 2);
                $this->assertDatabaseCount('financial_posting_events', 2);
                $this->assertSame(0, DB::transactionLevel());
            } finally {
                config(['database.financial_http_write_worker' => false]);
                $use('runtime');
                app('auth')->forgetGuards();
            }
            $this->assertFalse($invoiceWriter->issue($actor, (int) $subscriber->id, (int) $meter->id, $invoiceUuid, $postingNow)['registry_created']);
            $this->assertFalse($receiptWriter->collect($actor, (int) $subscriber->id, '0.04', $receiptUuid, $postingNow, invoiceId: (int) $invoice['invoice']->id)['registry_created']);
            $this->assertSame('0.04', $invoice['invoice']->fresh()->amount_paid);
            // Original financial values are denied by column grants before
            // triggers run. Permitted projection columns still require evidence.
            foreach ([
                ['invoices', (int) $invoice['invoice']->id, ['total_amount' => '0.11'], 1142, 'UPDATE command denied'],
                ['invoices', (int) $invoice['invoice']->id, ['bill_date' => '2026-11-24'], 1142, 'UPDATE command denied'],
                ['payments', (int) $receiptId, ['amount' => '0.05'], 1142, 'UPDATE command denied'],
                ['payments', (int) $receiptId, ['payment_date' => '2026-11-24'], 1142, 'UPDATE command denied'],
                ['invoices', (int) $invoice['invoice']->id, ['amount_paid' => '0.05'], 1644, 'Registered invoice projection requires financial evidence'],
            ] as [$table, $sourceId, $change, $expectedCode, $message]) {
                $before = DB::table($table)->where('id', $sourceId)->sole();
                // Direct projection is now denied. Prove the existing
                // evidence trigger independently with the schema owner.
                if ($expectedCode === 1644) $db->setDefaultConnection($admin);
                try {
                    DB::table($table)->where('id', $sourceId)->update($change);
                    $this->fail('Registered financial values mutated: '.$table);
                } catch (QueryException $error) {
                    $this->assertSame($expectedCode, (int) $error->errorInfo[1]);
                    $this->assertStringContainsString($message, $error->getMessage());
                } finally {
                    if ($expectedCode === 1644) $use('runtime');
                }
                $this->assertEquals($before, DB::table($table)->where('id', $sourceId)->sole());
            }
            $this->assertDatabaseCount('transactions', 2);
            $this->assertDatabaseCount('financial_posting_operations', 2);
            $this->assertDatabaseCount('financial_posting_events', 2);
            $this->assertSame(0, DB::transactionLevel());
            // No extra invoice item or observation-link rewrite can be
            // committed without a corresponding tracked issuance/cancellation.
            $invoiceDetailId = (int) $invoice['invoice']->id;
            $rawItem = (array) DB::table('invoice_items')->where('invoice_id', $invoiceDetailId)->first();
            unset($rawItem['id']);
            $detailBefore = DB::table('invoice_items')->where('invoice_id', $invoiceDetailId)->orderBy('id')->get()->all();
            $readingLinksBefore = DB::table('readings')->where('invoice_id', $invoiceDetailId)->orderBy('id')->get()->all();
            foreach ([
                function (array $context) use ($invoiceDetailId, $postingNow): void {
                    $statement = DB::connection()->getPdo()->prepare('CALL financial_link_invoice_observations(?, ?, ?, ?)');
                    try {
                        $statement->execute([$context['period_id'], $invoiceDetailId, 'cancel',
                            $postingNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
                    } finally {
                        $statement->closeCursor();
                    }
                },
            ] as $rawDetail) {
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow, fn (array $context) => $rawDetail($context));
                    $this->fail('Untracked invoice detail committed.');
                } catch (DomainException $error) {
                    $this->assertSame('financial_gate_invoice_detail_mismatch', $error->getMessage());
                } catch (\PDOException $error) {
                    $this->assertSame(1370, (int) $error->errorInfo[1]);
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertEquals($detailBefore, DB::table('invoice_items')->where('invoice_id', $invoiceDetailId)->orderBy('id')->get()->all());
                $this->assertEquals($readingLinksBefore, DB::table('readings')->where('invoice_id', $invoiceDetailId)->orderBy('id')->get()->all());
            }
            $sequenceBefore = DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all();
            $directCacheBefore = DB::table('subscribers')->where('id', $subscriber->id)->sole();
            $directMeter = \App\Models\Meter::query()->findOrFail($invoice['invoice']->meter_id);
            $directMeterBefore = DB::table('meters')->where('id', $directMeter->id)->sole();
            foreach ([
                fn () => app(\App\Services\DocumentSequenceService::class)->next('INV', '202611'),
                fn () => DB::transaction(fn () => app(\App\Services\DocumentSequenceService::class)->reserveForIssue('REC', '202611')),
                fn () => app(\App\Services\TransactionService::class)->updateSubscriberBalance($subscriber),
                fn () => DB::transaction(fn () => app(\App\Services\TransactionService::class)->updateMeterBalance($directMeter)),
            ] as $directHelper) {
                try {
                    $directHelper();
                    $this->fail('Configured runtime helper bypassed the financial gate.');
                } catch (DomainException $error) {
                    $this->assertSame('financial_bound_runtime_gate_required', $error->getMessage());
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertEquals($sequenceBefore, DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all());
                $this->assertEquals($directCacheBefore, DB::table('subscribers')->where('id', $subscriber->id)->sole());
                $this->assertEquals($directMeterBefore, DB::table('meters')->where('id', $directMeter->id)->sole());
            }
            $writerInventory = DB::transaction(fn () => app(\App\Services\FinancialWriterCoverageDiagnostic::class)->inspect());
            $this->assertTrue($writerInventory['runtime_posting_manifest_accepted']);
            $this->assertFalse($writerInventory['raw_sql_exclusivity_verified']);
            $this->assertSame('routine_and_entrypoint_exclusivity_unverified', $writerInventory['raw_sql_exclusivity_blocker']);
            $this->assertTrue($writerInventory['operation_write_surface']['no_direct_financial_dml']);
            $this->assertSame(0, $writerInventory['operation_write_surface']['financial_direct_rights']);
            $this->assertSame('target_restricted_execution_unverified', $writerInventory['known_operational_gaps']['held_cash_release']['status']);
            $this->assertContains('completed_cash_refund', $writerInventory['known_operational_gaps']['held_cash_release']['blocks']);
            $this->assertSame('target_restricted_execution_unverified',
                $writerInventory['known_operational_gaps']['signed_cash_refund']['status']);
            $this->assertSame([], $writerInventory['operation_write_surface']['unclassified']);
            $surface = $writerInventory['runtime_direct_dml_surface'];
            $this->assertTrue($surface['observed']);
            $this->assertSame([], $surface['issues']);
            $this->assertNotContains('document_sequences', array_column($surface['writes'], 'table'));
            $this->assertNotContains('meters', array_column($surface['writes'], 'table'));
            $this->assertNotContains('subscribers', array_column($surface['writes'], 'table'));
            $this->assertNotContains(['table' => 'subscribers', 'right' => 'UPDATE', 'columns' => ['balance', 'updated_at']], $surface['writes']);
            $this->assertNotContains('transactions', array_column($surface['writes'], 'table'));
            $this->assertNotContains('audit_events', array_column($surface['writes'], 'table'));
            $deny('INSERT INTO audit_events (event,occurred_at) VALUES (\'qa.general_activity\',CURRENT_TIMESTAMP)');
            $this->artisan('financial:database-preflight', ['--raw-write-surface' => true])
                ->expectsOutput('posting_identity_retains_direct_dml')->assertExitCode(1);
            $this->artisan('financial:database-preflight', ['--financial-write-surface' => true])
                ->expectsOutput('No direct financial DML grants observed.')
                ->expectsOutput('Reviewed activity-only rights: 2')
                ->expectsOutput('Routine and entrypoint exclusivity are not certified.')
                ->assertExitCode(0);
            $this->assertTrue($writerInventory['runtime_required_routine_grants']['complete']);
            $this->artisan('financial:database-preflight',['--runtime-readiness'=>true])
                ->expectsOutput('Required runtime routine grants: 17/17')
                ->expectsOutput('Trusted UTC wall clock accepted.')
                ->assertExitCode(0);
            $privileges=app(\App\Services\RuntimeDatabasePrivileges::class);
            $routineGrants=DB::connection()->getPdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN);
            $missingGrant=array_values(array_filter($routineGrants,fn($grant)=>!str_contains($grant,chr(96).'financial_transition_invoice'.chr(96))));
            $missingRoutineReport=$privileges->requiredRoutineGrants(DB::getDatabaseName(),$missingGrant);
            $this->assertFalse($missingRoutineReport['complete']);
            $this->assertSame(['financial_transition_invoice'],$missingRoutineReport['missing']);
            $this->assertSame(0,DB::transactionLevel());
            // Test the actual correction procedure, not merely the permit
            // primitive. A valid ticket cannot be applied to altered bytes,
            // and a subsequent source failure must roll back consumption.
            $sourceAuditBefore = DB::table('audit_events')->where('event', 'financial.completed_cash_refund_source_attested')->orderBy('id')->get()->all();
            $sourcePeriod = (int) DB::table('financial_periods')->where('month', '2026-11')->sole()->id;
            $sourceUuid = '19999999-1111-4111-8111-111111111111';
            $sourceEvidence = 'Synthetic signed source permit rollback fixture';
            $sourcePayload = json_encode([900000001, 900000002, 20, $sourceUuid, 'QA-PERMIT-DOC',
                '2026-11-25', '{}', $sourceEvidence], JSON_THROW_ON_ERROR);
            $rollbackTicket = bin2hex(random_bytes(32));
            try {
                $db->setDefaultConnection('full_refund_verifier');
                DB::transaction(fn () => $callPermit('financial_issue_refund_source_permit',
                    [$rollbackTicket, 'refund_source_attestation', (int) $actor->id, $sourcePeriod, hash('sha256', $sourcePayload)]));
            } finally {
                $db->setDefaultConnection('full_runtime');
                $db->purge('full_refund_verifier');
            }
            $attemptSource = function (string $ticket, string $payload, string $evidence) use ($sourcePeriod, $actor, $sourceUuid): void {
                DB::transaction(fn () => DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)', [
                    $sourcePeriod, 'attest_source', 900000001, $actor->id, 900000002, 20, $sourceUuid, 'QA-PERMIT-DOC',
                    '2026-11-25', json_encode(['permit' => $ticket, 'payload' => $payload], JSON_THROW_ON_ERROR),
                    $evidence, '2026-11-25 08:30:00',
                ]));
            };
            $modifiedPayload = json_encode([900000001, 900000002, 20, $sourceUuid, 'QA-PERMIT-DOC',
                '2026-11-25', '{}', $sourceEvidence.' changed'], JSON_THROW_ON_ERROR);
            foreach ([
                [str_repeat('f', 64), $sourcePayload, $sourceEvidence, 'Financial permit missing, expired, used or mismatched'],
                [$rollbackTicket, $sourcePayload, $sourceEvidence.' changed', 'Signed refund permit payload mismatch'],
                [$rollbackTicket, $modifiedPayload, $sourceEvidence.' changed', 'Financial permit missing, expired, used or mismatched'],
                [$rollbackTicket, $sourcePayload, $sourceEvidence, 'Refund document authority invalid'],
                [$rollbackTicket, $sourcePayload, $sourceEvidence, 'Refund document authority invalid'],
            ] as [$ticketAttempt, $payloadAttempt, $evidenceAttempt, $expectedError]) {
                try {
                    $attemptSource($ticketAttempt, $payloadAttempt, $evidenceAttempt);
                    $this->fail('Invalid source attestation committed.');
                } catch (QueryException $error) {
                    $this->assertSame(1644, (int) $error->errorInfo[1]);
                    $this->assertSame($expectedError, $error->errorInfo[2]);
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertDatabaseHas('financial_operation_permits', [
                    'ticket_hash' => hash('sha256', $rollbackTicket), 'consumed_at' => null,
                ]);
                $this->assertEquals($sourceAuditBefore, DB::table('audit_events')->where('event',
                    'financial.completed_cash_refund_source_attested')->orderBy('id')->get()->all());
            }
            // Even matching bytes from a source-attestation permit may not
            // authorize a group approval. The batch procedure owns consumption.
            $batchPayload = \App\Services\FinancialReceiptCorrectionRoutine::signedBatchPayload(
                900000003, 900000004, [], [], $sourceEvidence, '2026-11-25');
            $batchTicket = bin2hex(random_bytes(32));
            $wrongKindTicket = bin2hex(random_bytes(32));
            try {
                $db->setDefaultConnection('full_refund_verifier');
                foreach ([[$batchTicket, 'refund_batch_approval'], [$wrongKindTicket, 'refund_source_attestation']] as [$ticketValue, $kind]) {
                    DB::transaction(fn () => $callPermit('financial_issue_refund_source_permit',
                        [$ticketValue, $kind, (int) $actor->id, $sourcePeriod, hash('sha256', $batchPayload)]));
                }
            } finally {
                $db->setDefaultConnection('full_runtime');
                $db->purge('full_refund_verifier');
            }
            $batchAuditBefore = DB::table('audit_events')->where('event', 'financial.completed_cash_refund_batch_approved')->orderBy('id')->get()->all();
            foreach ([
                [$wrongKindTicket, $sourceEvidence, 'Financial permit missing, expired, used or mismatched'],
                [$batchTicket, $sourceEvidence.' changed', 'Signed refund batch permit payload mismatch'],
                [$batchTicket, $sourceEvidence, 'Refund batch binding invalid'],
                [$batchTicket, $sourceEvidence, 'Refund batch binding invalid'],
            ] as [$ticketValue, $confirmationValue, $expectedError]) {
                try {
                    DB::transaction(fn () => DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)', [
                        $sourcePeriod, 'approve_batch', 900000004, $actor->id, 900000003, null, 'signed settlement', null,
                        '2026-11-25', json_encode(['permit' => $ticketValue, 'payload' => $batchPayload], JSON_THROW_ON_ERROR),
                        $confirmationValue, '2026-11-25 08:30:00',
                    ]));
                    $this->fail('Invalid signed batch permit committed.');
                } catch (QueryException $error) {
                    $this->assertSame(1644, (int) $error->errorInfo[1]);
                    $this->assertSame($expectedError, $error->errorInfo[2]);
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertDatabaseHas('financial_operation_permits', [
                    'ticket_hash' => hash('sha256', $batchTicket), 'consumed_at' => null,
                ]);
                $this->assertEquals($batchAuditBefore, DB::table('audit_events')->where('event',
                    'financial.completed_cash_refund_batch_approved')->orderBy('id')->get()->all());
            }
            // A valid group authorization issued against old source state must
            // be rejected even before looking up its count or posting members.
            $staleBinding=['version'=>1,'reviewer_id'=>(int)$actor->id,'effective_on'=>'2026-11-25',
                'account_id'=>900000003,'count_id'=>900000004,'recorded_balance_minor'=>100,
                'observed_balance_minor'=>95,'total_claimed_minor'=>5,'posting_required_minor'=>5,
                'sources'=>[['operation_uuid'=>$sourceUuid,'proposal_id'=>900000005,'classification'=>'posting_required']]];
            $staleBatchPayload=\App\Services\FinancialReceiptCorrectionRoutine::signedBatchPayload(
                900000003,900000004,[$sourceUuid=>900000005],$staleBinding,$sourceEvidence,'2026-11-25',
                ['margins'=>(object)[],'watermark'=>[]]);
            $staleBatchTicket=bin2hex(random_bytes(32));
            try {
                $db->setDefaultConnection('full_refund_verifier');
                DB::transaction(fn()=>$callPermit('financial_issue_refund_source_permit',
                    [$staleBatchTicket,'refund_batch_approval',(int)$actor->id,$sourcePeriod,hash('sha256',$staleBatchPayload)]));
            } finally {
                $db->setDefaultConnection('full_runtime');
                $db->purge('full_refund_verifier');
            }
            $batchFinancialState=fn()=>array_map(fn($table)=>DB::table($table)->count(),[
                'payment_refunds','transactions','treasury_postings','payment_allocation_revisions','financial_posting_operations',
                'financial_posting_events','audit_events']);
            $beforeStaleBatch=$batchFinancialState();
            try {
                DB::transaction(fn()=>DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)',[
                    $sourcePeriod,'approve_batch',900000004,$actor->id,900000003,null,'signed settlement',null,'2026-11-25',
                    json_encode(['permit'=>$staleBatchTicket,'payload'=>$staleBatchPayload],JSON_THROW_ON_ERROR),
                    $sourceEvidence,'2026-11-25 08:30:00',
                ]));
                $this->fail('Stale group state was accepted.');
            } catch (QueryException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertSame('Refund batch source state stale',$error->errorInfo[2]);
            }
            $this->assertSame($beforeStaleBatch,$batchFinancialState());
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$staleBatchTicket),'consumed_at'=>null]);
            $signedAuditBefore = DB::table('audit_events')->whereIn('event', [
                'financial.completed_cash_refund_source_attested', 'financial.completed_cash_refund_batch_approved',
            ])->orderBy('id')->get()->all();
            foreach (['attest_source', 'approve_batch'] as $signedAction) {
                $periodId = (int) DB::table('financial_periods')->where('month', '2026-11')->sole()->id;
                try {
                    DB::transaction(fn () => DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)',
                        [$periodId, $signedAction, $receiptId, $actor->id, null, null, 'signed settlement', null,
                            '2026-11-25', '{}', 'Synthetic untrusted signature evidence', '2026-11-25 08:30:00']));
                    $this->fail('Unverified signed refund routine was accepted.');
                } catch (QueryException $error) {
                    $this->assertSame(1644, (int) $error->errorInfo[1]);
                    $this->assertSame('Independent signed refund verification required', $error->errorInfo[2]);
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertEquals($signedAuditBefore, DB::table('audit_events')->whereIn('event', [
                    'financial.completed_cash_refund_source_attested', 'financial.completed_cash_refund_batch_approved',
                ])->orderBy('id')->get()->all());
            }
            $ledgerBefore = DB::table('transactions')->orderBy('id')->get()->all();
            $periodForAppend = DB::table('financial_periods')->where('month', '2026-11')->sole()->id;
            $this->assertSame(0, DB::transactionLevel());
            try {
                DB::statement('CALL financial_append_source_ledger(?, ?, ?, ?, ?)',
                    ['payment', $receiptId, 'QA standalone source', '2026-11-25 08:30:00', $periodForAppend]);
                $this->fail('Standalone ledger append reached source processing.');
            } catch (QueryException $error) {
                $this->assertSame(1370, (int) $error->errorInfo[1]);
            }
            $this->assertEquals($ledgerBefore, DB::table('transactions')->orderBy('id')->get()->all());
            foreach ([['invoice', $invoice['invoice']->id], ['payment', $receiptId], ['invoice', 0]] as [$type, $source]) {
                try {
                    DB::transaction(fn () => DB::statement('CALL financial_append_source_ledger(?, ?, ?, ?, ?)',
                        [$type, $source, 'QA duplicate or missing source', '2026-11-25 08:30:00', $periodForAppend]));
                    $this->fail('Duplicate or missing ledger source was accepted.');
                } catch (QueryException $error) {
                    $this->assertSame(1370, (int) $error->errorInfo[1]);
                }
                $this->assertEquals($ledgerBefore, DB::table('transactions')->orderBy('id')->get()->all());
            }
            $this->assertFalse($writerInventory['complete_writer_coverage_verified']);
            $this->assertFalse($writerInventory['closure_authorized']);
            $deny("UPDATE document_sequences SET last_number = last_number + 1 WHERE kind = 'INV' AND period = '202611'");
            $this->assertEquals($sequenceBefore, DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all());
            $this->assertTrue(app(\App\Services\FinancialDocumentSequenceProtection::class)->active());
            foreach ([
                fn () => app(\App\Services\DocumentSequenceService::class)->reserveForIssue('REC', '202611'),
            ] as $untrackedSequence) {
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow, fn () => $untrackedSequence());
                    $this->fail('Unmatched document sequence reservation committed.');
                } catch (DomainException $error) {
                    $this->assertSame('financial_gate_document_sequence_mismatch', $error->getMessage());
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertEquals($sequenceBefore, DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all());
            }
            // Neither ledger projection accepts direct UPDATE from the posting identity.
            $cacheSubscriberId = (int) $subscriber->id;
            $cacheMeterId = (int) $invoice['invoice']->meter_id;
            foreach (['subscribers' => $cacheSubscriberId, 'meters' => $cacheMeterId] as $cacheTable => $cacheId) {
                $cacheBefore = DB::table($cacheTable)->where('id', $cacheId)->sole();
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                        fn () => DB::table($cacheTable)->where('id', $cacheId)->update(['balance' => '999.99']));
                    $this->fail('Unsupported balance projection committed.');
                } catch (QueryException $error) {
                    $this->assertContains((int) $error->errorInfo[1], [1142, 1143]);
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertEquals($cacheBefore, DB::table($cacheTable)->where('id', $cacheId)->sole());
            }
            $projectionPeriod = (int) DB::table('financial_periods')->where('month','2026-11')->sole()->id;
            foreach (['meter'=>['meters',$cacheMeterId],'subscriber'=>['subscribers',$cacheSubscriberId]] as $kind=>[$table,$id]) {
                $beforeRoutine=DB::table($table)->where('id',$id)->sole();
                foreach ([0,$projectionPeriod] as $period) {
                    foreach ([false,true] as $insideTransaction) {
                        $call=fn()=>DB::statement('CALL financial_refresh_'.$kind.'_balance(?, ?)',[$id,$period]);
                        try {
                            if ($insideTransaction) DB::transaction($call);
                            else $call();
                            $this->fail('Independent balance refresh was accepted.');
                        } catch (QueryException $error) {
                            $this->assertSame(1370,(int)$error->errorInfo[1]);
                        }
                        $this->assertSame(0,DB::transactionLevel());
                        $this->assertEquals($beforeRoutine,DB::table($table)->where('id',$id)->sole());
                    }
                }
            }
            $treasurySourceBefore=DB::table('treasury_postings')->orderBy('id')->get()->all();
            $treasuryAuditBefore=DB::table('audit_events')->orderBy('id')->get()->all();
            foreach (['cash_handover','payment_refund','reserve_surplus'] as $sourceKind) {
                try {
                    DB::transaction(fn()=>DB::statement('CALL financial_post_treasury_source(?,?,?,?,?,?,?)',[
                        $projectionPeriod,$sourceKind,$actor->id,1,1,'2026-11-25','2026-11-25 08:30:00']));
                    $this->fail('Standalone treasury source posting was accepted.');
                } catch (QueryException $error) {
                    $this->assertSame(1370,(int)$error->errorInfo[1]);
                }
                $this->assertEquals($treasurySourceBefore,DB::table('treasury_postings')->orderBy('id')->get()->all());
                $this->assertEquals($treasuryAuditBefore,DB::table('audit_events')->orderBy('id')->get()->all());
            }
            // A disposable migration connection can simulate lost protection.
            // Valid runtime grants alone must not permit a posting callback.
            $db->setDefaultConnection($admin);
            try {
                DB::unprepared('DROP TRIGGER reg_invoice_fixed_update');
                $use('runtime');
                $this->assertFalse(app(FinancialGuardInventory::class)->inspect()['registered_documents']);
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                        fn () => $this->fail('Runtime callback reached with missing document protection.'));
                    $this->fail('Runtime gate accepted missing document protection.');
                } catch (DomainException $error) {
                    $this->assertSame('financial_gate_guard_inventory_unverified', $error->getMessage());
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertDatabaseCount('financial_posting_operations', 2);
                $this->assertDatabaseCount('financial_posting_events', 2);
            } finally {
                $db->setDefaultConnection($admin);
                app(\App\Services\RegisteredDocumentProtection::class)->install();
                $use('runtime');
            }
            $this->assertSame($expected, app(FinancialGuardInventory::class)->inspect());
            $this->assertFalse($receiptWriter->collect($actor, (int) $subscriber->id, '0.04', $receiptUuid,
                $postingNow, invoiceId: (int) $invoice['invoice']->id)['registry_created']);
            $jump = (array) DB::table('invoices')->where('id', $invoice['invoice']->id)->sole();
            unset($jump['id']);
            $jump['bill_number'] = 'INV-202611-999999';
            $db->setDefaultConnection($admin);
            try {
                DB::table('invoices')->insert($jump);
                $this->fail('Nonsequential document number accepted.');
            } catch (QueryException $error) {
                $this->assertSame(1644, (int) $error->errorInfo[1]);
                $this->assertStringContainsString('Document sequence does not match next number', $error->getMessage());
            } finally {
                $use('runtime');
            }
            $this->assertEquals($sequenceBefore, DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all());
            $this->assertDatabaseMissing('invoices', ['bill_number' => $jump['bill_number']]);
            // Both document types reject noncanonical identifiers and dates
            // in a gap even outside the PHP transaction boundary.
            foreach ([
                ['invoices', (int) $invoice['invoice']->id, 'INV', 'bill_number', 'bill_date', []],
                ['payments', (int) $receiptId, 'REC', 'receipt_number', 'payment_date',
                    ['sync_uuid' => '9aaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']],
            ] as [$table, $originalId, $kind, $numberColumn, $dateColumn, $extra]) {
                $copy = (array) DB::table($table)->where('id', $originalId)->sole();
                unset($copy['id']);
                $last = (int) DB::table('document_sequences')->where('kind', $kind)->where('period', '202611')->sole()->last_number;
                $next = $kind.'-202611-'.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
                $before = DB::table($table)->orderBy('id')->get()->all();
                foreach ([
                    [[$numberColumn => 'QA-UNREGISTERED-'.$kind], ['Document number must be canonical']],
                    // Either installed period trigger may reject first. Only
                    // the two exact reviewed database messages are accepted.
                    [[$numberColumn => $next, $dateColumn => '2026-10-25'],
                        ['Document requires an open accounting period', 'Financial source period is fenced']],
                ] as [$invalid, $messages]) {
                    // Both source tables now deny runtime INSERT. Retain independent trigger tests.
                    $db->setDefaultConnection($admin);
                    try {
                        DB::table($table)->insert(array_replace($copy, $extra, $invalid));
                        $this->fail('Invalid source document accepted by database: '.$table);
                    } catch (QueryException $error) {
                        $this->assertSame(1644, (int) $error->errorInfo[1]);
                        $this->assertContains($error->errorInfo[2] ?? null, $messages);
                    } finally {
                        $use('runtime');
                    }
                    $this->assertEquals($before, DB::table($table)->orderBy('id')->get()->all());
                    $this->assertEquals($sequenceBefore, DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all());
                }
            }
            // A correctly numbered receipt still needs its own new registered
            // ledger entry. Invoice source-only rollback was proved before issuance.
            foreach ([
                ['payments', (int) $receiptId, 'REC', 'receipt_number',
                    ['sync_uuid' => '9aaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']],
            ] as [$table, $originalId, $kind, $numberColumn, $extra]) {
                $last = (int) DB::table('document_sequences')->where('kind', $kind)->where('period', '202611')->sole()->last_number;
                $change = $extra + [$numberColumn => $kind.'-202611-'.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT)];
                $before = DB::table($table)->orderBy('id')->get()->all();
                $copy = (array) DB::table($table)->where('id', $originalId)->sole();
                unset($copy['id']);
                $copy = array_replace($copy, $change);
                // Direct SQL cannot use a valid ordinary receipt source without a permit.
                try {
                    DB::transaction(function () use ($copy, $postingNow): void {
                        $period = DB::table('financial_periods')->where('scope_key', 'water')
                            ->where('month', '2026-11')->sole();
                        $stmt = DB::connection()->getPdo()->prepare('CALL financial_issue_receipt_document('.implode(',', array_fill(0, 20, '?')).')');
                        try {
                            $stmt->execute([$period->id, 'cash', null, $copy['subscriber_id'], $copy['meter_id'],
                                $copy['invoice_id'], $copy['user_id'], $copy['cash_session_id'], $copy['receipt_number'],
                                \App\Support\FinancialAmount::parse($copy['amount'])->minor, substr($copy['payment_date'], 0, 10),
                                $copy['payment_method'], $copy['reference_number'], $copy['notes'], $copy['reason'], $copy['sync_uuid'],
                                $postingNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), null, null, null]);
                        } finally {
                            $stmt->closeCursor();
                        }
                        $this->fail('Unsigned ordinary receipt accepted by raw SQL.');
                    });
                } catch (\PDOException $error) {
                    $this->assertSame(1644, (int) $error->errorInfo[1]);
                    $this->assertStringContainsString('Cash receipt independent permit mismatch', $error->getMessage());
                }
                $this->assertEquals($before, DB::table($table)->orderBy('id')->get()->all());
                $sourceOnlyAuthority = $issueCashPermit($actor, [
                    'subscriber_id' => $copy['subscriber_id'], 'invoice_id' => $copy['invoice_id'],
                    'meter_id' => $copy['meter_id'], 'amount' => $copy['amount'],
                    'payment_date' => substr((string) $copy['payment_date'], 0, 10), 'sync_uuid' => $copy['sync_uuid'],
                    'cash_session_id' => $copy['cash_session_id'], 'reference_number' => $copy['reference_number'],
                    'notes' => $copy['notes'], 'reason' => $copy['reason'],
                ]);
                // A raw caller with a valid permit must get the complete operation,
                // even without PHP's outer gate. Roll back the synthetic probe.
                $beforeAtomic = [];
                foreach (['payments', 'transactions', 'payment_allocation_revisions', 'payment_allocations',
                    'financial_posting_operations', 'financial_posting_events', 'invoices', 'meters', 'subscribers',
                    'document_sequences', 'held_cash_shadow_reinstatements'] as $atomicTable) {
                    $beforeAtomic[$atomicTable] = DB::table($atomicTable)->get()->all();
                }
                DB::beginTransaction();
                try {
                    $period = DB::table('financial_periods')->where('scope_key', 'water')
                        ->where('month', '2026-11')->sole();
                    $statement = DB::connection()->getPdo()->prepare(
                        'CALL financial_issue_receipt_document('.implode(',', array_fill(0, 20, '?')).')');
                    try {
                        $statement->execute([$period->id, 'cash', null,
                            $copy['subscriber_id'], $copy['meter_id'], $copy['invoice_id'], $copy['user_id'],
                            $copy['cash_session_id'], $copy['receipt_number'],
                            \App\Support\FinancialAmount::parse($copy['amount'])->minor,
                            substr($copy['payment_date'], 0, 10), $copy['payment_method'],
                            $copy['reference_number'], $copy['notes'], $copy['reason'], $copy['sync_uuid'],
                            $postingNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                            $sourceOnlyAuthority['permit'], $sourceOnlyAuthority['payload'], null]);
                        $newReceiptId = 0;
                        do {
                            if ($statement->columnCount() > 0) {
                                $row = $statement->fetch(\PDO::FETCH_ASSOC);
                                if (is_array($row) && isset($row['receipt_id'])) $newReceiptId = (int) $row['receipt_id'];
                            }
                        } while ($statement->nextRowset());
                    } finally {
                        $statement->closeCursor();
                    }
                    $this->assertGreaterThan(0, $newReceiptId);
                    $this->assertDatabaseHas('payments', $change + ['id' => $newReceiptId]);
                    $ledger = DB::table('transactions')->where('reference_type', \App\Models\Payment::class)
                        ->where('reference_id', $newReceiptId)->where('type', 'payment')->sole();
                    $this->assertSame(4, \App\Support\FinancialAmount::parse($ledger->amount)->minor);
                    $this->assertDatabaseHas('financial_posting_operations', ['operation_uuid' => $copy['sync_uuid']]);
                    $this->assertDatabaseHas('financial_posting_events', [
                        'operation_uuid' => $copy['sync_uuid'], 'source_type' => 'ledger_transaction',
                        'source_id' => (string) $ledger->id, 'amount_minor' => 4,
                    ]);
                    $revision = DB::table('payment_allocation_revisions')->where('subscriber_id', $copy['subscriber_id'])
                        ->orderByDesc('id')->first();
                    $this->assertDatabaseHas('payment_allocations', ['revision_id' => $revision->id,
                        'payment_id' => $newReceiptId, 'invoice_id' => $copy['invoice_id'], 'amount_minor' => 4]);
                    $this->assertDatabaseHas('invoices', ['id' => $copy['invoice_id'], 'amount_paid' => '0.08']);
                    $this->assertDatabaseHas('financial_operation_permits', [
                        'ticket_hash' => hash('sha256', $sourceOnlyAuthority['permit']),
                        'settlement_receipt_id' => $newReceiptId,
                    ]);
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash', hash('sha256', $sourceOnlyAuthority['permit']))->sole()->consumed_at);
                } finally {
                    DB::rollBack();
                }
                foreach ($beforeAtomic as $atomicTable => $rows) {
                    $this->assertEquals($rows, DB::table($atomicTable)->get()->all(), 'Atomic receipt rollback: '.$atomicTable);
                }
                $this->assertEquals($before, DB::table($table)->orderBy('id')->get()->all());
                $this->assertDatabaseMissing($table, $change);
                $this->assertDatabaseHas('financial_operation_permits', ['ticket_hash' => hash('sha256', $sourceOnlyAuthority['permit']), 'consumed_at' => null, 'settlement_receipt_id' => null]);
                $this->assertEquals($sequenceBefore, DB::table('document_sequences')->orderBy('kind')->orderBy('period')->get()->all());
                $this->assertDatabaseCount('transactions', 2);
                $this->assertDatabaseCount('financial_posting_operations', 2);
                $this->assertDatabaseCount('financial_posting_events', 2);
                $this->assertSame(0, DB::transactionLevel());
            }
            // The registry is internal to atomic financial parents. Neither
            // an independent envelope nor an independent event may be inserted.
            $deny('INSERT INTO financial_posting_operations (operation_uuid) SELECT operation_uuid FROM financial_posting_operations WHERE 1 = 0');
            $deny('INSERT INTO financial_posting_events (operation_uuid) SELECT operation_uuid FROM financial_posting_events WHERE 1 = 0');
            $this->assertNotContains('financial_posting_operations', array_column($surface['writes'], 'table'));
            $this->assertNotContains('financial_posting_events', array_column($surface['writes'], 'table'));
            $originalOperation = (array) DB::table('financial_posting_operations')
                ->where('operation_uuid', $invoiceUuid)->sole();
            $beforeOperations = DB::table('financial_posting_operations')->count();
            $beforeEvents = DB::table('financial_posting_events')->count();
            $newUuid = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
            $payload = json_decode($originalOperation['canonical_payload'], true, flags: JSON_THROW_ON_ERROR);
            $payload['operation_uuid'] = $newUuid;
            $bytes = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $call = static function (string $uuid, string $hash, string $bytes) use ($originalOperation): void {
                $statement = DB::connection()->getPdo()->prepare('CALL financial_record_operation(?, ?, ?, ?, ?, ?, ?, ?, ?)');
                try {
                    $statement->execute([$uuid, $originalOperation['scope_key'], $originalOperation['period_id'],
                        $originalOperation['effective_on'], $originalOperation['fence_epoch'], $originalOperation['period_version'],
                        $originalOperation['recorded_at_utc'], $hash, $bytes]);
                } finally {
                    $statement->closeCursor();
                }
            };
            // Autocommit must not persist even a partial operation. Use a
            // valid envelope with a duplicate source so both rows stay intact.
            try {
                $call($newUuid, hash('sha256', $bytes), $bytes);
                $this->fail('Raw autocommit registry call accepted.');
            } catch (\PDOException $error) {
                $this->assertSame(1370, (int) $error->errorInfo[1]);
            }
            $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $newUuid]);
            foreach ([
                [$originalOperation['canonical_payload'], $originalOperation['payload_hash'], 1370],
                [$bytes, str_repeat('0', 64), 1370],
                [$bytes, hash('sha256', $bytes), 1370],
            ] as [$invalidBytes, $hash, $code]) {
                DB::transaction(function () use ($call, $newUuid, $hash, $invalidBytes, $code, $beforeOperations, $beforeEvents): void {
                    try {
                        $call($newUuid, $hash, $invalidBytes);
                        $this->fail('Malformed or duplicate registry operation accepted.');
                    } catch (\PDOException $error) {
                        $this->assertSame($code, (int) $error->errorInfo[1]);
                    }
                    // Catch inside the outer transaction deliberately: even
                    // when the caller commits, no orphan envelope survives.
                    $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $newUuid]);
                    $this->assertSame($beforeOperations, DB::table('financial_posting_operations')->count());
                    $this->assertSame($beforeEvents, DB::table('financial_posting_events')->count());
                });
            }
            $this->assertSame($beforeOperations, DB::table('financial_posting_operations')->count());
            $this->assertSame($beforeEvents, DB::table('financial_posting_events')->count());
            $this->assertSame(0, DB::transactionLevel());
            // Direct projection replay and direct evidence insertion must
            // fail even with the actual restricted operational identity.
            $allocationSnapshot = static fn (): array => [
                DB::table('payment_allocation_revisions')->orderBy('id')->get()->all(),
                DB::table('payment_allocations')->orderBy('id')->get()->all(),
                DB::table('invoices')->orderBy('id')->get()->all(),
            ];
            $allocationBefore = $allocationSnapshot();
            $paymentService = app(\App\Services\PaymentService::class);
            foreach ([
                fn () => $paymentService->recalculateInvoices($subscriber),
                fn () => DB::transaction(fn () => app(\App\Services\PaymentAllocationHistory::class)
                    ->append($subscriber, [], [], 0)),
            ] as $ungatedAllocation) {
                try {
                    $ungatedAllocation();
                    $this->fail('Ungated allocation mutation accepted.');
                } catch (DomainException $error) {
                    $this->assertSame('active_held_release_requires_gate', $error->getMessage());
                }
                $this->assertEquals($allocationBefore, $allocationSnapshot());
                $this->assertSame(0, DB::transactionLevel());
            }
            $deny('INSERT INTO payment_allocation_revisions (subscriber_id) SELECT subscriber_id FROM payment_allocation_revisions WHERE 1 = 0');
            $deny('INSERT INTO payment_allocations (revision_id) SELECT revision_id FROM payment_allocations WHERE 1 = 0');
            $this->assertNotContains('payment_allocation_revisions', array_column($surface['writes'], 'table'));
            $this->assertNotContains('payment_allocations', array_column($surface['writes'], 'table'));
            $periodId = (int) DB::table('financial_periods')->where('month', '2026-11')->sole()->id;
            $invalidPayload = json_encode([(int) $subscriber->id, 0, 0, 0, []], JSON_THROW_ON_ERROR);
            DB::transaction(function () use ($subscriber, $periodId, $invalidPayload, $allocationBefore, $allocationSnapshot): void {
                $statement = null;
                try {
                    // Native MySQL prepares can reject EXECUTE privilege before
                    // execute() is reached. Both phases belong in this assertion.
                    $statement = DB::connection()->getPdo()->prepare('CALL financial_append_allocation_snapshot(?, ?, ?, ?)');
                    $statement->execute([$subscriber->id, $periodId, $invalidPayload, '2026-11-25 08:30:00']);
                    $this->fail('Standalone allocation snapshot reached execution.');
                } catch (\PDOException $error) {
                    $this->assertSame(1370, (int) $error->errorInfo[1]);
                } finally {
                    $statement?->closeCursor();
                }
                $this->assertEquals($allocationBefore, $allocationSnapshot());
            });
            $this->assertSame(0, DB::transactionLevel());
            $this->assertEquals($allocationBefore, $allocationSnapshot());
            $plan = DB::transaction(function () use ($subscriber, $paymentService): array {
                \App\Models\Subscriber::query()->lockForUpdate()->findOrFail($subscriber->id);
                return $paymentService->allocationPlanLocked($subscriber);
            });
            $this->assertSame(4, $plan['available']);
            $unchangedPayload = json_encode([(int) $subscriber->id, $plan['available'],
                array_sum($plan['paid']), $plan['available'] - array_sum($plan['paid']), $plan['rows']], JSON_THROW_ON_ERROR);
            $unappliedRows = array_map(fn ($row) => array_replace($row, ['invoice_id' => null]), $plan['rows']);
            $noncanonicalPayload = json_encode([(int) $subscriber->id, $plan['available'], 0,
                $plan['available'], $unappliedRows], JSON_THROW_ON_ERROR);
            foreach ([
                ['financial_append_allocation_snapshot', [$subscriber->id, $periodId, $unchangedPayload, '2026-11-25 08:30:00'], 1370, null],
                ['financial_append_allocation_snapshot', [$subscriber->id, $periodId, $noncanonicalPayload, '2026-11-25 08:30:00'], 1370, null],
                ['financial_persist_allocation_snapshot', [$subscriber->id, $periodId, $unchangedPayload, '2026-11-25 08:30:00', 1], 1370, null],
                ['financial_persist_allocation_snapshot', [$subscriber->id, $periodId, $unchangedPayload, '2026-11-25 08:30:00', 0], 1370, null],
            ] as [$routine, $arguments, $code, $message]) {
                try {
                    DB::transaction(function () use ($routine, $arguments): void {
                        $stmt = DB::connection()->getPdo()->prepare('CALL '.$routine.'('.implode(',', array_fill(0, count($arguments), '?')).')');
                        try {
                            $stmt->execute($arguments);
                        } finally {
                            $stmt->closeCursor();
                        }
                    });
                    $this->fail('Unchanged or noncanonical allocation accepted by runtime.');
                } catch (\PDOException $error) {
                    $this->assertSame($code, (int) $error->errorInfo[1]);
                    if ($message !== null) $this->assertSame($message, $error->errorInfo[2]);
                }
                $this->assertEquals($allocationBefore, $allocationSnapshot());
            }
            // The shared nonmonetary entrypoint cannot approve/prove a
            // receipt; the monetary decision helper has no runtime grant.
            foreach (['approve', 'prove'] as $action) {
                foreach (['financial_record_collection_evidence' => 1644, 'financial_apply_collection_evidence' => 1370] as $routine => $code) {
                    try {
                        DB::transaction(function () use ($routine, $action, $periodId): void {
                            $stmt = DB::connection()->getPdo()->prepare('CALL '.$routine.'('.implode(',', array_fill(0, 24, '?')).')');
                            try {
                                $stmt->execute(array_replace(array_fill(0, 24, null), [
                                    0 => $periodId, 1 => '2026-11-25', 2 => 'late', 3 => $action,
                                ]));
                            } finally {
                                $stmt->closeCursor();
                            }
                        });
                        $this->fail('Runtime independently invoked monetary collection decision.');
                    } catch (\PDOException $error) {
                        $this->assertSame($code, (int) $error->errorInfo[1]);
                        if ($code === 1644) $this->assertSame('Collection approval requires atomic receipt', $error->errorInfo[2]);
                    }
                }
            }
            try {
                DB::statement('CALL financial_derive_receipt_allocation(?, @allocation_probe)', [$subscriber->id]);
                $this->fail('Runtime gained direct EXECUTE on the internal receipt planner.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertSame(1370, (int) $error->errorInfo[1]);
            }
            $this->assertEquals($allocationBefore, $allocationSnapshot());

            $this->assertSame(-6, app(\App\Services\TransactionService::class)->accountBalanceMinor($subscriber));
            $this->assertDatabaseCount('financial_posting_operations', 2);
            $this->assertDatabaseCount('financial_posting_events', 2);
            $treasury = app(\App\Services\GatedTreasuryOpeningFundingWriter::class);
            $transfer = app(\App\Services\GatedTreasuryTransferWriter::class);
            $data = static fn (string $code): array => ['code' => $code, 'name' => 'Synthetic '.$code,
                'channel' => 'cash', 'opening_on' => '2026-11-25', 'opening_amount' => '100.25',
                'opening_reference' => $code.'-OPEN', 'opening_evidence' => 'Independent synthetic physical opening count'];
            $openFrom = fn () => $treasury->open($actor, $data('QA-FULL-FROM'),
                'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $postingNow);
            $openTo = fn () => $treasury->open($receiver, $data('QA-FULL-TO'),
                'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $postingNow);
            $treasuryHttp = function (string $path, array $payload, string $token) {
                config(['database.financial_http_write_worker' => true]);
                app('auth')->forgetGuards();
                try {
                    return $this->postJson($path, $payload, ['Authorization' => 'Bearer '.$token]);
                } finally {
                    config(['database.financial_http_write_worker' => false]);
                    app('auth')->forgetGuards();
                }
            };
            $treasuryHttp('/api/treasury/accounts', $data('QA-FULL-FROM'), $issued->plainTextToken)->assertUnprocessable();
            $fromPayload = $data('QA-FULL-FROM') + ['operation_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'];
            $toPayload = $data('QA-FULL-TO') + ['operation_uuid' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'];
            $issueOpeningFundingPermit=function(\App\Models\User $principal,array $data,?int $account=null) use ($db,$use,$verifierSettings): string {
                $settings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $principal=\App\Models\User::findOrFail($principal->id);
                    $this->actingAs($principal,'sanctum');
                    $issuer=app(\App\Services\TreasuryOpeningFundingPermitIssuer::class);
                    return $account===null?$issuer->prepareOpening($principal,$data,$data['operation_uuid'])
                        :$issuer->prepareFunding($principal,$account,$data,$data['operation_uuid']);
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
            };
            $treasuryHttp('/api/treasury/accounts',$fromPayload,$issued->plainTextToken)->assertStatus(409);
            $treasuryAuthority=function(string $operation,array $args,string $token,callable $action,?string $subject=null) use ($db,$use,$verifierSettings): mixed {
                $identityKey=$subject===null?'operation_uuid':'subject';
                $identity=$subject??$args['uuid'];
                $headers=['Authorization'=>'Bearer '.$token];
                $body=['financial_request'=>['operation'=>$operation,'arguments'=>$args]];
                $settings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $ticket=$this->postJson('/api/financial-authority/reading-invoice',$body,$headers)
                        ->assertOk()->assertJsonPath('operation',$operation)->assertJsonPath($identityKey,$identity)->json('permit');
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
                $url='https://'.$operation.'.authority.water.test/api/financial-authority/reading-invoice';
                $previous=config('financial_candidate.reading_invoice_authority_url');
                $calls=0;
                config(['financial_candidate.reading_invoice_authority_url'=>$url]);
                \Illuminate\Support\Facades\Http::fake([$url=>function($request) use ($headers,$body,$ticket,$operation,$identityKey,$identity,&$calls) {
                    $calls++;
                    $this->assertTrue($request->hasHeader('Authorization',$headers['Authorization']));
                    $this->assertEquals($body,$request->data());
                    return \Illuminate\Support\Facades\Http::response(['permit'=>$ticket,'operation'=>$operation,$identityKey=>$identity],200);
                }]);
                try {
                    $result=$action();
                    $this->assertSame(1,$calls);
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$ticket))->sole()->consumed_at);
                    return $result;
                } finally {
                    config(['financial_candidate.reading_invoice_authority_url'=>$previous]);
                    app('auth')->forgetGuards();
                }
            };
            $fromPermit=$issueOpeningFundingPermit($actor,$fromPayload);
            $treasuryHttp('/api/treasury/accounts',array_replace($fromPayload,['opening_amount'=>'100.26','opening_permit'=>$fromPermit]),$issued->plainTextToken)->assertStatus(409);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$fromPermit),'consumed_at'=>null]);
            $from=$treasuryAuthority('treasury_opening',['uuid'=>$fromPayload['operation_uuid'],'day'=>$fromPayload['opening_on'],
                'amount'=>$fromPayload['opening_amount'],'reference'=>$fromPayload['opening_reference'],'evidence'=>$fromPayload['opening_evidence'],
                'code'=>$fromPayload['code'],'name'=>$fromPayload['name'],'channel'=>$fromPayload['channel']],$issued->plainTextToken,
                fn()=>$treasuryHttp('/api/treasury/accounts',$fromPayload,$issued->plainTextToken)->assertOk()->json());
            $toPermit=$issueOpeningFundingPermit($receiver,$toPayload);
            $to = $treasuryHttp('/api/treasury/accounts', $toPayload+['opening_permit'=>$toPermit], $treasuryReceiverToken)->assertOk()->json();
            $treasuryHttp('/api/treasury/accounts', $fromPayload, $issued->plainTextToken)->assertOk()
                ->assertJsonPath('account.id', $from['account']['id']);
            $this->assertDatabaseHas('financial_posting_operations', ['operation_uuid' => $fromPayload['operation_uuid']]);
            $this->assertDatabaseHas('financial_posting_operations', ['operation_uuid' => $toPayload['operation_uuid']]);
            $this->assertFalse($openFrom()['registry_created']);
            $this->assertFalse($openTo()['registry_created']);
            $fromId = (int) $from['account']['id'];
            $toId = (int) $to['account']['id'];
            // An otherwise valid new source row without a registered
            // operation must not survive the runtime gate's commit.
            $unregistered = (array) DB::table('treasury_accounts')->where('id', $fromId)->sole();
            unset($unregistered['id']);
            $unregistered['code'] = 'QA-UNREGISTERED';
            $unregistered['opening_reference'] = 'QA-UNREGISTERED-OPEN';
            $rawOpening = static function (array $context, array $record) use ($postingNow): int {
                $statement = DB::connection()->getPdo()->prepare('CALL financial_record_treasury_custody('.implode(',',array_fill(0,13,'?')).')');
                try {
                    $statement->execute([$context['period_id'], 'open', $record['opened_by'], null, null, $record['opening_minor'],
                        $record['code'], $record['name'], $record['channel'], $record['opening_reference'], $record['opening_evidence'],
                        $record['opening_on'], $postingNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
                    return (int) $statement->fetchColumn();
                } finally {
                    $statement->closeCursor();
                }
            };
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function (array $context) use ($unregistered, $rawOpening): void {
                        $rawOpening($context, $unregistered);
                    });
                $this->fail('Unregistered treasury source survived gate commit.');
            } catch (\PDOException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertSame('Treasury opening independent permit required',$error->errorInfo[2]);
            }
            $this->assertDatabaseMissing('treasury_accounts', ['code' => 'QA-UNREGISTERED']);
            $this->assertDatabaseCount('treasury_accounts', 2);
            $this->assertDatabaseCount('financial_posting_operations', 4);
            $this->assertDatabaseCount('financial_posting_events', 4);
            $this->assertSame(0, DB::transactionLevel());

            // Correct registry structure and a new source identity do not
            // establish that the registered fingerprint describes the source.
            $forgedOpeningUuid = '10000020-1111-4111-8111-111111111111';
            $forgedOpening = array_replace($unregistered, ['code' => 'QA-FORGED-OPENING',
                'opening_reference' => 'QA-FORGED-OPENING-REF']);
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function (array $context) use ($forgedOpening, $forgedOpeningUuid, $postingNow, $rawOpening): void {
                        $id = $rawOpening($context, $forgedOpening);
                        $leg = app(\App\Services\TreasuryOpeningFundingEvidence::class)
                            ->opening($id, $context['effective_on']);
                        $leg['source_hash'] = str_repeat('a', 64);
                        $this->assertTrue(app(\App\Services\FinancialPostingRegistry::class)
                            ->record($context, $forgedOpeningUuid, [$leg], $postingNow));
                    });
                $this->fail('Incorrect opening source fingerprint accepted.');
            } catch (\PDOException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertSame('Treasury opening independent permit required',$error->errorInfo[2]);
            }
            $this->assertDatabaseMissing('treasury_accounts', ['code' => 'QA-FORGED-OPENING']);
            $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $forgedOpeningUuid]);
            $this->assertDatabaseCount('treasury_accounts', 2);
            $this->assertDatabaseCount('financial_posting_operations', 4);
            $this->assertDatabaseCount('financial_posting_events', 4);
            $this->assertSame(0, DB::transactionLevel());

            // Even individually valid evidence cannot combine two unrelated
            // treasury openings under a single operation identity.
            $combinedUuid = '10000021-1111-4111-8111-111111111111';
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function (array $context) use ($unregistered, $combinedUuid, $postingNow, $rawOpening): void {
                        $legs = [];
                        foreach (['A', 'B'] as $suffix) {
                            $id = $rawOpening($context, array_replace($unregistered, [
                                'code' => 'QA-COMBINED-'.$suffix, 'opening_reference' => 'QA-COMBINED-REF-'.$suffix,
                            ]));
                            $legs[] = app(\App\Services\TreasuryOpeningFundingEvidence::class)
                                ->opening($id, $context['effective_on']);
                        }
                        $this->assertTrue(app(\App\Services\FinancialPostingRegistry::class)
                            ->record($context, $combinedUuid, $legs, $postingNow));
                    });
                $this->fail('Unrelated sources accepted as one operation.');
            } catch (\PDOException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertSame('Treasury opening independent permit required',$error->errorInfo[2]);
            }
            $this->assertDatabaseMissing('treasury_accounts', ['code' => 'QA-COMBINED-A']);
            $this->assertDatabaseMissing('treasury_accounts', ['code' => 'QA-COMBINED-B']);
            $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $combinedUuid]);
            $this->assertDatabaseCount('treasury_accounts', 2);
            $this->assertDatabaseCount('financial_posting_operations', 4);
            $this->assertDatabaseCount('financial_posting_events', 4);
            $this->assertSame(0, DB::transactionLevel());

            $fund = fn () => $treasury->fund($collector, $actor, $fromId, '10.25',
                'QA-FULL-FUND', 'Independent synthetic physical funding receipt',
                'cccccccc-cccc-4ccc-8ccc-cccccccccccc', $postingNow);
            $fundPayload = ['collector_id' => $collector->id, 'amount' => '10.25', 'reference' => 'QA-FULL-FUND',
                'evidence' => 'Independent synthetic physical funding receipt', 'operation_uuid' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc'];
            $fundPath = '/api/treasury/accounts/'.$fromId.'/fund-collector';
            $treasuryHttp($fundPath,$fundPayload,$issued->plainTextToken)->assertStatus(409);
            $fundPermit=$issueOpeningFundingPermit($actor,$fundPayload,$fromId);
            $treasuryHttp($fundPath,array_replace($fundPayload,['amount'=>'10.26','funding_permit'=>$fundPermit]),$issued->plainTextToken)->assertStatus(409);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$fundPermit),'consumed_at'=>null]);
            $fundSessionId=$treasuryAuthority('collector_funding',['uuid'=>$fundPayload['operation_uuid'],'day'=>now('Asia/Aden')->toDateString(),
                'amount'=>$fundPayload['amount'],'reference'=>$fundPayload['reference'],'evidence'=>$fundPayload['evidence'],
                'account_id'=>$fromId,'collector_id'=>(int)$collector->id,'square_id'=>null,'notes'=>null],$issued->plainTextToken,
                fn()=>$treasuryHttp($fundPath,$fundPayload,$issued->plainTextToken)->assertOk()->json('cash_session.id'));
            $treasuryHttp($fundPath, $fundPayload, $issued->plainTextToken)->assertOk()->assertJsonPath('cash_session.id', $fundSessionId);
            $funded = $fund();
            $this->assertFalse($funded['registry_created']);
            $this->assertSame($fundSessionId, $funded['session']->id);
            $this->assertSame('10.25', $funded['session']->opening_amount);
            $this->assertFalse($fund()['registry_created']);
            $issueTransferPermit=function(\App\Models\User $principal,string $kind,array $data,string $uuid,?int $id=null) use ($db,$use,$verifierSettings): string {
                $settings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $principal=\App\Models\User::findOrFail($principal->id);
                    $this->actingAs($principal,'sanctum');
                    return app(\App\Services\TreasuryTransferPermitIssuer::class)->prepare($principal,$kind,$data,$uuid,$id);
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
            };
            $out = ['from_account_id' => $fromId, 'to_account_id' => $toId, 'amount' => '20.00',
                'reference' => 'QA-FULL-OUT', 'dispatched_on' => '2026-11-25',
                'evidence' => 'Independent synthetic physical transfer dispatch'];
            $dispatch = fn () => $transfer->dispatch($actor, $out,
                'dddddddd-dddd-4ddd-8ddd-dddddddddddd', $postingNow);
            $outPayload = $out + ['operation_uuid' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd'];
            $treasuryHttp('/api/treasury/transfers',$outPayload,$issued->plainTextToken)->assertStatus(409);
            $this->assertDatabaseCount('treasury_transfers',0);
            $outTicket=$issueTransferPermit($actor,'dispatch',$out,$outPayload['operation_uuid']);
            $treasuryHttp('/api/treasury/transfers',array_replace($outPayload,['amount'=>'20.01','transfer_permit'=>$outTicket]),
                $issued->plainTextToken)->assertStatus(409);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$outTicket),'consumed_at'=>null]);
            $this->assertDatabaseCount('treasury_transfers',0);
            $sent=$treasuryAuthority('treasury_dispatch',['uuid'=>$outPayload['operation_uuid'],'day'=>$out['dispatched_on'],
                'amount'=>$out['amount'],'reference'=>$out['reference'],'evidence'=>$out['evidence'],'from_account_id'=>$fromId,'to_account_id'=>$toId],
                $issued->plainTextToken,fn()=>$treasuryHttp('/api/treasury/transfers',$outPayload,$issued->plainTextToken)->assertOk()->json());
            $treasuryHttp('/api/treasury/transfers', $outPayload, $issued->plainTextToken)->assertOk()
                ->assertJsonPath('transfer.id', $sent['transfer']['id']);
            $this->assertFalse($dispatch()['registry_created']);
            $in = ['amount' => '20.00', 'reference' => 'QA-FULL-IN', 'received_on' => '2026-11-25',
                'evidence' => 'Independent synthetic physical transfer receipt'];
            $receive = fn () => $transfer->receive($receiver, (int) $sent['transfer']['id'], $in,
                'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', $postingNow);
            $inPayload = $in + ['operation_uuid' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee'];
            $receivePath = '/api/treasury/transfers/'.$sent['transfer']['id'].'/receive';
            $treasuryHttp($receivePath, $inPayload, $issued->plainTextToken)->assertForbidden();
            $this->assertDatabaseCount('treasury_transfer_receipts', 0);
            $treasuryHttp($receivePath,$inPayload,$treasuryReceiverToken)->assertStatus(409);
            $this->assertDatabaseCount('treasury_transfer_receipts',0);
            $inTicket=$issueTransferPermit($receiver,'receive',$in,$inPayload['operation_uuid'],(int)$sent['transfer']['id']);
            $receiptId=$treasuryAuthority('treasury_receive',['uuid'=>$inPayload['operation_uuid'],'day'=>$in['received_on'],
                'amount'=>$in['amount'],'reference'=>$in['reference'],'evidence'=>$in['evidence'],'transfer_id'=>(int)$sent['transfer']['id']],
                $treasuryReceiverToken,fn()=>$treasuryHttp($receivePath,$inPayload,$treasuryReceiverToken)->assertOk()->json('transfer.receipt.id'));
            $this->assertNotNull($receiptId);
            $treasuryHttp($receivePath, $inPayload, $treasuryReceiverToken)->assertOk()
                ->assertJsonPath('transfer.receipt.id', $receiptId);
            $this->assertFalse($receive()['registry_created']);
            $treasuryHttp('/api/treasury/accounts/'.$fromId.'/postings', [], $issued->plainTextToken)->assertForbidden();
            $this->assertDatabaseCount('treasury_accounts', 2);
            $this->assertDatabaseCount('cash_session_fundings', 1);
            $this->assertDatabaseCount('treasury_transfers', 1);
            $this->assertDatabaseCount('treasury_transfer_receipts', 1);
            $this->assertDatabaseCount('treasury_postings', 3);
            $register = app(\App\Services\TreasuryRegisterService::class);
            $this->assertSame(7000, $register->inspect($actor, $fromId)['provisional_recorded_balance_minor']);
            $this->assertSame(12025, $register->inspect($receiver, $toId)['provisional_recorded_balance_minor']);
            $this->assertDatabaseCount('financial_posting_operations', 7);
            $this->assertDatabaseCount('financial_posting_events', 7);
            // A new dispatch cannot survive without its registered cash effect.
            $transferBefore = DB::table('treasury_transfers')->orderBy('id')->get()->all();
            $unregisteredTransfer = (array) DB::table('treasury_transfers')->where('id', $sent['transfer']['id'])->sole();
            unset($unregisteredTransfer['id']);
            $unregisteredTransfer['reference'] = 'QA-UNREGISTERED-TRANSFER';
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function (array $context) use ($unregisteredTransfer, $postingNow): void {
                        $row = $unregisteredTransfer;
                        $statement = DB::connection()->getPdo()->prepare('CALL financial_record_treasury_custody('.implode(',',array_fill(0,13,'?')).')');
                        try {
                            $statement->execute([$context['period_id'], 'dispatch', $row['dispatched_by'], $row['from_account_id'],
                                $row['to_account_id'], $row['amount_minor'], null, null, null, $row['reference'], $row['evidence'],
                                $row['dispatched_on'], $postingNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
                        } finally {
                            $statement->closeCursor();
                        }
                    });
                $this->fail('Unregistered dispatch survived gate commit.');
            } catch (\PDOException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertSame('Treasury transfer independent permit required',$error->errorInfo[2]);
            }
            $this->assertEquals($transferBefore, DB::table('treasury_transfers')->orderBy('id')->get()->all());
            $this->assertDatabaseMissing('treasury_transfers', ['reference' => 'QA-UNREGISTERED-TRANSFER']);
            $this->assertDatabaseCount('treasury_postings', 3);
            $this->assertDatabaseCount('financial_posting_operations', 7);
            $this->assertDatabaseCount('financial_posting_events', 7);
            $this->assertSame(0, DB::transactionLevel());
            $sessions = app(\App\Services\CashSessionService::class);
            $issueIndependentPermit=function(\App\Models\User $principal,callable $action) use ($db,$use,$verifierSettings): string|array {
                $settings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $principal=\App\Models\User::findOrFail($principal->id);
                    $this->actingAs($principal,'sanctum');
                    return $action($principal);
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
            };
            $issueSessionDecision=fn(\App\Models\User $principal,int $id,bool $approve=true,?string $notes=null)=>
                $issueIndependentPermit($principal,fn($actor)=>$sessions->prepareDecision(\App\Models\CashSession::findOrFail($id),$approve,$actor,$notes));
            $issueSessionClose=fn(\App\Models\User $principal,int $id,string $amount,?string $notes=null)=>
                $issueIndependentPermit($principal,fn($actor)=>$sessions->prepareClose(\App\Models\CashSession::findOrFail($id),$amount,$notes,$actor));
            $issueSessionOpen=fn(\App\Models\User $principal)=>
                $issueIndependentPermit($principal,fn($actor)=>$sessions->prepareOpen($actor));
            $rawSessionId = (int) $funded['session']->id;
            $rawSessionBefore = DB::table('cash_sessions')->where('id', $rawSessionId)->sole();
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function (array $context) use ($rawSessionId, $collector, $postingNow): void {
                        $statement = DB::connection()->getPdo()->prepare('CALL financial_transition_cash_session('.implode(',', array_fill(0, 13, '?')).')');
                        try {
                            $statement->execute([$context['period_id'], 'close', $rawSessionId, $collector->id,
                                null, null, 1025, null, null, null, 'Untracked synthetic till closure',
                                $context['effective_on'], $postingNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
                        } finally {
                            $statement->closeCursor();
                        }
                    });
                $this->fail('Untracked cash session update committed.');
            } catch (\PDOException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertSame('Cash session lifecycle independent permit required',$error->errorInfo[2]);
            }
            $this->assertSame(0, DB::transactionLevel());
            $this->assertEquals($rawSessionBefore, DB::table('cash_sessions')->where('id', $rawSessionId)->sole());
            $sessionPath = '/api/cash-sessions/'.$funded['session']->id;
            $treasuryHttp($sessionPath.'/close',['counted_amount'=>'10.25','notes'=>'Synthetic physical count'],$collectorToken)->assertStatus(409);
            $closePermit=$issueSessionClose($collector,$rawSessionId,'10.25','Synthetic physical count');
            $treasuryHttp($sessionPath.'/close',['counted_amount'=>'10.24','notes'=>'Synthetic physical count','lifecycle_permit'=>$closePermit],
                $collectorToken)->assertStatus(409);
            $this->assertEquals($rawSessionBefore,DB::table('cash_sessions')->where('id',$rawSessionId)->sole());
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$closePermit),'consumed_at'=>null]);
            $treasuryAuthority('cash_session_close',['id'=>(int)$rawSessionId,'amount'=>'10.25','notes'=>'Synthetic physical count'],
                $collectorToken,fn()=>$treasuryHttp($sessionPath.'/close',['counted_amount'=>'10.25','notes'=>'Synthetic physical count'],$collectorToken)
                    ->assertOk()->assertJsonPath('cash_session.expected_amount','10.25'),(string)$rawSessionId);
            $session = $funded['session']->fresh();
            $this->assertSame('10.25', $session->expected_amount);
            $this->assertSame('0.00', $session->variance_amount);
            $treasuryHttp($sessionPath.'/approve', ['approve' => true], $collectorToken)->assertForbidden();
            $decisionBefore=DB::table('cash_sessions')->where('id',$session->id)->sole();
            $treasuryHttp($sessionPath.'/approve',['approve'=>true],$treasuryReceiverToken)->assertStatus(409);
            try {
                DB::transaction(fn()=>DB::statement('CALL financial_transition_cash_session(?,?,?,?,?,?,?,?,?,?,?,?,?)',[
                    DB::table('financial_periods')->where('month','2026-11')->sole()->id,'approve',$session->id,$receiver->id,
                    null,null,null,null,null,null,null,'2026-11-25','2026-11-25 08:30:00']));
                $this->fail('Raw cash session decision without independent permit accepted.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertSame('Cash session decision independent permit required',$error->errorInfo[2]);
            }
            $sessionPermit=$issueSessionDecision($receiver,(int)$session->id);
            $treasuryHttp($sessionPath.'/approve',['approve'=>false,'notes'=>'Synthetic mismatched decision',
                'decision_permit'=>$sessionPermit],$treasuryReceiverToken)->assertStatus(409);
            $this->assertEquals($decisionBefore,DB::table('cash_sessions')->where('id',$session->id)->sole());
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$sessionPermit),'consumed_at'=>null]);
            $treasuryAuthority('cash_session_decision',['id'=>(int)$session->id,'approve'=>true,'notes'=>null],$treasuryReceiverToken,
                fn()=>$treasuryHttp($sessionPath.'/approve',['approve'=>true],$treasuryReceiverToken)->assertOk(),(string)$session->id);
            $treasuryHttp($sessionPath.'/approve', ['approve' => false,
                'notes' => 'Synthetic rejected stale decision'], $treasuryReceiverToken)->assertStatus(409);
            $session = $session->fresh();
            $this->assertTrue($session->isApproved());
            $this->assertSame((int) $receiver->id, (int) $session->approved_by);
            $handover = app(\App\Services\GatedCashHandoverWriter::class);
            $issueHandoverPermit=function(\App\Models\User $principal,int $sessionId,array $data) use ($db,$use,$verifierSettings): string {
                $settings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $principal=\App\Models\User::findOrFail($principal->id);
                    $this->actingAs($principal,'sanctum');
                    return app(\App\Services\GatedCashHandoverWriter::class)->prepare($principal,$sessionId,
                        (int)$data['treasury_account_id'],$data['amount'],$data['reference'],$data['received_on'],$data['evidence'],
                        $data['operation_uuid'],now()->toDateTimeImmutable());
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
            };
            $deliver = fn () => $handover->receive($actor, (int) $session->id, $fromId, '10.25',
                'QA-FULL-HANDOVER', '2026-11-25', 'Independent synthetic custody receipt',
                '99999999-9999-4999-8999-999999999999', $postingNow);
            $handoverPayload = ['amount' => '10.25', 'reference' => 'QA-FULL-HANDOVER',
                'received_on' => '2026-11-25', 'evidence' => 'Independent synthetic custody receipt',
                'treasury_account_id' => $fromId, 'operation_uuid' => '99999999-9999-4999-8999-999999999999'];
            $treasuryHttp($sessionPath.'/handovers', $handoverPayload, $collectorToken)->assertForbidden();
            $treasuryHttp($sessionPath.'/handovers', array_diff_key($handoverPayload, ['operation_uuid' => true]),
                $issued->plainTextToken)->assertUnprocessable();
            $treasuryHttp($sessionPath.'/handovers',$handoverPayload,$issued->plainTextToken)->assertStatus(409);
            $handoverPermit=$issueHandoverPermit($actor,(int)$session->id,$handoverPayload);
            $treasuryHttp($sessionPath.'/handovers',array_replace($handoverPayload,['amount'=>'10.24','handover_permit'=>$handoverPermit]),$issued->plainTextToken)->assertStatus(409);
            $this->assertDatabaseCount('cash_handovers',0);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$handoverPermit),'consumed_at'=>null]);
            $handoverId=$treasuryAuthority('cash_handover',['uuid'=>$handoverPayload['operation_uuid'],'day'=>$handoverPayload['received_on'],
                'amount'=>$handoverPayload['amount'],'reference'=>$handoverPayload['reference'],'evidence'=>$handoverPayload['evidence'],
                'session_id'=>(int)$session->id,'account_id'=>$fromId],$issued->plainTextToken,
                fn()=>$treasuryHttp($sessionPath.'/handovers',$handoverPayload,$issued->plainTextToken)->assertOk()->json('handover.id'));
            $this->assertNotNull($handoverId);
            $atomicHandover = \App\Models\AuditEvent::query()->where('event','cash_handover.received')
                ->where('entity_id',(string) $handoverId)->sole();
            $this->assertSame('internal', $atomicHandover->source);
            $this->assertFalse($atomicHandover->after['subscriber_receipt_created']);
            $this->assertSame((int) $handoverId, (int) $atomicHandover->after['id']);
            $treasuryHttp($sessionPath.'/handovers', $handoverPayload, $issued->plainTextToken)->assertOk()
                ->assertJsonPath('handover.id', $handoverId);
            $this->assertFalse($deliver()['registry_created']);
            $this->assertDatabaseCount('cash_handovers', 1);
            $this->assertDatabaseCount('treasury_postings', 4);
            $this->assertSame(8025, $register->inspect($actor, $fromId)['provisional_recorded_balance_minor']);
            // Two independent till discrepancies. Recovery is real new cash;
            // unexplained surplus is reserved, not released as free liquidity.
            $shortFundingData=['collector_id'=>$shortCollector->id,'amount'=>'10.00','reference'=>'QA-SHORT-FUND',
                'evidence'=>'Synthetic shortage funding evidence','operation_uuid'=>'10000001-1111-4111-8111-111111111111'];
            $shortFundingPermit=$issueOpeningFundingPermit($actor,$shortFundingData,$fromId);
            $shortFund = $treasury->fund($shortCollector, $actor, $fromId, '10.00',
                'QA-SHORT-FUND', 'Synthetic shortage funding evidence',
                '10000001-1111-4111-8111-111111111111', $postingNow,null,null,$shortFundingPermit);
            $shortSession = $sessions->close($shortFund['session'], '8.00', 'Synthetic shortage count', $shortCollector,
                $issueSessionClose($shortCollector,(int)$shortFund['session']->id,'8.00','Synthetic shortage count'));
            $this->assertSame('-2.00', $shortSession->variance_amount);
            $shortSession = $sessions->decide($shortSession, true, $receiver,null,$issueSessionDecision($receiver,(int)$shortSession->id));
            $shortHandoverData=['amount'=>'8.00','reference'=>'QA-SHORT-HANDOVER','received_on'=>'2026-11-25',
                'evidence'=>'Synthetic physical shortage handover','treasury_account_id'=>$fromId,'operation_uuid'=>'10000002-1111-4111-8111-111111111111'];
            $shortHandoverPermit=$issueHandoverPermit($actor,(int)$shortSession->id,$shortHandoverData);
            $this->assertTrue($handover->receive($actor, (int) $shortSession->id, $fromId, '8.00',
                'QA-SHORT-HANDOVER', '2026-11-25', 'Synthetic physical shortage handover',
                '10000002-1111-4111-8111-111111111111', $postingNow,$shortHandoverPermit)['registry_created']);
            $this->assertSame(7825, $register->inspect($actor, $fromId)['provisional_recorded_balance_minor']);
            $runtimeActor = \App\Models\User::query()->findOrFail($actor->id);
            $runtimeReceiver = \App\Models\User::query()->findOrFail($receiver->id);
            $this->actingAs($runtimeActor, 'sanctum');
            $recoveryUuid = '10000003-1111-4111-8111-111111111111';
            $recoveryProposal = app(\App\Services\CustodyShortageRecoveryProposal::class);
            $recovery = app(\App\Services\CustodyShortageRecoveryWriter::class);
            $requestRecovery = fn () => $recoveryProposal->propose($runtimeActor, (int) $shortSession->id,
                $fromId, 'QA-SHORT-RECOVERY', 'Synthetic physical recovery evidence', $recoveryUuid, $postingNow, 200);
            $shortagePath = '/api/cash-sessions/'.$shortSession->id.'/shortage';
            $recoveryPayload = ['account_id' => $fromId, 'amount' => '2.00', 'reference' => 'QA-SHORT-RECOVERY',
                'evidence' => 'Synthetic physical recovery evidence', 'operation_uuid' => $recoveryUuid];
            $treasuryHttp($shortagePath.'/recovery-proposals',$recoveryPayload,$issued->plainTextToken)->assertStatus(409);
            $proposalPermit=$issueIndependentPermit($runtimeActor,fn($principal)=>$recoveryProposal->prepare(
                $principal,(int)$shortSession->id,$fromId,$recoveryPayload['reference'],$recoveryPayload['evidence'],
                $recoveryUuid,$postingNow,200));
            $treasuryHttp($shortagePath.'/recovery-proposals',array_replace($recoveryPayload,[
                'amount'=>'1.00','decision_permit'=>$proposalPermit]),$issued->plainTextToken)->assertStatus(409);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$proposalPermit),'consumed_at'=>null]);
            $treasuryHttp($shortagePath.'/recovery-proposals', $recoveryPayload+['decision_permit'=>$proposalPermit], $issued->plainTextToken)
                ->assertOk()->assertJsonPath('created', true);
            $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$proposalPermit))->sole()->consumed_at);
            $treasuryHttp($shortagePath.'/recovery-proposals', $recoveryPayload, $issued->plainTextToken)
                ->assertOk()->assertJsonPath('created', false);
            $this->assertDatabaseCount('custody_shortage_recoveries', 0);
            $proposalEvent = \App\Services\CustodyShortageRecoveryProposal::EVENT;
            $forgedProposal = (array) DB::table('audit_events')->where('event', $proposalEvent)
                ->where('entity_id', (string) $shortSession->id)->sole();
            unset($forgedProposal['id']);
            $forgedUuid = '10000049-1111-4111-8111-111111111111';
            $forgedProposal['entity_id'] = $shortSession->id.':'.$forgedUuid;
            $payload = json_decode($forgedProposal['after'], true, 512, JSON_THROW_ON_ERROR);
            $payload['operation_uuid'] = $forgedUuid;
            $payload['reference'] = 'QA-UNTRACKED-SHORTAGE-PROPOSAL';
            $forgedProposal['after'] = json_encode($payload, JSON_THROW_ON_ERROR);
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    fn () => DB::table('audit_events')->insert($forgedProposal));
                $this->fail('Untracked shortage proposal committed.');
            } catch (QueryException $error) {
                $this->assertContains((int) ($error->errorInfo[1] ?? 0), [1142, 1143]);
            }
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseMissing('audit_events', ['event' => $proposalEvent,
                'entity_id' => $forgedProposal['entity_id']]);
            $this->assertDatabaseCount('custody_shortage_recoveries', 0);
            // The request itself is an audit-backed business document.
            // A raw insert must not create an unresolved refund incident.
            $untrackedRefundUuid = '10000059-1111-4111-8111-111111111111';
            $untrackedRefund = \App\Services\CompletedCashRefundRequest::intent(
                (int) DB::table('payments')->orderBy('id')->value('id'), $fromId, '0.01',
                'QA-UNTRACKED-CASH-REFUND', '2026-11-25',
                'Synthetic untracked refund request', 'Synthetic unsupported disbursement evidence',
                $untrackedRefundUuid, (int) $runtimeActor->id);
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    fn () => DB::table('audit_events')->insert([
                        'event' => \App\Services\CompletedCashRefundRequest::EVENT,
                        'entity_type' => 'completed_cash_refund_request', 'entity_id' => $untrackedRefundUuid,
                        'actor_user_id' => $runtimeActor->id, 'source' => 'internal',
                        'after' => json_encode($untrackedRefund, JSON_THROW_ON_ERROR), 'occurred_at' => now(),
                    ]));
                $this->fail('Untracked completed refund incident committed.');
            } catch (QueryException $error) {
                $this->assertContains((int) ($error->errorInfo[1] ?? 0), [1142, 1143]);
            }
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseMissing('audit_events', ['entity_id' => $untrackedRefundUuid]);
            $approvalPayload = ['operation_uuid' => $recoveryUuid];
            $treasuryHttp($shortagePath.'/recovery-approval', $approvalPayload + ['amount' => '1.00'],
                $treasuryReceiverToken)->assertUnprocessable();
            $treasuryHttp($shortagePath.'/recovery-approval', $approvalPayload, $issued->plainTextToken)->assertStatus(409);
            $this->assertDatabaseCount('custody_shortage_recoveries', 0);
            // A treasury recovery leg is not sufficient without the
            // independently approved recovery document.
            $missingRecoveryUuid = '10000019-1111-4111-8111-111111111111';
            $postingsBefore = DB::table('treasury_postings')->count();
            $operationsBefore = DB::table('financial_posting_operations')->count();
            $eventsBefore = DB::table('financial_posting_events')->count();
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function (array $context) use ($fromId, $runtimeReceiver, $missingRecoveryUuid, $postingNow): void {
                        $postingId = DB::table('treasury_postings')->insertGetId([
                            'treasury_account_id' => $fromId, 'kind' => 'custody_shortage_recovery',
                            'amount_minor' => 200, 'effective_on' => $context['effective_on'],
                            'evidence_reference' => 'QA-MISSING-RECOVERY', 'posted_by' => $runtimeReceiver->id,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $this->assertTrue(app(\App\Services\FinancialPostingRegistry::class)->record(
                            $context, $missingRecoveryUuid, [[
                                'source_type' => 'treasury_posting', 'source_id' => (string) $postingId,
                                'leg' => 'treasury', 'amount_minor' => 200, 'currency' => 'YER',
                                'source_hash' => str_repeat('a', 64),
                            ]], $postingNow));
                    });
                $this->fail('Recovery posting committed without its approved document.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertContains((int) ($error->errorInfo[1] ?? 0), [1142,1143]);
            }
            $this->assertDatabaseMissing('treasury_postings', ['evidence_reference' => 'QA-MISSING-RECOVERY']);
            $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $missingRecoveryUuid]);
            $this->assertDatabaseCount('treasury_postings', $postingsBefore);
            $this->assertDatabaseCount('financial_posting_operations', $operationsBefore);
            $this->assertDatabaseCount('financial_posting_events', $eventsBefore);
            $this->assertDatabaseCount('custody_shortage_recoveries', 0);
            $this->assertSame(0, DB::transactionLevel());
            $treasuryHttp($shortagePath.'/recovery-approval',$approvalPayload,$treasuryReceiverToken)->assertStatus(409);
            $proposalId=(int)DB::table('audit_events')->where('event',$proposalEvent)
                ->where('entity_id',(string)$shortSession->id)->value('id');
            $recoveryPeriod=(int)DB::table('financial_periods')->where('scope_key','water')->where('month','2026-11')->value('id');
            try {
                DB::transaction(fn()=>DB::statement('CALL financial_record_cash_control(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[
                    $recoveryPeriod,'recover',$runtimeReceiver->id,$proposalId,null,null,null,null,null,null,null,null,
                    '2026-11-25',$postingNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]));
                $this->fail('Recovery raw SQL accepted without independent authority.');
            } catch (QueryException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertStringContainsString('Recovery independent permit required',$error->getMessage());
            }
            $recoveryPermit=$issueIndependentPermit($runtimeReceiver,fn($principal)=>$recovery->prepare(
                $principal,(int)$shortSession->id,$postingNow,$recoveryUuid));
            $recoveryState=fn()=>[
                'postings'=>DB::table('treasury_postings')->orderBy('id')->get()->all(),
                'recoveries'=>DB::table('custody_shortage_recoveries')->orderBy('id')->get()->all(),
                'operations'=>DB::table('financial_posting_operations')->orderBy('operation_uuid')->get()->all(),
                'events'=>DB::table('financial_posting_events')->orderBy('id')->get()->all(),
                'permit'=>DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$recoveryPermit))->sole(),
            ];
            $beforeRecovery=$recoveryState();
            $db->setDefaultConnection($admin);
            try {
                DB::unprepared("CREATE TRIGGER qa_fail_shortage_recovery_registry BEFORE INSERT ON financial_posting_events FOR EACH ROW BEGIN
                    IF NEW.operation_uuid='10000003-1111-4111-8111-111111111111' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA shortage recovery registry failure';
                    END IF; END");
            } finally { $use('runtime'); }
            try {
                $this->actingAs($runtimeReceiver,'sanctum');
                try {
                    $recovery->approve($runtimeReceiver,(int)$shortSession->id,$postingNow,$recoveryUuid,$recoveryPermit);
                    $this->fail('Shortage recovery committed without registry.');
                } catch (DomainException $error) {
                    $this->assertSame('shortage_recovery_permit_rejected',$error->getMessage());
                    $cause=$error;
                    while ($cause->getPrevious()!==null) $cause=$cause->getPrevious();
                    $this->assertStringContainsString('QA shortage recovery registry failure',$cause->getMessage());
                }
                $this->assertEquals($beforeRecovery,$recoveryState());
                $this->assertSame(0,DB::transactionLevel());
            } finally {
                $db->setDefaultConnection($admin);
                try { DB::unprepared('DROP TRIGGER IF EXISTS qa_fail_shortage_recovery_registry'); }
                finally { $use('runtime'); }
            }
            $recovered = $treasuryHttp($shortagePath.'/recovery-approval', $approvalPayload+['recovery_permit'=>$recoveryPermit],
                $treasuryReceiverToken)->assertOk()->assertJsonPath('registry_created', true)->json();
            $this->assertNotNull($recoveryState()['permit']->consumed_at);
            $this->assertDatabaseHas('financial_posting_events',['operation_uuid'=>$recoveryUuid,'leg'=>'treasury','amount_minor'=>200]);
            $treasuryHttp($shortagePath.'/recovery-approval', $approvalPayload,
                $treasuryReceiverToken)->assertOk()->assertJsonPath('registry_created', false);
            $this->actingAs($runtimeReceiver, 'sanctum');
            $recover = fn () => $recovery->approve($runtimeReceiver, (int) $shortSession->id, $postingNow, $recoveryUuid);
            $this->assertSame(200, $recovered['recovered_minor']);
            $this->assertFalse($recover()['registry_created']);
            $this->assertDatabaseCount('custody_shortage_recoveries', 1);
            $this->assertSame(8025, $register->inspect($actor, $fromId)['provisional_recorded_balance_minor']);
            $surplusFundingData=['collector_id'=>$surplusCollector->id,'amount'=>'10.00','reference'=>'QA-SURPLUS-FUND',
                'evidence'=>'Synthetic surplus funding evidence','operation_uuid'=>'10000004-1111-4111-8111-111111111111'];
            $surplusFundingPermit=$issueOpeningFundingPermit($actor,$surplusFundingData,$fromId);
            $surplusFund = $treasury->fund($surplusCollector, $actor, $fromId, '10.00',
                'QA-SURPLUS-FUND', 'Synthetic surplus funding evidence',
                '10000004-1111-4111-8111-111111111111', $postingNow,null,null,$surplusFundingPermit);
            $surplusSession = $sessions->close($surplusFund['session'], '12.00', 'Synthetic surplus count', $surplusCollector,
                $issueSessionClose($surplusCollector,(int)$surplusFund['session']->id,'12.00','Synthetic surplus count'));
            $this->assertSame('2.00', $surplusSession->variance_amount);
            $surplusSession = $sessions->decide($surplusSession, true, $receiver,null,$issueSessionDecision($receiver,(int)$surplusSession->id));
            $surplusHandoverData=['amount'=>'12.00','reference'=>'QA-SURPLUS-HANDOVER','received_on'=>'2026-11-25',
                'evidence'=>'Synthetic surplus physical handover','treasury_account_id'=>$fromId,'operation_uuid'=>'10000005-1111-4111-8111-111111111111'];
            $surplusHandoverPermit=$issueHandoverPermit($actor,(int)$surplusSession->id,$surplusHandoverData);
            $surplusHandover = fn () => $handover->receive($actor, (int) $surplusSession->id, $fromId, '12.00',
                'QA-SURPLUS-HANDOVER', '2026-11-25', 'Synthetic surplus physical handover',
                '10000005-1111-4111-8111-111111111111', $postingNow,$surplusHandoverPermit);
            $this->assertTrue($surplusHandover()['registry_created']);
            $this->assertFalse($surplusHandover()['registry_created']);
            $this->assertSame(200, DB::transaction(fn () => app(\App\Services\HandoverSurplusReservation::class)->forAccount($fromId)));
            $this->assertSame(8225, $register->inspect($actor, $fromId)['provisional_recorded_balance_minor']);
            $this->assertDatabaseCount('payments', 1);
            $this->assertDatabaseCount('transactions', 2);
            $pendingData=array_replace($out,['amount'=>'5.00','reference'=>'QA-FULL-PENDING']);
            $pendingUuid='ffffffff-ffff-4fff-8fff-ffffffffffff';
            $pendingTicket=$issueTransferPermit($actor,'dispatch',$pendingData,$pendingUuid);
            $pending=$transfer->dispatch($actor,$pendingData+['transfer_permit'=>$pendingTicket],$pendingUuid,$postingNow);
            $this->assertTrue($pending['registry_created']);
            $pendingId = (int) $pending['transfer']['id'];
            $this->assertSame(7725, $register->inspect($actor, $fromId)['provisional_recorded_balance_minor']);
            $this->assertDatabaseCount('financial_posting_operations', 14);
            $this->assertDatabaseCount('financial_posting_events', 14);
            // Separate cash-count lot, independent from the reserved till surplus.
            $counts = app(\App\Services\TreasuryCashCountService::class);
            $countPayload = ['counted_amount' => '125.25', 'reference' => 'QA-FULL-HELD-COUNT',
                'evidence' => 'Synthetic independent physical treasury count'];
            $countPath = '/api/treasury/accounts/'.$toId.'/cash-counts';
            $treasuryHttp($countPath,$countPayload,$issued->plainTextToken)->assertStatus(409);
            $countPermit=$issueIndependentPermit($actor,fn($principal)=>$counts->prepareCount($principal,(int)$toId,
                $countPayload['counted_amount'],$countPayload['reference'],$countPayload['evidence']));
            $treasuryHttp($countPath,array_replace($countPayload,['counted_amount'=>'125.24','observation_permit'=>$countPermit]),
                $issued->plainTextToken)->assertStatus(409);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$countPermit),'consumed_at'=>null]);
            $adminAction=function(\App\Models\User $principal,string $action,int $id,array $payload,?string $subject=null) use ($db,$use,$verifierSettings): array {
                $pair=sodium_crypto_sign_keypair();
                $settings=[
                    'database.financial_admin_bridge_worker'=>true,'database.financial_admin_bridge_identity'=>'water_full_reader@%',
                    'database.financial_http_write_worker'=>false,
                    'session.driver'=>'file','session.secure'=>true,'session.http_only'=>true,'session.domain'=>null,'cache.default'=>'file',
                    'financial_candidate.admin_action_public_key'=>base64_encode(sodium_crypto_sign_publickey($pair)),
                    'financial_candidate.admin_action_secret_key'=>base64_encode(sodium_crypto_sign_secretkey($pair)),
                    'financial_candidate.admin_action_audience'=>'qa-full-schema-admin',
                    'financial_candidate.reading_invoice_authority_url'=>'https://admin-'.substr(hash('sha256',sodium_crypto_sign_publickey($pair)),0,24).'.water.test/api/financial-authority/reading-invoice',
                ];
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                $intent=\App\Services\FinancialAdminActionProof::intent($action,$id,$payload);
                $birth=in_array($action,['subscriber_birth','meter_birth','meter_replace'],true);
                $operation=$birth?$action:$intent['authority']['financial_request']['operation'];
                $body=$intent['body'];
                $expectedStatus=match($action) {'receipt_void_request'=>202,'cash_receipt','subscriber_birth','meter_birth','meter_replace'=>201,default=>200};
                $header=\App\Services\FinancialAdminActionProof::HEADER;
                $url=$settings['financial_candidate.reading_invoice_authority_url'];
                try {
                    config($settings);
                    $use('reader');
                    app(\App\Services\FinancialAdminBridgeBoundaryService::class)->verify();
                    $this->postJson('/api/payments',[])->assertForbidden();
                    if ($action==='cash_count') {
                        // Use the real Laravel web guard and a persisted file
                        // session on the actual read-only MySQL account, not
                        // actingAs() or a directly manufactured delegation.
                        $priorRequest=app('request');
                        $priorStore=app('session.store');
                        $priorOrigin=config('financial_candidate.admin_action_runtime_origin');
                        $priorGuardDriver=config('auth.guards.web.driver');
                        config(['auth.guards.web.driver'=>'financial-read-only-session']);
                        $identityBefore=(array)DB::table('users')->find($principal->id);
                        $origin='https://qa-session-cash-count.water.test';
                        $target=$origin.'/'.$intent['path'];
                        $manager=new \Illuminate\Session\SessionManager(app());
                        $store=$manager->driver('file');
                        $store->start();
                        $originalSessionId=$store->getId();
                        $sessionRequest=\Illuminate\Http\Request::create('https://qa-admin.water.test/admin/treasury-cash-adjustments','POST');
                        $sessionRequest->setLaravelSession($store);
                        app()->instance('session.store',$store);
                        app()->instance('request',$sessionRequest);
                        app('auth')->forgetGuards();
                        config(['financial_candidate.admin_action_runtime_origin'=>$origin]);
                        $outboundProof=null;
                        $sent=0;
                        \Illuminate\Support\Facades\Http::fake([$target=>function($outbound) use ($header,$intent,&$outboundProof,&$sent) {
                            $sent++;
                            $this->assertEquals($intent['body'],$outbound->data());
                            $this->assertFalse($outbound->hasHeader('Authorization'));
                            $this->assertFalse($outbound->hasHeader('Cookie'));
                            $outboundProof=$outbound->header($header)[0]??null;
                            return \Illuminate\Support\Facades\Http::response(['session_transport_only'=>true],200);
                        }]);
                        $bridge=app(\App\Services\FinancialAdminBridge::class);
                        $denySession=function() use($bridge,$action,$id,$payload):void {
                            try {
                                $bridge->execute($action,$id,$payload);
                                $this->fail('Admin delegation without valid session was accepted.');
                            } catch (DomainException $error) {
                                $this->assertSame('admin_bridge_session_required',$error->getMessage());
                            }
                        };
                        try {
                            $guard=auth('web');
                            $denySession();
                            $this->assertFalse($guard->attempt(['email'=>$principal->email,'password'=>'wrong-qa-password'],false));
                            $denySession();
                            $this->assertInstanceOf(\App\Auth\ReadOnlyAdminSessionGuard::class,$guard);
                            // Even a forged remember=true cannot create a persistent login cookie.
                            $this->assertTrue($guard->attempt(['email'=>$principal->email,'password'=>'password'],true));
                            $this->assertFalse(app('cookie')->hasQueued($guard->getRecallerName()));
                            $this->assertSame($identityBefore,(array)DB::table('users')->find($principal->id));
                            $this->assertNotSame($originalSessionId,$store->getId());
                            $sessionId=$store->getId();
                            $store->save();
                            $reloaded=(new \Illuminate\Session\SessionManager(app()))->driver('file');
                            $reloaded->setId($sessionId);
                            $reloaded->start();
                            $sessionRequest->setLaravelSession($reloaded);
                            app()->instance('session.store',$reloaded);
                            app('auth')->forgetGuards();
                            $guard=auth('web');
                            $this->assertSame((int)$principal->id,(int)$guard->id());
                            $this->assertSame((int)$principal->id,(int)$reloaded->get($guard->getName()));
                            $sessionRequest->headers->set('Authorization','Bearer invalid-qa-bearer');
                            $denySession();
                            $sessionRequest->headers->remove('Authorization');
                            $sessionRequest->setMethod('GET');
                            $denySession();
                            $sessionRequest->setMethod('POST');
                            $reloaded->put($guard->getName(),(int)$principal->id+999999);
                            $denySession();
                            $reloaded->put($guard->getName(),(int)$principal->id);
                            $this->assertSame(['session_transport_only'=>true],$bridge->execute($action,$id,$payload));
                            $this->assertSame(1,$sent);
                            $this->assertIsString($outboundProof);
                            $proof=$outboundProof;
                            // A proof is produced only once. A session without
                            // its principal cannot produce a new delegation.
                            $guard->logout();
                            $this->assertNull($reloaded->get($guard->getName()));
                            $denySession();
                            $this->assertSame(1,$sent);
                            $this->assertSame($identityBefore,(array)DB::table('users')->find($principal->id));
                        } finally {
                            $store->getHandler()->destroy($store->getId());
                            app()->instance('session.store',$priorStore);
                            app()->instance('request',$priorRequest);
                            app('auth')->forgetGuards();
                            config(['financial_candidate.admin_action_runtime_origin'=>$priorOrigin,'auth.guards.web.driver'=>$priorGuardDriver]);
                        }
                    } else {
                        $proof=\App\Services\FinancialAdminActionProof::sign($principal,$intent);
                    }
                    config(['database.financial_admin_bridge_worker'=>false,'financial_candidate.admin_action_secret_key'=>null]);
                    $verifier=array_replace($verifierSettings,[
                        'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                        'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                        'database.financial_front_read_worker'=>false,
                    ]);
                    $priorVerifier=[];
                    foreach ($verifier as $key=>$value) $priorVerifier[$key]=config($key);
                    try {
                        config($verifier);
                        $db->setDefaultConnection('full_refund_verifier');
                        app('auth')->forgetGuards();
                        $tampered=$intent['authority'];
                        if ($birth) {
                            $key=$action==='subscriber_birth'?'subscriber':'meter';
                            $field=$action==='subscriber_birth'?'name':'unique_code';
                            $tampered[$key][$field]='Changed identity not approved by administrator';
                        } else {
                            $tampered['financial_request']['arguments']['evidence']='Changed evidence not approved by administrator';
                        }
                        $this->postJson('/api/financial-authority/reading-invoice',$tampered,[$header=>$proof])->assertForbidden();
                        $response=$this->postJson('/api/financial-authority/reading-invoice',$intent['authority'],[$header=>$proof])
                            ->assertOk()->assertJsonPath('operation',$operation);
                        $identityKey=$birth?'operation':($operation==='receipt_void_reject'?'request_id':($subject===null?'operation_uuid':'subject'));
                        $identity=$birth?$operation:($operation==='receipt_void_reject'?(string)$body['request_id']:($subject??$intent['authority']['financial_request']['arguments']['uuid']));
                        $response->assertJsonPath($identityKey,$identity);
                        $ticket=$response->json('permit');
                    } finally {
                        $use('runtime');
                        $db->purge('full_refund_verifier');
                        config($priorVerifier);
                        app('auth')->forgetGuards();
                    }
                    $calls=0;
                    \Illuminate\Support\Facades\Http::fake([$url=>function($request) use ($header,$proof,$intent,$ticket,$operation,$identityKey,$identity,&$calls) {
                        $calls++;
                        $this->assertTrue($request->hasHeader($header,$proof));
                        $this->assertFalse($request->hasHeader('Authorization'));
                        $this->assertEquals($intent['authority'],$request->data());
                        return \Illuminate\Support\Facades\Http::response(['permit'=>$ticket,'operation'=>$operation,$identityKey=>$identity],200);
                    }]);
                    config(['database.financial_http_write_worker'=>true]);
                    $path='/'.$intent['path'];
                    $changed=$birth?[$action==='subscriber_birth'?'name':'unique_code'=>'Changed unsigned identity']:['evidence'=>'Changed unsigned evidence'];
                    $this->postJson($path,array_replace($body,$changed),[$header=>$proof])->assertForbidden();
                    app('auth')->forgetGuards();
                    $this->postJson('/api/payments',[],[$header=>$proof])->assertForbidden();
                    app('auth')->forgetGuards();
                    // For synthetic birth fixtures only, preserve the exception chain
                    // in CI rather than hiding the precise cause behind HTTP 409.
                    if ($birth) $this->withoutExceptionHandling();
                    try {
                        $result=$this->postJson($path,$body,[$header=>$proof])->assertStatus($expectedStatus)->json();
                    } finally {
                        if ($birth) $this->withExceptionHandling();
                    }
                    $this->assertSame(1,$calls);
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$ticket))->sole()->consumed_at);
                    app('auth')->forgetGuards();
                    $retry=$this->postJson($path,$body,[$header=>$proof]);
                    if ($action==='cash_session_decision') $retry->assertStatus(409);
                    else $retry->assertStatus($expectedStatus);
                    if ($birth) {
                        $key=match($action){'subscriber_birth'=>'subscriber','meter_replace'=>'current_meter',default=>'meter'};
                        $retry->assertJsonPath($key.'.id',$result[$key]['id']);
                    }
                    $this->assertSame(1,$calls);
                    return $result;
                } finally {
                    config($prior);
                    $use('runtime');
                    app('auth')->forgetGuards();
                }
            };
            // The bank endpoint is a separate role with its own fixed issuer/executor.
            $signedBankAction=function(\App\Models\User $principal,string $action,int $id,array $payload) use($db,$use):array {
                $pair=sodium_crypto_sign_keypair();
                $settings=[
                    'database.financial_admin_bridge_worker'=>true,'database.financial_admin_bridge_identity'=>'water_full_reader@%',
                    'database.financial_bank_import_worker'=>false,'database.financial_http_write_worker'=>false,
                    'session.driver'=>'file','session.secure'=>true,'session.http_only'=>true,'session.domain'=>null,'cache.default'=>'file',
                    'financial_candidate.admin_action_public_key'=>base64_encode(sodium_crypto_sign_publickey($pair)),
                    'financial_candidate.admin_action_secret_key'=>base64_encode(sodium_crypto_sign_secretkey($pair)),
                    'financial_candidate.admin_action_audience'=>'qa-full-schema-bank-admin',
                ];
                $prior=[];
                foreach ($settings as $k=>$v) $prior[$k]=config($k);
                $intent=\App\Services\FinancialAdminActionProof::intent($action,$id,$payload);
                $header=\App\Services\FinancialAdminActionProof::HEADER;
                $path='/'.$intent['path'];
                try {
                    config($settings);
                    $use('reader');
                    app(\App\Services\FinancialAdminBridgeBoundaryService::class)->verify();
                    $proof=\App\Services\FinancialAdminActionProof::sign($principal,$intent);
                    config(['database.financial_admin_bridge_worker'=>false,'financial_candidate.admin_action_secret_key'=>null,
                        'database.financial_http_write_worker'=>true]);
                    $use('runtime');
                    app('auth')->forgetGuards();
                    $this->postJson($path,$intent['body'],[$header=>$proof])->assertForbidden();
                    config(['database.financial_http_write_worker'=>false,'database.financial_bank_import_worker'=>true]);
                    $db->setDefaultConnection('full_authorizer');
                    app('auth')->forgetGuards();
                    $this->postJson($path,array_replace($intent['body'],['evidence'=>'Changed unsigned bank evidence']),[$header=>$proof])->assertForbidden();
                    app('auth')->forgetGuards();
                    $this->postJson('/api/payments',[],[$header=>$proof])->assertForbidden();
                    app('auth')->forgetGuards();
                    $result=$this->postJson($path,$intent['body'],[$header=>$proof])->assertOk()->json();
                    app('auth')->forgetGuards();
                    $replay=$this->postJson($path,$intent['body'],[$header=>$proof])->assertOk()->json();
                    $this->assertEquals($result,$replay);
                    $statementId=(int)($action==='bank_statement_import'?$result['statement']['id']
                        :($action==='bank_fee_record'?$result['reconciliation']['statement']['id']:$result['statement']['id']));
                    config(['database.financial_bank_import_worker'=>false,'database.financial_admin_bridge_worker'=>true,
                        'financial_candidate.admin_action_secret_key'=>$settings['financial_candidate.admin_action_secret_key']]);
                    $use('reader');
                    $report=app(\App\Services\BankReconciliationService::class)->inspect($principal,$statementId);
                    $this->assertTrue($report['statement_integrity_matches']);
                    $this->assertFalse($report['certified_balance']);
                    $this->assertSame($statementId,(int)$report['statement']['id']);
                    return $result;
                } finally {
                    config($prior);
                    $db->setDefaultConnection('full_authorizer');
                    app('auth')->forgetGuards();
                }
            };
            $count=$adminAction($actor,'cash_count',(int)$toId,$countPayload,$countPayload['reference']);
            $countId = (int) $count['count']['id'];
            $treasuryHttp($countPath, $countPayload, $issued->plainTextToken)->assertOk()
                ->assertJsonPath('count.id', $countId);
            $this->assertSame(500, (int) $count['count']['variance_minor']);
            // Unsigned raw count and review calls are rejected by SQL itself,
            // before any untracked document can reach the application gate.
            $rawCount = (array) DB::table('treasury_cash_counts')->where('id', $countId)->sole();
            unset($rawCount['id']);
            $rawCount['reference'] = 'QA-UNTRACKED-CASH-COUNT';
            $rawCashControl = static function (array $context, string $kind, int $actor, int $target,
                array $fields = []) use ($postingNow): array {
                $statement = DB::connection()->getPdo()->prepare('CALL financial_record_cash_control('.implode(',', array_fill(0, 14, '?')).')');
                try {
                    $statement->execute([$context['period_id'], $kind, $actor, $target, $fields['minor'] ?? null,
                        $fields['balance'] ?? null, $fields['hash'] ?? null, $fields['reference'] ?? null,
                        $fields['evidence'] ?? null, $fields['accept'] ?? null, $fields['classification'] ?? null,
                        $fields['reason'] ?? null, $context['effective_on'],
                        $postingNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
                    return $statement->fetch(\PDO::FETCH_ASSOC);
                } finally {
                    $statement->closeCursor();
                }
            };
            foreach ([
                fn (array $context) => $rawCashControl($context, 'count', (int) $rawCount['counted_by'], (int) $rawCount['treasury_account_id'],
                    ['minor' => $rawCount['counted_minor'], 'balance' => $rawCount['recorded_minor'],
                        'hash' => $rawCount['ledger_hash'], 'reference' => $rawCount['reference'], 'evidence' => $rawCount['evidence']]),
                fn (array $context) => $rawCashControl($context, 'review', (int) $receiver->id, $countId,
                    ['accept' => 1, 'evidence' => 'Synthetic untracked review evidence']),
            ] as $rawObservation) {
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water',
                        $postingNow->setTimezone(new \DateTimeZone('Asia/Aden'))->format('Y-m-d'), $postingNow,
                        fn (array $context) => $rawObservation($context));
                    $this->fail('Unsigned cash observation committed.');
                } catch (\PDOException $error) {
                    $this->assertSame(1644,(int)$error->errorInfo[1]);
                    $this->assertStringContainsString('Cash observation independent permit required',$error->getMessage());
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertDatabaseMissing('treasury_cash_counts', ['reference' => $rawCount['reference']]);
                $this->assertDatabaseMissing('treasury_cash_count_reviews', ['treasury_cash_count_id' => $countId]);
            }
            $reviewPath = '/api/treasury/cash-counts/'.$countId.'/review';
            $reviewPayload = ['accept' => true, 'evidence' => 'Synthetic independent review of treasury count'];
            $treasuryHttp($reviewPath, $reviewPayload, $issued->plainTextToken)->assertForbidden();
            $treasuryHttp($reviewPath,$reviewPayload,$treasuryReceiverToken)->assertStatus(409);
            $reviewPermit=$issueIndependentPermit($receiver,fn($principal)=>$counts->prepareReview($principal,$countId,true,$reviewPayload['evidence']));
            $treasuryHttp($reviewPath,array_replace($reviewPayload,['accept'=>false,'observation_permit'=>$reviewPermit]),
                $treasuryReceiverToken)->assertStatus(409);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$reviewPermit),'consumed_at'=>null]);
            $adminAction($receiver,'cash_review',$countId,$reviewPayload,(string)$countId);
            $treasuryHttp($reviewPath, $reviewPayload, $treasuryReceiverToken)->assertOk();
            $treasuryHttp($reviewPath, array_replace($reviewPayload, ['accept' => false]), $treasuryReceiverToken)
                ->assertStatus(409);
            $authorizedCount=function(\App\Models\User $principal,int $account,string $amount,string $reference,string $evidence) use ($counts,$issueIndependentPermit): array {
                $ticket=$issueIndependentPermit($principal,fn($actor)=>$counts->prepareCount($actor,$account,$amount,$reference,$evidence));
                $this->actingAs($principal,'sanctum');
                return $counts->record($principal,$account,$amount,$reference,$evidence,$ticket);
            };
            $authorizedReview=function(\App\Models\User $principal,int $id,bool $accept,string $evidence) use ($counts,$issueIndependentPermit): array {
                $ticket=$issueIndependentPermit($principal,fn($actor)=>$counts->prepareReview($actor,$id,$accept,$evidence));
                $this->actingAs($principal,'sanctum');
                return $counts->review($principal,$id,$accept,$evidence,$ticket);
            };
            $adjuster = app(\App\Services\GatedCashCountAdjustmentWriter::class);
            $adjust = fn () => $adjuster->adjust($receiver, $countId, 'QA-FULL-HELD-ADJ',
                'unattributed_cash_held', 'Synthetic confirmed unexplained physical surplus',
                'Synthetic physical investigation evidence',
                '10000006-1111-4111-8111-111111111111', $postingNow);
            $adjustmentPath = '/api/treasury/cash-counts/'.$countId.'/adjustment';
            $adjustmentPayload = ['reference' => 'QA-FULL-HELD-ADJ', 'classification' => 'unattributed_cash_held',
                'reason' => 'Synthetic confirmed unexplained physical surplus', 'evidence' => 'Synthetic physical investigation evidence',
                'operation_uuid' => '10000006-1111-4111-8111-111111111111'];
            $treasuryHttp($adjustmentPath, array_diff_key($adjustmentPayload, ['operation_uuid' => true]),
                $treasuryReceiverToken)->assertUnprocessable();
            // A registered cash surplus without its matching liability
            // must roll back, even when the count and review already exist.
            $missingLotUuid = '10000018-1111-4111-8111-111111111111';
            $reviewId = DB::table('treasury_cash_count_reviews')->where('treasury_cash_count_id', $countId)->value('id');
            $before = DB::table('treasury_postings')->count();
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                    function (array $context) use ($countId, $receiver, $missingLotUuid, $postingNow, $rawCashControl): void {
                        $result = $rawCashControl($context, 'adjust', (int) $receiver->id, $countId,
                            ['classification' => 'unattributed_cash_held', 'reference' => 'QA-MISSING-LOT',
                                'reason' => 'Synthetic missing liability probe', 'evidence' => 'Synthetic physical count evidence']);
                        $postingId = (int) $result['posting_id'];
                        $this->assertTrue(app(\App\Services\FinancialPostingRegistry::class)->record(
                            $context, $missingLotUuid, [[
                                'source_type' => 'treasury_posting', 'source_id' => (string) $postingId,
                                'leg' => 'treasury', 'amount_minor' => 500, 'currency' => 'YER',
                                'source_hash' => str_repeat('a', 64),
                            ]], $postingNow));
                    });
                $this->fail('Cash surplus committed without a liability.');
            } catch (\PDOException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertSame('Cash adjustment independent permit required',$error->errorInfo[2]);
            }
            $this->assertDatabaseMissing('treasury_cash_adjustments', ['reference' => 'QA-MISSING-LOT']);
            $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $missingLotUuid]);
            $this->assertDatabaseCount('treasury_postings', $before);
            $this->assertDatabaseCount('treasury_held_cash_liabilities', 0);
            $this->assertSame(0, DB::transactionLevel());
            $issueAdjustmentPermit=function(\App\Models\User $principal,int $id,array $data) use ($db,$use,$verifierSettings): string {
                $settings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $principal=\App\Models\User::findOrFail($principal->id);
                    $this->actingAs($principal,'sanctum');
                    return app(\App\Services\GatedCashCountAdjustmentWriter::class)->prepare($principal,$id,
                        $data['reference'],$data['classification'],$data['reason'],$data['evidence'],$data['operation_uuid'],now()->toDateTimeImmutable());
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
            };
            $treasuryHttp($adjustmentPath,$adjustmentPayload,$treasuryReceiverToken)->assertStatus(409);
            $adjustmentPermit=$issueAdjustmentPermit($receiver,$countId,$adjustmentPayload);
            $treasuryHttp($adjustmentPath,array_replace($adjustmentPayload,['reason'=>'Changed synthetic physical surplus investigation',
                'adjustment_permit'=>$adjustmentPermit]),$treasuryReceiverToken)->assertStatus(409);
            $this->assertDatabaseCount('treasury_held_cash_liabilities',0);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$adjustmentPermit),'consumed_at'=>null]);
            $adjusted=$adminAction($receiver,'cash_adjustment',$countId,$adjustmentPayload);
            $lotId = (int) $adjusted['held_liability_id'];
            $this->assertGreaterThan(0, $lotId);
            $lotBefore=DB::table('treasury_held_cash_liabilities')->orderBy('id')->get()->all();
            $adjustmentRegistryBefore=DB::table('financial_posting_events')->orderBy('id')->get()->all();
            $recognizedLot=DB::table('treasury_held_cash_liabilities')->where('id',$lotId)->sole();
            $recognitionPeriod=(int) DB::table('financial_periods')->where('month','2026-11')->sole()->id;
            DB::transaction(function () use ($recognizedLot,$recognitionPeriod): void {
                try {
                    $stmt=DB::connection()->getPdo()->prepare('CALL financial_record_held_cash(?,?,?,?,?,?,?,?,?,?,?,?,?)');
                    try {
                        $stmt->execute([$recognitionPeriod,'recognize',null,$recognizedLot->treasury_cash_adjustment_id,
                            null,$recognizedLot->operation_uuid,null,null,null,null,'2026-11-25','2026-11-25 08:30:00',null]);
                    } finally { $stmt->closeCursor(); }
                    $this->fail('Standalone held recognition accepted.');
                } catch (\PDOException $error) {
                    $this->assertSame(1644,(int)$error->errorInfo[1]);
                    $this->assertSame('Held cash request invalid',$error->errorInfo[2]);
                }
            });
            $this->assertEquals($lotBefore,DB::table('treasury_held_cash_liabilities')->orderBy('id')->get()->all());
            $this->assertEquals($adjustmentRegistryBefore,DB::table('financial_posting_events')->orderBy('id')->get()->all());
            $treasuryHttp($adjustmentPath, $adjustmentPayload, $treasuryReceiverToken)->assertOk()
                ->assertJsonPath('held_liability_id', $lotId);
            $treasuryHttp($adjustmentPath, $adjustmentPayload + ['amount' => '1.00'], $treasuryReceiverToken)
                ->assertUnprocessable();
            $this->assertFalse($adjust()['registry_created']);
            $held = app(\App\Services\TreasuryHeldCashLiabilityService::class);
            $date = '2026-11-25';
            $assignmentUuid = '10000007-1111-4111-8111-111111111111';
            $payoutUuid = '10000008-1111-4111-8111-111111111111';
            $creditUuid = '10000009-1111-4111-8111-111111111111';
            $assign = fn (?string $permit=null) => $held->assign($collector, $lotId, (int) $subscriber->id, 500,
                'QA-FULL-HELD-OWNER', 'Synthetic independently documented ownership of funds',
                $assignmentUuid, $date, $postingNow,$permit);
            // A structurally valid assignment can still carry a false
            // fingerprint. The actual source must be reconstructed before commit.
            $forgedAssignmentUuid = '10000022-1111-4111-8111-111111111111';
            $heldBefore = DB::table('financial_posting_operations')->count();
            $heldEventsBefore = DB::table('financial_posting_events')->count();
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', $date, $postingNow,
                    function (array $context) use ($lotId, $subscriber, $collector, $forgedAssignmentUuid, $postingNow): void {
                        $base = ['source_type' => 'held_cash_assignment', 'source_id' => $forgedAssignmentUuid,
                            'currency' => 'YER', 'source_hash' => str_repeat('a', 64)];
                        $legs = [$base + ['leg' => 'identified_liability', 'amount_minor' => 100],
                            $base + ['leg' => 'unidentified_liability', 'amount_minor' => -100]];
                        $this->assertTrue(app(\App\Services\FinancialPostingRegistry::class)
                            ->record($context, $forgedAssignmentUuid, $legs, $postingNow));
                        app(\App\Services\FinancialHeldCashRoutine::class)->assign([
                            'operation_uuid' => $forgedAssignmentUuid, 'liability_id' => $lotId,
                            'subscriber_id' => $subscriber->id, 'approved_by' => $collector->id,
                            'amount_minor' => 100, 'effective_on' => $context['effective_on'],
                            'reference' => 'QA-FORGED-HELD-ASSIGN', 'evidence' => 'Synthetic incorrect fingerprint probe',
                        ]);
                        $this->assertDatabaseHas('treasury_held_cash_assignments', ['operation_uuid' => $forgedAssignmentUuid]);
                    });
                $this->fail('Incorrect held assignment fingerprint accepted.');
            } catch (DomainException $error) {
                $this->assertSame('financial_atomic_registry_required', $error->getMessage());
            }
            $this->assertDatabaseMissing('treasury_held_cash_assignments', ['operation_uuid' => $forgedAssignmentUuid]);
            $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $forgedAssignmentUuid]);
            $this->assertDatabaseCount('financial_posting_operations', $heldBefore);
            $this->assertDatabaseCount('financial_posting_events', $heldEventsBefore);
            $this->assertDatabaseCount('treasury_held_cash_assignments', 0);
            $this->assertSame(0, DB::transactionLevel());
            try {
                $assign();
                $this->fail('Assignment without independent permit.');
            } catch (DomainException $error) {
                $this->assertSame('held_independent_permit_required',$error->getMessage());
            }
            $heldEndpointPermit=function(\App\Models\User $principal,string $token,string $operation,array $args) use ($issueIndependentPermit): string {
                return $issueIndependentPermit($principal,function() use ($token,$operation,$args): string {
                    $headers=['Authorization'=>'Bearer '.$token];
                    $body=['financial_request'=>['operation'=>$operation,'arguments'=>$args]];
                    $invalid=$body;
                    $invalid['financial_request']['arguments']['actor_id']=123456;
                    $this->postJson('/api/financial-authority/reading-invoice',$invalid,$headers)->assertStatus(409);
                    return $this->postJson('/api/financial-authority/reading-invoice',$body,$headers)->assertOk()
                        ->assertJsonPath('operation',$operation)->assertJsonPath('operation_uuid',$args['uuid'])->json('permit');
                });
            };
            $heldHttp=function(string $token,string $operation,array $args,string $ticket,string $path,array $payload):array {
                $url='https://qa-held-'.substr(hash('sha256',$ticket),0,24).'.water.test/api/financial-authority/reading-invoice';
                $prior=['financial_candidate.reading_invoice_authority_url'=>config('financial_candidate.reading_invoice_authority_url'),
                    'database.financial_http_write_worker'=>config('database.financial_http_write_worker')];
                $calls=[];
                config(['financial_candidate.reading_invoice_authority_url'=>$url,'database.financial_http_write_worker'=>true]);
                \Illuminate\Support\Facades\Http::fake([$url=>function($outbound) use($operation,$args,$ticket,&$calls) {
                    $calls[]=$outbound;
                    return \Illuminate\Support\Facades\Http::response(['permit'=>$ticket,'operation'=>$operation,'operation_uuid'=>$args['uuid']],200);
                }]);
                try {
                    app('auth')->forgetGuards();
                    $headers=['Authorization'=>'Bearer '.$token];
                    $this->postJson($path,$payload+['permit'=>$ticket],$headers)->assertUnprocessable();
                    app('auth')->forgetGuards();
                    $response=$this->postJson($path,$payload,$headers);
                    $this->assertCount(1,$calls,$operation.': '.(string)$response->json('message'));
                    $this->assertTrue($calls[0]->hasHeader('Authorization','Bearer '.$token));
                    $this->assertEquals(['financial_request'=>['operation'=>$operation,'arguments'=>$args]],$calls[0]->data());
                    $this->assertSame(200,$response->getStatusCode(),$operation.': '.(string)$response->json('message'));
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$ticket))->sole()->consumed_at);
                    app('auth')->forgetGuards();
                    $replay=$this->postJson($path,$payload,$headers)->assertOk()->assertJsonPath('created',false);
                    $this->assertCount(1,$calls);
                    return $response->json();
                } finally {
                    config($prior);
                    app('auth')->forgetGuards();
                }
            };
            $heldReleaseHttp=fn(string $token,string $operation,array $args,string $ticket,string $suffix,array $payload):array =>
                $heldHttp($token,$operation,$args,$ticket,'/api/treasury/accounts/'.$toId.'/held-release-'.$suffix,$payload);
            $assignmentPermit=$heldEndpointPermit($collector,$collectorToken,'held_assign',[
                'liability_id'=>$lotId,'subscriber_id'=>(int)$subscriber->id,'minor'=>500,
                'reference'=>'QA-FULL-HELD-OWNER','evidence'=>'Synthetic independently documented ownership of funds',
                'uuid'=>$assignmentUuid,'day'=>$date]);
            try {
                $held->assign($collector,$lotId,(int)$subscriber->id,499,'QA-FULL-HELD-OWNER',
                    'Synthetic independently documented ownership of funds',$assignmentUuid,$date,$postingNow,$assignmentPermit);
                $this->fail('Changed assignment accepted.');
            } catch (DomainException $error) {
                $this->assertSame('held_authority_permit_rejected',$error->getMessage());
            }
            $this->assertDatabaseCount('treasury_held_cash_assignments',0);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$assignmentPermit),'consumed_at'=>null]);
            $assigned=$adminAction($collector,'held_assign',(int)$lotId,[
                'subscriber_id'=>(int)$subscriber->id,'amount_minor'=>500,'reference'=>'QA-FULL-HELD-OWNER',
                'evidence'=>'Synthetic independently documented ownership of funds','operation_uuid'=>$assignmentUuid]);
            $this->actingAs($collector,'sanctum');
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$assignmentPermit),'consumed_at'=>null]);
            $this->assertTrue($assigned['created']);
            $this->assertSame(500, $assigned['identified_minor']);
            $this->assertSame(0, $assigned['unidentified_minor']);
            $this->assertFalse($assign()['created']);
            // A registry-first assignment must not commit if the adapter
            // omits the source document, even with two well-formed legs.
            $missingAssignment = '10000017-1111-4111-8111-111111111111';
            $orphanLegs = DB::table('financial_posting_events')->where('operation_uuid', $assignmentUuid)
                ->orderBy('id')->get()->map(static fn ($event): array => [
                    'source_type' => $event->source_type, 'source_id' => $missingAssignment,
                    'leg' => $event->leg, 'amount_minor' => (int) $event->amount_minor,
                    'currency' => $event->currency, 'source_hash' => $event->source_hash,
                ])->all();
            $operationsBefore = DB::table('financial_posting_operations')->count();
            $eventsBefore = DB::table('financial_posting_events')->count();
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', $date, $postingNow,
                    function (array $context) use ($missingAssignment, $orphanLegs, $postingNow): void {
                        $this->assertTrue(app(\App\Services\FinancialPostingRegistry::class)
                            ->record($context, $missingAssignment, $orphanLegs, $postingNow));
                    });
                $this->fail('Held cash assignment registry committed without its document.');
            } catch (DomainException $error) {
                $this->assertSame('financial_atomic_registry_required', $error->getMessage());
            }
            $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $missingAssignment]);
            $this->assertDatabaseCount('financial_posting_operations', $operationsBefore);
            $this->assertDatabaseCount('financial_posting_events', $eventsBefore);
            $this->assertDatabaseCount('treasury_held_cash_assignments', 1);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(-6, app(\App\Services\TransactionService::class)->accountBalanceMinor($subscriber));
            $pay = fn (?string $permit=null) => $held->payout($surplusCollector, $assignmentUuid, 200,
                'QA-FULL-HELD-PAID', 'Synthetic signed receipt of cash by the owner',
                $payoutUuid, $date, $postingNow,$permit);
            try {
                $pay();
                $this->fail('Payout accepted without independent authorization.');
            } catch (DomainException $error) {
                $this->assertSame('held_cash_payout_authorization_required', $error->getMessage());
            }
            $authorize = fn (?string $permit=null) => $held->authorizePayout($shortCollector, $surplusCollector, $assignmentUuid, 200,
                'QA-FULL-HELD-AUTH', 'Synthetic independent prior cash return authorization',
                $payoutUuid, $date, $postingNow,$permit);
            // Cancellation releases only reserved payout authority. It
            // must never discharge the actual identified liability.
            $cancelUuid = '10000029-1111-4111-8111-111111111111';
            $cancelEvidence = 'Synthetic independent withdrawal of unused payout authorization';
            $inspectHeld = fn () => DB::transaction(fn () => $held->inspect($lotId));
            $beforeCancel = $inspectHeld();
            $cancelTreasury = DB::table('treasury_postings')->count();
            $cancelOps = DB::table('financial_posting_operations')->count();
            $cancelEvents = DB::table('financial_posting_events')->count();
            $cancelAuthPermit=$issueIndependentPermit($shortCollector,fn($principal)=>$held->preparePayoutAuthorization(
                $principal,$surplusCollector,$assignmentUuid,200,'QA-FULL-HELD-CANCEL-AUTH',
                'Synthetic prior authorization to be withdrawn independently',$cancelUuid,$date,$postingNow));
            $this->assertTrue($held->authorizePayout($shortCollector, $surplusCollector, $assignmentUuid, 200,
                'QA-FULL-HELD-CANCEL-AUTH', 'Synthetic prior authorization to be withdrawn independently',
                $cancelUuid, $date, $postingNow,$cancelAuthPermit)['created']);
            $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$cancelAuthPermit))->sole()->consumed_at);
            $this->assertSame(200, $inspectHeld()['pending_authorized_minor']);
            // Even within the transaction gate, raw authority document
            // insertion cannot silently bypass the reviewed writer.
            $rawAuth = (array) DB::table('treasury_held_cash_payout_authorizations')
                ->where('operation_uuid', $cancelUuid)->sole();
            $rawAuth['operation_uuid'] = '10000039-1111-4111-8111-111111111111';
            $rawAuth['reference'] = 'QA-UNTRACKED-HELD-AUTH';
            foreach ([
                fn () => app(\App\Services\FinancialHeldCashRoutine::class)->authorize($rawAuth, $postingNow),
                fn () => app(\App\Services\FinancialHeldCashRoutine::class)->cancel([
                    'operation_uuid' => $cancelUuid, 'cancelled_by' => $shortCollector->id,
                    'effective_on' => $date, 'evidence' => $cancelEvidence]),
            ] as $rawAuthorityWrite) {
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water', $date, $postingNow,
                        fn () => $rawAuthorityWrite());
                    $this->fail('Untracked held authority write committed.');
                } catch (DomainException $error) {
                    $this->assertSame('held_independent_permit_required', $error->getMessage());
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertDatabaseMissing('treasury_held_cash_payout_authorizations', [
                    'operation_uuid' => $rawAuth['operation_uuid']]);
                $this->assertDatabaseMissing('treasury_held_cash_payout_cancellations', ['operation_uuid' => $cancelUuid]);
                $this->assertSame(200, $inspectHeld()['pending_authorized_minor']);
            }
            try {
                $held->cancelPayoutAuthorization($surplusCollector, $cancelUuid, $cancelEvidence, $date, $postingNow);
                $this->fail('Payout executor cancelled own authorization.');
            } catch (DomainException $error) {
                $this->assertSame('held_cash_cancel_independence', $error->getMessage());
            }
            $cancelPermit=$issueIndependentPermit($shortCollector,fn($principal)=>$held->preparePayoutCancellation($principal,$cancelUuid,$cancelEvidence,$date,$postingNow));
            $this->assertTrue($adminAction($shortCollector,'held_cancel',(int)$lotId,
                ['operation_uuid'=>$cancelUuid,'evidence'=>$cancelEvidence])['created']);
            $this->actingAs($shortCollector,'sanctum');
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$cancelPermit),'consumed_at'=>null]);
            $this->assertFalse($held->cancelPayoutAuthorization($shortCollector, $cancelUuid, $cancelEvidence,
                $date, $postingNow)['created']);
            try {
                $held->cancelPayoutAuthorization($shortCollector, $cancelUuid, $cancelEvidence.' changed', $date, $postingNow);
                $this->fail('Cancellation replay changed its evidence.');
            } catch (DomainException $error) {
                $this->assertSame('held_cash_cancel_conflict', $error->getMessage());
            }
            try {
                $held->payout($surplusCollector, $assignmentUuid, 200, 'QA-FULL-CANCELLED-PAY',
                    'Synthetic attempted payout of cancelled authorization', $cancelUuid, $date, $postingNow);
                $this->fail('Cancelled authorization permitted payout.');
            } catch (DomainException $error) {
                $this->assertSame('held_cash_payout_authorization_mismatch', $error->getMessage());
            }
            $this->assertSame(0, $inspectHeld()['pending_authorized_minor']);
            $this->assertSame($beforeCancel['outstanding_minor'], $inspectHeld()['outstanding_minor']);
            $this->assertDatabaseCount('treasury_postings', $cancelTreasury);
            $this->assertDatabaseCount('financial_posting_operations', $cancelOps);
            $this->assertDatabaseCount('financial_posting_events', $cancelEvents);
            $this->assertDatabaseMissing('treasury_held_cash_payouts', ['operation_uuid' => $cancelUuid]);
            $this->assertDatabaseHas('treasury_held_cash_payout_cancellations', [
                'operation_uuid' => $cancelUuid, 'cancelled_by' => $shortCollector->id, 'evidence' => $cancelEvidence]);
            $this->assertSame(1, DB::table('audit_events')->where('event', 'treasury.held_cash_payout_cancelled')
                ->where('entity_id', $cancelUuid)->count());
            $authorizePermit=$issueIndependentPermit($shortCollector,fn($principal)=>$held->preparePayoutAuthorization(
                $principal,$surplusCollector,$assignmentUuid,200,'QA-FULL-HELD-AUTH','Synthetic independent prior cash return authorization',
                $payoutUuid,$date,$postingNow));
            $this->assertTrue($adminAction($shortCollector,'held_authorize',(int)$lotId,['executor_id'=>(int)$surplusCollector->id,
                    'assignment_uuid'=>$assignmentUuid,'amount_minor'=>200,'reference'=>'QA-FULL-HELD-AUTH',
                    'evidence'=>'Synthetic independent prior cash return authorization','operation_uuid'=>$payoutUuid])['created']);
            $this->actingAs($shortCollector,'sanctum');
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$authorizePermit),'consumed_at'=>null]);
            $this->assertFalse($authorize()['created']);
            try {
                $pay();
                $this->fail('Payout accepted without execution permit.');
            } catch (DomainException $error) {
                $this->assertSame('held_independent_permit_required',$error->getMessage());
            }
            $payoutPermit=$issueIndependentPermit($surplusCollector,fn($principal)=>$held->preparePayout($principal,$assignmentUuid,200,
                'QA-FULL-HELD-PAID','Synthetic signed receipt of cash by the owner',$payoutUuid,$date,$postingNow));
            $payoutState=fn()=>[
                'documents'=>DB::table('treasury_held_cash_payouts')->orderBy('operation_uuid')->get()->all(),
                'postings'=>DB::table('treasury_postings')->orderBy('id')->get()->all(),
                'operations'=>DB::table('financial_posting_operations')->orderBy('operation_uuid')->get()->all(),
                'events'=>DB::table('financial_posting_events')->orderBy('id')->get()->all(),
                'audits'=>DB::table('audit_events')->orderBy('id')->get()->all(),
                'permit'=>DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$payoutPermit))->sole(),
            ];
            $payoutBefore=$payoutState();
            $db->setDefaultConnection($admin);
            try {
                DB::unprepared("CREATE TRIGGER qa_fail_held_payout_registry BEFORE INSERT ON treasury_postings FOR EACH ROW BEGIN
                    IF NEW.held_cash_payout_uuid='10000008-1111-4111-8111-111111111111' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA held payout treasury failure';
                    END IF; END");
            } finally { $use('runtime'); }
            try {
                try {
                    $pay($payoutPermit);
                    $this->fail('Held payout committed without its treasury posting.');
                } catch (DomainException $error) {
                    $this->assertSame('held_authority_permit_rejected',$error->getMessage());
                    $cause=$error;
                    while ($cause->getPrevious()!==null) $cause=$cause->getPrevious();
                    $this->assertStringContainsString('QA held payout treasury failure',$cause->getMessage());
                }
                $this->assertEquals($payoutBefore,$payoutState());
                $this->assertSame(0,DB::transactionLevel());
            } finally {
                $db->setDefaultConnection($admin);
                try { DB::unprepared('DROP TRIGGER IF EXISTS qa_fail_held_payout_registry'); }
                finally { $use('runtime'); }
            }
            $paid=$adminAction($surplusCollector,'held_payout',(int)$lotId,['assignment_uuid'=>$assignmentUuid,'amount_minor'=>200,
                    'reference'=>'QA-FULL-HELD-PAID','evidence'=>'Synthetic signed receipt of cash by the owner','operation_uuid'=>$payoutUuid]);
            $this->actingAs($surplusCollector,'sanctum');
            $this->assertNull($payoutState()['permit']->consumed_at);
            $this->assertDatabaseHas('financial_posting_events',['operation_uuid'=>$payoutUuid,'leg'=>'treasury','amount_minor'=>-200]);
            $this->assertDatabaseHas('financial_posting_events',['operation_uuid'=>$payoutUuid,'leg'=>'identified_liability','amount_minor'=>-200]);
            $this->assertTrue($paid['created']);
            $this->assertSame(200, $paid['paid_minor']);
            $this->assertFalse($pay()['created']);
            $credit = fn (?string $permit=null) => $held->credit($shortCollector, $assignmentUuid, 300,
                'QA-FULL-HELD-CREDIT', 'Synthetic owner authorization to settle subscriber account',
                $creditUuid, $date, $postingNow,$permit);
            try {
                $credit();
                $this->fail('Held credit accepted without independent permit.');
            } catch (DomainException $error) {
                $this->assertSame('held_independent_permit_required',$error->getMessage());
            }
            $creditPermit=$issueIndependentPermit($shortCollector,fn($principal)=>$held->prepareCredit($principal,$assignmentUuid,300,
                'QA-FULL-HELD-CREDIT','Synthetic owner authorization to settle subscriber account',$creditUuid,$date,$postingNow));
            $creditState=fn()=>[
                'rows'=>array_map(fn($table)=>DB::table($table)->orderBy('id')->get()->all(),[
                    'treasury_held_cash_credits','transactions','treasury_postings','subscribers','invoices',
                    'payment_allocation_revisions','payment_allocations','financial_posting_events','audit_events']),
                'operations'=>DB::table('financial_posting_operations')->orderBy('operation_uuid')->get()->all(),
                'permit'=>DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$creditPermit))->sole(),
            ];
            $creditBefore=$creditState();
            $db->setDefaultConnection($admin);
            try {
                DB::unprepared("CREATE TRIGGER qa_fail_held_credit_registry BEFORE INSERT ON financial_posting_events FOR EACH ROW BEGIN
                    IF NEW.operation_uuid='10000009-1111-4111-8111-111111111111' AND NEW.leg='subscriber' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA held credit registry failure';
                    END IF; END");
            } finally { $use('runtime'); }
            try {
                try {
                    $credit($creditPermit);
                    $this->fail('Held credit committed without complete registry.');
                } catch (DomainException $error) {
                    $this->assertSame('held_authority_permit_rejected',$error->getMessage());
                    $cause=$error;
                    while ($cause->getPrevious()!==null) $cause=$cause->getPrevious();
                    $this->assertStringContainsString('QA held credit registry failure',$cause->getMessage());
                }
                $this->assertEquals($creditBefore,$creditState());
                $this->assertSame(0,DB::transactionLevel());
            } finally {
                $db->setDefaultConnection($admin);
                try { DB::unprepared('DROP TRIGGER IF EXISTS qa_fail_held_credit_registry'); }
                finally { $use('runtime'); }
            }
            $credited=$adminAction($shortCollector,'held_credit',(int)$lotId,['assignment_uuid'=>$assignmentUuid,'amount_minor'=>300,
                    'reference'=>'QA-FULL-HELD-CREDIT','evidence'=>'Synthetic owner authorization to settle subscriber account','operation_uuid'=>$creditUuid]);
            $this->actingAs($shortCollector,'sanctum');
            $this->assertNull($creditState()['permit']->consumed_at);
            $this->assertEquals($creditBefore['rows'][2],$creditState()['rows'][2]);
            $this->assertDatabaseHas('financial_posting_events',['operation_uuid'=>$creditUuid,'leg'=>'subscriber','amount_minor'=>300]);
            $this->assertDatabaseHas('financial_posting_events',['operation_uuid'=>$creditUuid,'leg'=>'identified_liability','amount_minor'=>-300]);
            $this->assertTrue($credited['created']);
            $this->assertSame(300, $credited['credited_minor']);
            $this->assertSame(0, $credited['outstanding_minor']);
            $this->assertFalse($credit()['created']);
            $this->assertSame(294, app(\App\Services\TransactionService::class)->accountBalanceMinor($subscriber));
            $this->assertSame('0.10', $invoice['invoice']->fresh()->amount_paid);
            $this->assertSame(12325, $register->inspect($actor, $toId)['provisional_recorded_balance_minor']);
            $this->assertDatabaseCount('treasury_held_cash_liabilities', 1);
            $this->assertDatabaseCount('treasury_held_cash_assignments', 1);
            $this->assertDatabaseCount('treasury_held_cash_payouts', 1);
            $this->assertDatabaseCount('treasury_held_cash_credits', 1);
            $this->assertDatabaseCount('payments', 1);
            $this->assertDatabaseCount('transactions', 3);
            $this->assertDatabaseCount('financial_posting_operations', 18);
            $this->assertDatabaseCount('financial_posting_events', 21);
            // Non-operative proposal and withdrawal must work through the
            // restricted runtime without moving cash or creating ledger legs.
            $releaseService = app(\App\Services\HeldCashReleaseProposalService::class);
            $releaseCreditId = (int) DB::table('treasury_held_cash_credits')->where('operation_uuid',$creditUuid)->sole()->id;
            $releaseUuid = '10000063-1111-4111-8111-111111111111';
            $releaseRef = 'QA-HELD-RELEASE-PROPOSAL';
            $releaseEvidence = 'Synthetic independent release proposal evidence';
            $releasePeriod = (int) DB::table('financial_periods')->where('month','2026-11')->sole()->id;
            $this->actingAs(\App\Models\User::query()->findOrFail($actor->id),'sanctum');
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water',$date,$postingNow,
                    function () use ($releasePeriod,$actor,$releaseCreditId,$releaseUuid,$toId,$releaseRef,$releaseEvidence,$date): void {
                        $stmt = DB::connection()->getPdo()->prepare('CALL financial_record_held_cash(?,?,?,?,?,?,?,?,?,?,?,?,?)');
                        try {
                            $stmt->execute([$releasePeriod,'release_propose',$actor->id,$releaseCreditId,null,$releaseUuid,
                                $toId,1,$releaseRef,$releaseEvidence,$date,'2026-11-25 08:30:00',null]);
                        } finally { $stmt->closeCursor(); }
                        $this->fail('Unsigned held release proposal accepted.');
                    });
                $this->fail('Unsigned held release proposal committed.');
            } catch (\PDOException $error) {
                $this->assertSame(1644,(int)$error->errorInfo[1]);
                $this->assertSame('Held release document independent permit required',$error->errorInfo[2]);
            }
            $this->assertDatabaseMissing('held_cash_release_proposals',['operation_uuid'=>$releaseUuid]);
            $this->assertDatabaseMissing('audit_events',['event'=>'treasury.held_release_proposed','entity_id'=>$releaseUuid]);
            $releaseTicket=$heldEndpointPermit($actor,$issued->plainTextToken,'held_release_propose',[
                'account_id'=>$toId,'credit_id'=>$releaseCreditId,'minor'=>1,'uuid'=>$releaseUuid,
                'reference'=>$releaseRef,'evidence'=>$releaseEvidence]);
            try {
                $releaseService->propose($actor,$toId,$releaseCreditId,1,$releaseUuid,$releaseRef,$releaseEvidence,$postingNow);
                $this->fail('Missing held release permit accepted.');
            } catch (DomainException $error) {
                $this->assertSame('held_release_document_independent_permit_required',$error->getMessage());
            }
            try {
                $releaseService->propose($actor,$toId,$releaseCreditId,1,$releaseUuid,$releaseRef,$releaseEvidence.' changed',$postingNow,$releaseTicket);
                $this->fail('Changed held release evidence accepted.');
            } catch (DomainException $error) {
                $this->assertSame('held_release_document_permit_rejected',$error->getMessage());
            }
            $this->assertDatabaseMissing('held_cash_release_proposals',['operation_uuid'=>$releaseUuid]);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$releaseTicket),'consumed_at'=>null]);
            $releaseProposal = fn () => $releaseService->propose($actor,$toId,$releaseCreditId,1,$releaseUuid,
                $releaseRef,$releaseEvidence,$postingNow,$releaseTicket);
            $this->assertTrue($adminAction($actor,'held_release_propose',(int)$toId,
                ['credit_id'=>$releaseCreditId,'amount_minor'=>1,'operation_uuid'=>$releaseUuid,
                    'reference'=>$releaseRef,'evidence'=>$releaseEvidence])['created']);
            $this->actingAs($actor,'sanctum');
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$releaseTicket),'consumed_at'=>null]);
            $this->assertFalse($releaseProposal()['created']);
            $withdrawEvidence = 'Synthetic independent withdrawal of non-operative release';
            try {
                $releaseService->withdraw($actor,$toId,$releaseUuid,$withdrawEvidence,$postingNow);
                $this->fail('Proposer withdrew own release.');
            } catch (DomainException $error) {
                $this->assertSame('held_release_withdrawal_identity',$error->getMessage());
            }
            $this->actingAs(\App\Models\User::query()->findOrFail($receiver->id),'sanctum');
            $withdrawTicket=$heldEndpointPermit($receiver,$treasuryReceiverToken,'held_release_withdraw',[
                'account_id'=>$toId,'uuid'=>$releaseUuid,'evidence'=>$withdrawEvidence]);
            $withdraw = fn () => $releaseService->withdraw($receiver,$toId,$releaseUuid,$withdrawEvidence,$postingNow,$withdrawTicket);
            $this->assertTrue($adminAction($receiver,'held_release_withdraw',(int)$toId,
                ['operation_uuid'=>$releaseUuid,'evidence'=>$withdrawEvidence])['created']);
            $this->actingAs($receiver,'sanctum');
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$withdrawTicket),'consumed_at'=>null]);
            $this->assertFalse($withdraw()['created']);
            $this->assertDatabaseHas('held_cash_release_withdrawals',['proposal_uuid'=>$releaseUuid,'withdrawn_by'=>$receiver->id]);
            $this->assertDatabaseCount('held_cash_release_journal',0);
            $this->assertDatabaseCount('held_cash_active_releases',0);
            $this->assertDatabaseCount('financial_posting_operations',18);
            $this->assertDatabaseCount('financial_posting_events',21);
            $this->assertSame(12325,$register->inspect($actor,$toId)['provisional_recorded_balance_minor']);
            app('auth')->forgetGuards();
            // Exercise restoration using the real credit and allocation rows.
            // A temporary synthetic release anchor is installed by the fixture
            // administrator, then every change is rolled back. This does not
            // establish restricted release authorization or activate a release.
            $restorationCounts = [];
            foreach (['held_cash_release_proposals', 'held_cash_release_journal', 'held_cash_shadow_reinstatements',
                'payment_allocation_revisions', 'payment_allocations'] as $table) {
                $restorationCounts[$table] = DB::table($table)->count();
            }
            $db->setDefaultConnection($admin);
            DB::beginTransaction();
            try {
                $creditRow = DB::table('treasury_held_cash_credits')->where('operation_uuid', $creditUuid)->sole();
                $revision = DB::table('payment_allocation_revisions')->where('subscriber_id', $subscriber->id)
                    ->orderByDesc('revision')->first();
                $this->assertNotNull($revision);
                $integrity = app(\App\Services\AllocationSnapshotIntegrity::class);
                $this->assertTrue($integrity->valid($revision));
                $rows = [];
                $applied = 0;
                $heldTotal = 0;
                foreach (DB::table('payment_allocations')->where('revision_id', $revision->id)->orderBy('position')->get() as $row) {
                    $member = ['payment_id' => $row->payment_id === null ? null : (int) $row->payment_id,
                        'account_transfer_id' => $row->account_transfer_id === null ? null : (int) $row->account_transfer_id];
                    if ($row->held_cash_credit_id !== null) $member['held_cash_credit_id'] = (int) $row->held_cash_credit_id;
                    $member += ['invoice_id' => $row->invoice_id === null ? null : (int) $row->invoice_id, 'amount_minor' => (int) $row->amount_minor];
                    $rows[] = $member;
                    if (($member['held_cash_credit_id'] ?? null) === (int) $creditRow->id) {
                        $heldTotal += $member['amount_minor'];
                        if ($member['invoice_id'] !== null) $applied += $member['amount_minor'];
                    }
                }
                $this->assertSame(300, $heldTotal);
                $this->assertGreaterThan(0, $applied);
                $restoreProposal = '10000061-1111-4111-8111-111111111111';
                $restoreOperation = '10000062-1111-4111-8111-111111111111';
                $restorePeriod = (int) DB::table('financial_periods')->where('month', '2026-11')->sole()->id;
                DB::table('held_cash_release_proposals')->insert([
                    'operation_uuid' => $restoreProposal, 'credit_id' => $creditRow->id,
                    'treasury_account_id' => $toId, 'subscriber_id' => $subscriber->id,
                    'revision_id' => $revision->id, 'period_id' => $restorePeriod, 'proposed_by' => $actor->id,
                    'allocation_hash' => $revision->allocation_hash, 'amount_minor' => $applied, 'applied_minor' => $applied,
                    'recorded_balance_minor' => 12325, 'pending_refunds_minor' => 0, 'protected_minor' => 300,
                    'effective_on' => $date, 'reference' => 'QA-RESTORE-TEMPORARY',
                    'evidence' => 'Temporary isolated restoration test anchor',
                ]);
                $anchorId = DB::table('held_cash_release_journal')->insertGetId([
                    'proposal_uuid' => $restoreProposal, 'credit_id' => $creditRow->id,
                    'treasury_account_id' => $toId, 'revision_id' => $revision->id, 'period_id' => $restorePeriod,
                    'kind' => 'release', 'amount_minor' => $applied, 'applied_minor' => $applied,
                    'before_minor' => 0, 'after_minor' => $applied, 'allocation_hash' => $revision->allocation_hash,
                    'effective_on' => $date, 'operation_uuid' => $restoreOperation, 'actor_id' => $receiver->id,
                    'evidence' => 'Temporary isolated restoration test anchor',
                ]);
                $reduced = array_values(array_filter($rows, fn ($row) => ($row['held_cash_credit_id'] ?? null) !== (int) $creditRow->id));
                $reduced[] = ['payment_id' => null, 'account_transfer_id' => null, 'held_cash_credit_id' => (int) $creditRow->id,
                    'invoice_id' => null, 'amount_minor' => $heldTotal];
                $append = function (array $members) use ($subscriber, $restorePeriod, $integrity): int {
                    $allocated = array_sum(array_column(array_filter($members, fn ($m) => $m['invoice_id'] !== null), 'amount_minor'));
                    $available = array_sum(array_column($members, 'amount_minor'));
                    $payload = json_encode([(int) $subscriber->id, $available, $allocated, $available-$allocated, $members], JSON_THROW_ON_ERROR);
                    // This synthetic restoration fixture is deliberately noncanonical and runs only as fixture administrator.
                    $stmt = DB::connection()->getPdo()->prepare('CALL financial_persist_allocation_snapshot(?,?,?,?,?)');
                    try {
                        $stmt->execute([(int) $subscriber->id, $restorePeriod, $payload, '2026-11-25 08:30:00', 0]);
                        $id = (int) $stmt->fetchColumn();
                    } finally {
                        $stmt->closeCursor();
                    }
                    $this->assertTrue($integrity->valid(DB::table('payment_allocation_revisions')->where('id', $id)->sole()));
                    return $id;
                };
                $reducedId = $append($reduced);
                $reducedRevision = DB::table('payment_allocation_revisions')->where('id', $reducedId)->sole();
                $this->assertDatabaseHas('held_cash_shadow_reinstatements', ['journal_id' => $anchorId,
                    'revision_id' => $reducedId, 'allocation_hash' => $reducedRevision->allocation_hash,
                    'before_minor' => $applied, 'applied_minor' => 0, 'after_minor' => 0]);
                $increasedId = $append($rows);
                $this->assertSame(1, DB::table('held_cash_shadow_reinstatements')->where('journal_id', $anchorId)->count());
                $this->assertSame(0, app(\App\Services\HeldCashShadowReinstatement::class)->afterAnchor(
                    DB::table('held_cash_release_journal')->where('id', $anchorId)->sole(), $creditRow, $increasedId));
            } finally {
                DB::rollBack();
                $use('runtime');
            }
            foreach ($restorationCounts as $table => $countBefore) $this->assertDatabaseCount($table, $countBefore);
            // The decision remains non-operative. A different reviewer must
            // approve a current proposal, and a withdrawn proposal is invalid.
            $decisionProposal = '10000064-1111-4111-8111-111111111111';
            $decisionUuid = '10000065-1111-4111-8111-111111111111';
            $decisionEvidence = 'Synthetic independently reviewed shadow release decision';
            $proposer = \App\Models\User::query()->findOrFail($actor->id);
            $approver = \App\Models\User::query()->findOrFail($receiver->id);
            $this->actingAs($proposer,'sanctum');
            $decisionProposalTicket=$issueIndependentPermit($proposer,fn($principal)=>$releaseService->prepareProposal($principal,$toId,$releaseCreditId,1,$decisionProposal,
                'QA-HELD-SHADOW-DECISION',$releaseEvidence,$postingNow));
            $this->assertTrue($heldReleaseHttp($issued->plainTextToken,'held_release_propose',
                ['account_id'=>$toId,'credit_id'=>$releaseCreditId,'minor'=>1,'uuid'=>$decisionProposal,
                    'reference'=>'QA-HELD-SHADOW-DECISION','evidence'=>$releaseEvidence],$decisionProposalTicket,'proposals',
                ['credit_id'=>$releaseCreditId,'amount_minor'=>1,'operation_uuid'=>$decisionProposal,
                    'reference'=>'QA-HELD-SHADOW-DECISION','evidence'=>$releaseEvidence])['created']);
            $this->actingAs($proposer,'sanctum');
            try {
                $releaseService->recordRelease($proposer,$toId,$decisionProposal,$decisionUuid,$decisionEvidence,$postingNow);
                $this->fail('Proposer approved own shadow release.');
            } catch (DomainException $error) {
                $this->assertSame('held_release_journal_proposal',$error->getMessage());
            }
            $this->actingAs($approver,'sanctum');
            try {
                $releaseService->recordRelease($approver,$toId,$releaseUuid,$decisionUuid,$decisionEvidence,$postingNow);
                $this->fail('Withdrawn proposal received a shadow decision.');
            } catch (DomainException $error) {
                $this->assertSame('held_release_journal_proposal',$error->getMessage());
            }
            $shadowTicket=$issueIndependentPermit($approver,fn($principal)=>$releaseService->prepareShadowDecision($principal,$toId,$decisionProposal,$decisionUuid,$decisionEvidence,$postingNow));
            try {
                $releaseService->recordRelease($approver,$toId,$decisionProposal,$decisionUuid,$decisionEvidence,$postingNow);
                $this->fail('Unsigned shadow release accepted.');
            } catch (DomainException $error) {
                $this->assertSame('held_release_document_independent_permit_required',$error->getMessage());
            }
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$shadowTicket),'consumed_at'=>null]);
            // The prior approved shadow-only fixture is now extended to a
            // genuine independent active release on this same unused credit.
            // No privileged fixture insertion is used for the activation.
            $activeFlag = config('financial_candidate.active_held_release');
            config(['financial_candidate.active_held_release'=>true]);
            try {
                $activate = fn (?string $permit, ?string $evidence = null) =>
                    $releaseService->recordActiveRelease($approver,$toId,$decisionProposal,$decisionUuid,$evidence ?? $decisionEvidence,$postingNow,$permit);
                try {
                    $activate(null);
                    $this->fail('Active release accepted without independent verification.');
                } catch (DomainException $error) {
                    $this->assertSame('held_release_independent_verification_required',$error->getMessage());
                }
                $this->assertDatabaseCount('held_cash_active_releases',0);
                $priorActivationSettings=[];
                $activationSettings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,
                    'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,
                    'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                foreach($activationSettings as $key=>$value) $priorActivationSettings[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($activationSettings);
                    app('auth')->forgetGuards();
                    $verifierActor=\App\Models\User::query()->findOrFail($receiver->id);
                    $this->actingAs($verifierActor,'sanctum');
                    $activationTicket=$releaseService->prepareActivationPermit($verifierActor,$toId,$decisionProposal,
                        $decisionUuid,$decisionEvidence,$postingNow);
                    $this->assertDatabaseHas('financial_operation_permits',[
                        'ticket_hash'=>hash('sha256',$activationTicket),'operation_type'=>'held_release_activation',
                        'actor_id'=>$receiver->id,'consumed_at'=>null]);
                } finally {
                    config($priorActivationSettings);
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    app('auth')->forgetGuards();
                    $this->actingAs($approver,'sanctum');
                }
                foreach ([str_repeat('0',64),$activationTicket] as $index=>$ticketValue) {
                    try {
                        $activate($ticketValue,$index===0 ? $decisionEvidence : $decisionEvidence.' changed');
                        $this->fail('Invalid or altered active release permit accepted.');
                    } catch (DomainException $error) {
                        $this->assertSame('held_release_activation_permit_rejected',$error->getMessage());
                    }
                    $this->assertDatabaseCount('held_cash_active_releases',0);
                    $this->assertDatabaseMissing('held_cash_release_journal',['operation_uuid'=>$decisionUuid]);
                    $this->assertDatabaseHas('financial_operation_permits',[
                        'ticket_hash'=>hash('sha256',$activationTicket),'consumed_at'=>null]);
                    $this->assertSame(0,DB::transactionLevel());
                }
                $decision=$adminAction($approver,'held_release_activation',(int)$toId,
                    ['proposal_uuid'=>$decisionProposal,'operation_uuid'=>$decisionUuid,'evidence'=>$decisionEvidence]);
                $this->actingAs($approver,'sanctum');
                $this->assertTrue($decision['created']);
                $this->assertTrue($decision['active_release_recorded']);
                $this->assertFalse($decision['spending_release_authorized']);
                $this->assertDatabaseHas('held_cash_release_journal',['operation_uuid'=>$decisionUuid,'proposal_uuid'=>$decisionProposal,
                    'before_minor'=>0,'after_minor'=>1,'actor_id'=>$approver->id]);
                $this->assertDatabaseCount('held_cash_active_releases',1);
                // The signed admin dispatch consumed its own independently issued permit.
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$activationTicket),'consumed_at'=>null]);
                $this->assertFalse($activate(null)['created']);
                $this->assertDatabaseCount('held_cash_active_releases',1);
                $liquidity=app(\App\Services\HeldCashReleaseReadiness::class)->withinPreview($toId,$postingNow,
                    fn()=>app(\App\Services\ActiveHeldCashRelease::class)->currentLiquidity($toId));
                $this->assertSame(1,$liquidity['active_released_minor']);
                $this->assertSame($liquidity['conservative_protected_minor']-1,$liquidity['protected_minor']);
                $this->assertSame(12325,$liquidity['recorded_balance_minor']);
                // Both identities must reconstruct the exact same outflow proof.
                $this->assertGreaterThan(0,$liquidity['available_for_ordinary_outflow_minor']);
                $cashProofAmount=1;
                $reservation=app(\App\Services\HeldCashReservation::class);
                $runtimeCashProof=app(\App\Services\HeldCashReleaseReadiness::class)->withinPreview($toId,$postingNow,
                    fn(array $proof)=>$reservation->ordinaryOutflowProof($toId,$cashProofAmount,$proof['effective_on'])
                        + ['period_id'=>$proof['period_id']]);
                $this->assertTrue($runtimeCashProof['reserve_enforced']);
                $this->assertSame($liquidity['protected_minor'],$runtimeCashProof['protected_minor']);
                $this->assertSame($liquidity['pending_refunds_minor'],$runtimeCashProof['pending_refunds_minor']);
                $this->assertSame($liquidity['recorded_balance_minor'],$runtimeCashProof['recorded_balance_minor']);
                $this->assertSame($liquidity['margin_minor'],$runtimeCashProof['margin_minor']);
                try {
                    $reservation->verifyOrdinaryCashOutflow($toId,1,$liquidity['effective_on'],$postingNow);
                    $this->fail('Runtime obtained independent cash reserve proof.');
                } catch (\DomainException $error) {
                    $this->assertSame('refund_source_verifier_process_required',$error->getMessage());
                }
                $cashProofSettings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $cashProofPrior=[];
                foreach ($cashProofSettings as $key=>$value) $cashProofPrior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($cashProofSettings);
                    $verifiedCashProof=$reservation->verifyOrdinaryCashOutflow($toId,1,$liquidity['effective_on'],$postingNow);
                    $this->assertSame($runtimeCashProof,$verifiedCashProof);
                    try {
                        $reservation->verifyOrdinaryCashOutflow($toId,$liquidity['margin_minor']+1,$liquidity['effective_on'],$postingNow);
                        $this->fail('Independent verifier accepted reserved cash.');
                    } catch (\DomainException $error) {
                        $this->assertSame('held_cash_reserved',$error->getMessage());
                    }
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($cashProofPrior);
                    app('auth')->forgetGuards();
                }
                $this->assertDatabaseCount('financial_posting_operations',18);
                $this->assertDatabaseCount('financial_posting_events',21);
            } finally {
                config(['financial_candidate.active_held_release'=>$activeFlag]);
                app('auth')->forgetGuards();
            }
            // Resolve the till surplus by proving a receipt already included
            // in its physical count, without receiving the same cash twice.
            $late = app(\App\Services\LateReceiptReviewService::class);
            $lateUuid = '10000010-1111-4111-8111-111111111111';
            $claim = ['sync_uuid' => $lateUuid, 'cash_session_id' => (int) $surplusSession->id,
                'subscriber_id' => (int) $subscriber->id, 'amount' => '2.00',
                'payment_date' => $date, 'payment_method' => 'cash',
                'reference_number' => 'QA-COUNTED-RECEIPT', 'reason' => 'Synthetic late receipt evidence'];
            $issueCollectionSubmission=fn(\App\Models\User $principal,string $family,array $data)=>
                $issueIndependentPermit($principal,fn($actor)=>app($family==='late'?\App\Services\LateReceiptReviewService::class:\App\Services\NonCashClaimService::class)->prepareSubmit($actor,$data));
            $latePermit=$issueCollectionSubmission($surplusCollector,'late',$claim);
            $treasuryHttp('/api/late-receipt-reviews',$claim,$surplusToken)->assertStatus(409);
            $treasuryHttp('/api/late-receipt-reviews',array_replace($claim,['amount'=>'1.00','evidence_permit'=>$latePermit]),$surplusToken)->assertStatus(409);
            $this->assertDatabaseMissing('late_receipt_reviews',['sync_uuid'=>$claim['sync_uuid']]);
            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$latePermit),'consumed_at'=>null]);
            $submitted=$treasuryAuthority('collection_late_submit',$claim,$surplusToken,
                fn()=>$treasuryHttp('/api/late-receipt-reviews',$claim,$surplusToken)
                    ->assertOk()->assertJsonPath('review.status','pending')->json('review'),$claim['sync_uuid']);
            $treasuryHttp('/api/late-receipt-reviews', $claim, $surplusToken)
                ->assertOk()->assertJsonPath('review.id', $submitted['id']);
            $treasuryHttp('/api/late-receipt-reviews', array_replace($claim, ['amount' => '1.00']), $surplusToken)
                ->assertStatus(409);
            $this->assertSame(294, app(\App\Services\TransactionService::class)->accountBalanceMinor($subscriber));
            $countedWriter = app(\App\Services\GatedCountedCashWriter::class);
            $postCounted = fn () => $countedWriter->allocate($receiver, (int) $submitted['id'],
                $date, 'QA-COUNTED-SETTLEMENT', 'Synthetic independently verified counted receipt evidence',
                $lateUuid, $postingNow);
            $decisionPath = '/api/late-receipt-reviews/'.$submitted['id'].'/decide';
            $decisionPayload = ['approve' => true, 'settlement_method' => 'already_counted',
                'evidence_reference' => 'QA-COUNTED-SETTLEMENT',
                'evidence' => 'Synthetic independently verified counted receipt evidence'];
            $treasuryHttp($decisionPath, $decisionPayload, $surplusToken)->assertForbidden();
            $this->assertDatabaseCount('payments', 1);
            $treasuryHttp($decisionPath, $decisionPayload, $treasuryReceiverToken)->assertStatus(409);
            $this->assertDatabaseCount('payments', 1);
            $countedKeys = sodium_crypto_sign_keypair();
            $countedIssuer = 'qa-counted-cash';
            $priorCountedKeys = config('financial_candidate.settlement_source_public_keys');
            config(['financial_candidate.settlement_source_public_keys' => [
                $countedIssuer => base64_encode(sodium_crypto_sign_publickey($countedKeys)),
            ]]);
            $countedSettings = array_replace($verifierSettings, [
                'database.financial_http_write_worker' => false,
                'database.financial_close_worker' => false,
                'database.financial_review_worker' => false,
                'database.financial_bank_import_worker' => false,
                'database.financial_front_read_worker' => false,
            ]);
            $priorCountedSettings = [];
            foreach ($countedSettings as $key => $value) $priorCountedSettings[$key] = config($key);
            try {
                $db->setDefaultConnection('full_refund_verifier');
                config($countedSettings);
                app('auth')->forgetGuards();
                $verifier = \App\Models\User::findOrFail($receiver->id);
                $this->actingAs($verifier, 'sanctum');
                $connection = app(\App\Services\RefundSourcePermitIssuer::class)->enter();
                $document = DB::transaction(fn () => app(\App\Services\CollectionSettlementDocument::class)->locked(
                    $verifier, 'already_counted', (int) $submitted['id'], (int) $surplusSession->id, null,
                    $date, $decisionPayload['evidence_reference'], null, $decisionPayload['evidence'], $connection));
                $statement=\App\Services\CollectionSettlementSignature::statement($document,$countedIssuer);
                $delegation=sodium_crypto_sign_keypair();
                $previewSettings=['database.financial_admin_bridge_worker'=>true,
                    'database.financial_refund_verifier_worker'=>false,
                    'financial_candidate.admin_action_secret_key'=>base64_encode(sodium_crypto_sign_secretkey($delegation)),
                    'financial_candidate.admin_action_public_key'=>base64_encode(sodium_crypto_sign_publickey($delegation)),
                    'financial_candidate.admin_action_audience'=>'qa-counted-settlement-preview'];
                $previewPrior=[];
                foreach ($previewSettings as $key=>$value) $previewPrior[$key]=config($key);
                $previewTables=['financial_operation_permits','payments','transactions','treasury_postings',
                    'financial_posting_operations','financial_posting_events','late_receipt_reviews','cash_sessions','audit_events'];
                $previewSnapshot=fn()=>array_map(fn($table)=>DB::table($table)->get()->all(),$previewTables);
                $beforePreview=$previewSnapshot();
                try {
                    config($previewSettings);
                    $use('reader');
                    $intent=\App\Services\FinancialAdminActionProof::intent('collection_counted_preview',(int)$submitted['id'],[
                        'evidence_reference'=>$decisionPayload['evidence_reference'],'evidence'=>$decisionPayload['evidence'],
                        'authorization'=>['issuer'=>$countedIssuer]]);
                    $countedPreviewProof=\App\Services\FinancialAdminActionProof::sign($verifier,$intent);
                    config(['database.financial_admin_bridge_worker'=>false,'database.financial_refund_verifier_worker'=>true,
                        'financial_candidate.admin_action_secret_key'=>null]);
                    $db->setDefaultConnection('full_refund_verifier');
                    app('auth')->forgetGuards();
                    $header=[\App\Services\FinancialAdminActionProof::HEADER=>$countedPreviewProof];
                    $changed=$intent['body'];
                    $changed['financial_request']['arguments']['kind']='late_cash';
                    $this->postJson('/'.$intent['path'],$changed,$header)->assertForbidden();
                    $preview=$this->postJson('/'.$intent['path'],$intent['body'],$header)->assertOk()
                        ->assertJsonPath('operation','collection_settlement_preview')
                        ->assertJsonPath('operation_uuid',$lateUuid)->assertJsonMissingPath('permit')->json();
                    $this->assertSame($statement,$preview['statement']);
                    \App\Services\FinancialAdminBridge::verifySettlementPreview($preview,
                        $intent['body']['financial_request']['arguments'],(int)$verifier->id);
                    $this->assertEquals($beforePreview,$previewSnapshot());
                    $statement=$preview['statement'];
                } finally {
                    config($previewPrior);
                    $db->setDefaultConnection('full_refund_verifier');
                    app('auth')->forgetGuards();
                    $this->actingAs($verifier,'sanctum');
                }
                $signature = base64_encode(sodium_crypto_sign_detached($statement,sodium_crypto_sign_secretkey($countedKeys)));
                $countedArgs=['kind'=>'already_counted','id'=>(int)$submitted['id'],'destination'=>(int)$surplusSession->id,
                    'line_id'=>null,'day'=>$date,'reference'=>$decisionPayload['evidence_reference'],'bank_reference'=>null,
                    'evidence'=>$decisionPayload['evidence'],'issuer'=>$countedIssuer,'signature'=>$signature,'uuid'=>$lateUuid];
                app('auth')->forgetGuards();
                $countedPermit=$this->postJson('/api/financial-authority/reading-invoice',[
                    'financial_request'=>['operation'=>'collection_settlement','arguments'=>$countedArgs]],
                    ['Authorization'=>'Bearer '.$treasuryReceiverToken])->assertOk()
                    ->assertJsonPath('operation','collection_settlement')->assertJsonPath('operation_uuid',$lateUuid)->json('permit');
            } finally {
                config($priorCountedSettings);
                $use('runtime');
                $db->purge('full_refund_verifier');
                app('auth')->forgetGuards();
            }
            try {
                // The valid counted permit cannot be repurposed as a new cash handover.
                $countedSignatureProof = app(\App\Services\CollectionSettlementSignature::class)->verifyCurrent($document, $countedIssuer, $signature);
                $countedSignedPayload = \App\Services\CollectionSettlementPermitIssuer::payload($countedSignatureProof);
                $countedBeforePayments = DB::table('payments')->orderBy('id')->get()->all();
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water', $date, $postingNow,
                        function (array $context) use ($submitted, $receiver, $countedPermit, $countedSignedPayload, $decisionPayload): void {
                            $source = DB::table('late_receipt_reviews')->where('id', $submitted['id'])->lockForUpdate()->sole();
                            $recorded = now()->utc()->format('Y-m-d H:i:s');
                            $number = app(\App\Services\DocumentSequenceService::class)->reserveForIssue('REC', now('Asia/Aden')->format('Ym'));
                            $stmt = DB::connection()->getPdo()->prepare('CALL financial_issue_receipt_document('.implode(',', array_fill(0, 20, '?')).')');
                            try {
                                $stmt->execute([$context['period_id'], 'late', $source->id, $source->subscriber_id, null,
                                    $source->invoice_id, $source->collector_id, null, $number,
                                    \App\Support\FinancialAmount::parse($source->amount)->minor, $source->payment_date,
                                    $source->payment_method, $source->reference_number, $source->notes, $source->reason,
                                    $source->sync_uuid, $recorded, $countedPermit, $countedSignedPayload, 'Altered independent decision evidence']);
                            } finally {
                                $stmt->closeCursor();
                            }
                            $this->fail('Counted permit accepted altered evidence.');
                        });
                    $this->fail('Mismatched settlement transaction committed.');
                } catch (\PDOException $error) {
                    $this->assertSame(1644, (int) $error->errorInfo[1]);
                    $this->assertStringContainsString('Counted receipt decision evidence mismatch', $error->getMessage());
                }
                $this->assertEquals($countedBeforePayments, DB::table('payments')->orderBy('id')->get()->all());
                $this->assertDatabaseHas('financial_operation_permits', [
                    'ticket_hash' => hash('sha256', $countedPermit), 'consumed_at' => null, 'settlement_receipt_id' => null,
                ]);
                $countedResult=$adminAction($receiver,'collection_counted_clear',(int)$submitted['id'],[
                    'evidence_reference'=>$decisionPayload['evidence_reference'],'evidence'=>$decisionPayload['evidence'],
                    'authorization'=>['issuer'=>$countedIssuer,'signature'=>$signature]]);
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$countedPermit),'consumed_at'=>null]);
                $countedPermitRow=DB::table('financial_operation_permits')->where('settlement_receipt_id',$countedResult['review']['payment_id'])->sole();
                $this->assertNotNull($countedPermitRow->consumed_at);
                $approvedCountedResponse=$treasuryHttp($decisionPath,$decisionPayload,$treasuryReceiverToken)->assertOk();
                $this->assertSame($countedResult['review']['payment_id'],$approvedCountedResponse->json('review.payment_id'));
                $this->assertDatabaseHas('financial_operation_permits', [
                    'ticket_hash' => $countedPermitRow->ticket_hash,
                    'settlement_receipt_id' => $approvedCountedResponse->json('review.payment_id'),
                    'settlement_kind' => 'already_counted', 'settlement_reference' => $decisionPayload['evidence_reference'],
                    'settlement_evidence_hash' => hash('sha256', $decisionPayload['evidence']),
                ]);
            } finally {
                config(['financial_candidate.settlement_source_public_keys' => $priorCountedKeys]);
            }
            $this->assertSame(200, $approvedCountedResponse->getStatusCode(),
                (string) $approvedCountedResponse->json('message'));
            $approvedCountedResponse->assertJsonPath('review.status', 'approved');
            $treasuryHttp($decisionPath, $decisionPayload, $treasuryReceiverToken)
                ->assertOk()->assertJsonPath('review.status', 'approved');
            $afterCountedLiquidity = app(\App\Services\HeldCashReleaseReadiness::class)->withinPreview($toId,$postingNow,
                fn()=>app(\App\Services\ActiveHeldCashRelease::class)->currentLiquidity($toId));
            $this->assertSame(12325,$afterCountedLiquidity['recorded_balance_minor']);
            $this->assertGreaterThanOrEqual(0,$afterCountedLiquidity['active_released_minor']);
            $this->assertLessThanOrEqual(1,$afterCountedLiquidity['active_released_minor']);
            $counted = $postCounted();
            $this->assertFalse($counted['registry_created']);
            $this->assertSame(200, $counted['allocation']['allocated_minor']);
            $this->assertSame(0, $counted['allocation']['available_minor']);
            $this->assertFalse($postCounted()['registry_created']);
            $this->assertSame(494, app(\App\Services\TransactionService::class)->accountBalanceMinor($subscriber));
            $this->assertSame(7725, $register->inspect($actor, $fromId)['provisional_recorded_balance_minor']);
            $this->assertSame(12325, $register->inspect($actor, $toId)['provisional_recorded_balance_minor']);
            $this->assertSame(200, DB::transaction(fn () => app(\App\Services\HandoverSurplusReservation::class)->forAccount($fromId)));
            $this->assertDatabaseCount('payments', 2);
            $this->assertDatabaseCount('transactions', 4);
            $this->assertDatabaseCount('financial_posting_operations', 19);
            $this->assertDatabaseCount('financial_posting_events', 22);
            $periodId = (int) DB::table('financial_periods')->sole()->id;
            $terms = app(\App\Services\FinancialTransitCarryTermsWriter::class);
            $this->actingAs($actor, 'sanctum');
            $propose = fn () => $terms->propose($actor, $pendingId, '2026-12-10',
                'QA-PENDING-TRANSFER-DOC', str_repeat('a', 64));
            // A runtime connection cannot impersonate the restricted reviewer.
            config(['database.financial_review_worker' => true]);
            try {
                $propose();
                $this->fail('Runtime passed the review execution boundary.');
            } catch (DomainException $e) {
                $this->assertSame('review_worker_privileges_unverified', $e->getMessage());
            }
            $use('review');
            // Simulate the review process authenticating against its own
            // default connection, not reusing the migration process's model.
            $reviewActor = \App\Models\User::query()->findOrFail($actor->id);
            $this->actingAs($reviewActor, 'sanctum');
            $this->assertSame('full_review', $reviewActor->getConnectionName());
            $propose = fn () => $terms->propose($reviewActor, $pendingId, '2026-12-10',
                'QA-PENDING-TRANSFER-DOC', str_repeat('a', 64));
            // The isolated review endpoint accepts only an exact short-lived signed action.
            $reviewHttp = function ($principal, string $action, int $id, array $data, bool $alter=false, int $expected=200): array {
                $intent=\App\Services\FinancialReviewEndpoint::intent($action,$id,$data);
                $pair=sodium_crypto_sign_keypair();
                $keys=['financial_candidate.admin_action_secret_key','financial_candidate.admin_action_public_key',
                    'financial_candidate.admin_action_audience','database.financial_admin_bridge_worker',
                    'database.financial_http_write_worker','database.financial_bank_import_worker',
                    'database.financial_front_read_worker','database.financial_refund_verifier_worker'];
                $old=[];
                foreach ($keys as $key) $old[$key]=config($key);
                try {
                    config(['financial_candidate.admin_action_secret_key'=>base64_encode(sodium_crypto_sign_secretkey($pair)),
                        'financial_candidate.admin_action_public_key'=>base64_encode(sodium_crypto_sign_publickey($pair)),
                        'financial_candidate.admin_action_audience'=>'review-qa-2026',
                        'database.financial_admin_bridge_worker'=>true]);
                    $proof=\App\Services\FinancialAdminActionProof::sign($principal,$intent);
                    config(['financial_candidate.admin_action_secret_key'=>null,'database.financial_admin_bridge_worker'=>false,
                        'database.financial_http_write_worker'=>false,'database.financial_bank_import_worker'=>false,
                        'database.financial_front_read_worker'=>false,'database.financial_refund_verifier_worker'=>false]);
                    $body=$intent['body'];
                    if ($alter) $body['id']++;
                    $request=\Illuminate\Http\Request::create('/'.$intent['path'],'POST',[],[],[],
                        ['CONTENT_TYPE'=>'application/json','HTTP_X_WATER_ADMIN_ACTION'=>$proof],
                        json_encode($body,JSON_THROW_ON_ERROR));
                    $response=app(\App\Http\Middleware\FinancialHttpProcessBoundary::class)->handle($request,
                        fn()=>throw new \LogicException('Review reached general routing.'));
                    $this->assertSame($expected,$response->getStatusCode(),$response->getContent());
                    return $response->getData(true);
                } finally {
                    config($old);
                }
            };
            $reviewData=['due_on'=>'2026-12-10','reference'=>'QA-PENDING-TRANSFER-DOC','document_hash'=>str_repeat('a',64)];
            try {
                $reviewHttp($reviewActor,'carry_transit_propose',$pendingId,$reviewData,true);
                $this->fail('Altered signed review document accepted.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                $this->assertSame(403,$error->getStatusCode());
            }
            $this->assertDatabaseCount('financial_carry_terms',0);
            $proposal=$reviewHttp($reviewActor,'carry_transit_propose',$pendingId,$reviewData);
            $this->assertTrue($proposal['created']);
            $this->actingAs($reviewActor,'sanctum');
            $this->assertFalse($propose()['created']);
            $this->assertFalse($proposal['closure_authorized']);
            try {
                $terms->approve($reviewActor, $proposal['proposal_id'], $proposal['proposal_hash']);
                $this->fail('Responsible sender approved own proposal.');
            } catch (DomainException $e) {
                $this->assertSame('carry_terms_review_independence', $e->getMessage());
            }
            $this->assertDatabaseCount('financial_carry_reviews', 0);
            $reviewReceiver = \App\Models\User::query()->findOrFail($receiver->id);
            $this->actingAs($reviewReceiver, 'sanctum');
            $this->assertSame('full_review', $reviewReceiver->getConnectionName());
            $approveTerms = fn () => $terms->approve($reviewReceiver, $proposal['proposal_id'], $proposal['proposal_hash']);
            $this->assertTrue($reviewHttp($reviewReceiver,'carry_approve',$proposal['proposal_id'],
                ['proposal_hash'=>$proposal['proposal_hash']])['created']);
            $this->actingAs($reviewReceiver,'sanctum');
            $this->assertFalse($approveTerms()['created']);
            $this->assertDatabaseCount('financial_carry_terms', 1);
            $this->assertDatabaseCount('financial_carry_reviews', 1);
            // Exercise the remaining fixed actions through the same signed
            // review endpoint against settled sources. None may create a
            // new document or change the registered financial state.
            $reviewTables=['financial_carry_terms','financial_carry_reviews','custody_recoverable_proposals',
                'custody_recoverable_approvals','treasury_postings','transactions','financial_posting_operations',
                'financial_posting_events','financial_period_closures','financial_close_commands'];
            $reviewState=fn()=>array_map(fn($table)=>DB::table($table)->get()->all(),$reviewTables);
            $beforeReviewRejections=$reviewState();
            $reviewHttp($reviewReceiver,'carry_custody_propose',(int)$session->id,$reviewData,false,409);
            $reviewHttp($reviewReceiver,'carry_liability_propose',(int)$actor->id,
                $reviewData+['source_key'=>'liability:lot-'.$lotId],false,409);
            $reviewHttp($reviewActor,'recoverable_propose',(int)$shortSession->id,$reviewData,false,409);
            $reviewHttp($reviewReceiver,'recoverable_approve',(int)$shortSession->id,
                ['proposal_hash'=>str_repeat('a',64)],false,409);
            $reviewHttp($reviewActor,'carry_approve',$proposal['proposal_id'],
                ['proposal_hash'=>$proposal['proposal_hash']],false,409);
            $this->assertEquals($beforeReviewRejections,$reviewState());
            $this->assertSame(0,DB::transactionLevel());
            $this->assertDatabaseCount('financial_posting_operations', 19);
            $this->assertDatabaseCount('financial_posting_events', 22);
            // Independent equal physical observations at the actual cutoff.
            $use('runtime');
            $this->travelTo(\Carbon\Carbon::parse('2026-11-30T15:00:00Z'));
            foreach ([$fromId => '77.25', $toId => '123.25'] as $accountId => $amount) {
                $count = $authorizedCount($actor, $accountId, $amount, 'QA-FINAL-COUNT-'.$accountId,
                    'Synthetic independent final-day physical count');
                $this->assertSame(0, (int) $count['count']['variance_minor']);
                $authorizedReview($receiver, (int) $count['count']['id'], true, 'Synthetic independent final-day count review');
            }
            $use('close');
            $this->assertDatabaseHas('financial_carry_terms', ['id' => $proposal['proposal_id'],
                'source_key' => 'transit:'.$pendingId, 'amount_minor' => 500, 'responsible_user_id' => $actor->id,
                'proposal_hash' => $proposal['proposal_hash']]);
            $this->assertDatabaseHas('financial_carry_reviews', ['proposal_id' => $proposal['proposal_id'],
                'approved_by' => $receiver->id, 'proposal_hash' => $proposal['proposal_hash']]);
            $this->travelTo(\Carbon\Carbon::instance($now));
            $outstanding = DB::transaction(fn () => app(\App\Services\FinancialOutstandingPeriodEvidence::class)->inspect($periodId));
            $this->assertTrue($outstanding['transit']['recorded_rollforward_verified'], json_encode($outstanding['transit']));
            $this->assertSame(500, $outstanding['transit']['recorded_closing_minor']);
            $row = collect($outstanding['transit']['rows'])->firstWhere('transfer_id', $pendingId);
            $this->assertNotNull($row);
            $doc = DB::table('financial_carry_terms')->where('id', $proposal['proposal_id'])->sole();
            $payload = json_decode($doc->proposal_json, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)), $payload['source_hash']);
            $this->assertTrue($outstanding['custody']['recorded_rollforward_verified'], json_encode($outstanding['custody']));
            $this->assertSame(0, $outstanding['custody']['recorded_closing_minor']);
            $custodyRow = collect($outstanding['custody']['rows'])->firstWhere('session_id', (int) $session->id);
            $this->assertNotNull($custodyRow);
            $this->assertSame(1025, $custodyRow['recognized_counted_minor']);
            $this->assertSame(1025, $custodyRow['received_minor']);
            $this->assertSame(0, $custodyRow['closing_minor']);
            $heldPeriod = DB::transaction(fn () => app(\App\Services\FinancialHeldLiabilityPeriodDiagnostic::class)->inspect($periodId));
            $this->assertTrue($heldPeriod['registered_held_subledger_rollforward_verified'], json_encode($heldPeriod));
            foreach (['recognized_minor' => 500, 'assigned_minor' => 500, 'paid_minor' => 200,
                'credited_minor' => 300, 'authorized_minor' => 400, 'cancelled_authorization_minor' => 200,
                'recorded_closing_identified_minor' => 0,
                'recorded_closing_unidentified_minor' => 0, 'recorded_closing_pending_payout_minor' => 0] as $key => $expectedMinor) {
                $this->assertSame($expectedMinor, $heldPeriod['totals'][$key], $key);
            }
            $variance = $outstanding['variance_exposure'];
            $this->assertSame(200, $variance['new_shortage_minor']);
            $this->assertSame(200, $variance['recovered_minor']);
            $this->assertSame(0, $variance['unresolved_shortage_minor']);
            $this->assertSame(0, $variance['unallocated_surplus_minor']);
            $this->assertTrue($outstanding['custody']['all_count_variances_resolved']);
            $this->assertSame(200, $variance['surplus_liquidity_reserve_minor']);
            $this->assertTrue($outstanding['carry_source_inventory']['recorded_sources_matched'], json_encode($outstanding['carry_source_inventory']));
            $termsEvidence = DB::transaction(fn () => app(\App\Services\FinancialCarryTermsEvidence::class)
                ->inspect($periodId, $outstanding['carry_source_inventory']));
            $this->assertTrue($termsEvidence['recorded_documents_matched'], json_encode($termsEvidence));
            $this->assertCount(1, $termsEvidence['candidate_carries']);
            $this->assertSame(500, $termsEvidence['candidate_carries'][0]['amount']);
            $this->assertFalse($termsEvidence['closure_authorized']);
            $this->assertFalse($outstanding['closure_authorized']);
            $coverage = DB::transaction(fn () => app(\App\Services\FinancialSourceCoverageDiagnostic::class)->inspect($periodId));
            $this->assertTrue($coverage['scanned_sources_match'], json_encode($coverage));
            $this->assertSame(22, $coverage['matched_legs']);
            $this->assertSame(22, $coverage['registry_events']);
            // Collect independently signed observations from the real three
            // restricted PDOs, bound to this migrated database and CI revision.
            // The verifier store and keys here are disposable test fixtures,
            // not production trust roots.
            $closeActor = \App\Models\User::query()->findOrFail($actor->id);
            $this->actingAs($closeActor, 'sanctum');
            $intentService = app(\App\Services\FinancialClosePrivilegeIntent::class);
            $syntheticPrivilegeHarnessPrior = config('financial_candidate.allow_synthetic_close_certification', false);
            config(['financial_candidate.allow_synthetic_close_certification' => true]);
            $path = tempnam(sys_get_temp_dir(), 'water_full_privilege_');
            $this->assertNotFalse($path);
            $store = new \PDO('sqlite:'.$path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $journal = new \App\Services\FinancialPrivilegeChallengeJournal($store);
            try {
                $revision = (string) getenv('WATER_QA_REVISION');
                $this->assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $revision);
                // Pin the disposable verifier roots before asking the intent
                // service to construct its deployment-bound context.
                $signerPairs = $keys = $identities = [];
                foreach (['runtime', 'review', 'close'] as $role) {
                    $signerPairs[$role] = sodium_crypto_sign_keypair();
                    $identities[$role] = 'water_full_'.$role.'@%';
                    $keys[$role] = sodium_crypto_sign_publickey($signerPairs[$role]);
                }
                config(['financial_candidate.close_privilege_public_keys' => $keys]);
                $context = $intentService->context($closeActor, $periodId, 'freeze', $freeze,
                    $now, 'full_schema_qa', $revision);
                $this->assertSame('water_test', $context['database']);
                $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $context['close_intent_hash']);
                // Independently reconstruct the signed intent, including the
                // full snapshot hash, from the locked source diagnostic.
                $this->assertSame($context, $intentService->context($closeActor, $periodId, 'freeze', $freeze,
                    $now, 'full_schema_qa', $revision));
                $snapshotReport = app(\App\Services\FinancialCloseEvidenceDiagnostic::class)->inspect($closeActor, $periodId, $now);
                $snapshotCandidate = app(\App\Services\FinancialCloseSnapshotCandidate::class)->inspect($snapshotReport);
                $this->assertTrue($snapshotCandidate['recorded_snapshot_matched'], json_encode($snapshotCandidate));
                $snapshotInventory = $snapshotReport['readiness_inventory'];
                $intentCommand = $freeze;
                ksort($intentCommand, SORT_STRING);
                $journalHash = DB::transaction(function () use ($periodId): ?string {
                    DB::table('financial_scopes')->where('scope_key', 'water')->lockForUpdate()->sole();
                    $period = DB::table('financial_periods')->where('id', $periodId)->lockForUpdate()->sole();
                    $base = app(FinancialClosePolicy::class)->open('water', $period->month, 'Asia/Aden');
                    [, $hash] = app(\App\Services\FinancialCloseJournalReader::class)->load($period, $base);
                    return $hash;
                });
                $intent = ['scope' => 'water', 'period_id' => $periodId, 'month' => $snapshotReport['month'],
                    'action' => 'freeze', 'actor' => (int) $closeActor->id, 'command' => $intentCommand,
                    'period_state' => $snapshotInventory['period_state'], 'period_version' => $snapshotInventory['period_version'],
                    'fence_epoch' => $snapshotInventory['fence_epoch'], 'active_freeze_uuid' => $snapshotInventory['active_freeze_uuid'],
                    'journal_hash' => $journalHash, 'manifest_hash' => $snapshotInventory['cutoff_manifest_hash'],
                    'readiness_hash' => $snapshotInventory['inventory_hash'],
                    'candidate_snapshot_hash' => $snapshotCandidate['candidate_hash'],
                    'writer_identities' => ['close' => config('database.financial_close_worker_identity'),
                        'review' => config('database.financial_review_worker_identity'),
                        'runtime' => config('database.financial_runtime_identity')]];
                $hashIntent = static fn (array $data): string => hash('sha256', "water.financial.close-intent.v3\n".
                    json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $this->assertSame($context['close_intent_hash'], $hashIntent($intent));
                $this->assertNotSame($context['close_intent_hash'],
                    $hashIntent(array_replace($intent, ['candidate_snapshot_hash' => str_repeat('0', 64)])));
                $context['challenge'] = $journal->issue($context, time());
                $capture = app(\App\Services\FinancialPrivilegeEvidenceCapture::class);
                $envelopes = [];
                foreach (['runtime', 'review', 'close'] as $role) {
                    $use($role);
                    $pair = $signerPairs[$role];
                    $this->assertSame($expected, app(FinancialGuardInventory::class)->inspect());
                    $envelope = $capture->capture($context['deployment'], $revision,
                        $context['challenge'], sodium_crypto_sign_secretkey($pair), $context['close_intent_hash']);
                    $this->assertSame($identities[$role], $envelope['observation']['identity']);
                    $this->assertTrue($envelope['observation']['accepted']);
                    $envelopes[] = $envelope;
                }
                // A real additional MySQL identity has one excessive table
                // grant, despite its otherwise restricted privileges.
                // It may sign a rejection, never an accepted observation.
                config(['database.connections.full_excess' => array_replace(config('database.connections.full_runtime'), [
                    'username' => 'water_full_excess', 'password' => 'disposable_full_excess',
                ]), 'database.financial_runtime_identity' => 'water_full_excess@%']);
                $use('excess');
                try {
                    $excessPolicy = app(FinancialWriterCoverageDiagnostic::class)->inspectConnectionPrivileges();
                    $this->assertSame('runtime', $excessPolicy['observed_role']);
                    $this->assertFalse($excessPolicy['runtime']['accepted']);
                    $this->assertFalse($excessPolicy['runtime']['posting_manifest_accepted']);
                    $this->assertContains('runtime_manifest_forbidden:squares:update',
                        $excessPolicy['runtime']['posting_manifest_issues']);
                    $this->artisan('financial:database-preflight', ['--runtime' => true])->assertExitCode(1);
                    $excessPair = sodium_crypto_sign_keypair();
                    $excessEnvelope = $capture->capture($context['deployment'], $revision,
                        $context['challenge'], sodium_crypto_sign_secretkey($excessPair), $context['close_intent_hash']);
                    $this->assertSame('water_full_excess@%', $excessEnvelope['observation']['identity']);
                    $this->assertFalse($excessEnvelope['observation']['accepted']);
                    $badEnvelopes = $envelopes;
                    $badEnvelopes[0] = $excessEnvelope;
                    $badIdentities = array_replace($identities, ['runtime' => 'water_full_excess@%']);
                    $badKeys = array_replace($keys, ['runtime' => sodium_crypto_sign_publickey($excessPair)]);
                    $bad = $journal->consume($badEnvelopes, $context, $badIdentities, $badKeys, time());
                    $this->assertFalse($bad['bundle_verified']);
                    $this->assertFalse($bad['challenge_consumed']);
                    $this->assertContains('privilege_evidence_policy_rejected', $bad['issues']);
                    try {
                        app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25', $postingNow,
                            fn () => $this->fail('Excessive grant reached mutation callback.'));
                        $this->fail('Excessive grant entered financial gate.');
                    } catch (DomainException $error) {
                        $this->assertSame('financial_gate_writer_identity_unverified', $error->getMessage());
                    }
                    $this->assertSame(0, DB::transactionLevel());
                    $this->assertDatabaseCount('financial_close_commands', 0);
                    $this->assertDatabaseCount('financial_period_closures', 0);
                } finally {
                    $use('close');
                    $db->purge('full_excess');
                    config(['database.financial_runtime_identity' => $identities['runtime'],
                        'database.connections.full_excess' => null]);
                }
                // A signed privilege observation must reject a missing live
                // protection even though the account grants remain unchanged.
                $db->setDefaultConnection($admin);
                try {
                    DB::unprepared('DROP TRIGGER reg_invoice_fixed_update');
                    $negativeEnvelopes = $negativeKeys = [];
                    foreach (['runtime', 'review', 'close'] as $role) {
                        $use($role);
                        $pair = sodium_crypto_sign_keypair();
                        $negativeKeys[$role] = sodium_crypto_sign_publickey($pair);
                        $privileges = app(FinancialWriterCoverageDiagnostic::class)->inspectConnectionPrivileges();
                        $this->assertTrue($privileges[$role]['accepted']);
                        $negative = $capture->capture($context['deployment'], $revision,
                            $context['challenge'], sodium_crypto_sign_secretkey($pair), $context['close_intent_hash']);
                        $this->assertFalse($negative['observation']['accepted']);
                        $negativeEnvelopes[] = $negative;
                    }
                    $rejected = $journal->consume($negativeEnvelopes, $context, $identities, $negativeKeys, time());
                    $this->assertFalse($rejected['bundle_verified']);
                    $this->assertFalse($rejected['challenge_consumed']);
                    $this->assertContains('privilege_evidence_policy_rejected', $rejected['issues']);
                } finally {
                    $db->setDefaultConnection($admin);
                    app(\App\Services\RegisteredDocumentProtection::class)->install();
                    $use('close');
                }
                $this->assertSame($expected, app(FinancialGuardInventory::class)->inspect());
                $wrongContext = array_replace($context, ['revision' => str_repeat('0', 40)]);
                $this->assertFalse($journal->consume($envelopes, $wrongContext, $identities, $keys, time())['bundle_verified']);
                $use('close');
                $changedCommand = array_replace($freeze, ['reason' => 'Different close intent']);
                $wrongIntent = $intentService->consume($closeActor, $periodId, 'freeze', $changedCommand,
                    $now, 'full_schema_qa', $revision, $context['challenge'], $envelopes, $identities, $keys, $journal);
                $this->assertFalse($wrongIntent['challenge_consumed']);
                $this->assertContains('privilege_challenge_unknown_or_context_mismatch', $wrongIntent['issues']);
                $wrongIdentities = array_replace($identities, ['runtime' => 'different_runtime@%']);
                $wrongIdentity = $intentService->consume($closeActor, $periodId, 'freeze', $freeze,
                    $now, 'full_schema_qa', $revision, $context['challenge'], $envelopes, $wrongIdentities, $keys, $journal);
                $this->assertFalse($wrongIdentity['bundle_verified']);
                $this->assertFalse($wrongIdentity['challenge_consumed']);
                $this->assertSame(['close_privilege_intent_identity_mismatch'], $wrongIdentity['issues']);
                // Configuration drift must invalidate an issued intent even
                // if all three worker identities remain structurally distinct.
                config(['database.financial_runtime_identity' => 'different_runtime@%']);
                try {
                    $drifted = $intentService->context($closeActor, $periodId, 'freeze', $freeze,
                        $now, 'full_schema_qa', $revision);
                    $this->assertNotSame($context['close_intent_hash'], $drifted['close_intent_hash']);
                    $wrongConfig = $intentService->consume($closeActor, $periodId, 'freeze', $freeze,
                        $now, 'full_schema_qa', $revision, $context['challenge'], $envelopes, $wrongIdentities, $keys, $journal);
                    $this->assertFalse($wrongConfig['challenge_consumed']);
                    $this->assertContains('privilege_challenge_unknown_or_context_mismatch', $wrongConfig['issues']);
                } finally {
                    config(['database.financial_runtime_identity' => $identities['runtime']]);
                }
                $boundary = app(\App\Services\FinancialCloseExecutionBoundary::class);
                $identity = $boundary->enter();
                try {
                    $intentService->contextLocked($closeActor, $periodId, 'freeze', $freeze,
                        $now, 'full_schema_qa', $revision, $identity);
                    $this->fail('Locked intent accepted without an outer transaction.');
                } catch (DomainException $error) {
                    $this->assertSame('close_worker_connection_changed', $error->getMessage());
                }
                $verified = null;
                $identity[0]->beginTransaction();
                try {
                    $locked = $intentService->contextLocked($closeActor, $periodId, 'freeze', $freeze,
                        $now, 'full_schema_qa', $revision, $identity);
                    $this->assertSame(array_diff_key($context, ['challenge' => true]), $locked);
                    $verified = $intentService->consumeLocked($closeActor, $periodId, 'freeze', $freeze,
                        $now, 'full_schema_qa', $revision, $context['challenge'], $envelopes, $identities, $keys, $journal, $identity);
                    $this->assertSame(1, DB::transactionLevel());
                    $this->assertDatabaseCount('financial_close_commands', 0);
                } finally {
                    // The separate verifier must retain consumption even when
                    // the caller's financial transaction is rolled back.
                    $identity[0]->rollBack();
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertTrue($verified['bundle_verified'], json_encode($verified));
                $this->assertTrue($verified['challenge_consumed']);
                $this->assertFalse($verified['exclusive_entrypoints_verified']);
                $this->assertFalse($verified['closure_authorized']);
                $this->assertFalse($journal->consume($envelopes, $context, $identities, $keys, time())['challenge_consumed']);
                // A second independently signed challenge is used by the
                // actual coordinator, not the synthetic financial proof.
                $context['challenge'] = $journal->issue(array_diff_key($context, ['challenge' => true]), time());
                $envelopes = [];
                foreach (['runtime', 'review', 'close'] as $role) {
                    $use($role);
                    $envelopes[] = $capture->capture($context['deployment'], $revision,
                        $context['challenge'], sodium_crypto_sign_secretkey($signerPairs[$role]), $context['close_intent_hash']);
                }
                $use('close');
                $verification = new \App\Services\FinancialClosePrivilegeVerification(
                    $intentService, $journal, 'full_schema_qa', $revision, $context['challenge'],
                    $envelopes, $identities, $keys);
                $signedCoordinator = new FinancialCloseCoordinator(new FinancialClosePolicy(),
                    app(\App\Services\FinancialCloseReadinessProofSource::class), $verification);
                try {
                    $signedCoordinator->execute('water', '2026-11', 'freeze', (int) $closeActor->id,
                        array_replace($freeze, ['reason' => 'Different close intent']), $now);
                    $this->fail('Signed coordinator accepted evidence for another command.');
                } catch (DomainException $error) {
                    $this->assertStringStartsWith('close_privilege_verification_rejected:', $error->getMessage());
                }
                try {
                    $signedCoordinator->execute('water', '2026-11', 'freeze', (int) $closeActor->id, $freeze, $now);
                    $this->fail('Valid signed privileges replaced missing business proof.');
                } catch (DomainException $error) {
                    $this->assertStringStartsWith('close_readiness_unverified:', $error->getMessage());
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertDatabaseCount('financial_close_commands', 0);
                $this->assertDatabaseCount('financial_period_closures', 0);
                $this->assertDatabaseHas('financial_periods', ['id' => $periodId, 'state' => 'OPEN', 'version' => 0]);
                $this->assertContains('privilege_challenge_already_consumed',
                    $journal->consume($envelopes, $context, $identities, $keys, time())['issues']);

            } finally {
                unset($journal, $store);
                unlink($path);
                $use('close');
                config(['financial_candidate.allow_synthetic_close_certification' => $syntheticPrivilegeHarnessPrior]);
            }
            // The actual proof adapter must not certify an incomplete close,
            // even with valid account separation and matching source records.
            $closeActor = \App\Models\User::query()->findOrFail($actor->id);
            $this->actingAs($closeActor, 'sanctum');
            $diagnostic = app(\App\Services\FinancialCloseEvidenceDiagnostic::class);
            $report = $diagnostic->inspect($closeActor, $periodId, $now);
            $this->assertTrue($report['source']['scanned_sources_match'], json_encode($report['source']));
            $this->assertTrue($report['cash_period_evidence']['all_accounts_matched'], json_encode($report['cash_period_evidence']));
            $this->assertTrue($report['writer_coverage']['connection_privileges']['close']['accepted']);
            $this->assertNotContains('custody_count_variances_unresolved', $report['blockers']);
            $guards = $report['writer_coverage']['guards'];
            unset($guards['financial_approval_audit']);
            $guards['custody_shortage_recoveries'] = false;
            $families = array_column(app(\App\Services\FinancialWriterCoverageDiagnostic::class)
                ->directWriterInventory($guards), null, 'family');
            foreach (['custody_shortage_recovery_proposal', 'custody_shortage_recovery_approval',
                'custody_shortage_loss_proposal_and_approval'] as $family) {
                $this->assertFalse($families[$family]['listed_guards_active']);
                $this->assertContains('financial_approval_audit', $families[$family]['missing_guards']);
                $this->assertContains('custody_shortage_recoveries', $families[$family]['missing_guards']);
            }
            $this->assertContains('complete_writer_coverage_unverified', $report['blockers']);
            $this->assertContains('runtime_authority_write_isolation_unverified', $report['blockers']);
            $this->assertFalse($report['writer_coverage']['runtime_authority_write_isolated']);
            $this->assertContains('runtime_append_only_write_isolation_unverified', $report['blockers']);
            $this->assertFalse($report['writer_coverage']['runtime_append_only_write_isolated']);
            $this->assertContains('trusted_close_proof_not_bound', $report['blockers']);
            $this->assertFalse($report['closure_authorized']);
            $actualCoordinator = new FinancialCloseCoordinator(new FinancialClosePolicy(),
                app(\App\Services\FinancialCloseReadinessProofSource::class));
            try {
                $actualCoordinator->execute('water', '2026-11', 'freeze', (int) $closeActor->id, $freeze, $now);
                $this->fail('Actual coordinator accepted a freeze without signed privileges.');
            } catch (DomainException $error) {
                $this->assertSame('close_privilege_verification_required', $error->getMessage());
            }
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseCount('financial_close_commands', 0);
            $this->assertDatabaseCount('financial_period_closures', 0);
            $this->assertDatabaseHas('financial_periods', ['id' => $periodId, 'state' => 'OPEN', 'version' => 0]);
            $this->assertDatabaseHas('financial_scopes', ['scope_key' => 'water', 'fence_epoch' => 10, 'active_freeze_uuid' => null]);
            // Assemble all eight snapshot sectors from the actual financial
            // report. Synthetic authority below is still test-only: it does
            // not certify the missing independent opening or external proof.
            $builder = app(\App\Services\FinancialCloseSnapshotCandidate::class);
            $candidate = $builder->inspect($report);
            $this->assertTrue($candidate['recorded_snapshot_matched'], json_encode($candidate));
            $this->assertFalse($candidate['closure_authorized']);
            $this->assertNotEmpty($candidate['snapshot']['rows']);
            $this->assertCount(1, $candidate['snapshot']['carries']);
            $this->assertSame(500, $candidate['snapshot']['carries'][0]['amount']);
            $bad = $report;
            $bad['combined_carry_evidence']['term_inventory']['candidate_carries'][0]['amount'] = 499;
            $this->assertSame(['snapshot_candidate_carry_conservation'], $builder->inspect($bad)['issues']);
            $bad = $report;
            $bad['candidate_snapshot_rows']['rows'][0]['closing']++;
            $this->assertSame(['snapshot_candidate_rows_hash_mismatch'], $builder->inspect($bad)['issues']);
            $proof->recordedSnapshot = $candidate['snapshot'];
            $this->assertSame('FROZEN', $coordinator->execute('water', '2026-11', 'freeze', 1, $freeze, $now)['current_state']);
            $use('runtime');
            try {
                app(FinancialWriteGate::class)->withinOpenPeriod('water', '2026-11-25',
                    new DateTimeImmutable('2026-11-25T08:30:00Z'), fn () => $this->fail('Frozen scope admitted runtime writer.'));
                $this->fail('Frozen scope not rejected.');
            } catch (DomainException $e) {
                $this->assertSame('financial_scope_not_active', $e->getMessage());
            }
            $use('close');
            $prepared = $coordinator->execute('water', '2026-11', 'prepare', 2, [
                'uuid' => '22222222-2222-4222-8222-222222222222', 'version' => 1, 'attempt_uuid' => $uuid], $now);
            $approve = ['uuid' => '33333333-3333-4333-8333-333333333333', 'version' => 2,
                'attempt_uuid' => $uuid, 'snapshot_hash' => $prepared['result']['attempt']['prepared']['hash']];
            // A prepared root snapshot can be structurally valid without
            // independent predecessor evidence. Never issue approval intent.
            $approvalActor = \App\Models\User::query()->findOrFail($receiver->id);
            $this->actingAs($approvalActor, 'sanctum');
            $syntheticApprovalGatePrior = config('financial_candidate.allow_synthetic_close_certification');
            config(['financial_candidate.allow_synthetic_close_certification' => true]);
            try {
                $intentService->context($approvalActor, $periodId, 'approve', $approve, $now, 'full_schema_qa', $revision);
                $this->fail('Approval intent accepted without predecessor continuity.');
            } catch (DomainException $error) {
                $this->assertSame('close_privilege_intent_prepared_snapshot_mismatch', $error->getMessage());
            } finally {
                // Only this structural-predecessor assertion uses the explicit
                // testing harness. Restore fail-closed certification before
                // the actual coordinator transition below.
                config(['financial_candidate.allow_synthetic_close_certification' => $syntheticApprovalGatePrior]);
            }
            $this->assertDatabaseCount('financial_close_commands', 2);
            $this->assertDatabaseCount('financial_period_closures', 0);
            $this->actingAs($closeActor, 'sanctum');
            $closed = $coordinator->execute('water', '2026-11', 'approve', 3, $approve, $now);
            $this->assertSame('CLOSED', $closed['current_state']);
            $comparison = app(\App\Services\FinancialCloseSnapshotComparison::class);
            $rowsCompared = $comparison->inspect($closed['result'], $report['candidate_snapshot_rows'],
                $candidate['snapshot']['manifest_hash']);
            $this->assertTrue($rowsCompared['snapshot_rows_matched'], json_encode($rowsCompared));
            $this->assertTrue($rowsCompared['manifest_matched']);
            $this->assertTrue($comparison->inspectCarries($closed['result'],
                $report['combined_carry_evidence']['amount_inventory'])['recorded_amounts_matched']);
            $this->assertTrue($comparison->inspectCarryTerms($closed['result'],
                $report['combined_carry_evidence']['term_inventory'])['recorded_terms_matched']);
            $this->assertTrue($coordinator->execute('water', '2026-11', 'approve', 3, $approve, $now)['replayed']);
            $this->assertDatabaseCount('financial_posting_operations', 19);
            $this->assertDatabaseCount('financial_posting_events', 22);
            $this->assertDatabaseCount('financial_close_commands', 3);
            $this->assertDatabaseCount('financial_period_closures', 1);
            $this->assertDatabaseHas('financial_periods', ['month' => '2026-11', 'state' => 'CLOSED', 'version' => 3]);
            $this->assertDatabaseHas('financial_scopes', ['scope_key' => 'water', 'fence_epoch' => 12, 'active_freeze_uuid' => null]);
            $this->assertSame($expected, app(FinancialGuardInventory::class)->inspect());

            // Provision the next period with the migration/administrative
            // fixture, then receive the actual carried transfer as runtime.
            $db->setDefaultConnection($admin);
            $nextId = DB::table('financial_periods')->insertGetId(['scope_key' => 'water', 'month' => '2026-12',
                'start_on' => '2026-12-01', 'next_on' => '2027-01-01', 'state' => 'OPEN', 'version' => 0]);
            $use('runtime');
            $december = new DateTimeImmutable('2026-12-03T08:30:00Z');
            $this->travelTo(\Carbon\Carbon::instance($december));
            $carriedData=['amount'=>'5.00','reference'=>'QA-CARRIED-RECEIPT','received_on'=>'2026-12-03',
                'evidence'=>'Independent synthetic next-period receipt'];
            $carriedUuid='10000011-1111-4111-8111-111111111111';
            $carriedTicket=$issueTransferPermit($receiver,'receive',$carriedData,$carriedUuid,$pendingId);
            $receiveCarried=fn()=>$transfer->receive($receiver,$pendingId,$carriedData+['transfer_permit'=>$carriedTicket],$carriedUuid,$december);
            $this->assertTrue($receiveCarried()['registry_created']);
            $this->assertFalse($receiveCarried()['registry_created']);
            $this->assertSame(7725, $register->inspect($actor, $fromId)['provisional_recorded_balance_minor']);
            $this->assertSame(12825, $register->inspect($actor, $toId)['provisional_recorded_balance_minor']);
            $this->travelTo(\Carbon\Carbon::parse('2026-12-31T15:00:00Z'));
            foreach ([$fromId => '77.25', $toId => '128.25'] as $accountId => $amount) {
                $count = $authorizedCount($actor, $accountId, $amount, 'QA-DEC-FINAL-'.$accountId,
                    'Synthetic next-period independent cash count');
                $this->assertSame(0, (int) $count['count']['variance_minor']);
                $authorizedReview($receiver, (int) $count['count']['id'], true,
                    'Synthetic next-period independent count review');
            }
            $use('close');
            $nextCutoff = new DateTimeImmutable('2027-01-01T00:00:00+03:00');
            $this->travelTo(\Carbon\Carbon::instance($nextCutoff));
            $closeActor = \App\Models\User::query()->findOrFail($actor->id);
            $this->actingAs($closeActor, 'sanctum');
            $nextReport = $diagnostic->inspect($closeActor, $nextId, $nextCutoff);
            $this->assertTrue($nextReport['source']['scanned_sources_match'], json_encode($nextReport['source']));
            $this->assertSame(1, $nextReport['source']['registry_events']);
            $nextOutstanding = $nextReport['outstanding_period_evidence'];
            $this->assertTrue($nextOutstanding['adjacent_carry']['recorded_adjacent_rollforward_verified'],
                json_encode($nextOutstanding['adjacent_carry']));
            $this->assertSame(1, $nextOutstanding['adjacent_carry']['matched_sources']);
            $carried = collect($nextOutstanding['transit']['rows'])->firstWhere('transfer_id', $pendingId);
            $this->assertSame(500, $carried['opening_minor']);
            $this->assertSame(500, $carried['received_minor']);
            $this->assertSame(0, $carried['closing_minor']);
            $this->assertTrue($nextReport['predecessor_evidence']['predecessor_journal_verified']);
            $opening = $nextReport['predecessor_opening_reconciliation'];
            $this->assertTrue($opening['matched'], json_encode($opening));
            $this->assertContains('transit:'.$sent['transfer']['id'], $opening['retired_zero_rows']);
            $this->assertContains('custody:'.$session->id, $opening['retired_zero_rows']);
            $this->assertFalse($nextReport['closure_authorized']);
            $this->assertDatabaseCount('financial_posting_operations', 20);
            $this->assertDatabaseCount('financial_posting_events', 23);
            $this->assertDatabaseCount('financial_period_closures', 1);
            $nextCandidate = $builder->inspect($nextReport);
            $this->assertTrue($nextCandidate['recorded_snapshot_matched'], json_encode($nextCandidate));
            $this->assertSame([], $nextCandidate['snapshot']['carries']);
            $proof->recordedSnapshot = $nextCandidate['snapshot'];
            $proof->predecessorHash = $closed['result']['closure']['hash'];
            $nextUuid = '41111111-1111-4111-8111-111111111111';
            $coordinator->execute('water', '2026-12', 'freeze', 1,
                ['uuid' => $nextUuid, 'version' => 0, 'reason' => 'Synthetic second-period QA'], $nextCutoff);
            $nextPrepared = $coordinator->execute('water', '2026-12', 'prepare', 2,
                ['uuid' => '42222222-2222-4222-8222-222222222222', 'version' => 1,
                    'attempt_uuid' => $nextUuid], $nextCutoff);
            $nextApprove = ['uuid' => '43333333-3333-4333-8333-333333333333', 'version' => 2,
                'attempt_uuid' => $nextUuid, 'snapshot_hash' => $nextPrepared['result']['attempt']['prepared']['hash']];
            // The requester and preparer cannot obtain approval evidence
            // even when the next-period sources and stored snapshot match.
            $syntheticNextApprovalGatePrior = config('financial_candidate.allow_synthetic_close_certification');
            config(['financial_candidate.allow_synthetic_close_certification' => true]);
            try {
                foreach ([$actor, $collector] as $excluded) {
                    $excluded = \App\Models\User::query()->findOrFail($excluded->id);
                    $this->actingAs($excluded, 'sanctum');
                    try {
                        $intentService->context($excluded, $nextId, 'approve', $nextApprove,
                            $nextCutoff, 'full_schema_qa', $revision);
                        $this->fail('Self-approval intent accepted.');
                    } catch (DomainException $error) {
                        $this->assertSame('self_approval', $error->getMessage());
                    }
                }
                $approvalActor = \App\Models\User::query()->findOrFail($receiver->id);
                $this->actingAs($approvalActor, 'sanctum');
                $approvalContext = $intentService->context($approvalActor, $nextId, 'approve', $nextApprove,
                    $nextCutoff, 'full_schema_qa', $revision);
            } finally {
                config(['financial_candidate.allow_synthetic_close_certification' => $syntheticNextApprovalGatePrior]);
            }
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $approvalContext['close_intent_hash']);
            $this->assertDatabaseCount('financial_close_commands', 5);
            $this->assertDatabaseCount('financial_period_closures', 1);
            $this->actingAs($closeActor, 'sanctum');
            $nextClosed = $coordinator->execute('water', '2026-12', 'approve', 3, $nextApprove, $nextCutoff);
            $this->assertSame('CLOSED', $nextClosed['current_state']);
            $checked = $diagnostic->inspect($closeActor, $nextId, $nextCutoff);
            $this->assertTrue($checked['snapshot_continuity']['adjacent_snapshots_match'], json_encode($checked['snapshot_continuity']));
            $this->assertTrue($checked['snapshot_continuity']['recorded_carry_transitions_matched'], json_encode($checked['snapshot_continuity']));
            $this->assertFalse($checked['snapshot_continuity']['carry_snapshots_unchanged']);
            $this->assertSame([$candidate['snapshot']['carries'][0]['id']],
                $checked['snapshot_continuity']['recorded_transition_evidence']['settled_carry_ids']);
            $this->assertNotContains('snapshot_continuity_unmatched', $checked['blockers']);
            $this->assertTrue($checked['stored_snapshot_comparison']['snapshot_rows_matched']);
            $this->assertTrue($checked['stored_snapshot_comparison']['manifest_matched']);
            $this->assertFalse($checked['closure_authorized']);
            $this->assertDatabaseCount('financial_close_commands', 6);
            $this->assertDatabaseCount('financial_period_closures', 2);
            $this->assertDatabaseHas('financial_scopes', ['scope_key' => 'water', 'fence_epoch' => 14, 'active_freeze_uuid' => null]);

            // Deliberately abandon a synthetic freeze. The real proof adapter
            // may release it only as a separate authenticated close operator.
            $db->setDefaultConnection($admin);
            $recoveryId = DB::table('financial_periods')->insertGetId(['scope_key' => 'water',
                'month' => '2027-01', 'start_on' => '2027-01-01', 'next_on' => '2027-02-01',
                'state' => 'OPEN', 'version' => 0]);
            $use('close');
            $recoveryTime = new DateTimeImmutable('2027-02-01T00:00:00+03:00');
            $this->travelTo(\Carbon\Carbon::instance($recoveryTime));
            $recoveryUuid = '51111111-1111-4111-8111-111111111111';
            $proof->predecessorHash = $nextClosed['result']['closure']['hash'];
            $coordinator->execute('water', '2027-01', 'freeze', (int) $actor->id,
                ['uuid' => $recoveryUuid, 'version' => 0, 'reason' => 'Synthetic abandoned close attempt'], $recoveryTime);
            $abort = ['uuid' => '54444444-4444-4444-8444-444444444444',
                'attempt_uuid' => $recoveryUuid, 'version' => 1, 'reason' => 'Independent recovery of abandoned freeze'];
            $closeActor = \App\Models\User::query()->findOrFail($actor->id);
            $this->actingAs($closeActor, 'sanctum');
            try {
                $actualCoordinator->execute('water', '2027-01', 'abort', (int) $actor->id, $abort, $recoveryTime);
                $this->fail('Requester released own freeze.');
            } catch (DomainException $error) {
                $this->assertSame('self_approval', $error->getMessage());
            }
            try {
                $actualCoordinator->execute('water', '2027-01', 'abort', (int) $receiver->id, $abort, $recoveryTime);
                $this->fail('Unauthenticated recovery actor accepted.');
            } catch (DomainException $error) {
                $this->assertSame('close_unauthorized', $error->getMessage());
            }
            $this->assertDatabaseCount('financial_close_commands', 7);
            $this->assertDatabaseHas('financial_periods', ['id' => $recoveryId, 'state' => 'FROZEN', 'version' => 1]);
            $independent = \App\Models\User::query()->findOrFail($receiver->id);
            $this->actingAs($independent, 'sanctum');
            $released = $actualCoordinator->execute('water', '2027-01', 'abort', (int) $independent->id, $abort, $recoveryTime);
            $this->assertSame('OPEN', $released['current_state']);
            $this->assertSame($recoveryUuid, $released['result']['aborted'][0]['attempt']['uuid']);
            $this->assertTrue($actualCoordinator->execute('water', '2027-01', 'abort',
                (int) $independent->id, $abort, $recoveryTime)['replayed']);
            $this->assertDatabaseCount('financial_close_commands', 8);
            $this->assertDatabaseCount('financial_period_closures', 2);
            $this->assertDatabaseCount('financial_posting_operations', 20);
            $this->assertDatabaseCount('financial_posting_events', 23);
            $this->assertDatabaseHas('financial_scopes', ['scope_key' => 'water', 'fence_epoch' => 16, 'active_freeze_uuid' => null]);
            $use('runtime');
            app(FinancialWriteGate::class)->withinOpenPeriod('water', '2027-01-31',
                new DateTimeImmutable('2027-01-31T15:00:00Z'), function (array $context): void {
                    $this->assertSame(16, $context['epoch']);
                });

            // Separate synthetic January account: no change to already closed
            // November/December source documents or snapshot assertions.
            $reversalNow = new DateTimeImmutable('2027-01-31T15:00:00Z');
            // Create both accounts before the earliest synthetic collection
            // at Aden midnight. The cutoff replay must reject entries before
            // actual subscriber birth, even in an otherwise valid period.
            $this->travelTo(\Carbon\Carbon::parse('2027-01-30T12:00:00Z'));
            $db->setDefaultConnection($admin);
            $reversalSubscriber = \App\Models\Subscriber::create([
                'name' => 'Synthetic January reversal account', 'square_id' => $subscriber->square_id, 'status' => 'active']);
            $reversalMeter = \App\Models\Meter::create(['subscriber_id' => $reversalSubscriber->id,
                'unique_code' => 'QA-JAN-REVERSAL-METER']);
            $reversalReading = $this->createMeasuredReading(['meter_id' => $reversalMeter->id, 'reading_date' => '2027-01-30',
                'period_start' => '2027-01-01', 'period_end' => '2027-01-30', 'previous_reading' => 0, 'current_reading' => 1]);

            \App\Models\Setting::set('auto_issue_invoice_on_reading', '1');
            \App\Models\Setting::set('void_approval_threshold', '0.04');
            $reviewToken = \App\Models\User::findOrFail($receiver->id)->createToken('qa-reversal-review')->plainTextToken;
            $use('runtime');
            config(['database.financial_http_write_worker'=>true]);
            try {
                $birthInput=['sync_uuid'=>'c5f57a37-5128-473b-851b-91751c9c9558',
                    'name'=>'Synthetic January automatic invoice account','phone'=>null,'address'=>null,
                    'status'=>'active','subscription_start_date'=>null];
                $birthResult=$adminAction($actor,'subscriber_birth',(int)$subscriber->square_id,$birthInput);
                $autoSubscriber=\App\Models\Subscriber::findOrFail($birthResult['subscriber']['id']);
                $this->assertSame('0.00',(string)$autoSubscriber->balance);
                $this->assertSame(1,DB::table('subscribers')->where('name',$birthInput['name'])->count());
                $this->assertDatabaseHas('financial_operation_permits',['subscriber_birth_uuid'=>$birthInput['sync_uuid'],
                    'subscriber_birth_id'=>$autoSubscriber->id]);
                $meterInput=['subscriber_id'=>(int)$autoSubscriber->id,'unique_code'=>'QA-JAN-AUTO-METER',
                    'path_number'=>null,'initial_reading'=>'0.00','installed_at'=>'2027-01-01','status'=>'active',
                    'sync_uuid'=>'e24f697b-d308-4e12-9ce1-b78f47bc2ed8'];
                $meterHeaders=['Authorization'=>'Bearer '.$issued->plainTextToken];
                $meterReply=$issueIndependentPermit($actor,function() use ($meterInput,$meterHeaders) {
                    app('auth')->forgetGuards();
                    return $this->postJson('/api/financial-authority/reading-invoice',['meter'=>$meterInput],$meterHeaders)
                        ->assertOk()->assertJsonPath('operation','meter_birth')->json();
                });
                app('auth')->forgetGuards();
                $this->postJson('/api/meters',array_replace($meterInput,['initial_reading'=>'1.00','meter_permit'=>$meterReply['permit']]),$meterHeaders)
                    ->assertStatus(409);
                $this->assertDatabaseMissing('meters',['subscriber_id'=>$autoSubscriber->id]);
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$meterReply['permit']),'consumed_at'=>null]);
                // Exercise the table's case-insensitive unique code comparison with
                // a separately issued permit, not a byte-sensitive approximation.
                $duplicateMeterInput=array_replace($meterInput,[
                    'unique_code'=>'qa-full-schema-meter','sync_uuid'=>'5f57a37b-5128-473b-851b-91751c9c9558']);
                $duplicateMeterReply=$issueIndependentPermit($actor,function() use ($duplicateMeterInput,$meterHeaders) {
                    app('auth')->forgetGuards();
                    return $this->postJson('/api/financial-authority/reading-invoice',['meter'=>$duplicateMeterInput],$meterHeaders)
                        ->assertOk()->assertJsonPath('operation','meter_birth')->json();
                });
                DB::beginTransaction();
                try {
                    $duplicateDoc=app(\App\Services\MeterBirthPermitIssuer::class)->locked($actor,$duplicateMeterInput);
                    $duplicateProbe=DB::connection()->getPdo()->prepare('CALL financial_create_meter(?,?,?,?,?,?,?,?,?,?)');
                    try {
                        $duplicateProbe->execute([(int)$actor->id,$duplicateMeterInput['subscriber_id'],$duplicateMeterInput['unique_code'],
                            $duplicateMeterInput['path_number'],$duplicateMeterInput['initial_reading'],$duplicateMeterInput['installed_at'],
                            $duplicateMeterInput['status'],now()->utc()->format('Y-m-d H:i:s'),$duplicateMeterReply['permit'],
                            \App\Services\CashRefundPermitIssuer::payload($duplicateDoc)]);
                        $this->fail('Case-equivalent meter code was accepted.');
                    } catch (\PDOException $error) {
                        $this->assertSame(1644,(int)$error->errorInfo[1]);
                        $this->assertSame('Meter birth destination unavailable',$error->errorInfo[2]);
                    } finally {
                        $duplicateProbe->closeCursor();
                    }
                    $this->assertDatabaseMissing('meters',['subscriber_id'=>$autoSubscriber->id]);
                    $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$duplicateMeterReply['permit']),
                        'consumed_at'=>null,'meter_birth_uuid'=>null]);
                } finally {
                    DB::rollBack();
                }
                // Isolate the real SQL procedure from the signed HTTP transport.
                // A valid independent permit must succeed, and rolling back the
                // probe must remove both the meter and its consumed UUID receipt.
                DB::beginTransaction();
                try {
                    $meterDoc=app(\App\Services\MeterBirthPermitIssuer::class)->locked($actor,$meterInput);
                    $meterBytes=\App\Services\CashRefundPermitIssuer::payload($meterDoc);
                    $probe=DB::connection()->getPdo()->prepare('CALL financial_create_meter(?,?,?,?,?,?,?,?,?,?)');
                    try {
                        $probe->execute([(int)$actor->id,$meterInput['subscriber_id'],$meterInput['unique_code'],
                            $meterInput['path_number'],$meterInput['initial_reading'],$meterInput['installed_at'],
                            $meterInput['status'],now()->utc()->format('Y-m-d H:i:s'),$meterReply['permit'],$meterBytes]);
                        $probeId=(int)$probe->fetchColumn();
                    } finally {
                        $probe->closeCursor();
                    }
                    $this->assertGreaterThan(0,$probeId);
                    $this->assertDatabaseHas('meters',['id'=>$probeId,'subscriber_id'=>$autoSubscriber->id,'balance'=>'0.00']);
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$meterReply['permit']))->sole()->consumed_at);
                } finally {
                    DB::rollBack();
                }
                $this->assertDatabaseMissing('meters',['subscriber_id'=>$autoSubscriber->id]);
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$meterReply['permit']),
                    'consumed_at'=>null,'meter_birth_uuid'=>null]);
                $meterResult=$adminAction($actor,'meter_birth',(int)$autoSubscriber->id,
                    \Illuminate\Support\Arr::except($meterInput,['subscriber_id']));
                $meterId=$meterResult['meter']['id'];
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$meterReply['permit']),'consumed_at'=>null]);
                app('auth')->forgetGuards();
                $this->postJson('/api/meters',$meterInput+['meter_permit'=>$meterReply['permit']],$meterHeaders)
                    ->assertCreated()->assertJsonPath('meter.id',$meterId);
                $this->postJson('/api/meters',$meterInput,$meterHeaders)->assertCreated()->assertJsonPath('meter.id',$meterId);
                $this->postJson('/api/meters',array_replace($meterInput,['initial_reading'=>'1.00']),$meterHeaders)->assertStatus(409);
                $this->assertSame(1,DB::table('meters')->where('subscriber_id',$autoSubscriber->id)->count());
                $this->assertDatabaseHas('financial_operation_permits',['meter_birth_uuid'=>$meterInput['sync_uuid'],'meter_birth_id'=>$meterId]);
                $replacementInput=['subscriber_id'=>(int)$autoSubscriber->id,'unique_code'=>'QA-JAN-AUTO-METER-REPLACED',
                    'path_number'=>null,'initial_reading'=>'0.00','installed_at'=>'2027-01-01','status'=>'active',
                    'sync_uuid'=>'8cfecc64-3a86-4f99-9a6b-a445504de276','removed_at'=>'2027-01-01','reason'=>'Synthetic meter replacement'];
                $replacement=$adminAction($actor,'meter_replace',(int)$meterId,$replacementInput);
                $this->assertNotEquals($meterId,$replacement['current_meter']['id']);
                $this->assertDatabaseMissing('meters',['id'=>$meterId]);
                $this->assertSame(1,DB::table('meters')->where('subscriber_id',$autoSubscriber->id)->count());
                $this->assertDatabaseHas('audit_events',['event'=>'meter.replaced','entity_id'=>(string)$replacement['current_meter']['id']]);
                $this->assertSame('0.00',(string)\App\Models\Subscriber::findOrFail($autoSubscriber->id)->balance);
                $autoMeter=\App\Models\Meter::findOrFail($replacement['current_meter']['id']);
            } finally {
                config(['database.financial_http_write_worker'=>false]);
                app('auth')->forgetGuards();
            }
            $this->travelTo(\Carbon\Carbon::instance($reversalNow));
            $use('runtime');
            config(['database.financial_http_write_worker' => true]);
            app('auth')->forgetGuards();
            try {
                $headers = ['Authorization' => 'Bearer '.$issued->plainTextToken];
                $batch = ['ids' => [(int) $reversalReading->id],
                    'operation_uuid' => '61111111-1111-4111-8111-111111111111'];
                $this->postJson('/api/readings/bulk-invoice', ['ids' => $batch['ids']], $headers)->assertUnprocessable();
                $this->postJson('/api/readings/bulk-invoice',$batch,$headers)->assertUnprocessable()
                    ->assertJsonPath('invoices_issued',0);
                $this->assertDatabaseMissing('invoices',['subscriber_id'=>$reversalSubscriber->id]);
                $batchOperation=\Ramsey\Uuid\Uuid::uuid5($batch['operation_uuid'],'water:reading-batch:meter:'.$reversalMeter->id)->toString();
                $settings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $issuerActor=\App\Models\User::findOrFail($actor->id);
                    $this->actingAs($issuerActor,'sanctum');
                    $batchPermit=app(\App\Services\InvoiceIssuePermitIssuer::class)->prepare(
                        $issuerActor,(int) $reversalSubscriber->id,(int) $reversalMeter->id,$batchOperation,null,$batch['ids']);
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
                $reversalInvoiceId = $this->postJson('/api/readings/bulk-invoice', $batch+['invoice_permits'=>[
                    $reversalMeter->id=>$batchPermit]], $headers)
                    ->assertCreated()->assertJsonPath('invoices_issued', 1)->json('invoices.0.id');
                $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$batchPermit))->sole()->consumed_at);
                $this->postJson('/api/readings/bulk-issue-invoices', $batch, $headers)->assertCreated()
                    ->assertJsonPath('invoices.0.id', $reversalInvoiceId);
                $reversalInvoice = \App\Models\Invoice::findOrFail($reversalInvoiceId);
                $this->assertDatabaseHas('readings', ['id' => $reversalReading->id, 'invoice_id' => $reversalInvoiceId]);
            } finally {
                config(['database.financial_http_write_worker' => false]);
                app('auth')->forgetGuards();
            }
            $reversalCashAuthority = $issueCashPermit($actor, ['subscriber_id' => $reversalSubscriber->id,
                'amount' => '0.04', 'sync_uuid' => '62222222-2222-4222-8222-222222222222',
                'invoice_id' => $reversalInvoice->id]);
            $reversalPayment = $receiptWriter->collect($actor, (int) $reversalSubscriber->id, '0.04',
                '62222222-2222-4222-8222-222222222222', $reversalNow, invoiceId: (int) $reversalInvoice->id,
                permit: $reversalCashAuthority['permit'])['payment'];
            $this->assertDatabaseCount('financial_posting_operations', 22);
            $this->assertDatabaseCount('financial_posting_events', 25);
            $this->assertSame(-6, app(\App\Services\TransactionService::class)->accountBalanceMinor($reversalSubscriber));

            config(['database.financial_http_write_worker' => true]);
            app('auth')->forgetGuards();
            try {
                $requestHeaders = ['Authorization' => 'Bearer '.$issued->plainTextToken];
                $reviewHeaders = ['Authorization' => 'Bearer '.$reviewToken];
                $voidPath = '/api/payments/'.$reversalPayment->id.'/void';
                $decisionPath = '/api/payments/'.$reversalPayment->id.'/void-decision';
                $intent = ['reason' => 'Synthetic erroneous January receipt', 'intent_uuid' => '63333333-3333-4333-8333-333333333333'];
                // A routine may create its own request evidence and projection,
                // but an untracked invocation must still roll back at the gate.
                $voidBefore = DB::table('payments')->where('id', $reversalPayment->id)->sole();
                try {
                    app(FinancialWriteGate::class)->withinOpenPeriod('water', '2027-01-31',
                        now()->toDateTimeImmutable(), function (array $context) use ($reversalPayment, $actor): void {
                            $stamp = now()->format('Y-m-d H:i:s');
                            $reason = 'Synthetic untracked void request';
                            $statement = DB::connection()->getPdo()->prepare('CALL financial_transition_receipt(?, ?, ?, ?, ?, ?, ?, ?, ?)');
                            try {
                                $statement->execute([$context['period_id'], $reversalPayment->id, 'request',
                                    $actor->id, $reason, null, null, $stamp, $stamp]);
                            } finally {
                                $statement->closeCursor();
                            }
                        });
                    $this->fail('Untracked void request committed.');
                } catch (\PDOException $error) {
                    $this->assertSame(1644,(int)$error->errorInfo[1]);
                    $this->assertSame('Receipt decision independent permit required',$error->errorInfo[2]);
                }
                $this->assertSame(0, DB::transactionLevel());
                $this->assertEquals($voidBefore, DB::table('payments')->where('id', $reversalPayment->id)->sole());
                $this->assertDatabaseMissing('audit_events', ['event' => 'payment.void_requested',
                    'entity_id' => (string) $reversalPayment->id]);
                $this->postJson($voidPath,$intent,$requestHeaders)->assertStatus(409);
                // Exercise automatic permit transport separately from the
                // existing raw SQL negative and independently-issued proofs.
                $withAuthorityReply=function(string $operation,array $arguments,string $ticket,array $headers,callable $action): mixed {
                    $url='https://'.$operation.'.authority.water.test/api/financial-authority/reading-invoice';
                    $previous=config('financial_candidate.reading_invoice_authority_url');
                    $calls=0;
                    config(['financial_candidate.reading_invoice_authority_url'=>$url]);
                    \Illuminate\Support\Facades\Http::fake([$url=>function($outbound) use ($operation,$arguments,$ticket,$headers,&$calls) {
                        $calls++;
                        $this->assertTrue($outbound->hasHeader('Authorization',$headers['Authorization']));
                        $this->assertSame(['financial_request'=>['operation'=>$operation,'arguments'=>$arguments]],$outbound->data());
                        return \Illuminate\Support\Facades\Http::response(['permit'=>$ticket,'operation'=>$operation,
                            'operation_uuid'=>$arguments['uuid']],200);
                    }]);
                    try {
                        $result=$action();
                        $this->assertSame(1,$calls);
                        return $result;
                    } finally {
                        config(['financial_candidate.reading_invoice_authority_url'=>$previous]);
                        app('auth')->forgetGuards();
                    }
                };
                $requestArguments=['id'=>(int)$reversalPayment->id,'uuid'=>$intent['intent_uuid'],'reason'=>$intent['reason']];
                $voidRequestPermit=$issueIndependentPermit($actor,fn($principal)=>$this->postJson(
                    '/api/financial-authority/reading-invoice',['financial_request'=>['operation'=>'receipt_void_request','arguments'=>$requestArguments]],
                    $requestHeaders)->assertOk()->assertJsonPath('operation','receipt_void_request')->json('permit'));
                $this->postJson($voidPath,array_replace($intent,['reason'=>'Altered request reason','void_permit'=>$voidRequestPermit]),$requestHeaders)->assertStatus(409);
                $this->assertEquals($voidBefore,DB::table('payments')->where('id',$reversalPayment->id)->sole());
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$voidRequestPermit),'consumed_at'=>null]);
                $adminVoid=$adminAction($actor,'receipt_void_request',(int)$reversalPayment->id,$intent);
                $this->assertTrue($adminVoid['pending_approval']);
                $requestId=$adminVoid['request_id'];
                $this->assertNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$voidRequestPermit))->sole()->consumed_at);
                $this->postJson($voidPath, $intent, $requestHeaders)->assertStatus(202)->assertJsonPath('request_id', $requestId);
                $intentProof = \App\Models\AuditEvent::query()->where('event','financial.void_intent')
                    ->where('after->payment_id',(int) $reversalPayment->id)->sole();
                $this->assertSame(true,$intentProof->after['pending']);
                $this->assertSame((int) $requestId,$intentProof->after['request_id']);
                $this->assertSame((int) $actor->id,(int) $intentProof->actor_user_id);
                $intentAuditBefore=DB::table('audit_events')->orderBy('id')->get()->all();
                $intentPeriod=(int) DB::table('financial_periods')->where('month','2027-01')->sole()->id;
                DB::transaction(function () use ($intentPeriod,$reversalPayment,$actor,$intent): void {
                    try {
                        $stamp=now()->utc()->format('Y-m-d H:i:s');
                        $stmt=DB::connection()->getPdo()->prepare('CALL financial_transition_receipt(?,?,?,?,?,?,?,?,?)');
                        try {
                            $stmt->execute([$intentPeriod,$reversalPayment->id,'prove_intent',$actor->id,$intent['reason'],
                                $intent['intent_uuid'],null,$stamp,$stamp]);
                        } finally { $stmt->closeCursor(); }
                        $this->fail('Standalone receipt intent accepted.');
                    } catch (\PDOException $error) {
                        $this->assertSame(1644,(int)$error->errorInfo[1]);
                        $this->assertSame('Receipt monetary transition requires atomic void',$error->errorInfo[2]);
                    }
                });
                $this->assertEquals($intentAuditBefore,DB::table('audit_events')->orderBy('id')->get()->all());
                $this->assertDatabaseCount('financial_posting_operations', 22);
                $decision = ['approve' => true, 'request_id' => $requestId,
                    'operation_uuid' => '64444444-4444-4444-8444-444444444444', 'notes' => 'Independent synthetic decision'];
                $this->postJson($decisionPath, $decision, $requestHeaders)->assertForbidden();
                $this->assertDatabaseCount('financial_posting_operations', 22);
                $voidPeriod = (int) DB::table('financial_periods')->where('month', '2027-01')->sole()->id;
                $voidState = fn () => array_map(fn ($table) => DB::table($table)
                    ->orderBy($table === 'financial_posting_operations' ? 'operation_uuid' : 'id')->get()->all(),
                    ['payments','transactions','payment_allocation_revisions','payment_allocations',
                        'invoices','meters','subscribers','audit_events','financial_posting_operations','financial_posting_events']);
                $beforeAtomicVoid = $voidState();
                app('auth')->forgetGuards();
                $this->postJson($decisionPath,['approve'=>false,'request_id'=>$requestId,'notes'=>'Unsigned rejection'],$reviewHeaders)->assertStatus(409);
                $this->assertEquals($beforeAtomicVoid,$voidState());
                // Prove the authorized evidence-only rejection without changing
                // the integrated scenario's subsequent approved reversal.
                $rejectNotes='Independent synthetic rejection proof';
                $rejectPermit=$issueIndependentPermit($receiver,fn($principal)=>$this->postJson(
                    '/api/financial-authority/reading-invoice',['financial_request'=>['operation'=>'receipt_void_reject','arguments'=>[
                        'id'=>(int)$reversalPayment->id,'request_id'=>(int)$requestId,'notes'=>$rejectNotes]]],
                    $reviewHeaders)->assertOk()->assertJsonPath('request_id',(string)$requestId)->json('permit'));
                $rejectPayload=app(FinancialWriteGate::class)->withinOpenPeriod('water','2027-01-31',now()->toDateTimeImmutable(),
                    fn()=>\App\Services\FinancialReceiptLifecycleRoutine::decisionPayload(
                        \App\Models\Payment::query()->lockForUpdate()->findOrFail($reversalPayment->id),(int)$receiver->id,'reject',null,$rejectNotes,(int)$requestId,null));
                $rejectStamp=now()->utc()->format('Y-m-d H:i:s');
                $rejectArgs=[$voidPeriod,$reversalPayment->id,'reject',$receiver->id,null,$rejectNotes,
                    json_encode(['permit'=>$rejectPermit,'payload'=>$rejectPayload],JSON_THROW_ON_ERROR),$rejectStamp,$rejectStamp];
                $callReject=static function(array $args): void {
                    $stmt=DB::connection()->getPdo()->prepare('CALL financial_transition_receipt(?,?,?,?,?,?,?,?,?)');
                    try {
                        $stmt->execute($args);
                        do {
                            if ($stmt->columnCount()>0) $stmt->fetchAll();
                        } while ($stmt->nextRowset());
                    } finally {
                        $stmt->closeCursor();
                    }
                };
                DB::transaction(function () use ($callReject,$rejectArgs): void {
                    try {
                        $callReject(array_replace($rejectArgs,[5=>'Altered raw rejection proof']));
                        $this->fail('Raw caller changed independent rejection evidence.');
                    } catch (\PDOException $error) {
                        $this->assertSame(1644,(int)$error->errorInfo[1]);
                        $this->assertSame('Receipt decision permit mismatch',$error->errorInfo[2]);
                    }
                });
                $this->assertEquals($beforeAtomicVoid,$voidState());
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$rejectPermit),'consumed_at'=>null]);
                DB::beginTransaction();
                try {
                    $callReject($rejectArgs);
                    $this->assertDatabaseHas('payments',['id'=>$reversalPayment->id,'void_requested_at'=>null,
                        'voided_at'=>null,'void_decided_by'=>$receiver->id,'void_decision_notes'=>$rejectNotes]);
                    $this->assertDatabaseHas('audit_events',['event'=>'payment.void_rejected','entity_id'=>(string)$reversalPayment->id,
                        'actor_user_id'=>$receiver->id]);
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$rejectPermit))->sole()->consumed_at);
                    $this->assertDatabaseCount('financial_posting_operations',22);
                } finally {
                    DB::rollBack();
                }
                $this->assertEquals($beforeAtomicVoid,$voidState());
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$rejectPermit),'consumed_at'=>null]);
                foreach ([
                    ['financial_append_source_ledger', ['payment_reversal', $reversalPayment->id, 'QA standalone reversal',
                        now()->utc()->format('Y-m-d H:i:s'), $voidPeriod], 1370],
                    ['financial_apply_source_ledger', ['payment_reversal', $reversalPayment->id, 'QA private reversal',
                        now()->utc()->format('Y-m-d H:i:s'), $voidPeriod], 1370],
                    ['financial_transition_receipt', [$voidPeriod, $reversalPayment->id, 'void', $actor->id,
                        $intent['reason'], null, 'gated', now()->utc()->format('Y-m-d H:i:s'), now()->utc()->format('Y-m-d H:i:s')], 1644],
                    ['financial_apply_receipt_lifecycle', [$voidPeriod, $reversalPayment->id, 'void', $actor->id,
                        $intent['reason'], null, 'gated', now()->utc()->format('Y-m-d H:i:s'), now()->utc()->format('Y-m-d H:i:s')], 1370],
                ] as [$routine, $args, $code]) {
                    try {
                        DB::transaction(function () use ($routine, $args): void {
                            $stmt = DB::connection()->getPdo()->prepare('CALL '.$routine.'('.implode(',', array_fill(0, count($args), '?')).')');
                            try {
                                $stmt->execute($args);
                            } finally {
                                $stmt->closeCursor();
                            }
                        });
                        $this->fail('Standalone receipt reversal or transition accepted.');
                    } catch (\PDOException $error) {
                        $this->assertSame($code, (int) $error->errorInfo[1]);
                    }
                    $this->assertEquals($beforeAtomicVoid, $voidState());
                }
                app('auth')->forgetGuards();
                $this->postJson($decisionPath, $decision, $reviewHeaders)->assertStatus(409);
                app('auth')->forgetGuards();
                $authority = $issueVoidPermit($receiver, (int) $reversalPayment->id, $decision['operation_uuid'],
                    $intent['reason'], $decision['notes'], (int) $requestId);
                $this->postJson($decisionPath, $decision + ['void_permit' => str_repeat('0',64)], $reviewHeaders)->assertStatus(409);
                app('auth')->forgetGuards();
                $this->postJson($decisionPath, array_replace($decision, ['notes' => 'Altered decision evidence',
                    'void_permit' => $authority['permit']]), $reviewHeaders)->assertStatus(409);
                $this->assertEquals($beforeAtomicVoid, $voidState());
                $this->assertDatabaseHas('financial_operation_permits', ['ticket_hash' => hash('sha256', $authority['permit']),
                    'operation_type' => 'receipt_void', 'consumed_at' => null]);
                app('auth')->forgetGuards();
                // Test the database boundary without the PHP financial gate.
                // A caught error followed by COMMIT must preserve every effect and ticket.
                $rawVoid = [$voidPeriod, $reversalPayment->id, $receiver->id, $intent['reason'],
                    $decision['notes'], 'approval', now()->utc()->format('Y-m-d H:i:s'),
                    $decision['operation_uuid'], $requestId, $authority['permit'], $authority['payload']];
                $callVoid = static function (array $args): void {
                    $stmt = DB::connection()->getPdo()->prepare('CALL financial_void_receipt_atomic(?,?,?,?,?,?,?,?,?,?,?)');
                    try {
                        $stmt->execute($args);
                        do {
                            if ($stmt->columnCount() > 0) $stmt->fetchAll();
                        } while ($stmt->nextRowset());
                    } finally {
                        $stmt->closeCursor();
                    }
                };
                DB::transaction(function () use ($callVoid, $rawVoid): void {
                    try {
                        $callVoid(array_replace($rawVoid, [4 => 'Altered raw decision evidence']));
                        $this->fail('Raw caller repurposed an independent receipt void permit.');
                    } catch (\PDOException $error) {
                        $this->assertSame(1644, (int) $error->errorInfo[1]);
                        $this->assertSame('Receipt void independent permit mismatch', $error->errorInfo[2]);
                    }
                });
                $this->assertEquals($beforeAtomicVoid, $voidState());
                $this->assertDatabaseHas('financial_operation_permits', [
                    'ticket_hash' => hash('sha256', $authority['permit']), 'consumed_at' => null,
                ]);
                DB::beginTransaction();
                try {
                    $callVoid($rawVoid);
                    $this->assertTrue($reversalPayment->fresh()->isVoided());
                    $this->assertDatabaseHas('financial_posting_operations', ['operation_uuid' => $decision['operation_uuid']]);
                    $this->assertDatabaseHas('transactions', ['reference_type' => \App\Models\Payment::class,
                        'reference_id' => $reversalPayment->id, 'type' => 'payment_reversal', 'amount' => '-0.04']);
                    $this->assertSame(-10, app(\App\Services\TransactionService::class)->accountBalanceMinor($reversalSubscriber));
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash', hash('sha256', $authority['permit']))->sole()->consumed_at);
                } finally {
                    DB::rollBack();
                }
                $this->assertEquals($beforeAtomicVoid, $voidState());
                $this->assertDatabaseHas('financial_operation_permits', [
                    'ticket_hash' => hash('sha256', $authority['permit']), 'consumed_at' => null,
                ]);
                $adminAction($receiver,'receipt_void_approve',(int)$reversalPayment->id,
                    array_replace($decision,['request_id'=>(int)$requestId,'request_reason'=>$intent['reason']]));
                $this->assertNull(DB::table('financial_operation_permits')->where('ticket_hash', hash('sha256', $authority['permit']))->sole()->consumed_at);
                $this->postJson($decisionPath, $decision, $reviewHeaders)->assertOk();
                $this->assertDatabaseCount('financial_posting_operations', 23);
                $this->assertDatabaseCount('financial_posting_events', 26);
                $voidProof = \App\Models\AuditEvent::query()->where('event', 'payment.voided')
                    ->where('entity_type', \App\Models\Payment::class)->where('entity_id', (string) $reversalPayment->id)->sole();
                $actualVoid = $reversalPayment->fresh();
                $this->assertSame('approval', $voidProof->source);
                $this->assertSame((int) $actualVoid->voided_by, (int) $voidProof->actor_user_id);
                $this->assertSame($actualVoid->void_reason, $voidProof->after['void_reason']);
                $this->assertSame($actualVoid->receipt_number, $voidProof->before['receipt_number']);
                $this->assertSame(-10, app(\App\Services\TransactionService::class)->accountBalanceMinor($reversalSubscriber));

                app('auth')->forgetGuards();
                $cancelPath = '/api/invoices/'.$reversalInvoice->id.'/cancel';
                $cancel = ['reason' => 'Synthetic erroneous January invoice', 'operation_uuid' => '65555555-5555-4555-8555-555555555555'];
                $this->postJson($cancelPath, ['reason' => $cancel['reason']], $requestHeaders)->assertUnprocessable();
                $invoiceCancelState = fn () => [$voidState(),
                    DB::table('readings')->orderBy('id')->get()->all(),
                    DB::table('invoice_tariff_lines')->orderBy('id')->get()->all(),
                    DB::table('invoice_items')->orderBy('id')->get()->all()];
                $settings = array_replace($verifierSettings, [
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $issuerActor=\App\Models\User::findOrFail($actor->id);
                    $this->actingAs($issuerActor,'sanctum');
                    $issuer=app(\App\Services\InvoiceCancellationPermitIssuer::class);
                    $args=[$issuerActor,(int) $reversalInvoice->id,$cancel['operation_uuid'],$cancel['reason']];
                    $connection=app(\App\Services\RefundSourcePermitIssuer::class)->enter();
                    $document=DB::transaction(fn ()=>$issuer->locked(...[...$args,$connection]));
                    $cancelAuthority=['permit'=>$issuer->prepare(...$args),
                        'payload'=>\App\Services\InvoiceCancellationPermitIssuer::payload($document)];
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
                $beforeInvoiceCancel = $invoiceCancelState();
                $this->postJson($cancelPath,$cancel,$requestHeaders)->assertStatus(409);
                app('auth')->forgetGuards();
                $this->postJson($cancelPath,$cancel+['invoice_permit'=>str_repeat('0',64)],$requestHeaders)->assertStatus(409);
                app('auth')->forgetGuards();
                $this->postJson($cancelPath,array_replace($cancel,['reason'=>'Altered invoice cancellation reason',
                    'invoice_permit'=>$cancelAuthority['permit']]),$requestHeaders)->assertStatus(409);
                $this->assertEquals($beforeInvoiceCancel,$invoiceCancelState());
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$cancelAuthority['permit']),
                    'consumed_at'=>null]);
                $cancelStamp = now()->utc()->format('Y-m-d H:i:s');
                // A SQL caller must not choose the calendar day of a live
                // status projection, even by overriding the session clock.
                $fakeClock=DB::selectOne("SELECT UNIX_TIMESTAMP(DATE_ADD(SYSDATE(),INTERVAL 2 DAY)) AS epoch,
                    DATE_FORMAT(DATE_ADD(SYSDATE(),INTERVAL 2 DAY),'%Y-%m-%d %H:%i:%s') AS stamp,
                    DATE(DATE_ADD(SYSDATE(),INTERVAL 51 HOUR)) AS day");
                try {
                    DB::statement('SET SESSION timestamp = '.(int)$fakeClock->epoch);
                    DB::transaction(function () use ($fakeClock,$voidPeriod,$reversalInvoice): void {
                        try {
                            $stmt=DB::connection()->getPdo()->prepare('CALL financial_transition_invoice(?,?,?,?,?,?,?)');
                            try {
                                $stmt->execute([$voidPeriod,$reversalInvoice->id,'status',null,null,$fakeClock->day,$fakeClock->stamp]);
                            } finally { $stmt->closeCursor(); }
                            $this->fail('Caller-selected invoice status clock accepted.');
                        } catch (\PDOException $error) {
                            $this->assertSame(1644,(int)$error->errorInfo[1]);
                            $this->assertSame('Invoice status clock mismatch',$error->errorInfo[2]);
                        }
                    });
                } finally { DB::statement('SET SESSION timestamp = 0'); }
                $this->assertEquals($beforeInvoiceCancel,$invoiceCancelState());
                try {
                    DB::statement("SET SESSION time_zone = '+03:00'");
                    DB::transaction(function () use ($voidPeriod,$reversalInvoice,$cancelStamp): void {
                        try {
                            $stmt=DB::connection()->getPdo()->prepare('CALL financial_transition_invoice(?,?,?,?,?,?,?)');
                            try {
                                $stmt->execute([$voidPeriod,$reversalInvoice->id,'status',null,null,'2027-01-31',$cancelStamp]);
                            } finally { $stmt->closeCursor(); }
                            $this->fail('Invoice status refresh with timezone drift accepted.');
                        } catch (\PDOException $error) {
                            $this->assertSame(1644,(int)$error->errorInfo[1]);
                            $this->assertSame('Invoice status clock timezone invalid',$error->errorInfo[2]);
                        }
                    });
                } finally { DB::statement("SET SESSION time_zone = '+00:00'"); }
                $this->assertEquals($beforeInvoiceCancel,$invoiceCancelState());
                foreach ([
                    ['financial_append_source_ledger', ['invoice_reversal', $reversalInvoice->id, 'QA isolated invoice reversal', $cancelStamp, $voidPeriod], 1370],
                    ['financial_apply_source_ledger', ['invoice_reversal', $reversalInvoice->id, 'QA private invoice reversal', $cancelStamp, $voidPeriod], 1370],
                    ['financial_transition_invoice', [$voidPeriod, $reversalInvoice->id, 'cancel', $actor->id,
                        $cancel['reason'], '2027-01-31', $cancelStamp], 1644],
                    ['financial_transition_invoice', [$voidPeriod, $reversalInvoice->id, 'allocation', null,
                        null, '2027-01-31', $cancelStamp], 1644],
                    ['financial_apply_invoice_projection', [$voidPeriod, $reversalInvoice->id, 'allocation', null,
                        null, '2027-01-31', $cancelStamp], 1370],
                    ['financial_apply_invoice_projection', [$voidPeriod, $reversalInvoice->id, 'cancel', $actor->id,
                        $cancel['reason'], '2027-01-31', $cancelStamp], 1370],
                ] as [$routine, $arguments, $code]) {
                    DB::transaction(function () use ($routine, $arguments, $code): void {
                        try {
                            $stmt = DB::connection()->getPdo()->prepare('CALL '.$routine.'('.implode(',', array_fill(0,count($arguments),'?')).')');
                            try {
                                $stmt->execute($arguments);
                            } finally {
                                $stmt->closeCursor();
                            }
                            $this->fail('Independent invoice reversal or cancellation accepted.');
                        } catch (\PDOException $error) {
                            $this->assertSame($code, (int) $error->errorInfo[1]);
                        }
                    });
                    $this->assertEquals($beforeInvoiceCancel, $invoiceCancelState());
                }
                DB::beginTransaction();
                try {
                    $stmt = DB::connection()->getPdo()->prepare('CALL financial_cancel_invoice_atomic(?,?,?,?,?,?,?,?,?)');
                    try {
                        $stmt->execute([$voidPeriod, $reversalInvoice->id, $actor->id, $cancel['reason'],
                            '2027-01-31', $cancelStamp, $cancel['operation_uuid'],$cancelAuthority['permit'],$cancelAuthority['payload']]);
                        do {
                            if ($stmt->columnCount()>0) $stmt->fetchAll();
                        } while ($stmt->nextRowset());
                    } finally {
                        $stmt->closeCursor();
                    }
                    $this->assertSame('cancelled', $reversalInvoice->fresh()->status);
                    $this->assertFalse($reversalInvoice->fresh()->readings()->exists());
                    $this->assertDatabaseHas('financial_posting_operations',['operation_uuid'=>$cancel['operation_uuid']]);
                    $this->assertSame(0, app(\App\Services\TransactionService::class)->accountBalanceMinor($reversalSubscriber));
                    $this->assertDatabaseHas('audit_events',['event'=>'invoice.cancelled','entity_id'=>(string) $reversalInvoice->id]);
                } finally {
                    DB::rollBack();
                }
                $this->assertEquals($beforeInvoiceCancel, $invoiceCancelState());
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$cancelAuthority['permit']),
                    'consumed_at'=>null]);
                app('auth')->forgetGuards();
                $adminCancel=$adminAction($actor,'invoice_cancel',(int)$reversalInvoice->id,$cancel);
                $this->assertSame('cancelled',$adminCancel['invoice']['status']);
                $this->assertNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$cancelAuthority['permit']))->sole()->consumed_at);
                $cancelAudit = \App\Models\AuditEvent::query()->where('event','invoice.cancelled')
                    ->where('after->reason',$cancel['reason'])->sole();
                $this->assertSame('internal',$cancelAudit->source);
                $this->assertNotEmpty($cancelAudit->before['readings']);
                $this->assertSame($cancelAudit->before['reading_ids'],array_column($cancelAudit->before['readings'],'id'));
                $this->assertSame('cancelled',$cancelAudit->after['status']);
                $this->postJson($cancelPath, $cancel, $requestHeaders)->assertOk()->assertJsonPath('invoice.status', 'cancelled');
                $this->assertDatabaseCount('financial_posting_operations', 24);
                $this->assertDatabaseCount('financial_posting_events', 27);
                $this->assertSame(0, app(\App\Services\TransactionService::class)->accountBalanceMinor($reversalSubscriber));

                // A new measured observation produces exactly one invoice.
                // A batch sync retry resumes the same observation, not a second bill.
                $reading = ['meter_id' => $autoMeter->id, 'reading_date' => '2027-01-30',
                    'actual_reading_date' => '2027-01-30', 'current_reading' => '2.00',
                    'sync_uuid' => '66666666-6666-4666-8666-666666666667'];
                $this->postJson('/api/readings', array_diff_key($reading, ['sync_uuid' => true]), $requestHeaders)->assertUnprocessable();
                $this->assertDatabaseMissing('readings', ['meter_id' => $autoMeter->id]);
                $authorityUrl='https://authority.water.test/api/financial-authority/reading-invoice';
                $priorAuthorityUrl=config('financial_candidate.reading_invoice_authority_url');
                $authorityReply=null;
                $adminReadingReply=null;
                $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII=',true);
                $imagePath='readings/'.$reading['sync_uuid'].'-'.hash('sha256',$png).'.png';
                $reading['image_base64']=base64_encode($png);
                $observationInput=['meter_id'=>(int)$autoMeter->id,'reading_date'=>$reading['reading_date'],
                    'actual_reading_date'=>$reading['actual_reading_date'],'current_reading'=>'2.00',
                    'sync_uuid'=>$reading['sync_uuid'],'image_path'=>$imagePath];
                $observationPermit=$issueIndependentPermit($actor,fn($principal)=>app(\App\Services\ReadingObservationPermitIssuer::class)->prepare($principal,$observationInput));
                $pair=sodium_crypto_sign_keypair();
                $bridgeSettings=['database.financial_admin_bridge_worker'=>true,'database.financial_http_write_worker'=>false,
                    'financial_candidate.admin_action_public_key'=>base64_encode(sodium_crypto_sign_publickey($pair)),
                    'financial_candidate.admin_action_secret_key'=>base64_encode(sodium_crypto_sign_secretkey($pair)),
                    'financial_candidate.admin_action_audience'=>'qa-reading-bridge'];
                $priorBridge=[];
                foreach ($bridgeSettings as $key=>$value) $priorBridge[$key]=config($key);
                $adminIntent=\App\Services\FinancialAdminActionProof::intent('reading_observation',(int)$autoMeter->id,[
                    'sync_uuid'=>$reading['sync_uuid'],'reading_date'=>$reading['reading_date'],
                    'current_reading'=>$reading['current_reading'],'notes'=>null,'image_base64'=>$reading['image_base64']]);
                config($bridgeSettings);
                try {
                    $adminProof=\App\Services\FinancialAdminActionProof::sign($actor,$adminIntent);
                } finally {
                    config($priorBridge);
                }
                $adminHeader=\App\Services\FinancialAdminActionProof::HEADER;
                $adminHeaders=[$adminHeader=>$adminProof];
                config(['financial_candidate.admin_action_public_key'=>$bridgeSettings['financial_candidate.admin_action_public_key'],
                    'financial_candidate.admin_action_audience'=>$bridgeSettings['financial_candidate.admin_action_audience']]);
                $adminReadingReply=$issueIndependentPermit($actor,function() use ($adminIntent,$adminHeaders) {
                    app('auth')->forgetGuards();
                    $tampered=$adminIntent['authority'];
                    $tampered['observation']['current_reading']='3.00';
                    $this->postJson('/api/financial-authority/reading-invoice',$tampered,$adminHeaders)->assertForbidden();
                    return $this->postJson('/api/financial-authority/reading-invoice',$adminIntent['authority'],$adminHeaders)
                        ->assertOk()->assertJsonPath('sync_uuid',$adminIntent['body']['sync_uuid'])->json();
                });
                $observationCalls=0;
                $invoiceCalls=0;
                config(['financial_candidate.reading_invoice_authority_url'=>$authorityUrl]);
                \Illuminate\Support\Facades\Http::fake([$authorityUrl=>function ($outbound) use (&$authorityReply,&$observationCalls,&$invoiceCalls,$adminHeaders,$adminHeader,$adminIntent,$adminReadingReply,$requestHeaders) {
                    if ($outbound->hasHeader($adminHeader,$adminHeaders[$adminHeader])) {
                        $this->assertFalse($outbound->hasHeader('Authorization'));
                        if (isset($outbound->data()['observation'])) {
                            $observationCalls++;
                            $this->assertEquals($adminIntent['authority'],$outbound->data());
                            return \Illuminate\Support\Facades\Http::response($adminReadingReply,200);
                        }
                        $invoiceCalls++;
                        $this->assertSame(['reading_id'],array_keys($outbound->data()));
                    } else {
                        $this->assertTrue($outbound->hasHeader('Authorization',$requestHeaders['Authorization']));
                    }
                    return $authorityReply===null ? \Illuminate\Support\Facades\Http::response([],503)
                        : \Illuminate\Support\Facades\Http::response($authorityReply,200);
                }]);
                try {
                    $this->postJson('/api/readings',$reading,$requestHeaders)->assertStatus(409);
                    $this->postJson('/api/readings',array_replace($reading,['current_reading'=>'3.00','observation_permit'=>$observationPermit]),$requestHeaders)->assertStatus(409);
                    $this->postJson('/api/readings',array_replace($reading,['image_base64'=>null,'observation_permit'=>$observationPermit]),$requestHeaders)->assertStatus(409);
                    $this->assertDatabaseMissing('readings',['meter_id'=>$autoMeter->id]);
                    $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$observationPermit),'consumed_at'=>null]);
                    app('auth')->forgetGuards();
                    $this->postJson('/api/readings',array_replace($adminIntent['body'],['image_base64'=>null]),$adminHeaders)->assertForbidden();
                    app('auth')->forgetGuards();
                    $created=$this->postJson('/api/readings',$adminIntent['body'],$adminHeaders)->assertCreated()
                        ->assertJsonPath('invoice_issued',false)->assertJsonPath('invoice_error','invoice_authority_request_rejected');
                    $this->assertSame(1,$observationCalls);
                    $this->assertSame(1,$invoiceCalls);
                    $readingId=$created->json('reading.id');
                    $this->assertNotNull($readingId);
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$adminReadingReply['permit']))->sole()->consumed_at);
                    $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$observationPermit),'consumed_at'=>null]);
                    $this->assertDatabaseHas('readings',['id'=>$readingId,'image_path'=>$imagePath]);
                    $this->assertSame($png,\Illuminate\Support\Facades\Storage::disk('public')->get($imagePath));
                    $this->assertDatabaseMissing('invoices',['subscriber_id'=>$autoSubscriber->id]);
                    $this->assertDatabaseHas('readings',['id'=>$readingId,'invoice_id'=>null,'is_invoiced'=>false]);
                    $endpoint='/api/financial-authority/reading-invoice';
                    $this->postJson($endpoint,['reading_id'=>$readingId],$requestHeaders)->assertForbidden();
                    $settings=array_replace($verifierSettings,[
                        'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                        'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                        'database.financial_front_read_worker'=>false,
                    ]);
                    $prior=[];
                    foreach ($settings as $key=>$value) $prior[$key]=config($key);
                    try {
                        $db->setDefaultConnection('full_refund_verifier');
                        config($settings);
                        app('auth')->forgetGuards();
                        $this->getJson('/api/me',$requestHeaders)->assertStatus(503);
                        $this->postJson($endpoint,['reading_id'=>$readingId],['Authorization'=>'Bearer 1|invalid'])->assertUnauthorized();
                        $this->postJson($endpoint,['reading_id'=>$readingId],$reviewHeaders)->assertForbidden();
                        $this->postJson($endpoint,['reading_id'=>(int)$readingId+999999],$adminHeaders)->assertForbidden();
                        $authorityReply=$this->postJson($endpoint,['reading_id'=>(int)$readingId],$adminHeaders)
                            ->assertOk()->json();
                        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/',$authorityReply['permit']);
                        $this->assertDatabaseHas('financial_operation_permits',[
                            'ticket_hash'=>hash('sha256',$authorityReply['permit']),'operation_type'=>'invoice_issue','consumed_at'=>null,
                        ]);
                    } finally {
                        $use('runtime');
                        $db->purge('full_refund_verifier');
                        config($prior);
                        app('auth')->forgetGuards();
                    }
                    $retry=$this->postJson('/api/readings',$adminIntent['body'],$adminHeaders)->assertOk()
                        ->assertJsonPath('duplicate',true)->assertJsonPath('invoice_issued',true);
                    $invoiceId=$retry->json('reading.invoice_id');
                    $this->assertSame(1,$observationCalls);
                    $this->assertSame(2,$invoiceCalls);
                    app('auth')->forgetGuards();
                    $this->postJson('/api/readings',$adminIntent['body'],$adminHeaders)->assertOk()->assertJsonPath('duplicate',true);
                    $this->assertSame(2,$invoiceCalls);
                    $this->assertNotNull(DB::table('financial_operation_permits')
                        ->where('ticket_hash',hash('sha256',$authorityReply['permit']))->sole()->consumed_at);
                } finally {
                    config($priorBridge);
                    config(['financial_candidate.reading_invoice_authority_url'=>$priorAuthorityUrl]);
                    app('auth')->forgetGuards();
                }
                $this->assertNotNull($invoiceId);
                $observationBefore = DB::table('readings')->where('id', $readingId)->sole();
                $intentBefore=DB::table('audit_events')->where('event','financial.reading_auto_invoice_intent')->orderBy('id')->get()->all();
                foreach ([false,true] as $transactional) {
                    $calls=[
                        fn()=>DB::statement('CALL financial_capture_observation_intent(?,?,?,?)',[$readingId,$actor->id,null,now()->utc()->format('Y-m-d H:i:s')]),
                        fn()=>DB::statement('CALL financial_attach_observation_image(?,?,?,?)',[$readingId,$actor->id,$imagePath,now()->utc()->format('Y-m-d H:i:s')]),
                    ];
                    foreach ($calls as $call) {
                    try {
                        if ($transactional) DB::transaction($call);
                        else $call();
                        $this->fail('Standalone observation intent was accepted.');
                    } catch (\Illuminate\Database\QueryException $error) {
                        $this->assertSame(1370,(int)$error->errorInfo[1]);
                    }
                    $this->assertEquals($intentBefore,DB::table('audit_events')->where('event','financial.reading_auto_invoice_intent')->orderBy('id')->get()->all());
                    $this->assertEquals($observationBefore,DB::table('readings')->where('id',$readingId)->sole());
                    }
                }
                try {
                    DB::table('readings')->where('id', $readingId)->update(['current_reading' => '3.00']);
                    $this->fail('Original observation mutated by posting identity.');
                } catch (QueryException $error) {
                    $this->assertSame(1142, (int) $error->errorInfo[1]);
                    $this->assertStringContainsString('UPDATE command denied', $error->getMessage());
                }
                $this->assertEquals($observationBefore, DB::table('readings')->where('id', $readingId)->sole());
                $this->postJson('/api/readings/sync-batch', ['readings' => [$reading]], $requestHeaders)
                    ->assertOk()->assertJsonPath('success_count', 1)->assertJsonPath('results.0.duplicate', true)
                    ->assertJsonPath('results.0.reading.id', $readingId)
                    ->assertJsonPath('results.0.reading.invoice_id', $invoiceId);
                $this->postJson('/api/readings', array_replace($reading, ['current_reading' => '3.00']), $requestHeaders)
                    ->assertStatus(409);
                $this->postJson('/api/invoices', ['subscriber_id' => $autoSubscriber->id], $requestHeaders)->assertForbidden();
                $this->assertSame(1, DB::table('readings')->where('meter_id', $autoMeter->id)->count());
                $this->assertSame(1, DB::table('invoices')->where('subscriber_id', $autoSubscriber->id)->count());
                $this->assertSame(-20, app(\App\Services\TransactionService::class)->accountBalanceMinor($autoSubscriber));
                $this->assertDatabaseCount('financial_posting_operations', 25);
                $this->assertDatabaseCount('financial_posting_events', 28);

                // A separate January bank account and independently recorded
                // fee: no manual amount and no mutation of prior closed periods.
                app('auth')->forgetGuards();
                $bank = ['code' => 'QA-JAN-BANK', 'name' => 'Synthetic January bank', 'channel' => 'bank',
                    'opening_on' => '2027-01-31', 'opening_amount' => '50.00',
                    'opening_reference' => 'QA-JAN-BANK-OPEN', 'opening_evidence' => 'Synthetic independent bank opening evidence',
                    'operation_uuid' => '67777777-7777-4777-8777-777777777777'];
                $bankId = $this->postJson('/api/treasury/accounts', $bank+['opening_permit'=>$issueOpeningFundingPermit($actor,$bank)], $requestHeaders)
                    ->assertOk()->json('account.id');
                $statementPath = '/api/treasury/accounts/'.$bankId.'/bank-statements';
                $statementPayload = ['reference' => 'QA-JAN-BANK-STMT', 'from_date' => '2027-01-31',
                    'to_date' => '2027-01-31', 'opening_amount' => '50.00', 'closing_amount' => '49.40',
                    'evidence' => 'Synthetic independent statement evidence', 'lines' => [
                        ['bank_reference' => 'QA-JAN-FEE-LINE', 'booked_on' => '2027-01-31', 'amount' => '-0.50'],
                        ['bank_reference' => 'QA-JAN-REFUND-LINE', 'booked_on' => '2027-01-31', 'amount' => '-0.10'],
                    ]];
                $this->postJson($statementPath, array_replace($statementPayload, ['closing_amount' => '49.00']), $requestHeaders)
                    ->assertUnprocessable();
                // Use the actual statement in the January integrated cycle
                // for the authorized-operation pilot. The normal API below
                // must recognize and verify exactly the same persisted data.
                $canonicalRecord = ['treasury_account_id' => (int) $bankId, 'reference' => $statementPayload['reference'],
                    'from_date' => '2027-01-31', 'to_date' => '2027-01-31',
                    'opening_minor' => 5000, 'closing_minor' => 4940,
                    'evidence' => $statementPayload['evidence'], 'imported_by' => (int) $actor->id];
                $canonicalLines = [
                    ['treasury_account_id' => (int) $bankId, 'bank_reference' => 'QA-JAN-FEE-LINE',
                        'booked_on' => '2027-01-31', 'amount_minor' => -50, 'description' => null],
                    ['treasury_account_id' => (int) $bankId, 'bank_reference' => 'QA-JAN-REFUND-LINE',
                        'booked_on' => '2027-01-31', 'amount_minor' => -10, 'description' => null],
                ];
                $payloadBytes = json_encode([$canonicalRecord, $canonicalLines], JSON_THROW_ON_ERROR);
                $badBytes = json_encode([array_replace($canonicalRecord, ['closing_minor' => 4900]), $canonicalLines], JSON_THROW_ON_ERROR);
                $janPeriod = (int) DB::table('financial_periods')->where('month', '2027-01')->sole()->id;
                $pilotSnapshot = static fn (): array => [
                    DB::table('bank_statements')->orderBy('id')->get()->all(),
                    DB::table('bank_statement_lines')->orderBy('id')->get()->all(),
                    DB::table('audit_events')->where('event', 'bank_statement.imported')->orderBy('id')->get()->all(),
                ];
                $beforePilot = $pilotSnapshot();
                config(['database.connections.full_bank_executor' => array_replace(config('database.connections.'.$admin), [
                    'url' => null, 'username' => 'water_full_bank_executor', 'password' => 'disposable_full_bank_executor', 'timezone' => '+00:00',
                ])]);
                try {
                    $db->setDefaultConnection('full_authorizer');
                    $issuer = app(\App\Services\FinancialOperationPermit::class);
                    $ticket = $issuer->issue((int) $actor->id, $janPeriod, 'bank_statement_import', $payloadBytes);
                    $badTicket = $issuer->issue((int) $actor->id, $janPeriod, 'bank_statement_import', $badBytes);
                    $db->setDefaultConnection('full_bank_executor');
                    $deny('INSERT INTO bank_statements (id) VALUES (999999999)');
                    $deny('INSERT INTO bank_statement_lines (id) VALUES (999999999)');
                    $deny('INSERT INTO audit_events (id) VALUES (999999999)');
                    $executor = app(\App\Services\FinancialAuthorizedBankImport::class);
                    foreach ([
                        [str_repeat('f', 64), $payloadBytes, 'Financial permit missing, expired, used or mismatched'],
                        [$ticket, $badBytes, 'Financial permit missing, expired, used or mismatched'],
                        [$badTicket, $badBytes, 'Bank import totals do not reconcile'],
                    ] as [$attemptTicket, $attemptPayload, $expectedError]) {
                        try {
                            $executor->execute($attemptTicket, (int) $actor->id, $janPeriod, $attemptPayload);
                            $this->fail('Unauthorized or unbalanced bank statement imported.');
                        } catch (\PDOException $error) {
                            $this->assertSame(1644, (int) $error->errorInfo[1], $error->getMessage());
                            $this->assertSame($expectedError, $error->errorInfo[2]);
                        }
                        $db->setDefaultConnection($admin);
                        $this->assertEquals($beforePilot, $pilotSnapshot());
                        $this->assertDatabaseHas('financial_operation_permits', ['ticket_hash' => hash('sha256', $badTicket), 'consumed_at' => null]);
                        $db->setDefaultConnection('full_bank_executor');
                    }
                    $pilotStatementId = $executor->execute($ticket, (int) $actor->id, $janPeriod, $payloadBytes);
                    try {
                        $executor->execute($ticket, (int) $actor->id, $janPeriod, $payloadBytes);
                        $this->fail('Successful import permit replayed.');
                    } catch (\PDOException $error) {
                        $this->assertSame(1644, (int) $error->errorInfo[1]);
                        $this->assertSame('Financial permit missing, expired, used or mismatched', $error->errorInfo[2]);
                    }
                    $db->setDefaultConnection($admin);
                    $this->assertDatabaseHas('bank_statements', ['id' => $pilotStatementId, 'content_hash' => hash('sha256', $payloadBytes)]);
                    $this->assertDatabaseHas('audit_events', ['event' => 'bank_statement.imported', 'entity_id' => (string) $pilotStatementId, 'actor_user_id' => $actor->id]);
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash', hash('sha256', $ticket))->sole()->consumed_at);
                } finally {
                    $db->purge('full_bank_executor');
                    $db->purge('full_authorizer');
                    $use('runtime');
                    app('auth')->forgetGuards();
                }
                $statement = $this->postJson($statementPath, $statementPayload, $requestHeaders)
                    ->assertOk()->assertJsonPath('statement_integrity_matches', true)
                    ->assertJsonPath('fully_matched', false)->json();
                $statementId = $statement['statement']['id'];
                $this->assertSame($pilotStatementId, (int) $statementId);
                $lineId = DB::table('bank_statement_lines')->where('bank_statement_id', $statementId)
                    ->where('bank_reference', 'QA-JAN-FEE-LINE')->sole()->id;
                $this->postJson($statementPath, $statementPayload, $requestHeaders)->assertOk()
                    ->assertJsonPath('statement.id', $statementId);
                $deny('INSERT INTO bank_statements (id) SELECT id FROM bank_statements WHERE 1 = 0');
                $deny('INSERT INTO bank_statement_lines (id) SELECT id FROM bank_statement_lines WHERE 1 = 0');
                $this->assertDatabaseCount('bank_statements', 1);
                $this->assertDatabaseCount('bank_statement_lines', 2);
                $feePath = '/api/treasury/bank-statements/'.$statementId.'/fees';
                $fee = ['line_id' => $lineId, 'reference' => 'QA-JAN-BANK-FEE',
                    'reason' => 'Synthetic documented bank service fee', 'evidence' => 'Synthetic independent bank fee evidence',
                    'operation_uuid' => '68888888-8888-4888-8888-888888888888'];
                $this->postJson($feePath, $fee, $requestHeaders)->assertForbidden();
                app('auth')->forgetGuards();
                $this->postJson($feePath, $fee + ['amount' => '1.00'], $reviewHeaders)->assertUnprocessable();
                $this->postJson($feePath, array_diff_key($fee, ['operation_uuid' => true]), $reviewHeaders)->assertUnprocessable();
                $this->postJson($feePath, $fee, $reviewHeaders)->assertStatus(409);
                $deny('INSERT INTO treasury_bank_fees (id) SELECT id FROM treasury_bank_fees WHERE 1 = 0');
                config(['database.financial_http_write_worker' => false,
                    'database.financial_bank_import_worker' => true,
                    'database.financial_bank_authorizer_identity' => 'water_full_authorizer@%',
                    'database.financial_bank_executor_identity' => 'water_full_bank_executor@%',
                    'database.financial_bank_executor_connection' => 'full_bank_executor']);
                try {
                    $db->setDefaultConnection('full_authorizer');
                    app('auth')->forgetGuards();
                    $this->postJson($feePath, $fee, $requestHeaders)->assertForbidden();
                    app('auth')->forgetGuards();
                    $feeResult=$signedBankAction($receiver,'bank_fee_record',(int)$statementId,
                        array_replace($fee,['line_id'=>(int)$fee['line_id']]));
                    $this->assertFalse($feeResult['reconciliation']['fully_matched']);
                    $this->assertSame(50, (int) $feeResult['fee']['amount_minor']);
                    $this->assertSame(-50, (int) $feeResult['posting']['amount_minor']);
                    $this->postJson($feePath, $fee, $reviewHeaders)->assertOk()->assertJsonPath('fee.id', $feeResult['fee']['id']);
                    $this->postJson($feePath, array_replace($fee, ['reason' => 'Changed synthetic fee evidence reason']), $reviewHeaders)->assertStatus(409);
                } finally {
                    config(['database.financial_bank_import_worker' => false,
                        'database.financial_bank_authorizer_identity' => null,
                        'database.financial_bank_executor_identity' => null,
                        'database.financial_bank_executor_connection' => 'financial_bank_executor',
                        'database.financial_http_write_worker' => true]);
                    $db->purge('full_authorizer');
                    $db->purge('full_bank_executor');
                    $use('runtime');
                    app('auth')->forgetGuards();
                }
                // Independently recompute the exact stored source and registry
                // bytes using the existing PHP verifiers, not the SQL generator.
                DB::transaction(function () use ($feeResult, $fee): void {
                    $leg = app(\App\Services\TreasuryAdjustmentEvidence::class)->leg((int) $feeResult['posting']['id']);
                    $event = DB::table('financial_posting_events')->where('operation_uuid', $fee['operation_uuid'])->sole();
                    $this->assertSame($leg['source_hash'], $event->source_hash);
                    $op = DB::table('financial_posting_operations')->where('operation_uuid', $fee['operation_uuid'])->sole();
                    app(\App\Services\FinancialPostingRegistry::class)->verifyPeriod('water', (int) $op->period_id);
                });
                $this->assertDatabaseCount('bank_statements', 1);
                $this->assertDatabaseCount('bank_statement_lines', 2);
                $this->assertDatabaseCount('treasury_bank_fees', 1);
                $this->assertDatabaseCount('bank_statement_matches', 1);
                $this->assertDatabaseCount('financial_posting_operations', 27);
                $this->assertDatabaseCount('financial_posting_events', 30);
                $this->assertSame(4950, $register->inspect($actor, (int) $bankId)['provisional_recorded_balance_minor']);
                $this->assertSame(-20, app(\App\Services\TransactionService::class)->accountBalanceMinor($autoSubscriber));

                // Ordinary completed bank refund and separate receipt reassignment.
                // The former changes cash and subscriber credit; the latter
                // conserves the aggregate credit and creates no treasury leg.
                app('auth')->forgetGuards();
                $creditReceipt = ['subscriber_id' => $autoSubscriber->id, 'amount' => '0.50',
                    'payment_method' => 'cash', 'payment_date' => '2027-01-31',
                    'sync_uuid' => '69999999-9999-4999-8999-999999999999'];
                $creditReceiptAuthority = $issueCashPermit($actor, $creditReceipt);
                $adminReceipt=$creditReceipt;
                unset($adminReceipt['subscriber_id']);
                $adminReceipt+=['cash_session_id'=>null,'invoice_id'=>null,'meter_id'=>null,'reference_number'=>null,'reason'=>null,'notes'=>null];
                $creditReceiptId=$adminAction($actor,'cash_receipt',(int)$autoSubscriber->id,$adminReceipt)['payment']['id'];
                $ledger = app(\App\Services\TransactionService::class);
                $this->assertSame(30, $ledger->accountBalanceMinor($autoSubscriber));

                // Replace a billed meter with real registered invoice/receipt/ledger
                // evidence. A rolled-back probe preserves the later scenario.
                $historyInput=['subscriber_id'=>(int)$autoSubscriber->id,'old_meter_id'=>(int)$autoMeter->id,
                    'unique_code'=>'QA-JAN-HISTORY-REPLACEMENT','path_number'=>null,'initial_reading'=>'1.25',
                    'installed_at'=>'2027-01-31','removed_at'=>'2027-01-31','status'=>'active',
                    'reason'=>'Synthetic billed meter replacement','sync_uuid'=>'7fd991c3-495f-466b-80c9-c4bfa2837ac1'];
                $historyReply=$issueIndependentPermit($actor,function() use($historyInput,$requestHeaders) {
                    app('auth')->forgetGuards();
                    return $this->postJson('/api/financial-authority/reading-invoice',['meter'=>$historyInput],$requestHeaders)
                        ->assertOk()->assertJsonPath('operation','meter_replace')->json();
                });
                $historyTicket=$historyReply['permit'];
                $historySnapshot=function() use($autoSubscriber,$autoMeter,$historyTicket):array {
                    $rows=[];
                    foreach (['invoices','payments','transactions'] as $table) {
                        $rows[$table]=DB::table($table)->where('subscriber_id',$autoSubscriber->id)->orderBy('id')->get()->all();
                    }
                    $rows['readings']=DB::table('readings')->where(fn($q)=>$q->where('meter_id',$autoMeter->id)
                        ->orWhere('retired_meter_id',$autoMeter->id))->orderBy('id')->get()->all();
                    $rows['tariffs']=DB::table('invoice_tariff_lines')->whereIn('invoice_id',
                        array_map(fn($row)=>$row->id,$rows['invoices']))->orderBy('id')->get()->all();
                    $rows['subscriber']=DB::table('subscribers')->where('id',$autoSubscriber->id)->sole();
                    $rows['meters']=DB::table('meters')->where('subscriber_id',$autoSubscriber->id)->orderBy('id')->get()->all();
                    $rows['registry']=DB::table('financial_posting_operations')->orderBy('operation_uuid')->get()->all();
                    $rows['events']=DB::table('financial_posting_events')->orderBy('id')->get()->all();
                    $rows['closures']=DB::table('financial_period_closures')->orderBy('period_id')->get()->all();
                    $rows['audit']=DB::table('audit_events')->orderBy('id')->get()->all();
                    $rows['permit']=DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$historyTicket))->sole();
                    return $rows;
                };
                $historyBefore=$historySnapshot();
                $this->assertNotEmpty(array_filter($historyBefore['invoices'],fn($row)=>(int)$row->meter_id===(int)$autoMeter->id));
                $this->assertNotEmpty(array_filter($historyBefore['readings'],fn($row)=>(int)$row->meter_id===(int)$autoMeter->id && (int)$row->is_invoiced===1));
                $this->assertNotEmpty(array_filter($historyBefore['transactions'],fn($row)=>(int)$row->meter_id===(int)$autoMeter->id));
                $historyCall=function() use($actor,$historyInput,$historyTicket):int {
                    $doc=app(\App\Services\MeterReplacementPermitIssuer::class)->locked($actor,$historyInput);
                    $stmt=DB::connection()->getPdo()->prepare('CALL financial_replace_meter(?,?,?,?,?,?,?,?,?,?,?,?,?)');
                    try {
                        $stmt->execute([(int)$actor->id,$historyInput['subscriber_id'],$historyInput['unique_code'],
                            $historyInput['path_number'],$historyInput['initial_reading'],$historyInput['installed_at'],
                            $historyInput['status'],$historyInput['old_meter_id'],$historyInput['removed_at'],$historyInput['reason'],
                            now()->utc()->format('Y-m-d H:i:s'),$historyTicket,\App\Services\CashRefundPermitIssuer::payload($doc)]);
                        return (int)$stmt->fetchColumn();
                    } finally {
                        $stmt->closeCursor();
                    }
                };
                $db->setDefaultConnection($admin);
                try {
                    DB::unprepared("CREATE TRIGGER qa_fail_meter_replacement_audit BEFORE INSERT ON audit_events FOR EACH ROW BEGIN
                        IF NEW.event='meter.replaced' THEN SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT='QA meter replacement audit failure'; END IF; END");
                } finally { $use('runtime'); }
                try {
                    DB::beginTransaction();
                    try {
                        try {
                            $historyCall();
                            $this->fail('Meter replacement committed without audit.');
                        } catch (\PDOException $error) {
                            $this->assertSame(1644,(int)$error->errorInfo[1]);
                            $this->assertSame('QA meter replacement audit failure',$error->errorInfo[2]);
                        }
                        $this->assertEquals($historyBefore,$historySnapshot());
                    } finally { DB::rollBack(); }
                } finally {
                    $db->setDefaultConnection($admin);
                    try { DB::unprepared('DROP TRIGGER IF EXISTS qa_fail_meter_replacement_audit'); }
                    finally { $use('runtime'); }
                }
                DB::beginTransaction();
                try {
                    $evidence=app(\App\Services\FinancialLedgerEvidence::class);
                    $legsBefore=[];
                    foreach ($historyBefore['transactions'] as $row) $legsBefore[$row->id]=$evidence->leg((int)$row->id);
                    $historyId=$historyCall();
                    $this->assertGreaterThan(0,$historyId);
                    $this->assertNotEquals($autoMeter->id,$historyId);
                    $historyAfter=$historySnapshot();
                    foreach (['invoices','payments','transactions','readings'] as $table) {
                        $expected=array_map(function($row) use($autoMeter) {
                            $row=clone $row;
                            if ((int)$row->meter_id===(int)$autoMeter->id) {
                                $row->retired_meter_id=$row->meter_id;
                                $row->retired_meter_code=$autoMeter->unique_code;
                                $row->meter_id=null;
                            }
                            return $row;
                        },$historyBefore[$table]);
                        $this->assertEquals($expected,$historyAfter[$table],$table.' changed beyond meter provenance');
                    }
                    foreach (['tariffs','registry','events','closures'] as $key)
                        $this->assertEquals($historyBefore[$key],$historyAfter[$key],$key.' changed during replacement');
                    foreach ($legsBefore as $id=>$leg) $this->assertSame($leg,$evidence->leg((int)$id));
                    $this->assertSame(30,$ledger->accountBalanceMinor($autoSubscriber));
                    $this->assertSame('0.30',(string)\App\Models\Subscriber::findOrFail($autoSubscriber->id)->balance);
                    $this->assertCount(1,$historyAfter['meters']);
                    $this->assertSame('0.00',(string)\App\Models\Meter::findOrFail($historyId)->balance);
                    $this->assertDatabaseMissing('meters',['id'=>$autoMeter->id]);
                    $this->assertNotNull($historyAfter['permit']->consumed_at);
                    $this->assertSame($historyId,(int)$historyAfter['permit']->meter_birth_id);
                    $this->assertDatabaseHas('audit_events',['event'=>'meter.replaced','entity_id'=>(string)$historyId]);
                } finally { DB::rollBack(); }
                $this->assertEquals($historyBefore,$historySnapshot());
                $this->assertSame(0,DB::transactionLevel());
                app('auth')->forgetGuards();
                $refundPath = '/api/payments/'.$creditReceiptId.'/refund';
                $refundPayload = ['amount' => '0.10', 'disbursement_reference' => 'QA-JAN-BANK-REFUND',
                    'method' => 'bank_transfer', 'disbursed_on' => '2027-01-31',
                    'reason' => 'Synthetic independently evidenced excess credit refund',
                    'evidence' => 'Synthetic completed bank disbursement evidence',
                    'disbursement_confirmed' => true, 'treasury_account_id' => $bankId,
                    'operation_uuid' => '70000000-0000-4000-8000-000000000001'];
                $this->postJson($refundPath, $refundPayload, $requestHeaders)->assertForbidden();
                $this->assertDatabaseCount('payment_refunds', 0);
                app('auth')->forgetGuards();
                $this->postJson($refundPath, array_replace($refundPayload, ['amount' => '0.31']), $reviewHeaders)
                    ->assertUnprocessable();
                $this->postJson($refundPath, array_replace($refundPayload, ['disbursement_confirmed' => false]), $reviewHeaders)
                    ->assertUnprocessable();
                $this->travelTo(\Carbon\Carbon::parse('2027-01-30T21:30:00Z'));
                $this->postJson($refundPath, array_replace($refundPayload, ['disbursed_on' => '2027-02-01']), $reviewHeaders)
                    ->assertUnprocessable()->assertJsonValidationErrors('disbursed_on');
                $bankRefundPeriod=(int) DB::table('financial_periods')->where('month','2027-01')->sole()->id;
                $bankRefundState=fn()=>array_map(fn($table)=>DB::table($table)->count(),[
                    'payment_refunds','transactions','treasury_postings','payment_allocation_revisions',
                    'financial_posting_operations','financial_posting_events','audit_events']);
                $beforeBankRefund=$bankRefundState();
                try {
                    DB::transaction(fn()=>DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)',[
                        $bankRefundPeriod,'refund',$creditReceiptId,$receiver->id,null,10,
                        $refundPayload['disbursement_reference'],'bank_transfer','2027-01-31',
                        $refundPayload['reason'],$refundPayload['evidence'],now()->utc()->format('Y-m-d H:i:s'),
                    ]));
                    $this->fail('Document-only bank refund accepted.');
                } catch (QueryException $error) {
                    $this->assertSame(1644,(int)$error->errorInfo[1]);
                    $this->assertStringContainsString('Bank refund requires atomic operation',$error->getMessage());
                }
                $this->assertSame($beforeBankRefund,$bankRefundState());
                $this->postJson($refundPath,$refundPayload,$reviewHeaders)->assertStatus(409);
                app('auth')->forgetGuards();
                $settings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $refundApprover=\App\Models\User::findOrFail($receiver->id);
                    $this->actingAs($refundApprover,'sanctum');
                    $refundIssuer=app(\App\Services\BankRefundPermitIssuer::class);
                    $refundArgs=[$refundApprover,(int)$creditReceiptId,(int)$bankId,10,
                        $refundPayload['disbursement_reference'],$refundPayload['disbursed_on'],
                        $refundPayload['operation_uuid'],$refundPayload['reason'],$refundPayload['evidence']];
                    $refundConnection=app(\App\Services\RefundSourcePermitIssuer::class)->enter();
                    $refundDocument=DB::transaction(fn()=>$refundIssuer->locked(...[...$refundArgs,$refundConnection]));
                    $refundTicket=$refundIssuer->prepare(...$refundArgs);
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
                $beforeBankRefund=$bankRefundState();
                foreach ([str_repeat('0',64),$refundTicket] as $ticket) {
                    $badPayload=$refundPayload+['refund_permit'=>$ticket];
                    if ($ticket===$refundTicket) $badPayload['amount']='0.11';
                    $this->postJson($refundPath,$badPayload,$reviewHeaders)->assertStatus(409);
                    app('auth')->forgetGuards();
                    $this->assertSame($beforeBankRefund,$bankRefundState());
                    $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$refundTicket),'consumed_at'=>null]);
                }
                try {
                    DB::transaction(fn()=>DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)',[
                        $bankRefundPeriod,'refund',$creditReceiptId,$receiver->id,$bankId,10,
                        $refundPayload['disbursement_reference'],'bank_transfer',$refundPayload['disbursed_on'],
                        json_encode(['permit'=>str_repeat('0',64),'payload'=>\App\Services\BankRefundPermitIssuer::payload($refundDocument)],JSON_THROW_ON_ERROR),
                        $refundPayload['evidence'],now()->utc()->format('Y-m-d H:i:s'),
                    ]));
                    $this->fail('Forged bank refund authority accepted.');
                } catch (QueryException $error) {
                    $this->assertSame(1644,(int)$error->errorInfo[1]);
                    $this->assertStringContainsString('Financial permit missing, expired, used or mismatched',$error->getMessage());
                }
                $this->assertSame($beforeBankRefund,$bankRefundState());
                $refundResult=$adminAction($receiver,'receipt_refund',(int)$creditReceiptId,
                    array_replace($refundPayload,['treasury_account_id'=>(int)$bankId]));
                $this->assertNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$refundTicket))->sole()->consumed_at);
                $this->assertSame(2,DB::table('financial_posting_events')->where('operation_uuid',$refundPayload['operation_uuid'])->count());
                $this->assertDatabaseHas('audit_events',['event'=>'payment.refunded','entity_id'=>(string)$refundResult['refund']['id']]);
                $this->assertDatabaseHas('audit_events',['event'=>'treasury.posted','entity_id'=>(string)$refundResult['posting']['id']]);
                $this->assertSame(-10, (int) $refundResult['posting']['amount_minor']);
                $this->postJson($refundPath, $refundPayload, $reviewHeaders)->assertOk()
                    ->assertJsonPath('refund.id', $refundResult['refund']['id']);
                // The ordinary cash refund must now include both legs and a fresh
                // independent permit; roll back the disposable probe to preserve
                // the subsequent integrated closing fixture.
                $cashSourceState=$bankRefundState();
                $cashPayload=array_replace($refundPayload,[
                    'amount'=>'0.05','method'=>'treasury_cash','treasury_account_id'=>$fromId,
                    'disbursement_reference'=>'QA-JAN-CASH-ATOMIC-SOURCE',
                    'operation_uuid'=>'70000000-0000-4000-8000-000000000019',
                    'reason'=>'Synthetic cash refund source atomicity test',
                    'evidence'=>'Synthetic cash source rollback evidence',
                ]);
                app('auth')->forgetGuards();
                $this->postJson($refundPath,$cashPayload,$reviewHeaders)->assertStatus(409);
                app('auth')->forgetGuards();
                $cashArgs=[$bankRefundPeriod,'refund',$creditReceiptId,$receiver->id,null,5,
                    $cashPayload['disbursement_reference'],'treasury_cash',$cashPayload['disbursed_on'],
                    $cashPayload['reason'],$cashPayload['evidence'],now()->utc()->format('Y-m-d H:i:s')];
                try {
                    DB::transaction(fn()=>DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)',$cashArgs));
                    $this->fail('Document-only ordinary cash refund accepted.');
                } catch (QueryException $error) {
                    $this->assertSame(1644,(int)$error->errorInfo[1]);
                    $this->assertStringContainsString('Ordinary cash refund requires atomic operation',$error->getMessage());
                }
                $this->assertSame($cashSourceState,$bankRefundState());
                // A claimed incident cannot bypass ordinary cash authority.
                // A syntactically valid member and batch are not a signed permit.
                $incidentUuid=$cashPayload['operation_uuid'];
                $incidentBinding=['reviewer_id'=>(int)$actor->id,'account_id'=>(int)$fromId,
                    'count_id'=>900000004,'sources'=>[['operation_uuid'=>$incidentUuid,
                        'classification'=>'posting_required','claimed_minor'=>5,'proposal_id'=>900000005,'attestation_id'=>900000006]]];
                $incidentPayload=\App\Services\FinancialReceiptCorrectionRoutine::signedBatchPayload(
                    (int)$fromId,900000004,[$incidentUuid=>900000005],$incidentBinding,
                    'Synthetic forged batch member confirmation',$cashPayload['disbursed_on']);
                $incidentArgs=$cashArgs;
                $incidentArgs[9]=json_encode(['permit'=>str_repeat('a',64),'payload'=>$incidentPayload,
                    'uuid'=>$incidentUuid,'reason'=>$cashPayload['reason']],JSON_THROW_ON_ERROR);
                try {
                    DB::transaction(fn()=>DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)',$incidentArgs));
                    $this->fail('Unsigned incident posting accepted.');
                } catch (QueryException $error) {
                    $this->assertSame(1644,(int)$error->errorInfo[1]);
                    $this->assertSame('Incident refund requires atomic batch',$error->errorInfo[2]);
                }
                $this->assertSame($cashSourceState,$bankRefundState());
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $cashApprover=\App\Models\User::findOrFail($receiver->id);
                    $this->actingAs($cashApprover,'sanctum');
                    $cashIssuer=app(\App\Services\CashRefundPermitIssuer::class);
                    $cashPermitArgs=[$cashApprover,(int)$creditReceiptId,(int)$fromId,5,
                        $cashPayload['disbursement_reference'],$cashPayload['disbursed_on'],$cashPayload['operation_uuid'],
                        $cashPayload['reason'],$cashPayload['evidence']];
                    $cashConnection=app(\App\Services\RefundSourcePermitIssuer::class)->enter();
                    $cashDocument=app(FinancialWriteGate::class)->withinOpenPeriod('water',$cashPayload['disbursed_on'],
                        now()->toDateTimeImmutable(),fn()=>$cashIssuer->locked(...[...$cashPermitArgs,$cashConnection]));
                    $cashTicket=$cashIssuer->prepare(...$cashPermitArgs);
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
                $cashArgs[4]=$fromId;
                $stale=$cashDocument;
                $stale['source_watermark'][0][0]++;
                $cashArgs[9]=json_encode(['permit'=>$cashTicket,'payload'=>\App\Services\CashRefundPermitIssuer::payload($stale)],JSON_THROW_ON_ERROR);
                try {
                    DB::transaction(fn()=>DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)',$cashArgs));
                    $this->fail('Changed cash source watermark accepted.');
                } catch (QueryException $error) {
                    $this->assertSame(1644,(int)$error->errorInfo[1]);
                    $this->assertStringContainsString('Cash refund liquidity permit stale or invalid',$error->getMessage());
                }
                $this->assertSame($cashSourceState,$bankRefundState());
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$cashTicket),'consumed_at'=>null]);
                $cashArgs[9]=json_encode(['permit'=>$cashTicket,'payload'=>\App\Services\CashRefundPermitIssuer::payload($cashDocument)],JSON_THROW_ON_ERROR);
                DB::beginTransaction();
                try {
                    $stmt=DB::connection()->getPdo()->prepare('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)');
                    $cashRefundId=null;
                    try {
                        $stmt->execute($cashArgs);
                        do {
                            if ($stmt->columnCount()>0) foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                                if (isset($row['atomic_refund_id'])) $cashRefundId=(int)$row['atomic_refund_id'];
                            }
                        } while ($stmt->nextRowset());
                    } finally {
                        $stmt->closeCursor();
                    }
                    $this->assertNotNull($cashRefundId);
                    $this->assertDatabaseHas('payment_refunds',['id'=>$cashRefundId,'method'=>'treasury_cash']);
                    $this->assertDatabaseHas('transactions',['reference_type'=>\App\Models\PaymentRefund::class,
                        'reference_id'=>$cashRefundId,'type'=>'payment_refund','amount'=>'-0.05']);
                    $this->assertSame(15,$ledger->accountBalanceMinor($autoSubscriber));
                    $this->assertDatabaseHas('audit_events',['event'=>'payment.refunded','entity_id'=>(string)$cashRefundId]);
                    $cashPosting=DB::table('treasury_postings')->where('payment_refund_id',$cashRefundId)->sole();
                    $this->assertSame((int)$fromId,(int)$cashPosting->treasury_account_id);
                    $this->assertSame(-5,(int)$cashPosting->amount_minor);
                    $this->assertSame(2,DB::table('financial_posting_events')->where('operation_uuid',$cashPayload['operation_uuid'])->count());
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$cashTicket))->sole()->consumed_at);
                    try {
                        DB::statement('CALL financial_append_source_ledger(?,?,?,?,?)',[
                            'payment_refund',$cashRefundId,'Duplicate component call',now()->utc()->format('Y-m-d H:i:s'),$bankRefundPeriod]);
                        $this->fail('Standalone cash refund ledger write accepted.');
                    } catch (QueryException $error) {
                        $this->assertSame(1370,(int)$error->errorInfo[1]);
                    }
                } finally {
                    DB::rollBack();
                }
                $this->assertSame($cashSourceState,$bankRefundState());
                $this->assertSame(20,$ledger->accountBalanceMinor($autoSubscriber));
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$cashTicket),'consumed_at'=>null]);
                $this->travelTo(\Carbon\Carbon::instance($reversalNow));
                $this->assertDatabaseCount('payment_refunds', 1);
                $this->assertSame(20, $ledger->accountBalanceMinor($autoSubscriber));
                $refundLineId = DB::table('bank_statement_lines')->where('bank_statement_id', $statementId)
                    ->where('bank_reference', 'QA-JAN-REFUND-LINE')->sole()->id;
                $refundMatch = ['line_id' => $refundLineId, 'posting_id' => $refundResult['posting']['id'],
                    'evidence' => 'Synthetic independent bank refund statement match'];
                $deny('INSERT INTO bank_statement_matches (id) SELECT id FROM bank_statement_matches WHERE 1 = 0');
                $this->assertDatabaseCount('bank_statement_matches', 1);
                $matchPath = '/api/treasury/bank-statements/'.$statementId.'/matches';
                $this->postJson($matchPath, $refundMatch, $reviewHeaders)->assertStatus(409);
                config(['database.financial_http_write_worker' => false,
                    'database.financial_bank_import_worker' => true,
                    'database.financial_bank_authorizer_identity' => 'water_full_authorizer@%',
                    'database.financial_bank_executor_identity' => 'water_full_bank_executor@%',
                    'database.financial_bank_executor_connection' => 'full_bank_executor']);
                try {
                    $db->setDefaultConnection('full_authorizer');
                    app('auth')->forgetGuards();
                    $this->postJson($matchPath, $refundMatch, $requestHeaders)->assertForbidden();
                    app('auth')->forgetGuards();
                    $signedMatch=$signedBankAction($receiver,'bank_statement_match',(int)$statementId,
                        array_replace($refundMatch,['line_id'=>(int)$refundMatch['line_id'],'posting_id'=>(int)$refundMatch['posting_id']]));
                    $this->assertTrue($signedMatch['fully_matched']);
                    $this->assertSame(0,$signedMatch['closing_difference_minor']);
                    $this->postJson($matchPath, $refundMatch, $reviewHeaders)->assertOk()->assertJsonPath('fully_matched', true);
                    $this->assertDatabaseCount('bank_statement_matches', 2);
                } finally {
                    config(['database.financial_bank_import_worker' => false,
                        'database.financial_bank_authorizer_identity' => null,
                        'database.financial_bank_executor_identity' => null,
                        'database.financial_bank_executor_connection' => 'financial_bank_executor',
                        'database.financial_http_write_worker' => true]);
                    $db->purge('full_authorizer');
                    $db->purge('full_bank_executor');
                    $use('runtime');
                    app('auth')->forgetGuards();
                }
                $this->assertSame(4940, $register->inspect($actor, (int) $bankId)['provisional_recorded_balance_minor']);

                app('auth')->forgetGuards();
                $misallocated = array_replace($creditReceipt, ['subscriber_id' => $reversalSubscriber->id,
                    'amount' => '0.05', 'sync_uuid' => '70000000-0000-4000-8000-000000000002']);
                $misallocatedAuthority = $issueCashPermit($actor, $misallocated);
                $misallocatedId = $this->postJson('/api/payments', $misallocated + ['cash_permit' => $misallocatedAuthority['permit']], $requestHeaders)
                    ->assertCreated()->json('payment.id');
                $this->assertSame(5, $ledger->accountBalanceMinor($reversalSubscriber));
                $transferPath = '/api/payments/'.$misallocatedId.'/transfer-account';
                $transferPayload = ['to_subscriber_id' => $autoSubscriber->id,
                    'reason' => 'Synthetic receipt assigned to wrong subscriber',
                    'evidence' => 'Synthetic verified original receipt ownership evidence',
                    'no_new_cash_movement' => true, 'operation_uuid' => '70000000-0000-4000-8000-000000000003'];
                $treasuryRows = DB::table('treasury_postings')->count();
                // The old document-only call must not leave a separately committable document.
                $transferPeriod=(int) DB::table('financial_periods')->where('month','2027-01')->sole()->id;
                try {
                    DB::transaction(fn () => DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)',[
                        $transferPeriod,'transfer',$misallocatedId,$receiver->id,$autoSubscriber->id,null,null,null,
                        $reversalNow->setTimezone(new \DateTimeZone('Asia/Aden'))->format('Y-m-d'),
                        $transferPayload['reason'],$transferPayload['evidence'],$reversalNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                    ]));
                    $this->fail('Document-only receipt transfer accepted.');
                } catch (\Illuminate\Database\QueryException $error) {
                    $this->assertSame(1644,(int) $error->errorInfo[1]);
                }
                $this->assertDatabaseCount('payment_account_transfers',0);
                $this->postJson($transferPath, $transferPayload, $requestHeaders)->assertForbidden();
                app('auth')->forgetGuards();
                $this->postJson($transferPath,$transferPayload,$reviewHeaders)->assertStatus(409);
                app('auth')->forgetGuards();
                $settings=array_replace($verifierSettings,[
                    'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                    'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                    'database.financial_front_read_worker'=>false,
                ]);
                $prior=[];
                foreach ($settings as $key=>$value) $prior[$key]=config($key);
                try {
                    $db->setDefaultConnection('full_refund_verifier');
                    config($settings);
                    app('auth')->forgetGuards();
                    $transferApprover=\App\Models\User::findOrFail($receiver->id);
                    $this->actingAs($transferApprover,'sanctum');
                    $transferIssuer=app(\App\Services\ReceiptTransferPermitIssuer::class);
                    $transferArgs=[$transferApprover,(int) $misallocatedId,(int) $autoSubscriber->id,
                        $transferPayload['operation_uuid'],$transferPayload['reason'],$transferPayload['evidence']];
                    $transferConnection=app(\App\Services\RefundSourcePermitIssuer::class)->enter();
                    $transferDocument=DB::transaction(fn ()=>$transferIssuer->locked(...[...$transferArgs,$transferConnection]));
                    $transferTicket=$transferIssuer->prepare(...$transferArgs);
                } finally {
                    $use('runtime');
                    $db->purge('full_refund_verifier');
                    config($prior);
                    app('auth')->forgetGuards();
                }
                // A forged ticket and a changed signed payload must fail before any effects.
                foreach ([str_repeat('0',64),$transferTicket] as $ticket) {
                    $badPayload=$transferPayload+['transfer_permit'=>$ticket];
                    if ($ticket===$transferTicket) $badPayload['evidence']='Changed synthetic transfer ownership evidence';
                    $this->postJson($transferPath,$badPayload,$reviewHeaders)->assertStatus(409);
                    app('auth')->forgetGuards();
                    $this->assertDatabaseCount('payment_account_transfers',0);
                    $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$transferTicket),'consumed_at'=>null]);
                }
                // Prove the database itself rejects a forged ticket with otherwise valid document bytes.
                try {
                    DB::transaction(fn () => DB::statement('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)',[
                        $transferPeriod,'transfer',$misallocatedId,$receiver->id,$autoSubscriber->id,null,$transferPayload['operation_uuid'],null,
                        $reversalNow->setTimezone(new \DateTimeZone('Asia/Aden'))->format('Y-m-d'),
                        json_encode(['permit'=>str_repeat('0',64),'payload'=>\App\Services\ReceiptTransferPermitIssuer::payload($transferDocument)],JSON_THROW_ON_ERROR),
                        $transferPayload['evidence'],$reversalNow->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                    ]));
                    $this->fail('Forged transfer authority accepted.');
                } catch (QueryException $error) {
                    $this->assertSame(1644,(int) $error->errorInfo[1]);
                    $this->assertStringContainsString('Financial permit missing, expired, used or mismatched',$error->getMessage());
                }
                $this->assertDatabaseCount('payment_account_transfers',0);
                $transferResult=$adminAction($receiver,'receipt_transfer',(int)$misallocatedId,
                    array_replace($transferPayload,['to_subscriber_id'=>(int)$autoSubscriber->id]));
                $this->assertNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$transferTicket))->sole()->consumed_at);
                $this->postJson($transferPath, $transferPayload, $reviewHeaders)->assertOk()
                    ->assertJsonPath('transfer.id', $transferResult['transfer']['id']);
                $this->assertDatabaseCount('payment_account_transfers', 1);
                $this->assertDatabaseHas('financial_posting_operations',['operation_uuid'=>$transferPayload['operation_uuid']]);
                $this->assertSame(2,DB::table('financial_posting_events')->where('operation_uuid',$transferPayload['operation_uuid'])->count());
                $this->assertDatabaseHas('audit_events',['event'=>'payment.account_transferred','entity_id'=>(string) $transferResult['transfer']['id']]);
                $transferAuditBefore=DB::table('audit_events')->orderBy('id')->get()->all();
                $transferOperation=DB::table('financial_posting_operations')->where('operation_uuid',$transferPayload['operation_uuid'])->sole();
                DB::transaction(function () use ($transferOperation,$transferResult): void {
                    try {
                        $stmt=DB::connection()->getPdo()->prepare('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)');
                        try {
                            $stmt->execute([$transferOperation->period_id,'prove_transfer',$transferResult['transfer']['id'],DB::table('payment_account_transfers')->where('id',$transferResult['transfer']['id'])->sole()->approved_by,
                                null,null,$transferOperation->operation_uuid,null,$transferOperation->effective_on,
                                'Account transfer proof','Registered transfer evidence',now()->utc()->format('Y-m-d H:i:s')]);
                        } finally { $stmt->closeCursor(); }
                        $this->fail('Standalone account transfer proof accepted.');
                    } catch (\PDOException $error) {
                        $this->assertSame(1644,(int)$error->errorInfo[1]);
                        $this->assertSame('Receipt correction request invalid',$error->errorInfo[2]);
                    }
                });
                $this->assertEquals($transferAuditBefore,DB::table('audit_events')->orderBy('id')->get()->all());
                $this->assertDatabaseCount('treasury_postings', $treasuryRows);
                $this->assertSame(0, $ledger->accountBalanceMinor($reversalSubscriber));
                $this->assertSame(25, $ledger->accountBalanceMinor($autoSubscriber));
                $this->assertSame(4940, $register->inspect($actor, (int) $bankId)['provisional_recorded_balance_minor']);
                $this->assertDatabaseCount('financial_posting_operations', 31);
                $this->assertDatabaseCount('financial_posting_events', 36);

                // Independent synthetic residual shortage after a partial
                // physical recovery. The loss classification must not debit
                // cash again or create an employee/subscriber receivable.
                app('auth')->forgetGuards();
                $this->travelTo(\Carbon\Carbon::parse('2027-01-30T21:30:00Z'));
                $lossAccount = array_replace($bank, ['code' => 'QA-JAN-LOSS-CASH',
                    'name' => 'Synthetic January loss cash account', 'channel' => 'cash',
                    'opening_amount' => '10.00', 'opening_reference' => 'QA-JAN-LOSS-OPEN',
                    'operation_uuid' => '71000000-0000-4000-8000-000000000001']);
                $this->postJson('/api/treasury/accounts', array_replace($lossAccount, ['opening_on' => '2027-02-01']), $requestHeaders)
                    ->assertUnprocessable()->assertJsonValidationErrors('opening_on');
                $lossAccountId = $this->postJson('/api/treasury/accounts', $lossAccount+['opening_permit'=>$issueOpeningFundingPermit($actor,$lossAccount)], $requestHeaders)
                    ->assertOk()->json('account.id');
                $lossFunding = ['collector_id' => $collector->id, 'amount' => '1.00',
                    'reference' => 'QA-JAN-LOSS-FUND', 'evidence' => 'Synthetic independent cash funding evidence',
                    'operation_uuid' => '71000000-0000-4000-8000-000000000002'];
                $lossSessionId = $this->postJson('/api/treasury/accounts/'.$lossAccountId.'/fund-collector',
                    $lossFunding+['funding_permit'=>$issueOpeningFundingPermit($actor,$lossFunding,(int)$lossAccountId)], $requestHeaders)->assertOk()->json('cash_session.id');
                $this->assertDatabaseHas('cash_session_fundings', ['cash_session_id' => $lossSessionId, 'issued_on' => '2027-01-31']);
                $this->assertDatabaseHas('cash_sessions', ['id' => $lossSessionId, 'session_date' => '2027-01-31']);
                $lossSessionPath = '/api/cash-sessions/'.$lossSessionId;
                app('auth')->forgetGuards();
                $lossCollectorHeaders = ['Authorization' => 'Bearer '.$collectorToken];
                $this->postJson($lossSessionPath.'/close', ['counted_amount' => '0.40','lifecycle_permit'=>$issueSessionClose($collector,(int)$lossSessionId,'0.40')],
                    $lossCollectorHeaders)->assertOk()->assertJsonPath('cash_session.variance_amount', '-0.60');
                app('auth')->forgetGuards();
                $adminAction($receiver,'cash_session_decision',(int)$lossSessionId,['approve'=>true,'notes'=>null],(string)$lossSessionId);
                app('auth')->forgetGuards();
                $lossHandover = ['amount' => '0.40', 'reference' => 'QA-JAN-LOSS-HANDOVER',
                    'received_on' => '2027-01-31', 'evidence' => 'Synthetic physical cash handover evidence',
                    'treasury_account_id' => $lossAccountId, 'operation_uuid' => '71000000-0000-4000-8000-000000000003'];
                $adminAction($actor,'cash_handover',(int)$lossSessionId,$lossHandover);
                $lossPath = $lossSessionPath.'/shortage';
                $partial = ['account_id' => $lossAccountId, 'amount' => '0.20',
                    'reference' => '00012345', 'evidence' => '000000012345',
                    'operation_uuid' => '71000000-0000-4000-8000-000000000004'];
                $recoveryProposal=$adminAction($actor,'shortage_propose_recover',(int)$lossSessionId,$partial);
                $this->assertTrue($recoveryProposal['created']);
                $recoveryProposalId=$recoveryProposal['proposal_id'];
                $this->postJson($lossPath.'/recovery-proposals', $partial, $requestHeaders)
                    ->assertOk()->assertJsonPath('created', false)->assertJsonPath('proposal_id', $recoveryProposalId)
                    ->assertJsonPath('cash_posted', false);
                foreach ([['reference' => '0012345'], ['evidence' => '0000012345']] as $changed) {
                    $this->postJson($lossPath.'/recovery-proposals', array_replace($partial, $changed), $requestHeaders)
                        ->assertStatus(409);
                }
                app('auth')->forgetGuards();
                $adminAction($receiver,'custody_shortage_recovery',(int)$lossSessionId,['operation_uuid'=>$partial['operation_uuid']]);
                $this->assertSame(960, $register->inspect($actor, (int) $lossAccountId)['provisional_recorded_balance_minor']);
                $this->assertDatabaseCount('financial_posting_operations', 35);
                $this->assertDatabaseCount('financial_posting_events', 40);
                $treasuryBeforeLoss = DB::table('treasury_postings')->count();
                $ledgerBeforeLoss = DB::table('transactions')->count();
                app('auth')->forgetGuards();
                $lossPayload = ['reason' => 'Synthetic independently investigated residual loss',
                    'evidence' => '000000012345'];
                $this->postJson($lossPath.'/loss-proposal', $lossPayload + ['amount' => '0.01'], $requestHeaders)
                    ->assertUnprocessable();
                $this->postJson($lossPath.'/loss-proposal',$lossPayload,$requestHeaders)->assertStatus(409);
                $lossProposalPermit=$issueIndependentPermit($actor,fn($principal)=>app(\App\Services\CustodyShortageLossDecision::class)->prepareProposal(
                    $principal,(int)$lossSessionId,$lossPayload['reason'],$lossPayload['evidence'],now()->toDateTimeImmutable()));
                $this->postJson($lossPath.'/loss-proposal',array_replace($lossPayload,[
                    'evidence'=>'00000012345','decision_permit'=>$lossProposalPermit]),$requestHeaders)->assertStatus(409);
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$lossProposalPermit),'consumed_at'=>null]);
                $lossProposal=$adminAction($actor,'shortage_propose_loss',(int)$lossSessionId,$lossPayload,(string)$lossSessionId);
                $this->assertTrue($lossProposal['created']);
                $proposalId=$lossProposal['proposal_id'];
                $this->postJson($lossPath.'/loss-proposal', $lossPayload, $requestHeaders)
                    ->assertOk()->assertJsonPath('created', false)->assertJsonPath('proposal_id', $proposalId);
                $this->postJson($lossPath.'/loss-proposal', array_replace($lossPayload, [
                    'evidence' => '00000012345']), $requestHeaders)->assertStatus(409);
                $this->postJson($lossPath.'/loss-approval', [], $requestHeaders)->assertStatus(409);
                app('auth')->forgetGuards();
                $this->postJson($lossPath.'/loss-approval', ['amount' => '0.01'], $reviewHeaders)->assertUnprocessable();
                app('auth')->forgetGuards();
                $this->postJson($lossPath.'/loss-approval', [])->assertUnauthorized();
                $this->postJson($lossPath.'/loss-approval', [], $lossCollectorHeaders)->assertForbidden();
                $this->assertDatabaseCount('treasury_postings', $treasuryBeforeLoss);
                $this->assertDatabaseCount('transactions', $ledgerBeforeLoss);
                app('auth')->forgetGuards();
                $this->postJson($lossPath.'/loss-approval',[],$reviewHeaders)->assertStatus(409);
                $lossApprovalPermit=$issueIndependentPermit($receiver,fn($principal)=>app(\App\Services\CustodyShortageLossDecision::class)->prepareApproval(
                    $principal,(int)$lossSessionId,now()->toDateTimeImmutable()));
                $this->postJson($lossPath.'/loss-approval',['decision_permit'=>$lossProposalPermit],$reviewHeaders)->assertStatus(409);
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$lossApprovalPermit),'consumed_at'=>null]);
                $lossDecision=$adminAction($receiver,'shortage_approve_loss',(int)$lossSessionId,[],(string)$lossSessionId);
                $this->assertSame(40,$lossDecision['confirmed_loss_minor']);
                $this->assertSame(0,$lossDecision['remaining_minor']);
                $this->assertFalse($lossDecision['receivable_created']);
                $this->assertFalse($lossDecision['closure_authorized']);
                $lossDecisionId=$lossDecision['decision_id'];
                $this->postJson($lossPath.'/loss-approval', [], $reviewHeaders)->assertOk()
                    ->assertJsonPath('created', false)->assertJsonPath('decision_id', $lossDecisionId);
                app('auth')->forgetGuards();
                $this->postJson($lossPath.'/recovery-proposals', array_replace($partial, [
                    'reference' => 'QA-JAN-LOSS-REJECTED-RECOVERY',
                    'operation_uuid' => '71000000-0000-4000-8000-000000000005']), $requestHeaders)->assertStatus(409);
                app('auth')->forgetGuards();
                $sessionsBeforeOpening = DB::table('cash_sessions')->count();
                $this->postJson('/api/cash-sessions', ['opening_amount' => '1.00'], $lossCollectorHeaders)
                    ->assertUnprocessable()->assertJsonValidationErrors('opening_amount');
                $this->assertDatabaseCount('cash_sessions', $sessionsBeforeOpening);
                $this->postJson('/api/cash-sessions',['opening_amount'=>'0.00'],$lossCollectorHeaders)->assertStatus(409);
                $openPermit=$issueSessionOpen($collector);
                $this->postJson('/api/cash-sessions',['opening_amount'=>'0.00','notes'=>'Changed opening','lifecycle_permit'=>$openPermit],
                    $lossCollectorHeaders)->assertStatus(409);
                $this->assertDatabaseCount('cash_sessions',$sessionsBeforeOpening);
                $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$openPermit),'consumed_at'=>null]);
                $newSessionId = $this->postJson('/api/cash-sessions', ['opening_amount' => '0.00','lifecycle_permit'=>$openPermit], $lossCollectorHeaders)
                    ->assertCreated()->json('cash_session.id');
                $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$openPermit))->sole()->consumed_at);
                $this->assertDatabaseHas('cash_sessions', ['id' => $newSessionId, 'user_id' => $collector->id, 'state' => 'open', 'session_date' => '2027-01-31']);
                $this->assertDatabaseHas('audit_events', ['event' => 'cash_session.opened', 'entity_id' => (string) $newSessionId,
                    'actor_user_id' => $collector->id]);
                $openedAudit = \App\Models\AuditEvent::query()->where('event','cash_session.opened')
                    ->where('entity_id',(string) $newSessionId)->sole();
                $this->assertSame('internal',$openedAudit->source);
                $this->assertEquals(json_decode(json_encode(app(\App\Services\CashSessionService::class)->summary(
                    \App\Models\CashSession::findOrFail($newSessionId)), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR), $openedAudit->after);
                $this->postJson('/api/cash-sessions', [], $lossCollectorHeaders)
                    ->assertUnprocessable()->assertJsonValidationErrors('cash_session');
                $this->assertDatabaseCount('cash_sessions', $sessionsBeforeOpening + 1);
                $this->assertDatabaseCount('treasury_postings', $treasuryBeforeLoss);
                $this->assertDatabaseCount('transactions', $ledgerBeforeLoss);
                $this->assertSame(960, $register->inspect($actor, (int) $lossAccountId)['provisional_recorded_balance_minor']);
                $this->assertDatabaseCount('financial_posting_operations', 35);
                $this->assertDatabaseCount('financial_posting_events', 40);
                $tillReceipt = array_replace($creditReceipt, ['cash_session_id' => $newSessionId,
                    'sync_uuid' => '71000000-0000-4000-8000-000000000006', 'amount' => '0.07']);
                unset($tillReceipt['payment_date']);
                $beforeCollection = $ledger->accountBalanceMinor($autoSubscriber);
                $tillReceiptAuthority = $issueCashPermit($collector, $tillReceipt);
                $receiptId = $this->postJson('/api/payments', $tillReceipt + ['cash_permit' => $tillReceiptAuthority['permit']], $lossCollectorHeaders)
                    ->assertCreated()->json('payment.id');
                $this->postJson('/api/payments', $tillReceipt, $lossCollectorHeaders)
                    ->assertSuccessful()->assertJsonPath('payment.id', $receiptId);
                $this->assertDatabaseHas('payments', ['id' => $receiptId, 'cash_session_id' => $newSessionId,
                    'user_id' => $collector->id, 'payment_date' => '2027-01-31']);
                app('auth')->forgetGuards();
                $this->postJson('/api/payments', $tillReceipt, $requestHeaders)->assertStatus(409);
                $foreignTillReceipt = array_replace($tillReceipt, [
                    'sync_uuid' => '71000000-0000-4000-8000-000000000007',
                ]);
                $this->postJson('/api/payments', $foreignTillReceipt, $requestHeaders)->assertStatus(409);
                $this->assertDatabaseMissing('payments', ['sync_uuid' => $foreignTillReceipt['sync_uuid']]);
                $this->assertDatabaseMissing('financial_posting_operations', [
                    'operation_uuid' => $foreignTillReceipt['sync_uuid'],
                ]);
                app('auth')->forgetGuards();
                $cancelledReceipt = array_replace($tillReceipt, ['amount' => '0.04',
                    'sync_uuid' => '76000000-0000-4000-8000-000000000001']);
                $cancelledReceiptAuthority = $issueCashPermit($collector, $cancelledReceipt);
                $cancelledId = $this->postJson('/api/payments', $cancelledReceipt + ['cash_permit' => $cancelledReceiptAuthority['permit']], $lossCollectorHeaders)
                    ->assertCreated()->json('payment.id');
                $preCountRequestPermit=$issueIndependentPermit($collector,fn($principal)=>app(\App\Services\GatedReceiptVoidWriter::class)
                    ->prepareRequest($principal,(int)$cancelledId,'Synthetic pre-count receipt reversal',now()->toDateTimeImmutable(),'76000000-0000-4000-8000-000000000002'));
                $voidId = $this->postJson('/api/payments/'.$cancelledId.'/void', [
                    'reason' => 'Synthetic pre-count receipt reversal',
                    'intent_uuid' => '76000000-0000-4000-8000-000000000002','void_permit'=>$preCountRequestPermit,
                ], $lossCollectorHeaders)->assertStatus(202)->json('request_id');
                app('auth')->forgetGuards();
                $preCountAuthority = $issueVoidPermit($receiver, (int) $cancelledId, '76000000-0000-4000-8000-000000000003',
                    'Synthetic pre-count receipt reversal', 'Independent pre-count decision', (int) $voidId);
                $this->postJson('/api/payments/'.$cancelledId.'/void-decision', ['approve' => true,
                    'request_id' => $voidId, 'operation_uuid' => '76000000-0000-4000-8000-000000000003',
                    'notes' => 'Independent pre-count decision', 'void_permit' => $preCountAuthority['permit']], $reviewHeaders)->assertOk();
                app('auth')->forgetGuards();
                $this->postJson('/api/cash-sessions/'.$newSessionId.'/close', ['counted_amount' => '0.07','lifecycle_permit'=>$issueSessionClose($collector,(int)$newSessionId,'0.07')],
                    $lossCollectorHeaders)->assertOk()->assertJsonPath('cash_session.variance_amount', '0.00');
                $this->postJson('/api/payments', $foreignTillReceipt, $lossCollectorHeaders)->assertStatus(409);
                $this->assertDatabaseMissing('payments', ['sync_uuid' => $foreignTillReceipt['sync_uuid']]);
                $this->assertDatabaseMissing('financial_posting_operations', [
                    'operation_uuid' => $foreignTillReceipt['sync_uuid'],
                ]);
                $this->assertDatabaseCount('treasury_postings', $treasuryBeforeLoss);
                $this->assertSame($beforeCollection + 7, $ledger->accountBalanceMinor($autoSubscriber));
                $this->assertDatabaseCount('transactions', $ledgerBeforeLoss + 3);
                $this->assertDatabaseCount('financial_posting_operations', 38);
                $this->assertDatabaseCount('financial_posting_events', 43);

                // A new bank collection under the real restricted runtime:
                // the pending claim does not move funds; clearance posts both
                // the subscriber and bank effects exactly once.
                $this->travelTo(\Carbon\Carbon::parse('2027-01-31T10:00:00Z'));
                app('auth')->forgetGuards();
                $collectionBank = array_replace($bank, ['code' => 'QA-JAN-COLLECTION-BANK',
                    'name' => 'Synthetic January collection bank',
                    'opening_reference' => 'QA-JAN-COLLECTION-OPEN',
                    'operation_uuid' => '72000000-0000-4000-8000-000000000001']);
                $collectionBankId = $this->postJson('/api/treasury/accounts', $collectionBank+['opening_permit'=>$issueOpeningFundingPermit($actor,$collectionBank)], $requestHeaders)
                    ->assertOk()->json('account.id');
                $collectionStatement = array_replace($statementPayload, [
                    'reference' => 'QA-JAN-COLLECTION-STMT', 'closing_amount' => '50.40',
                    'lines' => [
                        ['bank_reference' => 'QA-JAN-COLLECTION-WRONG', 'booked_on' => '2027-01-31', 'amount' => '0.10'],
                        ['bank_reference' => 'QA-JAN-COLLECTION-LINE', 'booked_on' => '2027-01-31', 'amount' => '0.30'],
                    ],
                ]);
                // The old runtime route cannot create this statement. The
                // independent process authenticates and executes the same
                // public API request without direct financial DML rights.
                $collectionPath = '/api/treasury/accounts/'.$collectionBankId.'/bank-statements';
                $this->postJson($collectionPath, $collectionStatement, $requestHeaders)->assertStatus(409);
                $this->assertDatabaseMissing('bank_statements', ['reference' => $collectionStatement['reference']]);
                config(['database.financial_http_write_worker' => false,
                    'database.financial_bank_import_worker' => true,
                    'database.financial_bank_authorizer_identity' => 'water_full_authorizer@%',
                    'database.financial_bank_executor_identity' => 'water_full_bank_executor@%',
                    'database.financial_bank_executor_connection' => 'full_bank_executor']);
                try {
                    $db->setDefaultConnection('full_authorizer');
                    app('auth')->forgetGuards();
                    $deny('INSERT INTO bank_statements (id) VALUES (999999999)');
                    $deny('INSERT INTO bank_statement_lines (id) VALUES (999999999)');
                    $this->postJson('/api/payments', [], $requestHeaders)->assertForbidden();
                    $this->postJson($collectionPath, $collectionStatement, [])->assertUnauthorized();
                    app('auth')->forgetGuards();
                    $signedStatement=$signedBankAction($actor,'bank_statement_import',(int)$collectionBankId,$collectionStatement);
                    $this->assertTrue($signedStatement['statement_integrity_matches']);
                    $collectionStatementId=$signedStatement['statement']['id'];
                    $this->postJson($collectionPath, $collectionStatement, $requestHeaders)
                        ->assertOk()->assertJsonPath('statement.id', $collectionStatementId);
                    $this->postJson($collectionPath, array_replace($collectionStatement, [
                        'evidence' => 'Changed independent statement evidence',
                    ]), $requestHeaders)->assertStatus(409);
                } finally {
                    config(['database.financial_bank_import_worker' => false,
                        'database.financial_bank_authorizer_identity' => null,
                        'database.financial_bank_executor_identity' => null,
                        'database.financial_bank_executor_connection' => 'financial_bank_executor',
                        'database.financial_http_write_worker' => true]);
                    $db->purge('full_authorizer');
                    $db->purge('full_bank_executor');
                    $use('runtime');
                    app('auth')->forgetGuards();
                }
                $claim = ['sync_uuid' => '72000000-0000-4000-8000-000000000002',
                    'subscriber_id' => $autoSubscriber->id, 'amount' => '0.30', 'payment_method' => 'bank_transfer',
                    'instrument_reference' => 'QA-JAN-CLAIM-INSTRUMENT', 'instrument_on' => '2027-01-31'];
                $beforeBankCredit = $ledger->accountBalanceMinor($autoSubscriber);
                $beforeBankPostings = DB::table('treasury_postings')->count();
                $beforeBankLedger = DB::table('transactions')->count();
                $this->travelTo(\Carbon\Carbon::parse('2027-01-30T21:30:00Z'));
                $this->postJson('/api/noncash-claims', array_replace($claim, ['instrument_on' => '2027-02-01']),
                    $requestHeaders)->assertUnprocessable()->assertJsonValidationErrors('claim');
                $this->assertDatabaseMissing('noncash_collection_claims', ['sync_uuid' => $claim['sync_uuid']]);
                $claimId = $this->postJson('/api/noncash-claims', $claim+['evidence_permit'=>$issueIndependentPermit($actor,function() use ($claim,$requestHeaders) {
                    return $this->postJson('/api/financial-authority/reading-invoice',[
                        'financial_request'=>['operation'=>'collection_claim_submit','arguments'=>$claim]],$requestHeaders)
                        ->assertOk()->assertJsonPath('operation','collection_claim_submit')->assertJsonPath('subject',$claim['sync_uuid'])->json('permit');
                })], $requestHeaders)
                    ->assertCreated()->assertJsonPath('claim.status', 'pending')->json('claim.id');
                $this->postJson('/api/noncash-claims', $claim, $requestHeaders)->assertCreated()->assertJsonPath('claim.id', $claimId);
                $this->assertDatabaseMissing('payments', ['sync_uuid' => $claim['sync_uuid']]);
                $this->travelTo(\Carbon\Carbon::parse('2027-01-31T10:00:00Z'));
                $lineFor = static fn (string $ref) => DB::table('bank_statement_lines')
                    ->where('bank_statement_id', $collectionStatementId)->where('bank_reference', $ref)->sole()->id;
                $clear = ['statement_id' => $collectionStatementId, 'line_id' => $lineFor('QA-JAN-COLLECTION-LINE'),
                    'reference' => 'QA-JAN-CLAIM-CLEAR', 'evidence' => 'Synthetic independent bank credit evidence'];
                $clearPath = '/api/noncash-claims/'.$claimId.'/clear';
                $this->postJson($clearPath, $clear, $requestHeaders)->assertForbidden();
                app('auth')->forgetGuards();
                $this->postJson($clearPath, array_replace($clear, ['line_id' => $lineFor('QA-JAN-COLLECTION-WRONG')]),
                    $reviewHeaders)->assertUnprocessable();
                $this->assertDatabaseHas('noncash_collection_claims', ['id' => $claimId, 'status' => 'pending', 'payment_id' => null]);
                $this->assertDatabaseCount('transactions', $beforeBankLedger);
                $this->assertDatabaseCount('treasury_postings', $beforeBankPostings);
                $this->assertSame($beforeBankCredit, $ledger->accountBalanceMinor($autoSubscriber));
                $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $claim['sync_uuid']]);
                // Exercise the new permit transport internally with two real PDO identities.
                $signedSettlement = function (string $kind, int $id, int $destination, ?int $lineId, string $day,
                    string $reference, ?string $bankReference, string $evidence, string $uuid)
                    use ($db, $use, $verifierSettings, $receiver,$adminAction): array {
                    $pair = sodium_crypto_sign_keypair();
                    $issuer = 'qa-collection-settlement';
                    $settings = array_replace($verifierSettings, [
                        'database.financial_http_write_worker' => false,
                        'database.financial_close_worker' => false,
                        'database.financial_review_worker' => false,
                        'database.financial_bank_import_worker' => false,
                        'database.financial_front_read_worker' => false,
                        'financial_candidate.signed_collection_settlements' => true,
                        'financial_candidate.settlement_source_public_keys' => [
                            $issuer => base64_encode(sodium_crypto_sign_publickey($pair)),
                        ],
                    ]);
                    $prior = [];
                    foreach ($settings as $key => $value) $prior[$key] = config($key);
                    config($settings);
                    try {
                        $db->setDefaultConnection('full_refund_verifier');
                        app('auth')->forgetGuards();
                        $reviewer = \App\Models\User::findOrFail($receiver->id);
                        $this->actingAs($reviewer, 'sanctum');
                        $connection = app(\App\Services\RefundSourcePermitIssuer::class)->enter();
                        $document = DB::transaction(fn () => app(\App\Services\CollectionSettlementDocument::class)
                            ->locked($reviewer, $kind, $id, $destination, $lineId, $day, $reference, $bankReference, $evidence, $connection));
                        $statement=\App\Services\CollectionSettlementSignature::statement($document,$issuer);
                        if (in_array($kind,['claim','late_bank','late_cash'],true)) {
                            $delegation=sodium_crypto_sign_keypair();
                            $adminSettings=['database.financial_admin_bridge_worker'=>true,
                                'database.financial_refund_verifier_worker'=>false,
                                'financial_candidate.admin_action_secret_key'=>base64_encode(sodium_crypto_sign_secretkey($delegation)),
                                'financial_candidate.admin_action_public_key'=>base64_encode(sodium_crypto_sign_publickey($delegation)),
                                'financial_candidate.admin_action_audience'=>'qa-settlement-preview'];
                            $adminPrior=[];
                            foreach ($adminSettings as $key=>$value) $adminPrior[$key]=config($key);
                            $payload=['evidence'=>$evidence,'authorization'=>['issuer'=>$issuer]];
                            $payload+=$kind==='late_cash'?['treasury_account_id'=>$destination,'received_on'=>$day,'evidence_reference'=>$reference]
                                :(['statement_id'=>$destination,'line_id'=>$lineId]+($kind==='claim'?['reference'=>$reference]:['evidence_reference'=>$reference,'bank_clearance_reference'=>$bankReference]));
                            $previewTables=['financial_operation_permits','payments','transactions','treasury_postings',
                                'financial_posting_operations','financial_posting_events','noncash_collection_claims','late_receipt_reviews','audit_events'];
                            $previewSnapshot=fn()=>array_map(fn($table)=>DB::table($table)->get()->all(),$previewTables);
                            $beforePreview=$previewSnapshot();
                            try {
                                config($adminSettings);
                                $use('reader');
                                $intent=\App\Services\FinancialAdminActionProof::intent(match($kind){'claim'=>'collection_claim_preview','late_cash'=>'collection_late_cash_preview',default=>'collection_late_bank_preview'},$id,$payload);
                                $proof=\App\Services\FinancialAdminActionProof::sign($reviewer,$intent);
                                config(['database.financial_admin_bridge_worker'=>false,'database.financial_refund_verifier_worker'=>true,
                                    'financial_candidate.admin_action_secret_key'=>null]);
                                $db->setDefaultConnection('full_refund_verifier');
                                app('auth')->forgetGuards();
                                $header=[\App\Services\FinancialAdminActionProof::HEADER=>$proof];
                                $altered=$intent['body'];
                                $altered['financial_request']['arguments']['evidence']='Changed unsigned settlement evidence';
                                $this->postJson('/'.$intent['path'],$altered,$header)->assertForbidden();
                                $preview=$this->postJson('/'.$intent['path'],$intent['body'],$header)->assertOk()
                                    ->assertJsonPath('operation','collection_settlement_preview')
                                    ->assertJsonPath('operation_uuid',$uuid)->assertJsonMissingPath('permit')->json();
                                $this->assertSame($statement,$preview['statement']);
                                $args = $intent['body']['financial_request']['arguments'];
                                \App\Services\FinancialAdminBridge::verifySettlementPreview($preview, $args, (int) $reviewer->id);
                                $otherDocument = $document;
                                $otherDocument['destination_id']++;
                                $otherStatement = \App\Services\CollectionSettlementSignature::statement($otherDocument, $issuer);
                                try {
                                    \App\Services\FinancialAdminBridge::verifySettlementPreview(array_replace($preview, [
                                        'statement' => $otherStatement, 'statement_sha256' => hash('sha256', $otherStatement),
                                    ]), $args, (int) $reviewer->id);
                                    $this->fail('A statement for a different destination was accepted for export.');
                                } catch (\DomainException $error) {
                                    $this->assertSame('admin_collection_preview_rejected', $error->getMessage());
                                }
                                $this->assertSame(hash('sha256',$statement),$preview['statement_sha256']);
                                $this->assertSame(hash('sha256',sodium_crypto_sign_publickey($pair)),$preview['issuer_key_fingerprint']);
                                $this->assertEquals($beforePreview,$previewSnapshot());
                                $statement=$preview['statement'];
                            } finally {
                                config($adminPrior);
                                $db->setDefaultConnection('full_refund_verifier');
                                app('auth')->forgetGuards();
                                $this->actingAs($reviewer,'sanctum');
                            }
                        }
                        $signature = base64_encode(sodium_crypto_sign_detached($statement, sodium_crypto_sign_secretkey($pair)));
                        $permit = app(\App\Services\CollectionSettlementPermitIssuer::class)->prepare($reviewer, $kind, $id,
                            $destination, $lineId, $day, $reference, $bankReference, $evidence, $issuer, $signature);
                        $use('runtime');
                        // The executor must never inherit the verifier process role.
                        config(['database.financial_refund_verifier_worker' => false]);
                        $db->purge('full_refund_verifier');
                        $reviewer = \App\Models\User::findOrFail($receiver->id);
                        $writer = app(\App\Services\GatedCollectionWriter::class);
                        $now = now()->toDateTimeImmutable();
                        $execute = fn (?array $authorization) => match ($kind) {
                            'claim' => $writer->clearClaim($reviewer, $id, $destination, $lineId, $day, $reference, $evidence, $uuid, $now, $authorization),
                            'late_bank' => $writer->clearLateBank($reviewer, $id, $destination, $lineId, $day, $reference, $bankReference, $evidence, $uuid, $now, $authorization),
                            'late_cash' => $writer->receiveLateCash($reviewer, $id, $destination, $day, $reference, $evidence, $uuid, $now, $authorization),
                        };
                        $authorization = ['permit' => $permit, 'issuer' => $issuer, 'signature' => $signature];
                        $tables = ['payments', 'transactions', 'treasury_postings', 'financial_posting_operations', 'financial_posting_events'];
                        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->count(), $tables);
                        $before = $snapshot();
                        // A pending claim/review must not acquire a registry
                        // envelope before its independently authorized effects.
                        $rawEnvelope = json_encode(['legs' => [['source_type' => 'ledger_transaction',
                            'source_id' => '1', 'leg' => 'subscriber', 'amount_minor' => (string) $document['amount_minor'],
                            'currency' => 'YER', 'source_hash' => str_repeat('a', 64)]]], JSON_THROW_ON_ERROR);
                        try {
                            DB::transaction(function () use ($document, $uuid, $day, $rawEnvelope): void {
                                $stmt = DB::connection()->getPdo()->prepare('CALL financial_record_operation(?,?,?,?,?,?,?,?,?)');
                                try {
                                    $stmt->execute([$uuid, 'water', $document['period_id'], $day,
                                        $document['fence_epoch'], $document['period_version'], now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
                                        hash('sha256', $rawEnvelope), $rawEnvelope]);
                                } finally {
                                    $stmt->closeCursor();
                                }
                            });
                            $this->fail('Incomplete settlement registered.');
                        } catch (\PDOException $error) {
                            $this->assertSame(1370, (int) $error->errorInfo[1]);
                        }
                        $this->assertSame($before, $snapshot());
                        // The treasury component is internal-only; runtime has no EXECUTE grant.
                        config(['financial_candidate.signed_collection_settlements' => false]);
                        $raw = [$kind === 'late_cash' ? 'cash' : 'bank', $document['period_id'], $id,
                            $lineId ?? $destination, $reviewer->id, $bankReference ?? $reference, $evidence,
                            $day, now()->format('Y-m-d H:i:s'), null, null];
                        try {
                            DB::transaction(function () use ($raw): void {
                                $stmt = DB::connection()->getPdo()->prepare('CALL financial_append_collection_treasury(?,?,?,?,?,?,?,?,?,?,?)');
                                try { $stmt->execute($raw); } finally { $stmt->closeCursor(); }
                            });
                            $this->fail('Raw unsigned treasury settlement succeeded.');
                        } catch (\PDOException $error) {
                            $this->assertSame(1370, (int) $error->errorInfo[1]);
                        }
                        $this->assertSame($before, $snapshot());
                        foreach ([null, array_replace($authorization, ['permit' => str_repeat('0', 64)])] as $invalid) {
                            try {
                                $execute($invalid);
                                $this->fail('Unsigned or forged settlement succeeded.');
                            } catch (\DomainException|\Illuminate\Database\QueryException|\PDOException $error) {
                                $this->assertTrue(str_contains($error->getMessage(), 'settlement_independent_permit_required')
                                    || str_contains($error->getMessage(), 'Financial permit missing, expired, used or mismatched')
                                    || str_contains($error->getMessage(), 'Receipt settlement permit mismatch')
                                    || str_contains($error->getMessage(), 'Receipt settlement independent permit required'), $error->getMessage());
                            }
                            $this->assertSame($before, $snapshot());
                            $this->assertDatabaseHas('financial_operation_permits', ['ticket_hash' => hash('sha256', $permit), 'consumed_at' => null]);
                        }
                        if (in_array($kind, ['claim', 'late_bank', 'late_cash'], true)) {
                            $proof = app(\App\Services\CollectionSettlementSignature::class)->verifyCurrent($document, $issuer, $signature);
                            $payload = \App\Services\CollectionSettlementPermitIssuer::payload($proof);
                            $rawTables = [...$tables, 'payment_allocations', 'payment_allocation_revisions',
                                'late_receipt_reviews', 'noncash_collection_claims', 'treasury_late_cash_receipts',
                                'treasury_bank_collections', 'bank_statement_matches', 'financial_operation_permits',
                                'subscribers', 'meters', 'invoices', 'document_sequences', 'audit_events'];
                            $rawSnapshot = fn () => array_map(fn ($table) => DB::table($table)->get()->all(), $rawTables);
                            $rawBefore = $rawSnapshot();
                            DB::beginTransaction();
                            try {
                                $source = DB::table($kind === 'claim' ? 'noncash_collection_claims' : 'late_receipt_reviews')->where('id', $id)->sole();
                                $meter = $source->invoice_id === null ? null : DB::table('invoices')->where('id', $source->invoice_id)->value('meter_id');
                                $month = now('Asia/Aden')->format('Ym');
                                $last = DB::table('document_sequences')->where('kind', 'REC')->where('period', $month)->value('last_number') ?? 0;
                                $number = 'REC-'.$month.'-'.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
                                $stmt = DB::connection()->getPdo()->prepare('CALL financial_issue_receipt_document('.implode(',', array_fill(0,20,'?')).')');
                                try {
                                    $stmt->execute([$document['period_id'], $kind === 'claim' ? 'claim' : 'late', $kind === 'claim' ? null : $id,
                                        $source->subscriber_id, $meter, $source->invoice_id,
                                        $kind === 'claim' ? $source->submitted_by : $source->collector_id, null, $number,
                                        $document['amount_minor'], $day, $source->payment_method,
                                        $kind === 'claim' ? $source->instrument_reference : $source->reference_number, $source->notes,
                                        $source->reason ?? null, $uuid, now()->utc()->format('Y-m-d H:i:s'), $permit, $payload, $evidence]);
                                    do {
                                        if ($stmt->columnCount() > 0) $stmt->fetchAll();
                                    } while ($stmt->nextRowset());
                                } finally {
                                    $stmt->closeCursor();
                                }
                                if ($kind === 'late_cash') {
                                    $this->assertDatabaseHas('late_receipt_reviews', ['id' => $id, 'status' => 'approved',
                                        'settlement_method' => 'separate_handover', 'evidence' => $evidence]);
                                    $cashReceipt = DB::table('treasury_late_cash_receipts')->where('late_receipt_review_id', $id)->sole();
                                    $this->assertSame($destination, (int) $cashReceipt->treasury_account_id);
                                    $this->assertDatabaseHas('treasury_postings', ['treasury_late_cash_receipt_id' => $cashReceipt->id,
                                        'amount_minor' => $document['amount_minor']]);
                                } else {
                                    $this->assertDatabaseHas($kind === 'claim' ? 'noncash_collection_claims' : 'late_receipt_reviews',
                                        ['id' => $id, 'status' => $kind === 'claim' ? 'cleared' : 'approved']);
                                    $receipt = DB::table('payments')->where('sync_uuid', $uuid)->sole();
                                    $bankReceipt = DB::table('treasury_bank_collections')->where('payment_id', $receipt->id)->sole();
                                    $this->assertSame($lineId, (int) $bankReceipt->bank_statement_line_id);
                                    $bankPosting = DB::table('treasury_postings')->where('treasury_bank_collection_id', $bankReceipt->id)->sole();
                                    $this->assertSame($document['amount_minor'], (int) $bankPosting->amount_minor);
                                    $this->assertDatabaseHas('bank_statement_matches', ['bank_statement_line_id' => $lineId,
                                        'treasury_posting_id' => $bankPosting->id, 'matched_by' => $reviewer->id]);
                                }
                                $this->assertSame(2, DB::table('financial_posting_events')->where('operation_uuid', $uuid)->count());
                                $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash', hash('sha256', $permit))->sole()->consumed_at);
                            } finally {
                                DB::rollBack();
                            }
                            $this->assertEquals($rawBefore, $rawSnapshot());
                        }
                        if (in_array($kind,['claim','late_bank','late_cash'],true)) {
                            // Execute the actual positive settlement via the signed
                            // administration boundary and independent HTTPS permit.
                            $payload=['evidence'=>$evidence,'authorization'=>['issuer'=>$issuer,'signature'=>$signature]];
                            $payload+=$kind==='late_cash'?['treasury_account_id'=>$destination,'received_on'=>$day,'evidence_reference'=>$reference]
                                :(['statement_id'=>$destination,'line_id'=>$lineId]+($kind==='claim'?['reference'=>$reference]
                                :['evidence_reference'=>$reference,'bank_clearance_reference'=>$bankReference]));
                            $result=$adminAction($receiver,match($kind){'claim'=>'collection_claim_clear','late_cash'=>'collection_late_cash_clear',default=>'collection_late_bank_clear'},$id,$payload);
                            $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$permit),'consumed_at'=>null]);
                            $receipt=$result['payment_id']??$result['review']['payment_id'];
                            $consumed=DB::table('financial_operation_permits')->where('settlement_receipt_id',$receipt)->sole();
                            $this->assertNotNull($consumed->consumed_at);
                            $ticketHash=$consumed->ticket_hash;
                            $this->assertSame(2,DB::table('financial_posting_events')->where('operation_uuid',$uuid)->count());
                        } else {
                            $result=$execute($authorization);
                            $ticketHash=hash('sha256',$permit);
                            $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',$ticketHash)->sole()->consumed_at);
                            $this->assertTrue($result['registry_created']);
                            $after=$snapshot();
                            $this->assertFalse($execute($authorization)['registry_created']);
                            $this->assertSame($after,$snapshot());
                        }
                        $this->assertDatabaseHas('financial_operation_permits',[
                            'ticket_hash'=>$ticketHash,
                            'settlement_receipt_id'=>$result['payment_id']??$result['review']['payment_id'],
                            'settlement_kind'=>$kind,'settlement_reference'=>$reference,
                            'settlement_bank_reference'=>$bankReference,'settlement_evidence_hash'=>hash('sha256',$evidence),
                        ]);
                        return $result;
                    } finally {
                        $use('runtime');
                        $db->purge('full_refund_verifier');
                        config($prior);
                        app('auth')->forgetGuards();
                    }
                };
                $cleared = $signedSettlement('claim', (int) $claimId, (int) $clear['statement_id'], (int) $clear['line_id'],
                    '2027-01-31', $clear['reference'], null, $clear['evidence'], $claim['sync_uuid']);
                $this->postJson($clearPath, $clear, $reviewHeaders)->assertOk()
                    ->assertJsonPath('payment_id', $cleared['payment_id']);
                $this->assertDatabaseHas('payments', ['id' => $cleared['payment_id'], 'sync_uuid' => $claim['sync_uuid'],
                    'amount' => '0.30', 'cash_session_id' => null, 'payment_date' => '2027-01-31']);
                $this->assertSame($beforeBankCredit + 30, $ledger->accountBalanceMinor($autoSubscriber));
                $this->assertSame(5030, $register->inspect($actor, (int) $collectionBankId)['provisional_recorded_balance_minor']);
                $this->assertDatabaseCount('transactions', $beforeBankLedger + 1);
                $this->assertDatabaseCount('treasury_postings', $beforeBankPostings + 1);
                $deny('INSERT INTO treasury_bank_collections (id) SELECT id FROM treasury_bank_collections WHERE 1 = 0');
                $deny('INSERT INTO treasury_late_cash_receipts (id) SELECT id FROM treasury_late_cash_receipts WHERE 1 = 0');
                $this->assertDatabaseCount('treasury_bank_collections', 1);
                $atomicCollection = \App\Models\AuditEvent::query()->where('event', 'treasury.bank_collection_confirmed')
                    ->where('entity_id', (string) $cleared['bank']['collection']['id'])->sole();
                $atomicClaim = \App\Models\AuditEvent::query()->where('event', 'noncash_claim.cleared')
                    ->where('entity_id', (string) $claimId)->sole();
                $this->assertSame('internal', $atomicCollection->source);
                $this->assertSame('internal', $atomicClaim->source);
                $this->assertSame((int) $cleared['bank']['collection']['id'], (int) $atomicClaim->after['bank_collection_id']);
                $this->assertSame((int) $cleared['bank']['posting']['id'], (int) $atomicCollection->after['posting_id']);
                $this->assertFalse($atomicCollection->after['subscriber_posting_created']);
                $this->assertSame(2, DB::table('financial_posting_events')->where('operation_uuid', $claim['sync_uuid'])->count());
                $this->assertDatabaseCount('financial_posting_operations', 40);
                $this->assertDatabaseCount('financial_posting_events', 46);
                $sessionPath = '/api/cash-sessions/'.$newSessionId;
                app('auth')->forgetGuards();
                $this->postJson($sessionPath.'/approve', ['approve' => true,'decision_permit'=>$issueSessionDecision($receiver,(int)$newSessionId)], $reviewHeaders)->assertOk();
                $handover = array_replace($lossHandover, ['amount' => '0.07', 'reference' => 'QA-COUNTED-RECEIPT',
                    'operation_uuid' => '73000000-0000-4000-8000-000000000001']);
                app('auth')->forgetGuards();
                $this->postJson($sessionPath.'/handovers', $handover, $lossCollectorHeaders)->assertForbidden();
                app('auth')->forgetGuards();
                $beforeHandover = DB::table('treasury_postings')->count();
                $received = $this->postJson($sessionPath.'/handovers', $handover+['handover_permit'=>$issueHandoverPermit($actor,(int)$newSessionId,$handover)], $requestHeaders)->assertOk()->json();
                $this->postJson($sessionPath.'/handovers', $handover, $requestHeaders)->assertOk()
                    ->assertJsonPath('handover.id', $received['handover']['id'])
                    ->assertJsonPath('posting.id', $received['posting']['id']);
                $this->assertSame(967, $register->inspect($actor, (int) $lossAccountId)['provisional_recorded_balance_minor']);
                $this->assertDatabaseCount('treasury_postings', $beforeHandover + 1);
                $this->assertDatabaseHas('financial_posting_events', ['operation_uuid' => $handover['operation_uuid'],
                    'source_type' => 'treasury_posting', 'source_id' => (string) $received['posting']['id'], 'amount_minor' => 7]);
                $this->assertDatabaseCount('transactions', $beforeBankLedger + 1);

                // A late receipt from the till closed just after local
                // midnight must use Aden's date, not the UTC calendar day.
                $originalTill = DB::table('cash_sessions')->where('id', $newSessionId)->sole();
                $originalTillReceipts = DB::table('payments')->where('cash_session_id', $newSessionId)->orderBy('id')->get()->all();
                $lateBefore = $ledger->accountBalanceMinor($autoSubscriber);
                $lateLedgerBefore = DB::table('transactions')->count();
                $latePostingBefore = DB::table('treasury_postings')->count();
                $late = ['sync_uuid' => '74000000-0000-4000-8000-000000000001',
                    'subscriber_id' => $autoSubscriber->id, 'cash_session_id' => $newSessionId,
                    'amount' => '0.13', 'payment_method' => 'cash', 'payment_date' => '2027-01-31'];
                app('auth')->forgetGuards();
                $lateId = $this->postJson('/api/late-receipt-reviews', $late+['evidence_permit'=>$issueCollectionSubmission($collector,'late',$late)], $lossCollectorHeaders)
                    ->assertOk()->assertJsonPath('review.status', 'pending')->json('review.id');
                $this->postJson('/api/late-receipt-reviews', $late, $lossCollectorHeaders)
                    ->assertOk()->assertJsonPath('review.id', $lateId);
                $latePath = '/api/late-receipt-reviews/'.$lateId.'/clear-cash';
                $lateClear = ['treasury_account_id' => $lossAccountId, 'received_on' => '2027-01-31',
                    'evidence_reference' => 'QA-JAN-LATE-CASH', 'evidence' => 'Synthetic independently received late cash evidence'];
                $this->postJson($latePath, $lateClear, $lossCollectorHeaders)->assertForbidden();
                app('auth')->forgetGuards();
                $this->postJson($latePath, $lateClear + ['amount' => '0.14'], $reviewHeaders)->assertUnprocessable();
                $this->postJson($latePath, array_replace($lateClear, ['received_on' => '2027-01-30']),
                    $reviewHeaders)->assertStatus(409);
                $this->assertDatabaseHas('late_receipt_reviews', ['id' => $lateId, 'status' => 'pending', 'payment_id' => null]);
                $this->assertDatabaseMissing('payments', ['sync_uuid' => $late['sync_uuid']]);
                $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $late['sync_uuid']]);
                $this->assertSame($lateBefore, $ledger->accountBalanceMinor($autoSubscriber));
                $this->assertDatabaseCount('transactions', $lateLedgerBefore);
                $this->assertDatabaseCount('treasury_postings', $latePostingBefore);
                $lateResult = $signedSettlement('late_cash', (int) $lateId, (int) $lateClear['treasury_account_id'], null,
                    $lateClear['received_on'], $lateClear['evidence_reference'], null, $lateClear['evidence'], $late['sync_uuid']);
                $this->postJson($latePath, $lateClear, $reviewHeaders)->assertOk()
                    ->assertJsonPath('receipt.id', $lateResult['receipt']['id'])->assertJsonPath('posting.id', $lateResult['posting']['id']);
                $atomicCash = \App\Models\AuditEvent::query()->where('event', 'treasury.late_cash_received')
                    ->where('entity_id', (string) $lateResult['receipt']['id'])->sole();
                $this->assertSame('internal', $atomicCash->source);
                $this->assertSame((int) $lateResult['posting']['id'], (int) $atomicCash->after['posting_id']);
                $this->assertFalse($atomicCash->after['original_till_changed']);
                $this->assertDatabaseHas('payments', ['sync_uuid' => $late['sync_uuid'], 'amount' => '0.13',
                    'payment_date' => '2027-01-31', 'cash_session_id' => null]);
                $this->assertSame($lateBefore + 13, $ledger->accountBalanceMinor($autoSubscriber));
                $this->assertSame(980, $register->inspect($actor, (int) $lossAccountId)['provisional_recorded_balance_minor']);
                $this->assertEquals($originalTill, DB::table('cash_sessions')->where('id', $newSessionId)->sole());
                $this->assertEquals($originalTillReceipts, DB::table('payments')->where('cash_session_id', $newSessionId)->orderBy('id')->get()->all());
                $this->assertDatabaseCount('transactions', $lateLedgerBefore + 1);
                $this->assertDatabaseCount('treasury_postings', $latePostingBefore + 1);
                $this->assertDatabaseCount('treasury_late_cash_receipts', 1);
                $this->assertSame(2, DB::table('financial_posting_events')->where('operation_uuid', $late['sync_uuid'])->count());
                $this->assertDatabaseCount('financial_posting_operations', 42);
                $this->assertDatabaseCount('financial_posting_events', 49);

                // Late noncash receipts must clear against independent bank
                // evidence, never alter the already approved original till.
                $lateBankBefore = $ledger->accountBalanceMinor($autoSubscriber);
                $lateBankLedger = DB::table('transactions')->count();
                $lateBankPostings = DB::table('treasury_postings')->count();
                $lateBank = array_replace($late, [
                    'sync_uuid' => '74000000-0000-4000-8000-000000000002',
                    'amount' => '0.10', 'payment_method' => 'bank_transfer',
                    'reference_number' => 'QA-JAN-LATE-BANK-INSTRUMENT',
                ]);
                app('auth')->forgetGuards();
                $lateBankId = $this->postJson('/api/late-receipt-reviews', $lateBank+['evidence_permit'=>$issueCollectionSubmission($collector,'late',$lateBank)], $lossCollectorHeaders)
                    ->assertOk()->assertJsonPath('review.status', 'pending')->json('review.id');
                $lateBankPath = '/api/late-receipt-reviews/'.$lateBankId.'/clear-bank';
                $bankClear = ['statement_id' => $collectionStatementId, 'line_id' => $lineFor('QA-JAN-COLLECTION-WRONG'),
                    'evidence_reference' => 'QA-JAN-LATE-BANK-REVIEW', 'bank_clearance_reference' => 'QA-JAN-LATE-BANK-CLEAR',
                    'evidence' => 'Synthetic independent late bank clearance evidence'];
                $this->postJson($lateBankPath, $bankClear, $lossCollectorHeaders)->assertForbidden();
                app('auth')->forgetGuards();
                $this->postJson($lateBankPath, array_replace($bankClear, ['line_id' => $lineFor('QA-JAN-COLLECTION-LINE')]),
                    $reviewHeaders)->assertUnprocessable();
                $this->postJson($lateBankPath, array_replace($bankClear, ['bank_clearance_reference' => $bankClear['evidence_reference']]),
                    $reviewHeaders)->assertUnprocessable();
                $this->assertDatabaseHas('late_receipt_reviews', ['id' => $lateBankId, 'status' => 'pending', 'payment_id' => null]);
                $this->assertDatabaseMissing('payments', ['sync_uuid' => $lateBank['sync_uuid']]);
                $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $lateBank['sync_uuid']]);
                $this->assertDatabaseCount('transactions', $lateBankLedger);
                $this->assertDatabaseCount('treasury_postings', $lateBankPostings);
                $this->assertSame($lateBankBefore, $ledger->accountBalanceMinor($autoSubscriber));
                $lateBankDocumentBefore = (array) DB::table('late_receipt_reviews')->where('id', $lateBankId)->sole();
                $lateBankResult = $signedSettlement('late_bank', (int) $lateBankId, (int) $bankClear['statement_id'], (int) $bankClear['line_id'],
                    '2027-01-31', $bankClear['evidence_reference'], $bankClear['bank_clearance_reference'], $bankClear['evidence'], $lateBank['sync_uuid']);
                $this->postJson($lateBankPath, $bankClear, $reviewHeaders)->assertOk()
                    ->assertJsonPath('review.payment_id', $lateBankResult['review']['payment_id'])
                    ->assertJsonPath('bank.collection.id', $lateBankResult['bank']['collection']['id']);
                $lateBankAudit = \App\Models\AuditEvent::query()->where('event', 'late_receipt.approved')
                    ->where('entity_id', (string) $lateBankId)->sole();
                $this->assertSame('internal', $lateBankAudit->source);
                $this->assertEquals($lateBankDocumentBefore, $lateBankAudit->before);
                $this->assertSame((int) $lateBankResult['bank']['collection']['id'], (int) $lateBankAudit->after['bank_collection_id']);
                $this->assertFalse($lateBankAudit->after['new_cash_movement']);
                $this->postJson($lateBankPath, array_replace($bankClear, ['evidence_reference' => 'QA-JAN-CHANGED-REVIEW']),
                    $reviewHeaders)->assertStatus(409);
                $this->assertDatabaseHas('payments', ['id' => $lateBankResult['review']['payment_id'],
                    'sync_uuid' => $lateBank['sync_uuid'], 'amount' => '0.10',
                    'payment_method' => 'bank_transfer', 'cash_session_id' => null, 'payment_date' => '2027-01-31']);
                $this->assertSame($lateBankBefore + 10, $ledger->accountBalanceMinor($autoSubscriber));
                $this->assertSame(5040, $register->inspect($actor, (int) $collectionBankId)['provisional_recorded_balance_minor']);
                $this->assertSame(980, $register->inspect($actor, (int) $lossAccountId)['provisional_recorded_balance_minor']);
                $this->assertEquals($originalTill, DB::table('cash_sessions')->where('id', $newSessionId)->sole());
                $this->assertEquals($originalTillReceipts, DB::table('payments')->where('cash_session_id', $newSessionId)->orderBy('id')->get()->all());
                $this->assertDatabaseCount('transactions', $lateBankLedger + 1);
                $this->assertDatabaseCount('treasury_postings', $lateBankPostings + 1);
                $this->assertDatabaseCount('treasury_bank_collections', 2);
                $this->assertSame(2, DB::table('financial_posting_events')->where('operation_uuid', $lateBank['sync_uuid'])->count());
                $this->assertDatabaseCount('financial_posting_operations', 43);
                $this->assertDatabaseCount('financial_posting_events', 51);

                // Evidence-only rejection remains immutable, auditable and
                // non-posting on both collection submission families.
                $rejectionBalance = $ledger->accountBalanceMinor($autoSubscriber);
                $rejectionTables = ['payments', 'transactions', 'treasury_postings',
                    'financial_posting_operations', 'financial_posting_events'];
                $rejectionSnapshot = static fn (): array => array_map(
                    static fn (string $table) => DB::table($table)->get()->all(), $rejectionTables);
                $beforeRejections = $rejectionSnapshot();
                $rejectedClaim = array_replace($claim, [
                    'sync_uuid' => '75000000-0000-4000-8000-000000000001',
                    'instrument_reference' => 'QA-JAN-REJECTED-INSTRUMENT',
                ]);
                $rejectedLate = array_replace($late, [
                    'sync_uuid' => '75000000-0000-4000-8000-000000000002',
                ]);
                app('auth')->forgetGuards();
                $rejectedClaimId = $this->postJson('/api/noncash-claims', $rejectedClaim+['evidence_permit'=>$issueCollectionSubmission($actor,'claim',$rejectedClaim)], $requestHeaders)
                    ->assertCreated()->json('claim.id');
                $rejectClaimPath = '/api/noncash-claims/'.$rejectedClaimId.'/reject';
                $rejectEvidence = ['evidence' => 'Synthetic independent rejection evidence'];
                $this->postJson($rejectClaimPath, $rejectEvidence, $requestHeaders)->assertForbidden();
                app('auth')->forgetGuards();
                $rejectedLateId = $this->postJson('/api/late-receipt-reviews', $rejectedLate+['evidence_permit'=>$issueCollectionSubmission($collector,'late',$rejectedLate)], $lossCollectorHeaders)
                    ->assertOk()->json('review.id');
                // Open-period SQL must not silently rewrite a submitted
                // document even when no accounting leg is affected.
                foreach (['noncash_collection_claims' => $rejectedClaimId,
                    'late_receipt_reviews' => $rejectedLateId] as $evidenceTable => $evidenceId) {
                    $beforeEvidence = DB::table($evidenceTable)->where('id', $evidenceId)->sole();
                    try {
                        app(FinancialWriteGate::class)->withinOpenPeriod('water', '2027-01-31',
                            now()->toDateTimeImmutable(), fn () => DB::table($evidenceTable)->where('id', $evidenceId)
                                ->update([$evidenceTable === 'noncash_collection_claims' ? 'decision_evidence' : 'evidence' => 'Untracked synthetic evidence modification']));
                        $this->fail('Untracked collection evidence update committed.');
                    } catch (\Illuminate\Database\QueryException $error) {
                        $this->assertContains((int) ($error->errorInfo[1] ?? 0), [1142,1143]);
                    }
                    $this->assertSame(0, DB::transactionLevel());
                    $this->assertEquals($beforeEvidence, DB::table($evidenceTable)->where('id', $evidenceId)->sole());
                }
                $rejectLatePath = '/api/late-receipt-reviews/'.$rejectedLateId.'/decide';
                $rejectDecision = $rejectEvidence + ['approve' => false];
                $this->postJson($rejectLatePath, $rejectDecision, $lossCollectorHeaders)->assertForbidden();
                app('auth')->forgetGuards();
                foreach ([
                    [$rejectClaimPath, $rejectEvidence, 'claim', 'noncash_collection_claims', $rejectedClaimId, 'noncash_claim.rejected'],
                    [$rejectLatePath, $rejectDecision, 'review', 'late_receipt_reviews', $rejectedLateId, 'late_receipt.rejected'],
                ] as [$path, $payload, $key, $table, $id, $event]) {
                    $this->postJson($path,$payload,$reviewHeaders)->assertStatus(409);
                    $rejectionPermit=$issueIndependentPermit($receiver,fn($principal)=>app($key==='claim'?\App\Services\NonCashClaimService::class:\App\Services\LateReceiptReviewService::class)->prepareRejection($principal,$id,$payload['evidence']));
                    $this->postJson($path,array_replace($payload,['evidence'=>'Altered independent rejection','evidence_permit'=>$rejectionPermit]),$reviewHeaders)->assertStatus(409);
                    $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$rejectionPermit),'consumed_at'=>null]);
                    if ($key==='review') {
                        $result=$adminAction($receiver,'collection_late_reject',(int)$id,$payload,(string)$id);
                        $this->assertSame('rejected',$result['review']['status']);
                    } else {
                        $treasuryAuthority('collection_claim_reject',['id'=>(int)$id,'evidence'=>$payload['evidence']],$reviewToken,
                            fn()=>$this->postJson($path,$payload,$reviewHeaders)->assertOk()->assertJsonPath('claim.status','rejected'),(string)$id);
                    }
                    $saved = DB::table($table)->where('id', $id)->sole();
                    $this->postJson($path, $payload, $reviewHeaders)->assertOk()->assertJsonPath($key.'.id', $id);
                    $this->postJson($path, array_replace($payload, ['evidence' => 'Different synthetic rejection evidence']),
                        $reviewHeaders)->assertStatus(409);
                    $this->assertEquals($saved, DB::table($table)->where('id', $id)->sole());
                    $this->assertDatabaseHas($table, ['id' => $id, 'status' => 'rejected', 'payment_id' => null]);
                    $this->assertSame(1, DB::table('audit_events')->where('event', $event)
                        ->where('entity_id', (string) $id)->count());
                    if ($table === 'noncash_collection_claims') {
                        foreach (['noncash_claim.submitted', 'noncash_claim.rejected'] as $atomicEvent) {
                            $atomicAudit = \App\Models\AuditEvent::query()->where('event', $atomicEvent)
                                ->where('entity_id', (string) $id)->sole();
                            $this->assertSame('internal', $atomicAudit->source);
                            $this->assertSame((int) ($atomicEvent === 'noncash_claim.submitted' ? $saved->submitted_by : $saved->decided_by),
                                (int) $atomicAudit->actor_user_id);
                        }
                    } else {
                        $submission = \App\Models\AuditEvent::query()->where('event', 'late_receipt.submitted')
                            ->where('entity_id', (string) $id)->sole();
                        $rejection = \App\Models\AuditEvent::query()->where('event', 'late_receipt.rejected')
                            ->where('entity_id', (string) $id)->sole();
                        $this->assertSame('internal', $submission->source);
                        $this->assertSame('internal', $rejection->source);
                        $this->assertSame('pending', $rejection->before['status']);
                        $this->assertSame('rejected', $rejection->after['status']);
                        $this->assertFalse($rejection->after['counted_cash_allocation']);
                        $this->assertSame((int) $saved->collector_id, (int) $submission->actor_user_id);
                        $this->assertSame((int) $saved->decided_by, (int) $rejection->actor_user_id);
                    }
                }
                $this->postJson('/api/noncash-claims/'.$rejectedClaimId.'/clear', $clear, $reviewHeaders)->assertStatus(409);
                $this->postJson('/api/late-receipt-reviews/'.$rejectedLateId.'/clear-cash', $lateClear, $reviewHeaders)->assertStatus(409);
                $this->assertEquals($beforeRejections, $rejectionSnapshot());
                // Independently reconstruct every January source from the
                // persisted documents, not the successful API responses.
                $januaryId = (int) DB::table('financial_periods')->where('scope_key', 'water')
                    ->where('month', '2027-01')->sole()->id;
                $januaryCoverage = DB::transaction(fn () =>
                    app(\App\Services\FinancialSourceCoverageDiagnostic::class)->inspect($januaryId));
                $this->assertTrue($januaryCoverage['scanned_sources_match'], json_encode($januaryCoverage));
                $this->assertSame([], $januaryCoverage['issues']);
                $this->assertSame(0, $januaryCoverage['unverified_registry_legs']);
                $this->assertGreaterThan(0, $januaryCoverage['documents_checked']);
                $this->assertSame($januaryCoverage['expected_legs'], $januaryCoverage['matched_legs']);
                $this->assertSame($januaryCoverage['registry_events'], $januaryCoverage['matched_legs']);
                $this->assertFalse($januaryCoverage['closure_authorized']);
                // Preserve one pending claim at the cutoff; it is evidence
                // only, never part of the subscriber or treasury movements.
                $pendingAtCutoff = array_replace($claim, [
                    'sync_uuid' => '75000000-0000-4000-8000-000000000003',
                    'instrument_reference' => 'QA-JAN-PENDING-AT-CUTOFF',
                ]);
                app('auth')->forgetGuards();
                $pendingAtCutoffId = $this->postJson('/api/noncash-claims', $pendingAtCutoff+['evidence_permit'=>$issueCollectionSubmission($actor,'claim',$pendingAtCutoff)], $requestHeaders)
                    ->assertCreated()->assertJsonPath('claim.status', 'pending')->json('claim.id');
                // Actual independent final cash observations for all three
                // accounts, including the two carried from December.
                $this->travelTo(\Carbon\Carbon::parse('2027-01-31T15:00:00Z'));
                foreach ([$fromId => '77.25', $toId => '128.25', $lossAccountId => '9.80'] as $accountId => $amount) {
                    app('auth')->forgetGuards();
                    $countData=['counted_amount'=>$amount,'reference'=>'QA-JAN-FINAL-'.$accountId,
                        'evidence'=>'Synthetic independently observed January final cash count'];
                    $ticket=$issueIndependentPermit($actor,fn($principal)=>$counts->prepareCount($principal,(int)$accountId,
                        $countData['counted_amount'],$countData['reference'],$countData['evidence']));
                    $finalCount = $this->postJson('/api/treasury/accounts/'.$accountId.'/cash-counts',
                        $countData+['observation_permit'=>$ticket],$requestHeaders)->assertOk()->json('count');
                    $this->assertSame(0, (int) $finalCount['variance_minor']);
                    app('auth')->forgetGuards();
                    $reviewEvidence='Synthetic independently reviewed January final cash count';
                    $ticket=$issueIndependentPermit($receiver,fn($principal)=>$counts->prepareReview($principal,
                        (int)$finalCount['id'],true,$reviewEvidence));
                    $this->postJson('/api/treasury/cash-counts/'.$finalCount['id'].'/review',[
                        'accept'=>true,'evidence'=>$reviewEvidence,'observation_permit'=>$ticket],$reviewHeaders)->assertOk();
                }
                $this->travelTo(\Carbon\Carbon::parse('2027-02-01T00:00:00+03:00'));
                $cutoffEvidence = DB::transaction(fn () =>
                    app(\App\Services\FinancialCollectionPeriodEvidence::class)->inspect($januaryId));
                $this->assertTrue($cutoffEvidence['period_ended']);
                $this->assertSame('2027-01-31 21:00:00', $cutoffEvidence['cutoff_utc']);
                $this->assertTrue($cutoffEvidence['recorded_evidence_matched'], json_encode($cutoffEvidence));
                $this->assertSame([], $cutoffEvidence['issues']);
                $this->assertFalse($cutoffEvidence['closure_authorized']);
                foreach ([
                    ['noncash_collection_claim', $claimId, 'cleared', 30, 2],
                    ['late_receipt_review', $lateId, 'approved', 13, 2],
                    ['late_receipt_review', $lateBankId, 'approved', 10, 2],
                    ['noncash_collection_claim', $rejectedClaimId, 'rejected', null, 0],
                    ['late_receipt_review', $rejectedLateId, 'rejected', null, 0],
                    ['noncash_collection_claim', $pendingAtCutoffId, 'pending', null, 0],
                ] as [$type, $id, $status, $minor, $legCount]) {
                    $row = collect($cutoffEvidence['rows'])->where('source_type', $type)->where('id', (int) $id)->sole();
                    $this->assertSame($status, $row['status_at_cutoff']);
                    $this->assertSame($minor, $row['decision']['posting']['amount_minor'] ?? null);
                    $this->assertCount($legCount, $row['decision']['posting']['legs'] ?? []);
                    if ($status === 'pending') $this->assertNull($row['decision']);
                }
                $this->assertGreaterThanOrEqual(1, $cutoffEvidence['pending_count']);
                $movementEvidence = DB::transaction(fn () =>
                    app(\App\Services\FinancialPeriodMovementDiagnostic::class)->inspect($januaryId));
                $this->assertTrue($movementEvidence['recorded_movements_verified'], json_encode($movementEvidence));
                $this->assertSame($januaryCoverage['registry_events'], $movementEvidence['registry_events']);
                $this->assertMatchesRegularExpression('/\\A[0-9a-f]{64}\\z/', $movementEvidence['movement_hash']);
                foreach ([
                    ['bank', $collectionBankId, 5000, 40, 0, 40],
                    ['cash', $lossAccountId, 1000, 80, 100, -20],
                ] as [$sector, $id, $opening, $incoming, $outgoing, $net]) {
                    $row = collect($movementEvidence['rows'])->where('sector', $sector)->where('key', (string) $id)->sole();
                    $this->assertSame($opening, $row['recorded_opening_document_minor']);
                    $this->assertSame($incoming, $row['incoming_minor']);
                    $this->assertSame($outgoing, $row['outgoing_minor']);
                    $this->assertSame($net, $row['net_movement_minor']);
                }
                $this->assertFalse($movementEvidence['closure_authorized']);
                $use('close');
                try {
                    $closeActor = \App\Models\User::findOrFail($actor->id);
                    $this->actingAs($closeActor, 'sanctum');
                    $januaryReport = $diagnostic->inspect($closeActor, $januaryId,
                        new DateTimeImmutable('2027-02-01T00:00:00+03:00'));
                    $bankEvidence = $januaryReport['settlement']['bank_period_evidence'];
                    $this->assertTrue($bankEvidence['all_accounts_matched'], json_encode($bankEvidence));
                    $this->assertSame(4940, collect($bankEvidence['rows'])->firstWhere('account_id', $bankId)['closing_minor']);
                    $this->assertSame(5040, collect($bankEvidence['rows'])->firstWhere('account_id', $collectionBankId)['closing_minor']);
                    $refundBankProofs = collect($bankEvidence['rows'])->firstWhere('account_id', $bankId)['match_proofs'];
                    $this->assertCount(2, $refundBankProofs);
                    $this->assertEqualsCanonicalizing(['treasury.bank_fee_recorded', 'bank_statement.matched'],
                        array_column($refundBankProofs, 'audit_event'));
                    $collectionBankProofs = collect($bankEvidence['rows'])->firstWhere('account_id', $collectionBankId)['match_proofs'];
                    $this->assertCount(2, $collectionBankProofs);
                    $this->assertSame(['treasury.bank_collection_confirmed', 'treasury.bank_collection_confirmed'],
                        array_column($collectionBankProofs, 'audit_event'));
                    $cashEvidence = $januaryReport['cash_period_evidence'];
                    $this->assertTrue($cashEvidence['all_accounts_matched'], json_encode($cashEvidence));
                    foreach (['treasury.opened','treasury.transfer_dispatched','treasury.transfer_received','treasury.posted','payment.refunded'] as $atomicEvent) {
                        $atomicAudits = \App\Models\AuditEvent::query()->where('event', $atomicEvent)->get();
                        $this->assertNotEmpty($atomicAudits);
                        $this->assertTrue($atomicAudits->every(fn ($audit) => $audit->source === 'internal'));
                    }
                    foreach (['treasury.cash_count_recorded','treasury.cash_count_reviewed','treasury.cash_count_adjusted'] as $atomicEvent) {
                        $atomicAudits = \App\Models\AuditEvent::query()->where('event', $atomicEvent)->get();
                        $this->assertNotEmpty($atomicAudits);
                        $this->assertTrue($atomicAudits->every(fn ($audit) => $audit->source === 'internal'));
                    }
                    foreach ([$fromId => 7725, $toId => 12825] as $accountId => $amount) {
                        $row = collect($cashEvidence['rows'])->firstWhere('account_id', $accountId);
                        $this->assertTrue($row['prior_observation_verified']);
                        $this->assertSame($amount, $row['opening_minor']);
                        $this->assertSame($amount, $row['closing_minor']);
                    }
                    $this->assertSame(980, collect($cashEvidence['rows'])->firstWhere('account_id', $lossAccountId)['closing_minor']);
                    $this->assertTrue($januaryReport['predecessor_evidence']['predecessor_journal_verified']);
                    $outstandingJanuary = $januaryReport['outstanding_period_evidence'];
                    $custodyJanuary = $outstandingJanuary['custody'];
                    $this->assertTrue($custodyJanuary['recorded_rollforward_verified'], json_encode($custodyJanuary['issues']));
                    $tillRow = collect($custodyJanuary['rows'])->firstWhere('session_id', (int) $newSessionId);
                    $this->assertNotNull($tillRow);
                    $this->assertSame(0, $tillRow['opening_minor']);
                    $this->assertSame(7, $tillRow['recognized_counted_minor']);
                    $this->assertSame(7, $tillRow['received_minor']);
                    $this->assertSame(0, $tillRow['closing_minor']);
                    $this->assertSame(11, $tillRow['source_evidence']['gross_collections_minor']);
                    $this->assertSame(4, $tillRow['source_evidence']['voided_minor']);
                    $this->assertSame(7, $tillRow['source_evidence']['expected_minor']);
                    $this->assertSame(0, $tillRow['source_evidence']['variance_minor']);
                    $this->assertTrue($tillRow['source_evidence']['variance_disposition_verified']);
                    $this->assertTrue($januaryReport['collection_period_evidence']['recorded_evidence_matched']);
                    $this->assertTrue($januaryReport['cutoff_physical_movements']['matched'],
                        json_encode($januaryReport['cutoff_physical_movements']['issues']));
                    // Reconstruct subscriber and allocation balances without
                    // treating the live ledger balance as cutoff evidence.
                    $subscriberEvidence = $januaryReport['subscriber_period_evidence'];
                    $this->assertTrue($subscriberEvidence['all_cutoff_accounts_match'], json_encode($subscriberEvidence['issues']));
                    $this->assertTrue($subscriberEvidence['allocation_policy_verified']);
                    $this->assertSame([], $subscriberEvidence['prior_accounts']);
                    $autoCutoff = collect($subscriberEvidence['rows'])->firstWhere('subscriber_id', (int) $autoSubscriber->id);
                    $this->assertSame(0, $autoCutoff['opening_minor']);
                    $this->assertSame(85, $autoCutoff['recorded_balance_minor']);
                    $this->assertSame(85, $autoCutoff['closing_minor']);
                    $this->assertSame($autoCutoff['available_minor'],
                        $autoCutoff['allocated_minor'] + $autoCutoff['unallocated_minor']);
                    $this->assertTrue($custodyJanuary['all_count_variances_resolved']);
                    $lossRow = collect($outstandingJanuary['variance_exposure']['rows'])->firstWhere('session_id', (int) $lossSessionId);
                    $this->assertSame(60, $lossRow['new_shortage_minor']);
                    $this->assertSame(20, $lossRow['recovered_minor']);
                    $this->assertSame(40, $lossRow['confirmed_loss_minor']);
                    $this->assertSame(0, $lossRow['unresolved_shortage_minor']);
                    $this->assertTrue($outstandingJanuary['adjacent_carry']['recorded_adjacent_rollforward_verified'],
                        json_encode($outstandingJanuary['adjacent_carry']));
                    foreach (['cutoff_account_movements', 'cutoff_held_movements', 'predecessor_opening_reconciliation',
                        'candidate_snapshot_rows'] as $section) {
                        $this->assertTrue($januaryReport[$section]['matched'], json_encode($januaryReport[$section]));
                    }
                    $this->assertTrue($januaryReport['candidate_snapshot_rows']['recoverable_candidate_rows_matched']);
                    $this->assertTrue($januaryReport['cutoff_evidence_manifest']['all_listed_sectors_matched']);
                    $januaryCandidate = $builder->inspect($januaryReport);
                    $this->assertTrue($januaryCandidate['recorded_snapshot_matched'], json_encode($januaryCandidate['issues']));
                    $this->assertMatchesRegularExpression('/\\A[0-9a-f]{64}\\z/', $januaryCandidate['candidate_hash']);
                    $this->assertCount(8, $januaryCandidate['snapshot']['coverage']);
                    $this->assertSame([], $januaryCandidate['snapshot']['carries']);
                    $this->assertFalse($januaryCandidate['closure_authorized']);
                    $this->assertFalse($januaryCandidate['independent_opening_verified']);
                    $this->assertContains('trusted_close_proof_not_bound', $januaryReport['blockers']);
                    $this->assertFalse($januaryReport['closure_authorized']);
                } finally {
                    $use('runtime');
                    app('auth')->forgetGuards();
                }
                $this->assertDatabaseMissing('payments', ['sync_uuid' => $pendingAtCutoff['sync_uuid']]);
                $this->assertDatabaseMissing('financial_posting_operations', ['operation_uuid' => $pendingAtCutoff['sync_uuid']]);
                $this->assertEquals($beforeRejections, $rejectionSnapshot());
                $this->assertSame($rejectionBalance, $ledger->accountBalanceMinor($autoSubscriber));
                $this->assertSame(5040, $register->inspect($actor, (int) $collectionBankId)['provisional_recorded_balance_minor']);
                $this->assertSame(980, $register->inspect($actor, (int) $lossAccountId)['provisional_recorded_balance_minor']);
                $this->assertEquals($originalTill, DB::table('cash_sessions')->where('id', $newSessionId)->sole());
                $this->assertDatabaseCount('financial_period_closures', 2);
                $this->assertSame(0, DB::transactionLevel());

                // A real signed group on the restricted schema, after all
                // adjacent-close assertions. Distinct principals own each
                // business decision, the verifier and the execution grant.
                $this->travelTo(\Carbon\Carbon::parse('2027-01-31T19:00:00Z'));
                $incidentNow=now()->toDateTimeImmutable();
                $incidentDate='2027-01-31';
                $incidentConfig=[
                    'financial_candidate.completed_cash_refund'=>true,
                    'financial_candidate.active_held_release'=>true,
                    'financial_candidate.refund_source_public_keys'=>[],
                ];
                $incidentPrior=[];
                foreach ($incidentConfig as $key=>$value) $incidentPrior[$key]=config($key);
                $keys=sodium_crypto_sign_keypair();
                $issuer='qa-incident-group';
                $incidentConfig['financial_candidate.refund_source_public_keys']=[$issuer=>base64_encode(sodium_crypto_sign_publickey($keys))];
                config($incidentConfig);
                $db->setDefaultConnection($admin);
                try {
                    $principals=[];
                    $incidentTokens=[];
                    foreach (['requester','decision','counter','count_reviewer','proposal','renewal','document','bytes','attest','approve'] as $role) {
                        $principal=\App\Models\User::factory()->create(['role'=>'admin']);
                        $principal->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin','web'));
                        $principals[$role]=$principal;
                        $incidentTokens[$role]=$principal->createToken('qa-incident-'.$role)->plainTextToken;
                    }
                } finally {
                    $use('runtime');
                }
                $as=function(string $role) use ($principals) {
                    app('auth')->forgetGuards();
                    $user=\App\Models\User::findOrFail($principals[$role]->id);
                    $this->actingAs($user,'sanctum');
                    return $user;
                };
                $withVerifier=function(callable $action) use ($db,$use,$verifierSettings) {
                    $settings=array_replace($verifierSettings,[
                        'database.financial_http_write_worker'=>false,'database.financial_close_worker'=>false,
                        'database.financial_review_worker'=>false,'database.financial_bank_import_worker'=>false,
                        'database.financial_front_read_worker'=>false,
                    ]);
                    $prior=[];
                    foreach ($settings as $key=>$value) $prior[$key]=config($key);
                    try {
                        $db->setDefaultConnection('full_refund_verifier');
                        config($settings);
                        return $action();
                    } finally {
                        $use('runtime');
                        $db->purge('full_refund_verifier');
                        config($prior);
                        app('auth')->forgetGuards();
                    }
                };
                $incidentPermit=function(string $role,string $operation,array $args,?string $subject=null) use ($withVerifier,$incidentTokens): string {
                    return $withVerifier(function() use ($role,$operation,$args,$subject,$incidentTokens): string {
                        app('auth')->forgetGuards();
                        $headers=['Authorization'=>'Bearer '.$incidentTokens[$role]];
                        $payload=['financial_request'=>['operation'=>$operation,'arguments'=>$args]];
                        $invalid=$payload;
                        $invalid['financial_request']['arguments']['actor_id']=123456;
                        $this->postJson('/api/financial-authority/reading-invoice',$invalid,$headers)->assertStatus(409);
                        return $this->postJson('/api/financial-authority/reading-invoice',$payload,$headers)->assertOk()
                            ->assertJsonPath('operation',$operation)->assertJsonPath($subject===null?'operation_uuid':'subject',$subject??$args['uuid'])
                            ->json('permit');
                    });
                };
                // Reuse real authority-issued permits in positive HTTP
                // paths, instead of calling the services directly. Assert the
                // exact outbound principal/operation/arguments and no fallback.
                $incidentHttp=function(string $role,string $operation,array $args,string $ticket,string $path,array $payload,?string $subject=null) use ($incidentTokens):array {
                    // Laravel accumulates HTTP fake callbacks. Give each
                    // synthetic ticket a distinct exact endpoint so two
                    // members of the same operation never reuse a stub.
                    $url='https://qa-incident-'.substr(hash('sha256',$ticket),0,24).'.water.test/api/financial-authority/reading-invoice';
                    $priorUrl=config('financial_candidate.reading_invoice_authority_url');
                    $calls=[];
                    $identity=$subject===null?'operation_uuid':'subject';
                    $expected=$subject??$args['uuid'];
                    config(['financial_candidate.reading_invoice_authority_url'=>$url]);
                    \Illuminate\Support\Facades\Http::fake([$url=>function($outbound) use($operation,$ticket,$identity,$expected,&$calls) {
                        $calls[]=$outbound;
                        return \Illuminate\Support\Facades\Http::response(['permit'=>$ticket,'operation'=>$operation,$identity=>$expected],200);
                    }]);
                    try {
                        app('auth')->forgetGuards();
                        $headers=['Authorization'=>'Bearer '.$incidentTokens[$role]];
                        $response=$this->postJson($path,$payload,$headers);
                        // Assert outside the client's Throwable redaction so
                        // a failed transport assertion cannot appear as 409.
                        $this->assertCount(1,$calls,$operation.' HTTP '. $response->getStatusCode().' '.(string)$response->json('message'));
                        $this->assertTrue($calls[0]->hasHeader('Authorization','Bearer '.$incidentTokens[$role]));
                        $this->assertEquals(['financial_request'=>['operation'=>$operation,'arguments'=>$args]],$calls[0]->data());
                        $this->assertSame(200,$response->getStatusCode(),$operation.': '.(string)$response->json('message'));
                        $result=$response->json();
                        $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$ticket))->sole()->consumed_at);
                        return $result;
                    } finally {
                        config(['financial_candidate.reading_invoice_authority_url'=>$priorUrl]);
                        app('auth')->forgetGuards();
                    }
                };
                $incidents=app(\App\Services\CompletedCashRefundRequest::class);
                $members=['79000000-0000-4000-8000-000000000001'=>'QA-INCIDENT-ATOMIC-ONE',
                    '79000000-0000-4000-8000-000000000002'=>'QA-INCIDENT-ATOMIC-TWO'];
                $confirmation='Synthetic independent signed batch confirmation';
                try {
                    $this->assertTrue(app(\App\Services\ActiveHeldCashRelease::class)->hasAccount((int)$toId));
                    $this->assertSame(12825,$register->inspect($as('requester'),(int)$toId)['provisional_recorded_balance_minor']);
                    foreach ($members as $uuid=>$reference) {
                        $requester=$as('requester');
                        $intent=$incidents::intent((int)$creditReceiptId,(int)$toId,'0.05',$reference,$incidentDate,
                            'Synthetic completed cash incident','Synthetic physical disbursement source evidence',$uuid,(int)$requester->id);
                        $requestTicket=$incidentPermit('requester','refund_doc_request',[
                            'uuid'=>$uuid,'payment_id'=>(int)$creditReceiptId,'account_id'=>(int)$toId,'amount'=>$intent['amount'],
                            'reference'=>$reference,'day'=>$incidentDate,'reason'=>$intent['reason'],'evidence'=>$intent['evidence']]);
                        foreach ([null,$requestTicket] as $badTicket) {
                            $attempt=$badTicket===null?$intent:array_replace($intent,['evidence'=>'Synthetic changed disbursement evidence']);
                            try {
                                $incidents->submit($as('requester'),$attempt,$incidentNow,$badTicket);
                                $this->fail('Unauthorized incident request accepted.');
                            } catch (DomainException $error) {
                                $this->assertSame($badTicket===null?'refund_document_independent_permit_required':'refund_document_permit_rejected',$error->getMessage());
                            }
                        }
                        $this->assertDatabaseMissing('audit_events',['event'=>'financial.completed_cash_refund_requested','entity_id'=>$uuid]);
                        $this->assertDatabaseHas('financial_operation_permits',['ticket_hash'=>hash('sha256',$requestTicket),'consumed_at'=>null]);
                        $requestArgs=['uuid'=>$uuid,'payment_id'=>(int)$creditReceiptId,'account_id'=>(int)$toId,'amount'=>$intent['amount'],
                            'reference'=>$reference,'day'=>$incidentDate,'reason'=>$intent['reason'],'evidence'=>$intent['evidence']];
                        $this->assertTrue($incidentHttp('requester','refund_doc_request',$requestArgs,$requestTicket,
                            '/api/payments/'.$creditReceiptId.'/completed-cash-refund-requests',[
                                'account_id'=>(int)$toId,'amount'=>$intent['amount'],'reference'=>$reference,'date'=>$incidentDate,
                                'reason'=>$intent['reason'],'evidence'=>$intent['evidence'],'operation_uuid'=>$uuid,'disbursement_confirmed'=>true])['created']);
                        $this->assertFalse($incidents->submit($as('requester'),$intent,$incidentNow)['created']);
                        $decisionReason='Synthetic independent original decision';
                        $closeTicket=$incidentPermit('decision','refund_doc_close_request',['uuid'=>$uuid,'decision'=>'rejected','reason'=>$decisionReason]);
                        $this->assertTrue($incidentHttp('decision','refund_doc_close_request',['uuid'=>$uuid,'decision'=>'rejected','reason'=>$decisionReason],
                            $closeTicket,'/api/completed-cash-refund-requests/'.$uuid.'/close',['decision'=>'rejected','reason'=>$decisionReason])['created']);
                        app('auth')->forgetGuards();
                        foreach (['approve','resolution-approve','resolution-post'] as $legacy) {
                            $this->postJson('/api/completed-cash-refund-requests/'.$uuid.'/'.$legacy,
                                ['confirmation'=>'Synthetic forbidden legacy approval'],['Authorization'=>'Bearer '.$incidentTokens['decision']])->assertForbidden();
                        }
                        foreach ([$requestTicket,$closeTicket] as $usedTicket) $this->assertNotNull(DB::table('financial_operation_permits')
                            ->where('ticket_hash',hash('sha256',$usedTicket))->sole()->consumed_at);
                    }
                    $observation=$authorizedCount($as('counter'),(int)$toId,'128.15','QA-INCIDENT-ATOMIC-COUNT',
                        'Synthetic independent cash count after both incidents');
                    $countId=(int)$observation['count']['id'];
                    $this->assertSame(-10,(int)$observation['count']['variance_minor']);
                    $authorizedReview($as('count_reviewer'),$countId,true,'Synthetic independent review of the observed cash count');
                    $proposalIds=$attestationIds=[];
                    foreach ($members as $uuid=>$reference) {
                        $proposalEvidence='Synthetic posting required by the source evidence';
                        $proposalTicket=$incidentPermit('proposal','refund_doc_propose',['uuid'=>$uuid,'count_id'=>$countId,
                            'classification'=>'posting_required','evidence'=>$proposalEvidence,'supersedes_id'=>null]);
                        $proposal=$incidentHttp('proposal','refund_doc_propose',['uuid'=>$uuid,'count_id'=>$countId,
                            'classification'=>'posting_required','evidence'=>$proposalEvidence,'supersedes_id'=>null],$proposalTicket,
                            '/api/completed-cash-refund-requests/'.$uuid.'/resolution-proposal',
                            ['count_id'=>$countId,'classification'=>'posting_required','evidence'=>$proposalEvidence]);
                        $proposalIds[$uuid]=(int)$proposal['proposal_id'];
                    }
                    $renewedCount=$authorizedCount($as('counter'),(int)$toId,'128.15','QA-INCIDENT-RENEWAL-COUNT',
                        'Synthetic renewed independent count of both incidents');
                    $renewalCount=(int)$renewedCount['count']['id'];
                    $authorizedReview($as('count_reviewer'),$renewalCount,true,'Synthetic independent review of renewed count');
                    $renewalEvidence='Synthetic complete renewal of both incident proposals';
                    $renewalTicket=$incidentPermit('renewal','refund_doc_revise_group',['account_id'=>(int)$toId,
                        'predecessors'=>$proposalIds,'count_id'=>$renewalCount,'evidence'=>$renewalEvidence],(string)$renewalCount);
                    $renewalSnapshot=fn()=>[
                        DB::table('audit_events')->orderBy('id')->get()->all(),
                        DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$renewalTicket))->sole(),
                    ];
                    $renewalBefore=$renewalSnapshot();
                    foreach ([null,$renewalTicket] as $badTicket) {
                        try {
                            $incidents->renewResolutionGroup($as('renewal'),(int)$toId,$proposalIds,$renewalCount,
                                $badTicket===null?$renewalEvidence:$renewalEvidence.' changed',$incidentNow,$badTicket);
                            $this->fail('Unauthorized group renewal accepted.');
                        } catch (DomainException $error) {
                            $this->assertSame($badTicket===null?'refund_document_independent_permit_required':'refund_document_permit_rejected',$error->getMessage());
                        }
                        $this->assertEquals($renewalBefore,$renewalSnapshot());
                    }
                    $db->setDefaultConnection($admin);
                    try {
                        DB::unprepared("CREATE TRIGGER qa_fail_second_renewal BEFORE INSERT ON audit_events FOR EACH ROW BEGIN
                            IF NEW.event='financial.completed_cash_refund_resolution_revised' AND NEW.entity_id LIKE '79000000-0000-4000-8000-000000000002:%' THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA second renewal failure';
                            END IF; END");
                    } finally { $use('runtime'); }
                    try {
                        try {
                            $incidents->renewResolutionGroup($as('renewal'),(int)$toId,$proposalIds,$renewalCount,$renewalEvidence,$incidentNow,$renewalTicket);
                            $this->fail('Partial renewal committed.');
                        } catch (DomainException $error) {
                            $this->assertSame('refund_document_permit_rejected',$error->getMessage());
                        }
                        $this->assertEquals($renewalBefore,$renewalSnapshot());
                    } finally {
                        $db->setDefaultConnection($admin);
                        try { DB::unprepared('DROP TRIGGER IF EXISTS qa_fail_second_renewal'); }
                        finally { $use('runtime'); }
                    }
                    $renewalMembers=[];
                    foreach ($proposalIds as $uuid=>$proposalId) $renewalMembers[]=['operation_uuid'=>$uuid,'proposal_id'=>$proposalId];
                    $renewed=$incidentHttp('renewal','refund_doc_revise_group',['account_id'=>(int)$toId,
                        'predecessors'=>$proposalIds,'count_id'=>$renewalCount,'evidence'=>$renewalEvidence],$renewalTicket,
                        '/api/completed-cash-refund-settlements/renew',['account_id'=>(int)$toId,'members'=>$renewalMembers,
                            'count_id'=>$renewalCount,'evidence'=>$renewalEvidence],(string)$renewalCount);
                    $this->assertTrue($renewed['created']);
                    $this->assertCount(2,$renewed['proposal_ids']);
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$renewalTicket))->sole()->consumed_at);
                    $renewalAfter=$renewalSnapshot();
                    $this->assertFalse($incidents->renewResolutionGroup($as('renewal'),(int)$toId,$proposalIds,$renewalCount,$renewalEvidence,$incidentNow)['created']);
                    $this->assertEquals($renewalAfter,$renewalSnapshot());
                    $proposalIds=$renewed['proposal_ids'];
                    foreach ($members as $uuid=>$reference) {
                        $bytes='Synthetic independently retained cash refund document '.$uuid;
                        $docTicket=$incidentPermit('document','refund_doc_record_doc',['uuid'=>$uuid,'proposal_id'=>$proposalIds[$uuid],
                            'reference'=>$reference.'-DOC','document_base64'=>base64_encode($bytes)]);
                        $doc=$incidentHttp('document','refund_doc_record_doc',['uuid'=>$uuid,'proposal_id'=>$proposalIds[$uuid],
                            'reference'=>$reference.'-DOC','document_base64'=>base64_encode($bytes)],$docTicket,
                            '/api/completed-cash-refund-requests/'.$uuid.'/resolution-document',
                            ['proposal_id'=>$proposalIds[$uuid],'document_reference'=>$reference.'-DOC','document_base64'=>base64_encode($bytes)]);
                        $documentId=(int)$doc['document_id'];
                        $reviewConfirmation='Synthetic independent byte review confirmation';
                        $reviewTicket=$incidentPermit('bytes','refund_doc_review_doc',['uuid'=>$uuid,'proposal_id'=>$proposalIds[$uuid],
                            'document_id'=>$documentId,'reference'=>$reference.'-DOC','document_base64'=>base64_encode($bytes),'confirmation'=>$reviewConfirmation]);
                        $incidentHttp('bytes','refund_doc_review_doc',['uuid'=>$uuid,'proposal_id'=>$proposalIds[$uuid],
                            'document_id'=>$documentId,'reference'=>$reference.'-DOC','document_base64'=>base64_encode($bytes),'confirmation'=>$reviewConfirmation],
                            $reviewTicket,'/api/completed-cash-refund-requests/'.$uuid.'/resolution-document-review',
                            ['proposal_id'=>$proposalIds[$uuid],'document_id'=>$documentId,'document_reference'=>$reference.'-DOC',
                                'document_base64'=>base64_encode($bytes),'confirmation'=>$reviewConfirmation]);
                        foreach ([$proposalTicket,$docTicket,$reviewTicket] as $usedTicket) $this->assertNotNull(DB::table('financial_operation_permits')
                            ->where('ticket_hash',hash('sha256',$usedTicket))->sole()->consumed_at);
                        $sourceReference=$reference.'-SOURCE';
                        $signature=base64_encode(sodium_crypto_sign_detached($incidents::sourceStatement($doc['document'],$issuer,$sourceReference),
                            sodium_crypto_sign_secretkey($keys)));
                        $attestationArgs=[$uuid,$proposalIds[$uuid],$documentId,$issuer,$sourceReference,$signature,
                            'Synthetic independent signature and source review',$incidentNow];
                        $ticket=$incidentPermit('attest','refund_source_attestation',['uuid'=>$uuid,'proposal_id'=>$proposalIds[$uuid],
                            'document_id'=>$documentId,'issuer'=>$issuer,'source_reference'=>$sourceReference,'signature'=>$signature,
                            'substantive_review'=>$attestationArgs[6]]);
                        $attested=$incidentHttp('attest','refund_source_attestation',['uuid'=>$uuid,'proposal_id'=>$proposalIds[$uuid],
                            'document_id'=>$documentId,'issuer'=>$issuer,'source_reference'=>$sourceReference,'signature'=>$signature,
                            'substantive_review'=>$attestationArgs[6]],$ticket,'/api/completed-cash-refund-requests/'.$uuid.'/resolution-source-attestation',
                            ['proposal_id'=>$proposalIds[$uuid],'document_id'=>$documentId,'issuer'=>$issuer,'source_reference'=>$sourceReference,
                                'signature'=>$signature,'substantive_review'=>$attestationArgs[6]]);
                        $attestationIds[$uuid]=(int)$attested['attestation_id'];
                    }
                    $batchTicket=$incidentPermit('approve','refund_batch_approval',['account_id'=>(int)$toId,
                        'proposal_ids'=>$proposalIds,'attestation_ids'=>$attestationIds,'confirmation'=>$confirmation],(string)$toId);
                    $snapshot=function() use ($ledger,$autoSubscriber,$toId,$register,$principals,$batchTicket) {
                        return ['rows'=>array_map(fn($table)=>DB::table($table)->orderBy('id')->get()->all(),[
                            'payment_refunds','transactions','treasury_postings','payment_allocation_revisions','payment_allocations','financial_posting_events','audit_events']),
                            'operations'=>DB::table('financial_posting_operations')->orderBy('operation_uuid')->get()->all(),
                            'subscriber'=>$ledger->accountBalanceMinor($autoSubscriber),
                            'cash'=>$register->inspect($principals['approve'],(int)$toId)['provisional_recorded_balance_minor'],
                            'ticket'=>DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$batchTicket))->sole()];
                    };
                    $before=$snapshot();
                    $db->setDefaultConnection($admin);
                    try {
                        DB::unprepared("CREATE TRIGGER qa_fail_second_incident BEFORE INSERT ON payment_refunds FOR EACH ROW BEGIN
                            IF NEW.disbursement_reference='QA-INCIDENT-ATOMIC-TWO' THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA second incident failure';
                            END IF; END");
                    } finally {
                        $use('runtime');
                    }
                    try {
                        try {
                            $incidents->postMixedResolution($as('approve'),(int)$toId,$proposalIds,$attestationIds,$confirmation,$incidentNow,$batchTicket);
                            $this->fail('Partial incident group committed.');
                        } catch (\DomainException $error) {
                            $this->assertSame('completed_refund_batch_permit_rejected',$error->getMessage());
                            $cause=$error;
                            while ($cause->getPrevious()!==null) $cause=$cause->getPrevious();
                            $this->assertStringContainsString('QA second incident failure',$cause->getMessage());
                        }
                        $this->assertEquals($before,$snapshot());
                        $this->assertSame(0,DB::transactionLevel());
                    } finally {
                        $db->setDefaultConnection($admin);
                        try { DB::unprepared('DROP TRIGGER IF EXISTS qa_fail_second_incident'); }
                        finally { $use('runtime'); }
                    }
                    $signedMembers=[];
                    foreach ($proposalIds as $uuid=>$proposalId) $signedMembers[]=['operation_uuid'=>$uuid,'proposal_id'=>$proposalId,'attestation_id'=>$attestationIds[$uuid]];
                    $result=$incidentHttp('approve','refund_batch_approval',['account_id'=>(int)$toId,
                        'proposal_ids'=>$proposalIds,'attestation_ids'=>$attestationIds,'confirmation'=>$confirmation],$batchTicket,
                        '/api/completed-cash-refund-settlements/settle',['account_id'=>(int)$toId,'members'=>$signedMembers,'confirmation'=>$confirmation],(string)$toId);
                    $this->assertTrue($result['registry_created']);
                    $this->assertSame(10,$result['batch']['posting_required_minor']);
                    $this->assertSame($before['subscriber']-10,$ledger->accountBalanceMinor($autoSubscriber));
                    $this->assertSame($before['cash']-10,$register->inspect($as('approve'),(int)$toId)['provisional_recorded_balance_minor']);
                    foreach ($members as $uuid=>$reference) {
                        $this->assertSame(2,DB::table('financial_posting_events')->where('operation_uuid',$uuid)->count());
                        $refund=DB::table('payment_refunds')->where('disbursement_reference',$reference)->sole();
                        $this->assertDatabaseHas('audit_events',['event'=>'financial.completed_cash_refund','entity_id'=>(string)$refund->id,
                            'actor_user_id'=>$principals['approve']->id]);
                        $this->assertDatabaseHas('treasury_postings',['payment_refund_id'=>$refund->id,'amount_minor'=>-5,'treasury_account_id'=>$toId]);
                    }
                    $this->assertNotNull(DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$batchTicket))->sole()->consumed_at);
                    $after=$snapshot();
                    $proofPeriod=(int) DB::table('financial_periods')->where('month','2027-01')->sole()->id;
                    $proofUuid=array_key_first($members);
                    $proofRefund=DB::table('payment_refunds')->where('disbursement_reference',$members[$proofUuid])->sole();
                    DB::transaction(function () use ($proofPeriod,$proofRefund,$principals,$toId,$proofUuid,$incidentDate,$confirmation): void {
                        try {
                            $stmt=DB::connection()->getPdo()->prepare('CALL financial_record_receipt_correction(?,?,?,?,?,?,?,?,?,?,?,?)');
                            try {
                                $stmt->execute([$proofPeriod,'prove_refund',$proofRefund->id,$principals['approve']->id,$toId,null,
                                    $proofUuid,null,$incidentDate,'Completed refund proof',$confirmation,now()->utc()->format('Y-m-d H:i:s')]);
                            } finally { $stmt->closeCursor(); }
                            $this->fail('Standalone completed refund proof accepted.');
                        } catch (\PDOException $error) {
                            $this->assertSame(1644,(int)$error->errorInfo[1]);
                            $this->assertSame('Receipt correction request invalid',$error->errorInfo[2]);
                        }
                    });
                    $this->assertEquals($after,$snapshot());
                    $this->assertFalse($incidents->postMixedResolution($as('approve'),(int)$toId,$proposalIds,$attestationIds,
                        $confirmation,$incidentNow)['registry_created']);
                    $this->assertEquals($after,$snapshot());

                    // Independently observed cash loss: retain the real negative
                    // variance without manufacturing a held liability.
                    $negativeOpening=array_replace($lossAccount,['code'=>'QA-ATOMIC-CASH-LOSS',
                        'name'=>'Synthetic atomic cash loss account','opening_amount'=>'9.80',
                        'opening_reference'=>'QA-ATOMIC-LOSS-OPEN','operation_uuid'=>'79000000-0000-4000-8000-000000000004']);
                    $negativeOpeningPermit=$issueOpeningFundingPermit($principals['approve'],$negativeOpening);
                    $negativeAccountId=(int)$treasury->open($as('approve'),$negativeOpening+['opening_permit'=>$negativeOpeningPermit],
                        $negativeOpening['operation_uuid'],$incidentNow)['account']['id'];
                    $lossBefore=$register->inspect($as('counter'),(int)$negativeAccountId)['provisional_recorded_balance_minor'];
                    $this->assertSame(980,$lossBefore);
                    $negative=$authorizedCount($as('counter'),(int)$negativeAccountId,'9.75','QA-ATOMIC-COUNT-LOSS',
                        'Synthetic independently observed negative cash variance');
                    $negativeId=(int)$negative['count']['id'];
                    $this->assertSame(-5,(int)$negative['count']['variance_minor']);
                    $authorizedReview($as('count_reviewer'),$negativeId,true,'Synthetic independent cash loss review');
                    $negativeUuid='79000000-0000-4000-8000-000000000003';
                    $negativeArgs=[$negativeId,'QA-ATOMIC-CASH-LOSS','confirmed_cash_loss',
                        'Synthetic independently investigated physical cash loss','Synthetic retained cash loss evidence',$negativeUuid,$incidentNow];
                    $negativeTicket=$withVerifier(fn()=>$adjuster->prepare($as('approve'),...$negativeArgs));
                    $negativeState=fn()=>[
                        'adjustments'=>DB::table('treasury_cash_adjustments')->orderBy('id')->get()->all(),
                        'postings'=>DB::table('treasury_postings')->orderBy('id')->get()->all(),
                        'liabilities'=>DB::table('treasury_held_cash_liabilities')->orderBy('id')->get()->all(),
                        'operations'=>DB::table('financial_posting_operations')->orderBy('operation_uuid')->get()->all(),
                        'events'=>DB::table('financial_posting_events')->orderBy('id')->get()->all(),
                        'audit'=>DB::table('audit_events')->orderBy('id')->get()->all(),
                        'ticket'=>DB::table('financial_operation_permits')->where('ticket_hash',hash('sha256',$negativeTicket))->sole(),
                    ];
                    $negativeBefore=$negativeState();
                    $db->setDefaultConnection($admin);
                    try {
                        DB::unprepared("CREATE TRIGGER qa_fail_cash_loss_registry BEFORE INSERT ON financial_posting_events FOR EACH ROW BEGIN
                            IF NEW.operation_uuid='79000000-0000-4000-8000-000000000003' THEN
                                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA cash loss registry failure';
                            END IF; END");
                    } finally { $use('runtime'); }
                    try {
                        try {
                            $adjuster->adjust($as('approve'),...([...$negativeArgs,$negativeTicket]));
                            $this->fail('Cash loss committed without its registry.');
                        } catch (\DomainException $error) {
                            $this->assertSame('cash_adjustment_permit_rejected',$error->getMessage());
                            $cause=$error;
                            while ($cause->getPrevious()!==null) $cause=$cause->getPrevious();
                            $this->assertStringContainsString('QA cash loss registry failure',$cause->getMessage());
                        }
                        $this->assertEquals($negativeBefore,$negativeState());
                        $this->assertSame(0,DB::transactionLevel());
                    } finally {
                        $db->setDefaultConnection($admin);
                        try { DB::unprepared('DROP TRIGGER IF EXISTS qa_fail_cash_loss_registry'); }
                        finally { $use('runtime'); }
                    }
                    $negativeResult=$adjuster->adjust($as('approve'),...([...$negativeArgs,$negativeTicket]));
                    $this->assertTrue($negativeResult['registry_created']);
                    $this->assertSame(-5,(int)$negativeResult['adjustment']['amount_minor']);
                    $this->assertArrayNotHasKey('held_liability_id',$negativeResult);
                    $this->assertSame(975,$register->inspect($as('approve'),(int)$negativeAccountId)['provisional_recorded_balance_minor']);
                    $this->assertDatabaseHas('financial_posting_events',['operation_uuid'=>$negativeUuid,'leg'=>'treasury','amount_minor'=>-5]);
                    $this->assertEquals($negativeBefore['liabilities'],$negativeState()['liabilities']);
                    $this->assertNotNull($negativeState()['ticket']->consumed_at);
                    $negativeAfter=$negativeState();
                    $this->assertFalse($adjuster->adjust($as('approve'),...$negativeArgs)['registry_created']);
                    $this->assertEquals($negativeAfter,$negativeState());

                    // The incident batch and loss adjustment occurred after the
                    // earlier January cutoff observations. A new independent
                    // physical count is mandatory; never reuse the pre-posting
                    // variance observation as evidence of final cash.
                    $this->travelTo(\Carbon\Carbon::parse('2027-01-31T20:00:00Z'));
                    foreach ([(int)$toId=>'128.15',(int)$negativeAccountId=>'9.75'] as $closingAccount=>$physicalAmount) {
                        $finalObservation=$authorizedCount($as('counter'),$closingAccount,$physicalAmount,
                            'QA-JAN-CERTIFIED-FINAL-'.$closingAccount,'Synthetic final physical cash observation after all January postings');
                        $this->assertSame(0,(int)$finalObservation['count']['variance_minor']);
                        $authorizedReview($as('count_reviewer'),(int)$finalObservation['count']['id'],true,
                            'Synthetic independent review of the final post-settlement cash observation');
                    }

                    // Step 2 & Step 3 acceptance: isolated admin review bridge gating +
                    // full real close certification on January 2027-01 via 3-worker
                    // challenge verification, FinancialCloseReadinessProofSource, and CLI.
                    $reviewOriginPrior = config('financial_candidate.admin_action_review_origin');
                    $bridgeFlagPrior = config('database.financial_admin_bridge_worker');
                    $httpWriteFlagPrior = config('database.financial_http_write_worker');
                    config([
                        'database.financial_admin_bridge_worker' => true,
                        'database.financial_http_write_worker' => false,
                        'financial_candidate.admin_action_review_origin' => 'https://review-qa.water.test',
                    ]);
                    try {
                        app('auth')->forgetGuards();
                        $webAdmin = \App\Models\User::query()->findOrFail($actor->id);
                        \Illuminate\Support\Facades\Auth::guard('web')->setUser($webAdmin);
                        $this->assertFalse(\App\Filament\Resources\VoidRequests\VoidRequestResource::canViewAny());
                        $this->assertTrue(\App\Filament\Pages\FinancialReviewDocuments::canAccess());
                    } finally {
                        app('auth')->forgetGuards();
                        config([
                            'database.financial_admin_bridge_worker' => $bridgeFlagPrior,
                            'database.financial_http_write_worker' => $httpWriteFlagPrior,
                            'financial_candidate.admin_action_review_origin' => $reviewOriginPrior,
                        ]);
                    }

                    $switchKeys = ['invoices', 'cash_receipts', 'collection_evidence', 'cash_session_lifecycle',
                        'void_api', 'subscriber_transfers', 'treasury_opening_funding', 'treasury_transfers',
                        'cash_handovers', 'refunds', 'completed_cash_refund', 'bank_fees', 'bank_evidence',
                        'cash_count_adjustments', 'late_cash_settlements', 'noncash_settlements',
                        'active_held_release', 'signed_collection_settlements', 'independent_cash_receipts'];
                    $switchPrior = [];
                    foreach ($switchKeys as $switchKey) {
                        $switchPrior['financial_candidate.'.$switchKey] = config('financial_candidate.'.$switchKey);
                    }
                    $this->travelTo(\Carbon\Carbon::parse('2027-02-01T00:00:00+03:00'));
                    $realCloseCutoff = now()->toDateTimeImmutable();
                    $closeDbPath = tempnam(sys_get_temp_dir(), 'water_real_close_');
                    $this->assertNotFalse($closeDbPath);
                    $bundlePath = tempnam(sys_get_temp_dir(), 'water_real_close_bundle_');
                    $this->assertNotFalse($bundlePath);
                    $closeStore = new \PDO('sqlite:'.$closeDbPath, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
                    $closeJournal = new \App\Services\FinancialPrivilegeChallengeJournal($closeStore);
                    $captureReal = app(\App\Services\FinancialPrivilegeEvidenceCapture::class);
                    $intentReal = app(\App\Services\FinancialClosePrivilegeIntent::class);
                    $readinessProof = app(\App\Services\FinancialCloseReadinessProofSource::class);
                    $syntheticCloseCertificationPrior = config('financial_candidate.allow_synthetic_close_certification', false);
                    config(['financial_candidate.allow_synthetic_close_certification' => false]);
                    $use('close');
                    try {
                        $januaryRow = DB::table('financial_periods')->where('scope_key', 'water')->where('month', '2027-01')->sole();
                        $januaryPeriodId = (int) $januaryRow->id;
                        $startVersion = (int) $januaryRow->version;
                        $freezeActor = \App\Models\User::query()->findOrFail($principals['document']->id);
                        $prepareActor = \App\Models\User::query()->findOrFail($principals['bytes']->id);
                        $approveActor = \App\Models\User::query()->findOrFail($principals['approve']->id);
                        $revisionSha = (string) getenv('WATER_QA_REVISION');
                        $closeTrustKeysPrior = config('financial_candidate.close_privilege_public_keys', []);
                        $realPairs = [];
                        $realKeys = [];
                        $realIdentities = [];
                        foreach (['runtime', 'review', 'close'] as $role) {
                            $realPairs[$role] = sodium_crypto_sign_keypair();
                            $realKeys[$role] = sodium_crypto_sign_publickey($realPairs[$role]);
                            $realIdentities[$role] = 'water_full_'.$role.'@%';
                        }
                        config(['financial_candidate.close_privilege_public_keys' => $realKeys]);
                        $expectedTrustKeys = $realKeys;
                        ksort($expectedTrustKeys, SORT_STRING);
                        $this->assertSame($expectedTrustKeys,
                            \App\Services\FinancialPrivilegeEvidenceBundle::configuredPublicKeys(
                                json_encode(array_map('base64_encode', $realKeys), JSON_THROW_ON_ERROR)));
                        $this->assertSame([], \App\Services\FinancialPrivilegeEvidenceBundle::configuredPublicKeys('{}'));

                        // The live close gate must reject the current diagnostic-only
                        // inventory before issuing a verifier challenge. The explicit
                        // override below is confined to this disposable QA fixture.
                        app('auth')->forgetGuards();
                        $this->actingAs($freezeActor, 'sanctum');
                        $blockedCoverageCmd = ['uuid' => '81000000-0000-4000-8000-000000000099',
                            'version' => $startVersion, 'reason' => 'Uncertified writer coverage probe'];
                        try {
                            $intentReal->context($freezeActor, $januaryPeriodId, 'freeze', $blockedCoverageCmd,
                                $realCloseCutoff, 'full_schema_real_close', $revisionSha);
                            $this->fail('Close intent was issued while writer exclusivity remained uncertified.');
                        } catch (DomainException $error) {
                            $this->assertSame('close_readiness_unverified:writer_exclusivity_unverified',
                                $error->getMessage());
                        }
                        config(['financial_candidate.allow_synthetic_close_certification' => true]);

                        $prepareBundle = function (\App\Models\User $commandActor, string $transition, array $cmd) use (
                            $use, $intentReal, $januaryPeriodId, $realCloseCutoff, $revisionSha, $closeJournal, $captureReal, $realPairs, $realIdentities, $realKeys, $bundlePath
                        ): array {
                            app('auth')->forgetGuards();
                            $this->actingAs($commandActor, 'sanctum');
                            $use('close');
                            $context = $intentReal->context($commandActor, $januaryPeriodId, $transition, $cmd,
                                $realCloseCutoff, 'full_schema_real_close', $revisionSha);
                            $context['challenge'] = $closeJournal->issue($context, time());
                            $envelopes = [];
                            foreach (['runtime', 'review', 'close'] as $role) {
                                $use($role);
                                $envelopes[] = $captureReal->capture($context['deployment'], $revisionSha,
                                    $context['challenge'], sodium_crypto_sign_secretkey($realPairs[$role]), $context['close_intent_hash']);
                            }
                            $use('close');
                            app('auth')->forgetGuards();
                            $this->actingAs($commandActor, 'sanctum');
                            // Public keys and expected identities are pinned in deployment config;
                            // the transport file carries signed observations only.
                            $bundlePayload = ['envelopes' => $envelopes];
                            file_put_contents($bundlePath, json_encode($bundlePayload, JSON_THROW_ON_ERROR));
                            return [$context, new \App\Services\FinancialClosePrivilegeVerification(
                                $intentReal, $closeJournal, 'full_schema_real_close', $revisionSha,
                                $context['challenge'], $envelopes, $realIdentities, $realKeys
                            )];
                        };

                        foreach ($switchKeys as $switchKey) {
                            config(['financial_candidate.'.$switchKey => true]);
                        }
                        // Fail closed when even one candidate switch is disabled.
                        config(['financial_candidate.signed_collection_settlements' => false]);
                        $blockedFreezeCmd = ['uuid' => '81000000-0000-4000-8000-000000000001',
                            'version' => $startVersion, 'reason' => 'Real close certification blocked check'];
                        [$blockedCtx, $blockedVerify] = $prepareBundle($freezeActor, 'freeze', $blockedFreezeCmd);
                        try {
                            (new FinancialCloseCoordinator(new FinancialClosePolicy(), $readinessProof, $blockedVerify))
                                ->execute('water', '2027-01', 'freeze', (int) $freezeActor->id, $blockedFreezeCmd, $realCloseCutoff);
                            $this->fail('Real readiness proof accepted incomplete candidate switch.');
                        } catch (DomainException $error) {
                            $this->assertSame('close_readiness_unverified:candidate_writer_switches_incomplete', $error->getMessage());
                        }
                        config(['financial_candidate.signed_collection_settlements' => true]);

                        $this->artisan('financial:close', ['action' => 'readiness', 'month' => '2027-01', '--actor' => $freezeActor->id])
                            ->assertExitCode(0);

                        $realFreezeUuid = '81000000-0000-4000-8000-000000000002';
                        $realFreezeCmd = ['uuid' => $realFreezeUuid, 'version' => $startVersion,
                            'reason' => 'Certified real January close freeze'];
                        [$freezeCtx, $freezeVerify] = $prepareBundle($freezeActor, 'freeze', $realFreezeCmd);
                        $freezeBundle = json_decode((string) file_get_contents($bundlePath), true, 512, JSON_THROW_ON_ERROR);
                        $forgedKeys = $realKeys;
                        $forgedPair = sodium_crypto_sign_keypair();
                        $forgedKeys['runtime'] = sodium_crypto_sign_publickey($forgedPair);
                        $forgedVerify = new \App\Services\FinancialClosePrivilegeVerification(
                            $intentReal, $closeJournal, 'full_schema_real_close', $revisionSha,
                            $freezeCtx['challenge'], $freezeBundle['envelopes'], $realIdentities, $forgedKeys);
                        try {
                            (new FinancialCloseCoordinator(new FinancialClosePolicy(), $readinessProof, $forgedVerify))
                                ->execute('water', '2027-01', 'freeze', (int) $freezeActor->id, $realFreezeCmd, $realCloseCutoff);
                            $this->fail('Caller-supplied close public key was accepted.');
                        } catch (DomainException $error) {
                            $this->assertSame('close_privilege_verification_rejected:close_privilege_intent_trust_root_mismatch',
                                $error->getMessage());
                        }
                        $this->assertDatabaseHas('financial_periods', ['id' => $januaryPeriodId,
                            'state' => 'OPEN', 'version' => $startVersion]);
                        $this->assertDatabaseHas('financial_scopes', ['scope_key' => 'water', 'active_freeze_uuid' => null]);

                        $frozenReal = (new FinancialCloseCoordinator(new FinancialClosePolicy(), $readinessProof, $freezeVerify))
                            ->execute('water', '2027-01', 'freeze', (int) $freezeActor->id, $realFreezeCmd, $realCloseCutoff);
                        $this->assertSame('FROZEN', $frozenReal['current_state']);

                        $use('runtime');
                        try {
                            app(FinancialWriteGate::class)->withinOpenPeriod('water', '2027-01-31',
                                new DateTimeImmutable('2027-01-31T19:00:00Z'), fn () => $this->fail('Frozen real close allowed runtime write.'));
                            $this->fail('Frozen real close did not fence runtime.');
                        } catch (DomainException $error) {
                            $this->assertSame('financial_scope_not_active', $error->getMessage());
                        }

                        $realPrepareCmd = ['uuid' => '81000000-0000-4000-8000-000000000003',
                            'version' => $startVersion + 1, 'attempt_uuid' => $realFreezeUuid];
                        [$prepareCtx, $prepareVerify] = $prepareBundle($prepareActor, 'prepare', $realPrepareCmd);
                        $preparedReal = (new FinancialCloseCoordinator(new FinancialClosePolicy(), $readinessProof, $prepareVerify))
                            ->execute('water', '2027-01', 'prepare', (int) $prepareActor->id, $realPrepareCmd, $realCloseCutoff);
                        $preparedHash = $preparedReal['result']['attempt']['prepared']['hash'];
                        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $preparedHash);

                        $realApproveUuid = '81000000-0000-4000-8000-000000000004';
                        $realApproveCmd = ['uuid' => $realApproveUuid, 'version' => $startVersion + 2,
                            'attempt_uuid' => $realFreezeUuid, 'snapshot_hash' => $preparedHash];
                        [$approveCtx, $approveVerify] = $prepareBundle($approveActor, 'approve', $realApproveCmd);
                        $approveCommand = [
                            'action' => 'approve',
                            'month' => '2027-01',
                            '--actor' => (string) $approveActor->id,
                            '--uuid' => $realApproveUuid,
                            '--attempt-uuid' => $realFreezeUuid,
                            '--snapshot-hash' => $preparedHash,
                            '--period-version' => (string) ($startVersion + 2),
                            '--deployment' => 'full_schema_real_close',
                            '--revision' => $revisionSha,
                            '--challenge' => $approveCtx['challenge'],
                            '--challenge-db' => $closeDbPath,
                            '--bundle' => $bundlePath,
                        ];
                        $trustedBundleBytes = file_get_contents($bundlePath);
                        $untrustedBundle = json_decode((string) $trustedBundleBytes, true, 512, JSON_THROW_ON_ERROR);
                        $untrustedBundle['public_keys'] = array_map('base64_encode', $realKeys);
                        $untrustedBundle['identities'] = $realIdentities;
                        file_put_contents($bundlePath, json_encode($untrustedBundle, JSON_THROW_ON_ERROR));
                        $this->artisan('financial:close', $approveCommand)->assertExitCode(1);
                        $this->assertDatabaseHas('financial_periods', ['id' => $januaryPeriodId,
                            'state' => 'FROZEN', 'version' => $startVersion + 2]);
                        file_put_contents($bundlePath, (string) $trustedBundleBytes);

                        // A valid signature bundle must not be accepted from
                        // the application tree or a group/world-readable file.
                        $commandsBeforeUnprotectedFiles = DB::table('financial_close_commands')->count();
                        $localEvidenceDirectory = storage_path('framework/testing');
                        if (! is_dir($localEvidenceDirectory)) mkdir($localEvidenceDirectory, 0700, true);

                        $localBundlePath = tempnam($localEvidenceDirectory, 'water_close_local_bundle_');
                        $this->assertNotFalse($localBundlePath);
                        file_put_contents($localBundlePath, (string) $trustedBundleBytes);
                        chmod($localBundlePath, 0600);
                        $this->artisan('financial:close', array_replace($approveCommand,
                            ['--bundle' => $localBundlePath]))->assertExitCode(1);
                        @unlink($localBundlePath);

                        $localJournalPath = tempnam($localEvidenceDirectory, 'water_close_local_journal_');
                        $this->assertNotFalse($localJournalPath);
                        chmod($localJournalPath, 0600);
                        $this->artisan('financial:close', array_replace($approveCommand,
                            ['--challenge-db' => $localJournalPath]))->assertExitCode(1);
                        @unlink($localJournalPath);

                        $sharedBundlePath = tempnam(sys_get_temp_dir(), 'water_close_shared_bundle_');
                        $this->assertNotFalse($sharedBundlePath);
                        file_put_contents($sharedBundlePath, (string) $trustedBundleBytes);
                        chmod($sharedBundlePath, 0644);
                        $this->artisan('financial:close', array_replace($approveCommand,
                            ['--bundle' => $sharedBundlePath]))->assertExitCode(1);
                        chmod($sharedBundlePath, 0600);
                        @unlink($sharedBundlePath);

                        $symlinkBundlePath = tempnam(sys_get_temp_dir(), 'water_close_symlink_bundle_');
                        $this->assertNotFalse($symlinkBundlePath);
                        @unlink($symlinkBundlePath);
                        symlink($bundlePath, $symlinkBundlePath);
                        $this->artisan('financial:close', array_replace($approveCommand,
                            ['--bundle' => $symlinkBundlePath]))->assertExitCode(1);
                        @unlink($symlinkBundlePath);

                        $sameFilePath = tempnam(sys_get_temp_dir(), 'water_close_same_file_');
                        $this->assertNotFalse($sameFilePath);
                        @unlink($sameFilePath);
                        link($bundlePath, $sameFilePath);
                        $this->artisan('financial:close', array_replace($approveCommand,
                            ['--challenge-db' => $sameFilePath]))->assertExitCode(1);
                        @unlink($sameFilePath);

                        $this->assertSame($commandsBeforeUnprotectedFiles,
                            DB::table('financial_close_commands')->count());
                        $this->assertDatabaseHas('financial_periods', ['id' => $januaryPeriodId,
                            'state' => 'FROZEN', 'version' => $startVersion + 2]);
                        $this->artisan('financial:close', $approveCommand)->assertExitCode(0);

                        $this->assertDatabaseHas('financial_periods', ['id' => $januaryPeriodId, 'state' => 'CLOSED', 'version' => $startVersion + 3]);
                        $this->assertDatabaseCount('financial_period_closures', 3);
                        $this->assertDatabaseHas('financial_scopes', ['scope_key' => 'water', 'active_freeze_uuid' => null]);

                        $this->actingAs($approveActor, 'sanctum');
                        $replayedReal = (new FinancialCloseCoordinator(new FinancialClosePolicy(), $readinessProof))
                            ->execute('water', '2027-01', 'approve', (int) $approveActor->id, $realApproveCmd, $realCloseCutoff);
                        $this->assertTrue($replayedReal['replayed']);
                        $this->assertSame('CLOSED', $replayedReal['current_state']);
                        $this->assertDatabaseCount('financial_period_closures', 3);
                    } catch (\Throwable $realCloseError) {
                        $diagSummary = '';
                        if (isset($freezeActor, $januaryPeriodId)) {
                            try {
                                $use('close');
                                $diagReport = app(\App\Services\FinancialCloseEvidenceDiagnostic::class)
                                    ->inspect($freezeActor, $januaryPeriodId, $realCloseCutoff);
                                $diagCandidate = app(\App\Services\FinancialCloseSnapshotCandidate::class)->inspect($diagReport);
                                $diagSummary = ' blockers='.json_encode($diagReport['blockers'] ?? [])
                                    .' candidate_issues='.json_encode($diagCandidate['issues'] ?? [])
                                    .' openings_issues='.json_encode($diagReport['predecessor_opening_reconciliation']['issues'] ?? [])
                                    .' cash_issues='.json_encode($diagReport['cash_period_evidence']['issues'] ?? [])
                                    .' account_movement_issues='.json_encode($diagReport['cutoff_account_movements']['issues'] ?? [])
                                    .' recoverable_issues='.json_encode($diagReport['outstanding_period_evidence']['recoverable_document_evidence']['issues'] ?? []);
                            } catch (\Throwable $diagError) {
                                $diagSummary = ' diag_error='.$diagError->getMessage();
                            }
                        }
                        if ($realCloseError instanceof \PHPUnit\Framework\ExpectationFailedException) {
                            // Preserve PHPUnit's original assertion line and expected/actual diff.
                            throw $realCloseError;
                        }
                        $this->fail($realCloseError::class.': '.$realCloseError->getMessage().' @ '.basename($realCloseError->getFile()).':'.$realCloseError->getLine().$diagSummary);
                    } finally {
                        unset($closeJournal, $closeStore);
                        @unlink($closeDbPath);
                        @unlink($bundlePath);
                        config(['financial_candidate.close_privilege_public_keys' => $closeTrustKeysPrior]);
                        config(['financial_candidate.allow_synthetic_close_certification' => $syntheticCloseCertificationPrior]);
                        config($switchPrior);
                        $use('runtime');
                        app('auth')->forgetGuards();
                    }
                } finally {
                    config($incidentPrior);
                    app('auth')->forgetGuards();
                }
            } finally {
                config(['database.financial_http_write_worker' => false]);
                app('auth')->forgetGuards();
            }
        } finally {
            $db->setDefaultConnection($admin);
            foreach (['runtime', 'review', 'close', 'reader', 'front'] as $role) $db->purge('full_'.$role);
            config($previous);
        }
    }
}
