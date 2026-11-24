<?php

declare(strict_types=1);

namespace App\Module\Background\DTO;

final readonly class OutboxClaim
{
    public function __construct(
        public string $id,
        public string $messageType,
        public int $schemaVersion,
        public string $referenceId,
        public string $leaseOwner,
        public int $fencingToken,
        public ?string $deliveryIntentId = null,
    ) {
    }
}
