<?php

declare(strict_types=1);

namespace App\Module\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Current minimal organizer data for service adapters, not a durable authorization grant.
 *
 * @phpstan-type Organizer array{id: string, displayName: string}
 */
final readonly class OrganizerDirectory
{
    public function __construct(
        private Connection $db,
        #[Autowire('%kernel.secret%')] #[\SensitiveParameter] private string $secret,
    ) {
    }

    /** @return array{items: list<Organizer>, nextCursor: ?string} */
    public function search(string $query, int $limit = 20, ?string $cursor = null): array
    {
        if ($limit < 1 || $limit > 50 || 1 !== preg_match('/\A[^\x00]{2,128}\z/us', $query) || 1 !== preg_match('/\S/u', $query)) {
            throw new \InvalidArgumentException('Invalid organizer search.');
        }
        $after = null === $cursor ? null : $this->readCursor($query, $cursor);
        $items = $this->read(<<<'SQL'
            SELECT a.id::text AS id, a.display_name
            FROM public.identity_account a JOIN public.identity_account_role role ON role.account_id = a.id
            WHERE a.active AND role.role = 'organizer'
                AND (CAST(? AS uuid) IS NULL OR a.id > CAST(? AS uuid))
                AND (a.id::text COLLATE "C" = ? OR strpos(lower(a.display_name), lower(?)) > 0)
            ORDER BY a.id LIMIT ?
            SQL, [$after, $after, $query, $query, $limit + 1], [4 => ParameterType::INTEGER]);

        return [
            'items' => array_slice($items, 0, $limit),
            'nextCursor' => \count($items) > $limit ? $this->cursor($query, $items[$limit - 1]['id']) : null,
        ];
    }

    /** @return Organizer|null */
    public function verify(string $organizerId): ?array
    {
        if (1 !== preg_match('/\A[^\s\x00]{1,128}\z/u', $organizerId)) {
            throw new \InvalidArgumentException('Invalid organizer identifier.');
        }

        // The external ID stays a string. Casting it as UUID would fold or reject valid opaque input.
        return $this->read(<<<'SQL'
            SELECT a.id::text AS id, a.display_name
            FROM public.identity_account a JOIN public.identity_account_role role ON role.account_id = a.id
            WHERE a.id::text COLLATE "C" = ? AND a.active AND role.role = 'organizer'
            LIMIT 1
            SQL, [$organizerId])[0] ?? null;
    }

    private function cursor(string $query, string $after): string
    {
        return $after.'_'.hash_hmac('sha256', "organizer-directory:v1\0".$query."\0".$after, $this->secret);
    }

    private function readCursor(string $query, string $cursor): string
    {
        if (101 !== \strlen($cursor) || 1 !== preg_match('/\A('.AccountId::PATTERN.')_[a-f0-9]{64}\z/', $cursor, $matches)
            || !hash_equals($this->cursor($query, $matches[1]), $cursor)) {
            throw new InvalidOrganizerCursor();
        }

        return $matches[1];
    }

    /**
     * @param list<int|string|null>                  $parameters
     * @param array<non-negative-int, ParameterType> $types
     *
     * @return list<Organizer>
     */
    private function read(string $sql, array $parameters, array $types = []): array
    {
        if ($this->db->isTransactionActive()) {
            throw new \LogicException('The organizer directory requires an independent read.');
        }
        try {
            return $this->db->transactional(static function (Connection $db) use ($sql, $parameters, $types): array {
                $db->executeStatement("SET LOCAL lock_timeout = '500ms'");
                $db->executeStatement("SET LOCAL statement_timeout = '1200ms'");
                $items = [];
                foreach ($db->fetchAllAssociative($sql, $parameters, $types) as $row) {
                    if (!\is_string($row['id']) || !\is_string($row['display_name'])) {
                        throw new OrganizerDirectoryUnavailable();
                    }
                    $items[] = ['id' => $row['id'], 'displayName' => $row['display_name']];
                }

                return $items;
            });
        } catch (DatabaseException) {
            throw new OrganizerDirectoryUnavailable();
        }
    }
}
