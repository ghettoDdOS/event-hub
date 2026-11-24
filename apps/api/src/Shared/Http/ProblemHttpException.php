<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class ProblemHttpException extends HttpException
{
    /** @param array<string, mixed> $publicExtensions Safe response fields only; never include input or exception text. */
    public function __construct(
        int $status,
        public readonly string $publicCode,
        public readonly array $publicExtensions = [],
    ) {
        parent::__construct($status);
    }
}
