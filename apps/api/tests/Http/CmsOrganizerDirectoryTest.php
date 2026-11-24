<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

const CMS_DIRECTORY_PATH = 'https://api.eventhub.example.test/internal/cms/v1/organizers';
const CMS_DIRECTORY_TEST_KEY = 'fixture-directory-key-for-api-http-tests';
const CMS_DIRECTORY_TEST_ID = 'c9a80000-0000-4000-8000-000000000001';

function cmsDirectoryRequest(KernelBrowser $client, string $suffix, ?string $key = CMS_DIRECTORY_TEST_KEY): Response
{
    $server = ['HTTP_X_REQUEST_ID' => 'test-cms-directory', 'HTTP_COOKIE' => 'eventhub_session=browser-only'];
    if (null !== $key) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$key;
    }
    $client->request('GET', CMS_DIRECTORY_PATH.$suffix, server: $server);
    $response = $client->getResponse();
    expect($response->headers->get('X-Request-ID'))->toBe('test-cms-directory')
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();

    return $response;
}

function cmsDirectoryProblem(Response $response, int $status, string $code): void
{
    expect($response->getStatusCode())->toBe($status)
        ->and($response->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and(json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR))
        ->toMatchArray(['status' => $status, 'code' => $code, 'requestId' => 'test-cms-directory']);
}

beforeEach(function (): void {
    $_ENV['CMS_ORGANIZER_DIRECTORY_KEY'] = $_SERVER['CMS_ORGANIZER_DIRECTORY_KEY'] = CMS_DIRECTORY_TEST_KEY;
});

afterEach(function (): void {
    unset($_ENV['CMS_ORGANIZER_DIRECTORY_KEY'], $_SERVER['CMS_ORGANIZER_DIRECTORY_KEY']);
});

it('requires the receiver-specific Bearer on both routes without a browser cookie fallback', function (): void {
    $client = self::createClient();
    foreach (['?query=current', '/'.CMS_DIRECTORY_TEST_ID] as $path) {
        foreach ([null, 'fixture-content-read-key-for-api-http-tests'] as $credential) {
            $response = cmsDirectoryRequest($client, $path, $credential);
            cmsDirectoryProblem($response, 401, 'SERVICE_AUTH_REQUIRED');
            expect($response->headers->get('WWW-Authenticate'))->toBe('Bearer');
        }
    }
});

it('accepts a previous key only during rotation and rejects the opposite-direction key', function (): void {
    $previous = 'fixture-directory-previous-key-in-rotation';
    $previousEnv = $_ENV;
    $previousServer = $_SERVER;
    try {
        $_ENV['CMS_ORGANIZER_DIRECTORY_PREVIOUS_KEY'] = $_SERVER['CMS_ORGANIZER_DIRECTORY_PREVIOUS_KEY'] = $previous;
        $client = self::createClient();
        expect(cmsDirectoryRequest($client, '?query=current', $previous)->getStatusCode())->toBe(200);
        $_ENV['CMS_READ_KEY'] = $_SERVER['CMS_READ_KEY'] = $previous;
        cmsDirectoryProblem(cmsDirectoryRequest($client, '?query=current', $previous), 401, 'SERVICE_AUTH_REQUIRED');
        $_ENV['CMS_READ_KEY'] = $_SERVER['CMS_READ_KEY'] = '';
        $_ENV['CMS_ORGANIZER_DIRECTORY_KEY'] = $_SERVER['CMS_ORGANIZER_DIRECTORY_KEY'] = '';
        cmsDirectoryProblem(cmsDirectoryRequest($client, '?query=current', $previous), 401, 'SERVICE_AUTH_REQUIRED');
    } finally {
        $_ENV = $previousEnv;
        $_SERVER = $previousServer;
    }
});

it('returns minimal live data and stops returning an organizer immediately after revocation', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $id = CMS_DIRECTORY_TEST_ID;
    $db->executeStatement(<<<'SQL'
        INSERT INTO identity_account (id, email_key, delivery_email, display_name, password_hash, locale, email_verified_at)
        VALUES (?, 'private@directory-http.example.test', 'private@directory-http.example.test', 'Current CMS Organizer', 'fixture', 'en', statement_timestamp())
        SQL, [$id]);
    try {
        $db->executeStatement("INSERT INTO identity_account_role (account_id, role) VALUES (?, 'organizer')", [$id]);
        $expected = ['id' => $id, 'displayName' => 'Current CMS Organizer'];
        $verify = cmsDirectoryRequest($client, '/'.$id);
        expect($verify->getStatusCode())->toBe(200)
            ->and($verify->headers->get('Content-Type'))->toBe('application/json')
            ->and(json_decode($verify->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
        $search = cmsDirectoryRequest($client, '?query='.$id.'&pageSize=1');
        expect($search->getStatusCode())->toBe(200)
            ->and(json_decode($search->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['items' => [$expected], 'nextCursor' => null]);
        cmsDirectoryProblem(cmsDirectoryRequest($client, '/'.strtoupper($id)), 404, 'ORGANIZER_NOT_AVAILABLE');

        $db->executeStatement("DELETE FROM identity_account_role WHERE account_id = ? AND role = 'organizer'", [$id]);
        cmsDirectoryProblem(cmsDirectoryRequest($client, '/'.$id), 404, 'ORGANIZER_NOT_AVAILABLE');
        $empty = cmsDirectoryRequest($client, '?query='.$id);
        expect($empty->getStatusCode())->toBe(200)
            ->and(json_decode($empty->getContent(), true, flags: JSON_THROW_ON_ERROR))->toBe(['items' => [], 'nextCursor' => null]);
    } finally {
        $db->executeStatement('DELETE FROM identity_account_role WHERE account_id = ?', [$id]);
        $db->executeStatement('DELETE FROM identity_account WHERE id = ?', [$id]);
    }
});

it('distinguishes unknown opaque IDs from a bounded unavailable directory', function (): void {
    $client = self::createClient();
    $db = self::getContainer()->get(Connection::class);
    $unknown = '/'.rawurlencode('opaque:Организатор/id%2F');
    cmsDirectoryProblem(cmsDirectoryRequest($client, $unknown), 404, 'ORGANIZER_NOT_AVAILABLE');
    $holder = DriverManager::getConnection($db->getParams());
    $holder->beginTransaction();
    try {
        $holder->executeStatement('LOCK TABLE public.identity_account IN ACCESS EXCLUSIVE MODE');
        foreach ([$unknown, '?query=unknown'] as $path) {
            $start = hrtime(true);
            cmsDirectoryProblem(cmsDirectoryRequest($client, $path), 503, 'ORGANIZER_DIRECTORY_UNAVAILABLE');
            expect(hrtime(true) - $start)->toBeLessThan(2_000_000_000);
        }
    } finally {
        $holder->rollBack();
        $holder->close();
    }
});

it('rejects malformed parameters and tells the caller to restart an invalid continuation', function (): void {
    $client = self::createClient();
    foreach (['', '?query=a', '?query[]=name', '?query=name&pageSize=51', '?query=name&unknown=1',
        '?query=name&query=other', '?query=name&query.name=other', '?query=name&cursor=!', '/bad%20id', '/opaque?other=1',
    ] as $path) {
        cmsDirectoryProblem(cmsDirectoryRequest($client, $path), 400, 'INVALID_REQUEST');
    }
    cmsDirectoryProblem(cmsDirectoryRequest($client, '?query=name&cursor=unusable'), 410, 'CURSOR_EXPIRED');
});
