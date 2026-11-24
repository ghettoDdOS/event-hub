<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

it('reports delivery backlog, expiry lag and unresolved financial operations without exposing stored payloads', function (): void {
    $kernel = self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $db->beginTransaction();
    try {
        $owner = $db->fetchOne(<<<'SQL'
            INSERT INTO public.identity_account (email_key, delivery_email, display_name, password_hash, locale)
            VALUES ('ops-private@example.test', 'ops-private@example.test', 'Private Display Name', 'private-hash', 'en')
            RETURNING id
            SQL);
        $order = $db->fetchOne(<<<'SQL'
            INSERT INTO public.booking_order (
                event_id, owner_id, status, currency, unit_price_minor, total_minor, participant_count,
                content_generation, event_starts_at, created_at, hold_expires_at
            ) VALUES (gen_random_uuid(), ?, 'held', 'RUB', 1000, 1000, 1, 1, now() + interval '1 day',
                now() - interval '17 minutes', now() - interval '2 minutes')
            RETURNING id
            SQL, [$owner]);
        $payment = $db->fetchOne(<<<'SQL'
            INSERT INTO public.payment_creation (
                order_id, amount_minor, currency, request_bytes, request_hash, return_url, notification_url, stage
            ) VALUES (?, 1000, 'RUB', 'provider-secret', sha256('provider-secret'::bytea),
                'https://web.example.test/return', 'https://api.example.test/webhook', 'started')
            RETURNING id
            SQL, [$order]);
        $settledOrder = $db->fetchOne(<<<'SQL'
            INSERT INTO public.booking_order (
                event_id, owner_id, status, currency, unit_price_minor, total_minor, participant_count,
                content_generation, event_starts_at, created_at, hold_expires_at, confirmed_at
            ) VALUES (gen_random_uuid(), ?, 'confirmed', 'RUB', 1000, 1000, 1, 1,
                statement_timestamp() + interval '1 day', statement_timestamp(), statement_timestamp() + interval '900 seconds', statement_timestamp())
            RETURNING id
            SQL, [$owner]);
        $settled = $db->fetchAssociative(<<<'SQL'
            INSERT INTO public.payment_creation (
                order_id, amount_minor, currency, request_bytes, request_hash, return_url, notification_url, stage, provider_id, provider_status
            ) VALUES (?, 1000, 'RUB', 'settled-payment', sha256('settled-payment'::bytea),
                'https://web.example.test/return', 'https://api.example.test/webhook', 'verified', gen_random_uuid(), 'succeeded')
            RETURNING id, provider_id
            SQL, [$settledOrder]);
        $refund = $db->fetchOne(<<<'SQL'
            INSERT INTO public.payment_refund (
                payment_id, provider_payment_id, reason, cause_id, amount_minor, request_bytes, request_hash, stage
            ) VALUES (?, ?, 'compensation', ?, 1000, 'private-refund-request', sha256('private-refund-request'::bytea), 'started')
            RETURNING id
            SQL, [$settled['id'], $settled['provider_id'], $settledOrder]);
        $db->executeStatement(<<<'SQL'
            INSERT INTO public.command_receipt (actor_id, operation, idempotency_key, request_digest, result_id, result_status, created_at)
            VALUES (?, 'booking.create', 'private-receipt-key', sha256('receipt'::bytea), ?, 201, now() - interval '90 days')
            SQL, [$owner, $order]);
        $db->executeStatement(<<<'SQL'
            INSERT INTO public.operations_audit (target_id, action, subject, result, request_id, created_at)
            VALUES (?, 'identity.role.grant', 'organizer', 'applied', 'private-audit-request', now() - interval '90 days')
            SQL, [$owner]);
        $intent = $db->fetchOne(<<<'SQL'
            INSERT INTO public.background_outbox (intent_key, message_type, schema_version, reference_id, error_code)
            VALUES ('private-intent-key', 'payment.create', 1, ?, 'amqp_confirm_timeout') RETURNING id
            SQL, [$payment]);
        $db->executeStatement(<<<'SQL'
            INSERT INTO public.background_delivery (consumer, intent_id, stage, attempts, error_code)
            VALUES ('private-consumer-label', ?, 'retry_wait', 1, 'external_outcome_unknown'),
                   ('private-consumer-label', gen_random_uuid(), 'failure_reported', 1, 'raw-provider-secret'),
                   ('private-consumer-label', gen_random_uuid(), 'completed', 1, NULL)
            SQL, [$intent]);
        $command = new CommandTester((new Application($kernel))->find('app:operations:status'));
        expect($command->execute([]))->toBe(0);
        $output = $command->getDisplay();
        $status = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        expect($status['background']['unpublished'])->toBeGreaterThanOrEqual(1)
            ->and($status['background']['retryWaiting'])->toBeGreaterThanOrEqual(1)
            ->and($status['background']['failureReported'])->toBeGreaterThanOrEqual(1)
            ->and($status['background']['lastCompletedAt'])->toBeString()
            ->and($status['background']['reasonCounts']['external_outcome_unknown'])->toBeGreaterThanOrEqual(1)
            ->and($status['background']['reasonCounts']['other'])->toBeGreaterThanOrEqual(1)
            ->and($status['booking']['expiryLagSeconds'])->toBeGreaterThanOrEqual(120)
            ->and($status['finance']['unresolvedPayments'])->toBeGreaterThanOrEqual(1)
            ->and($status['finance']['unresolvedRefunds'])->toBeGreaterThanOrEqual(1)
            ->and($output)->not->toContain('ops-private@', 'Private Display Name', 'private-hash', 'provider-secret', 'private-intent-key', 'private-consumer-label', 'private-refund-request', $order, $payment, $refund, $intent);

        $directory = sys_get_temp_dir().'/eventhub-ops-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $oldJournal = $directory.'/eventhub-2000-01-01.jsonl';
        $todayJournal = $directory.'/eventhub-'.gmdate('Y-m-d').'.jsonl';
        $env = [
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'API_TECHNICAL_LOG_DIR' => $directory,
            'API_TECHNICAL_LOG_RETENTION_DAYS' => '30',
        ];
        try {
            file_put_contents($oldJournal, "{}\n");
            $http = new Process([PHP_BINARY, '-r', <<<'PHP'
                require 'vendor/autoload.php';
                $kernel = new App\Kernel('prod', false);
                $request = Symfony\Component\HttpFoundation\Request::create('/missing?token=private-query', server: [
                    'HTTP_X_REQUEST_ID' => 'ops-prod-request',
                    'HTTP_AUTHORIZATION' => 'Bearer private-header',
                ]);
                exit(404 === $kernel->handle($request)->getStatusCode() ? 0 : 1);
                PHP], dirname(__DIR__, 2), $env, timeout: 10);
            $http->mustRun();
            $journal = (string) file_get_contents($todayJournal);
            expect($journal)->toContain('api_request_failed', 'ops-prod-request')
                ->not->toContain('private-query', 'private-header');
            expect(fileperms($todayJournal) & 0777)->toBe(0600);

            $cleanup = new Process([PHP_BINARY, 'bin/console', 'app:operations:logs-cleanup', '--no-interaction'], dirname(__DIR__, 2), $env, timeout: 10);
            $cleanup->mustRun();
            expect(trim($cleanup->getOutput()))->toBe('{"removed":1}')
                ->and(is_file($oldJournal))->toBeFalse()
                ->and(is_file($todayJournal))->toBeTrue()
                ->and($db->fetchOne('SELECT provider_id FROM public.payment_creation WHERE id = ?', [$settled['id']]))->toBe($settled['provider_id'])
                ->and($db->fetchOne('SELECT stage FROM public.payment_refund WHERE id = ?', [$refund]))->toBe('started')
                ->and($db->fetchOne("SELECT result_id FROM public.command_receipt WHERE idempotency_key = 'private-receipt-key'"))->toBe($order)
                ->and($db->fetchOne("SELECT target_id FROM public.operations_audit WHERE request_id = 'private-audit-request'"))->toBe($owner);
        } finally {
            foreach ([$oldJournal, $todayJournal] as $journal) {
                if (is_file($journal)) {
                    unlink($journal);
                }
            }
            rmdir($directory);
        }
    } finally {
        $db->rollBack();
    }
});
