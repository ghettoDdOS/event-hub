<?php

declare(strict_types=1);

it('boots the real Symfony kernel and provides Doctrine', function (): void {
    self::bootKernel();

    expect(self::getContainer()->get(Doctrine\ORM\EntityManagerInterface::class))
        ->toBeInstanceOf(Doctrine\ORM\EntityManagerInterface::class);
});
