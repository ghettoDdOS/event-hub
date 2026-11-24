<?php

declare(strict_types=1);

namespace EventHub\Content;

final class ServiceProblem extends \DomainException
{
    public function __construct(public readonly int $status, public readonly string $problemCode)
    {
        parent::__construct('CMS service request refused');
    }
}
