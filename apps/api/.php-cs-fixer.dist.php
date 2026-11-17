<?php

declare(strict_types=1);

return (new PhpCsFixer\Config())
    ->setRules(['@Symfony' => true, 'declare_strict_types' => true])
    ->setRiskyAllowed(true)
    ->setFinder((new PhpCsFixer\Finder())
        ->in([__DIR__.'/src', __DIR__.'/config', __DIR__.'/migrations', __DIR__.'/tests', __DIR__.'/tooling', __DIR__.'/public'])
        ->exclude('Fixtures')
        ->notPath('reference.php')
        ->append([__DIR__.'/bin/console', __FILE__]));
