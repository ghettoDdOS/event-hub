<?php

declare(strict_types=1);

namespace App\Module\Content;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class SnapshotConsumer
{
    public function __construct(
        #[Autowire(service: 'cms.client')] private HttpClientInterface $client,
        private SnapshotSchema $schema,
        #[Autowire('%env(CMS_READ_KEY)%')] private string $key,
        private float $seconds = 5.0,
        private int $maxBytes = 33554432,
        #[Autowire('%env(CMS_API_URL)%')] private string $origin = 'https://cms.example.test',
    ) {
    }

    public function load(): VerifiedSnapshot
    {
        $deadline = hrtime(true) + (int) ($this->seconds * 1e9);
        $bytesLeft = $this->maxBytes;
        $stream = tmpfile();
        if (false === $stream) {
            throw new SyncFailure('staging_unavailable');
        }
        try {
            SnapshotSchema::require('' !== $this->key && !preg_match('/[\r\n]/', $this->key));
            SnapshotSchema::require(false !== filter_var($this->origin, FILTER_VALIDATE_URL)
                && (bool) preg_match('/^https:\/\/[^\/?#@]+\/?$/D', $this->origin));
            $manifest = $this->schema->manifest($this->read('POST', '/internal/content/v1/snapshots', [], $deadline, $bytesLeft, 1048576));
            $kinds = [];
            $previous = '';
            $order = ['city' => '0', 'topic' => '1', 'venue' => '2', 'speaker' => '3', 'event' => '4'];
            foreach ($manifest['pages'] as $page) {
                $bytes = $this->read('GET', '/internal/content/v1/snapshots/'.$manifest['snapshotId'].'/pages/'.$page['index'],
                    ['X-Snapshot-Token' => $manifest['token']], $deadline, $bytesLeft, 4194304);
                SnapshotSchema::require(hash_equals($page['sha256'], hash('sha256', $bytes)));
                foreach ($this->schema->page($bytes, $page['itemCount']) as $document) {
                    $kind = SnapshotSchema::text($document['kind']);
                    $id = SnapshotSchema::uuid($document['id']);
                    $sort = $order[$kind].$id;
                    SnapshotSchema::require($sort > $previous && !isset($kinds[$id]));
                    $previous = $sort;
                    $kinds[$id] = $kind;
                    $line = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
                    if (fwrite($stream, $line) !== strlen($line)) {
                        throw new SyncFailure('staging_unavailable');
                    }
                    $this->budget($deadline, $bytesLeft);
                }
            }
            SnapshotSchema::require(count($kinds) === $manifest['totalItems'] && strtotime($manifest['expiresAt']) > time());
            $snapshot = new VerifiedSnapshot($manifest['snapshotId'], $manifest['checksum'], $manifest['createdAt'], $stream, $deadline);
            $used = [];
            foreach ($snapshot->documents() as $document) {
                $references = match ($document['kind']) {
                    'venue' => ['city' => [$document['cityId']]],
                    'event' => ['venue' => [$document['venueId']], 'speaker' => SnapshotSchema::list($document['speakerIds']), 'topic' => SnapshotSchema::list($document['topicIds'])],
                    default => [],
                };
                foreach ($references as $kind => $ids) {
                    foreach ($ids as $id) {
                        $id = SnapshotSchema::uuid($id);
                        SnapshotSchema::require(($kinds[$id] ?? null) === $kind);
                        $used[$id] = true;
                    }
                }
                $this->budget($deadline, $bytesLeft);
            }
            foreach ($kinds as $id => $kind) {
                SnapshotSchema::require('event' === $kind || isset($used[$id]));
            }

            return $snapshot;
        } catch (SyncFailure $e) {
            fclose($stream);
            throw $e;
        } catch (\JsonException|\ValueError $e) {
            fclose($stream);
            throw new SyncFailure();
        } catch (\Throwable $e) {
            fclose($stream);
            throw new SyncFailure('upstream_unavailable');
        }
    }

    /** @param array<string, string> $headers */
    private function read(string $method, string $path, array $headers, int $deadline, int &$bytesLeft, int $limit): string
    {
        $this->budget($deadline, $bytesLeft);
        $remaining = ($deadline - hrtime(true)) / 1e9;
        $options = ['headers' => $headers + ['Authorization' => 'Bearer '.$this->key, 'Accept' => 'application/json'],
            'buffer' => false, 'max_redirects' => 0, 'timeout' => min(2.0, $remaining), 'max_duration' => $remaining];
        if ('POST' === $method) {
            $options['json'] = ['pageSize' => 100];
        }
        $response = $this->client->request($method, rtrim($this->origin, '/').$path, $options);
        try {
            if (200 !== $response->getStatusCode()) {
                throw new SyncFailure('upstream_unavailable');
            }
            SnapshotSchema::require(1 === preg_match('/^application\/json(?:;|$)/i', $response->getHeaders(false)['content-type'][0] ?? ''));
            $body = '';
            foreach ($this->client->stream($response, max(0.001, ($deadline - hrtime(true)) / 1e9)) as $chunk) {
                if ($chunk->isTimeout()) {
                    throw new SyncFailure('budget_exceeded');
                }
                $part = $chunk->getContent();
                $bytesLeft -= strlen($part);
                $this->budget($deadline, $bytesLeft);
                if (strlen($body) + strlen($part) > $limit) {
                    throw new SyncFailure('budget_exceeded');
                }
                $body .= $part;
            }

            return $body;
        } finally {
            $response->cancel();
        }
    }

    private function budget(int $deadline, int $bytesLeft): void
    {
        if (hrtime(true) >= $deadline || $bytesLeft < 0) {
            throw new SyncFailure('budget_exceeded');
        }
    }
}
