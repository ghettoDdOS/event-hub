<?php

declare(strict_types=1);

namespace App\Module\Content;

final class GenerationChanged extends \DomainException
{
    public function __construct()
    {
        parent::__construct('The accepted content generation changed.');
    }
}
