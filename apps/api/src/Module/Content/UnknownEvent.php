<?php

declare(strict_types=1);

namespace App\Module\Content;

final class UnknownEvent extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Unknown event.');
    }
}
