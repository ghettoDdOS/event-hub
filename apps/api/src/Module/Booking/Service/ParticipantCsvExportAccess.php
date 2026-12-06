<?php

declare(strict_types=1);

namespace App\Module\Booking\Service;

use App\Integration\Cms\CurrentOrganizerAssignments;
use App\Module\Booking\DTO\BookingRejected;
use App\Module\Identity\AccountPrincipal;
use App\Module\Identity\Service\AccountAccess;
use Doctrine\DBAL\Connection;

final readonly class ParticipantCsvExportAccess
{
    public function __construct(private Connection $db, private AccountAccess $accounts, private CurrentOrganizerAssignments $assignments)
    {
    }

    public function authorize(AccountPrincipal $actor, string $eventId): void
    {
        $current = $this->accounts->current($actor->id, $actor->credentialVersion)
            ?? throw new BookingRejected('AUTHENTICATION_REQUIRED');
        $roles = $current->getRoles();
        if (\in_array('ROLE_ADMIN', $roles, true)) {
            return;
        }
        if (!\in_array('ROLE_ORGANIZER', $roles, true)) {
            throw new BookingRejected('ORGANIZATIONAL_ACCESS_REQUIRED');
        }
        $assigned = $this->assignments->includes($eventId, $current->id);
        if (true !== $assigned) {
            throw new BookingRejected(null === $assigned ? 'CMS_ASSIGNMENT_UNAVAILABLE' : 'ORGANIZATIONAL_ACCESS_REQUIRED');
        }
    }

    public function authorizeOwner(string $actorId, string $eventId): void
    {
        $version = $this->db->fetchOne('SELECT credential_version FROM public.identity_account WHERE id = ? AND active', [$actorId]);
        $actor = \is_int($version) ? $this->accounts->current($actorId, $version) : null;
        if (null === $actor) {
            throw new BookingRejected('AUTHENTICATION_REQUIRED');
        }
        $this->authorize($actor, $eventId);
    }
}
