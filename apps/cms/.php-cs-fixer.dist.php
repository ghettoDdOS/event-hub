<?php

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__.'/local', __DIR__.'/bootstrap', __DIR__.'/tests', __DIR__.'/public', __DIR__.'/research'])
    ->exclude(['Fixtures', 'sprint.migration'])
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRules(['@PER-CS2.0' => true])
    ->setFinder($finder);
