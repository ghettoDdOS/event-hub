<?php

declare(strict_types=1);

namespace App\Shared\Http;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class ProblemHttpException extends HttpException
{
    /**
     * @param array<string, mixed>  $publicExtensions safe response fields only; never include input or exception text
     * @param array<string, string> $headers
     */
    public function __construct(
        int $status,
        public readonly string $publicCode,
        public readonly array $publicExtensions = [],
        array $headers = [],
    ) {
        parent::__construct($status, headers: $headers);
    }
}
