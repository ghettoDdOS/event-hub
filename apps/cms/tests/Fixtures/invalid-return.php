<?php

declare(strict_types=1);

namespace EventHub\Cms\AnalysisFixture;

// Intentionally invalid, outside production analysis paths: proves PHPStan detects own-code errors.
function invalidReturn(): int
{
    return 'wrong type';
}
