<?php

declare(strict_types=1);

pest()->extend(Symfony\Bundle\FrameworkBundle\Test\KernelTestCase::class)->in('Integration');
pest()->extend(Symfony\Bundle\FrameworkBundle\Test\WebTestCase::class)->in('Http');
