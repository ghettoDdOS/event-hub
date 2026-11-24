<?php

declare(strict_types=1);

namespace App\Module\Background\Service;

use App\Integration\Messaging\BackgroundAmqp;
use App\Integration\Messaging\PublishOutcome;
use App\Module\Background\DTO\OutboxClaim;
use App\Module\Background\Repository\Outbox;

final readonly class Relay
{
    public function __construct(private Outbox $outbox, private BackgroundAmqp $amqp)
    {
    }

    public function publish(OutboxClaim $claim): bool
    {
        if (!$this->outbox->ownsClaim($claim)) {
            return false;
        }

        $outcome = $this->amqp->publish($claim);
        if (PublishOutcome::Confirmed !== $outcome) {
            $this->outbox->recordPublishError($claim, $outcome->value);

            return false;
        }

        return $this->outbox->markPublished($claim);
    }
}
