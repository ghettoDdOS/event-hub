<?php

declare(strict_types=1);

use App\Tests\Support\LocalHttpServer;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Process\Process;

it('shares context across processes without holding the session lock during a slow external request', function (): void {
    self::bootKernel();
    $db = self::getContainer()->get(Connection::class);
    $first = new LocalHttpServer('public/index.php');
    $second = new LocalHttpServer('public/index.php');
    $upstream = new LocalHttpServer('tests/Support/delayed-upstream.php');
    $pending = null;
    $ids = [];
    $http = HttpClient::create(['timeout' => 5, 'max_duration' => 8]);
    try {
        $context = $http->request('GET', $first->origin.'/api/csrf');
        $token = $context->toArray()['token'];
        $cookie = Cookie::fromString($context->getHeaders()['set-cookie'][0]);
        $ids[] = $cookie->getValue();
        $cookieHeader = 'eventhub_session='.$cookie->getValue();
        $pending = new Process([PHP_BINARY, 'tests/Support/http-request.php'], dirname(__DIR__, 2), [
            'PROBE_URL' => $first->origin.'/_test/session/slow?'.http_build_query(['upstream' => $upstream->origin]),
            'PROBE_COOKIE' => $cookieHeader,
            'PROBE_TOKEN' => $token,
        ]);
        $pending->setTimeout(12);
        $pending->start();
        $deadline = microtime(true) + 5;
        do {
            $data = $db->fetchOne("SELECT convert_from(sess_data, 'UTF8') FROM sessions WHERE sess_id = ?", [$cookie->getValue()]);
            if (is_string($data) && str_contains($data, 'inflight')) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline && $pending->isRunning());
        if (!$pending->isRunning() && 0 !== $pending->getExitCode()) {
            throw new RuntimeException('Concurrent request failed: '.$pending->getErrorOutput());
        }
        expect($data)->toBeString()->toContain('inflight');
        expect($pending->isRunning())->toBeTrue();
        $start = microtime(true);
        $headers = ['Cookie' => $cookieHeader, 'Origin' => 'https://eventhub.example.test', 'X-CSRF-Token' => $token];
        foreach ([$second->origin, $second->origin] as $origin) {
            expect($http->request('POST', $origin.'/_test/session', ['headers' => $headers])->getStatusCode())->toBe(200);
        }
        expect(microtime(true) - $start)->toBeLessThan(1.5);
        expect($pending->isRunning())->toBeTrue();
        expect($pending->wait())->toBe(0);
        foreach ([$first->origin, $second->origin] as $origin) {
            expect($http->request('GET', $origin.'/_test/session', ['headers' => ['Cookie' => $cookieHeader]])->toArray())->toBe(['value' => 2]);
        }
        $guest = $http->request('GET', $second->origin.'/api/csrf');
        $guest->toArray();
        $guestCookie = Cookie::fromString($guest->getHeaders()['set-cookie'][0]);
        $ids[] = $guestCookie->getValue();
        expect($guestCookie->getValue())->not->toBe($cookie->getValue());
        expect($http->request('GET', $first->origin.'/_test/session', ['headers' => ['Cookie' => 'eventhub_session='.$guestCookie->getValue()]])->toArray())->toBe(['value' => 0]);
    } finally {
        $pending?->stop();
        $first->stop();
        $second->stop();
        $upstream->stop();
        foreach ($ids as $id) {
            $db->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [$id]);
        }
    }
});
