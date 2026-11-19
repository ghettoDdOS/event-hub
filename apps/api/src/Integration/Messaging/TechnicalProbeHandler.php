<?php

declare(strict_types=1);

namespace App\Integration\Messaging;

use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(fromTransport: 'technical')]
final readonly class TechnicalProbeHandler
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function __invoke(TechnicalProbe $message): void
    {
        $this->logger->warning('technical_probe_handled', ['probe' => $message->marker]);
    }
}
