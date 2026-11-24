<?php

declare(strict_types=1);

namespace App\Integration\Mail;

use Symfony\Component\Mailer\Exception\ExceptionInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

final class NotificationSmtp
{
    public static function create(#[\SensitiveParameter] string $dsn): EsmtpTransport
    {
        // Do not attach the framework dispatcher/profiler or a wire logger to proof messages.
        try {
            $transport = Transport::fromDsn($dsn);
        } catch (ExceptionInterface) {
            throw new \InvalidArgumentException('Invalid notification SMTP configuration.');
        }
        if (!$transport instanceof EsmtpTransport || !($stream = $transport->getStream()) instanceof SocketStream) {
            throw new \InvalidArgumentException('Notifications require a direct SMTP transport.');
        }
        $stream->setTimeout(10.0);

        return $transport;
    }
}
