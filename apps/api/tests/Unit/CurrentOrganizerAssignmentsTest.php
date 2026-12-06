<?php

declare(strict_types=1);

use App\Integration\Cms\CurrentOrganizerAssignments;
use App\Shared\Logging\RedactionProcessor;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

it('links the API request to a distinct CMS request without forwarding browser data or logging private data', function (int $status, ?bool $expected, string $code): void {
    $eventId = 'c65a5b2c-d755-4691-8e3f-422ffa2101d0';
    $organizerId = 'private-organizer';
    $key = 'fixture-private-cms-assignment-read-key';
    $request = Request::create('/api/events/'.$eventId.'/participants?cursor=private-query', server: [
        'HTTP_COOKIE' => 'eventhub_session=private-session',
        'HTTP_AUTHORIZATION' => 'Bearer private-browser-credential',
    ]);
    $request->attributes->set('requestId', 'web-request-42');
    $stack = new RequestStack();
    $stack->push($request);
    $handler = new TestHandler();
    $logger = new Logger('test', [$handler], [new RedactionProcessor($stack)]);
    $mock = new MockResponse(json_encode([
        'eventId' => $eventId,
        'organizerIds' => [$organizerId],
        'checkedAt' => '2026-12-04T10:00:00Z',
    ], JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type: application/json']]);
    $assignments = new CurrentOrganizerAssignments(new MockHttpClient($mock), 'https://cms.example.test', $key, null, null, $logger);

    expect($assignments->includes($eventId, $organizerId))->toBe($expected);
    $headers = $mock->getRequestOptions()['headers'];
    $outgoingId = array_values(preg_grep('/\AX-Request-ID: [0-9a-f]{32}\z/i', $headers));
    expect($outgoingId)->toHaveCount(1)
        ->and($mock->getRequestUrl())->toBe('https://cms.example.test/internal/content/v1/events/'.$eventId.'/organizers')
        ->and($headers)->toContain('Authorization: Bearer '.$key);
    foreach (['private-session', 'private-browser-credential', 'private-query', 'web-request-42'] as $private) {
        expect(implode("\n", $headers))->not->toContain($private);
    }

    $records = $handler->getRecords();
    expect($records)->toHaveCount(1)
        ->and($records[0]->message)->toBe('cms_assignment_checked')
        ->and($records[0]->context)->toMatchArray([
            'requestId' => 'web-request-42',
            'cmsRequestId' => substr($outgoingId[0], strlen('X-Request-ID: ')),
            'code' => $code,
        ]);
    expect(json_encode($records, JSON_THROW_ON_ERROR))
        ->not->toContain($key, $eventId, $organizerId, 'private-session', 'private-browser-credential', 'private-query');
})->with([
    'assigned' => [200, true, 'assigned'],
    'unavailable' => [503, null, 'unavailable'],
]);
