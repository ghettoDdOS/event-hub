<?php

declare(strict_types=1);

use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\ContentProcess;
use EventHub\Content\Tests\Support\ContentFixture;
use EventHub\Content\Tests\Support\ContentMigrationFixture;
use EventHub\Content\Tests\Support\IblockFixture;
use EventHub\Content\ContentLock;
use Sprint\Migration\VersionManager;

beforeAll(fn() => Cms::boot());

it('rejects first acquisition in raw or native transactions without disturbing their snapshots or savepoints', function (string $begin, string $rollback): void {
    $process = new ContentProcess();
    try {
        expect($process->command(['action' => $begin])['ok'])->toBeTrue()
            ->and($process->command(['action' => 'snapshot'])['ok'])->toBeTrue()
            ->and($process->command(['action' => 'savepoint'])['ok'])->toBeTrue()
            ->and($process->command(['action' => 'acquire'])['ok'])->toBeFalse()
            ->and($process->command(['action' => 'release-savepoint'])['ok'])->toBeTrue()
            ->and($process->command(['action' => $rollback])['ok'])->toBeTrue()
            ->and($process->command(['action' => 'acquire'])['ok'])->toBeTrue()
            ->and($process->command(['action' => 'finish'])['ok'])->toBeTrue();
    } finally {
        $process->close();
    }
})->with([
    'native' => ['begin', 'rollback'],
    'raw SQL' => ['raw-begin', 'raw-rollback'],
]);

it('keeps one session lock through outer commit or rollback until the owning connection really closes', function (string $end): void {
    $first = new ContentProcess();
    $second = new ContentProcess();
    $run = static function (ContentProcess $process, string $action, array $extra = []): array {
        $process->send(['action' => $action] + $extra);
        expect($process->read())->toBe(['entered' => $action]);

        return $process->read();
    };
    try {
        expect($run($first, 'acquire')['ok'])->toBeTrue()
            ->and($run($first, 'acquire')['ok'])->toBeTrue()
            ->and($run($first, 'begin')['ok'])->toBeTrue();
        $second->send(['action' => 'acquire']);
        expect($second->read())->toBe(['entered' => 'acquire']);
        $second->awaitLockWait();
        expect($second->waiting())->toBeTrue()
            ->and($second->waiting())->toBeTrue();
        expect($run($first, $end)['ok'])->toBeTrue()
            ->and($second->waiting())->toBeTrue()
            ->and($run($first, 'finish')['ok'])->toBeTrue()
            ->and($second->read()['ok'])->toBeTrue()
            ->and($run($second, 'finish')['ok'])->toBeTrue();
    } finally {
        $first->close();
        $second->close();
    }
})->with(['commit', 'rollback']);

it('fails closed for autocommit zero and lost connection ownership', function (): void {
    $process = new ContentProcess();
    $run = static function (string $action) use ($process): array {
        $process->send(['action' => $action]);
        expect($process->read())->toBe(['entered' => $action]);

        return $process->read();
    };
    try {
        expect($run('autocommit-off')['ok'])->toBeTrue()
            ->and($run('acquire')['ok'])->toBeFalse()
            ->and($run('autocommit-on')['ok'])->toBeTrue()
            ->and($run('acquire')['ok'])->toBeTrue()
            ->and($run('disconnect')['ok'])->toBeTrue()
            ->and($run('acquire')['ok'])->toBeFalse();
    } finally {
        $process->close();
    }
});

it('serializes native mutations after classification and refuses stale external transactions without partial writes', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $fixture = ContentFixture::graph();
        ContentLock::finish();
        $owner = new ContentProcess();
        $writer = new ContentProcess();
        try {
            expect($owner->command(['action' => 'acquire'])['ok'])->toBeTrue();
            $writer->send(['action' => 'update', 'id' => $fixture['event'], 'fields' => ['NAME' => 'Serialized editor change']]);
            expect($writer->read())->toBe(['entered' => 'update']);
            $writer->awaitLockWait();
            expect($writer->waiting())->toBeTrue()
                ->and($writer->waiting())->toBeTrue()
                ->and(CIBlockElement::GetByID($fixture['event'])->Fetch()['NAME'])->toBe('Same name');
            expect($owner->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and($writer->read())->toBe(['ok' => true, 'result' => true])
                ->and($writer->command(['action' => 'finish'])['ok'])->toBeTrue()
                ->and(CIBlockElement::GetByID($fixture['event'])->Fetch()['NAME'])->toBe('Serialized editor change');
            expect($writer->command(['action' => 'begin'])['ok'])->toBeTrue()
                ->and($writer->command(['action' => 'snapshot'])['ok'])->toBeTrue()
                ->and($writer->command(['action' => 'update', 'id' => $fixture['event'], 'fields' => ['NAME' => 'Forbidden stale change']])['result'])->toBeFalse()
                ->and($writer->command(['action' => 'rollback'])['ok'])->toBeTrue()
                ->and(CIBlockElement::GetByID($fixture['event'])->Fetch()['NAME'])->toBe('Serialized editor change');
        } finally {
            $owner->close();
            $writer->close();
        }
    });
});

it('does not accumulate recursive named lock references on repeated native entry', function (): void {
    $process = new ContentProcess();
    try {
        expect($process->command(['action' => 'acquire'])['ok'])->toBeTrue()
            ->and($process->command(['action' => 'acquire'])['ok'])->toBeTrue()
            ->and($process->command(['action' => 'release-once'])['result'])->toBe('1')
            ->and($process->command(['action' => 'lock-owner'])['result'])->toBeNull()
            ->and($process->command(['action' => 'acquire'])['ok'])->toBeFalse();
    } finally {
        $process->close();
    }
});

it('turns a broken native connection into a safe domain refusal at every lock boundary', function (string $method): void {
    $process = new ContentProcess();
    try {
        if ($method === 'finish') {
            expect($process->command(['action' => 'acquire'])['ok'])->toBeTrue();
        }
        expect($process->command(['action' => 'broken-connection', 'method' => $method]))
            ->toBe(['ok' => false, 'error' => DomainException::class]);
    } finally {
        $process->close();
    }
})->with(['acquire', 'requireIdle', 'finish']);

it('fails a timed out native write without changing fields while leaving foreign writes and read-only content available', function (): void {
    ContentMigrationFixture::run(function (VersionManager $manager): void {
        CModule::CreateModuleObject('eventhub.content')->DoInstall();
        expect($manager->startMigration(ContentMigrationFixture::VERSION))->toBeTrue()
            ->and($manager->startMigration(ContentMigrationFixture::PRICE_VERSION))->toBeTrue();
        $f = ContentFixture::graph();
        IblockFixture::run(function (IblockFixture $foreign) use ($f): void {
            $id = $foreign->element('Foreign content');
            ContentLock::finish();
            $owner = new ContentProcess();
            $writer = new ContentProcess();
            $other = new ContentProcess();
            try {
                expect($owner->command(['action' => 'acquire'])['ok'])->toBeTrue();
                $writer->send(['action' => 'update', 'id' => $f['event'], 'fields' => ['NAME' => 'Timed out change']]);
                expect($writer->read())->toBe(['entered' => 'update']);
                $writer->awaitLockWait();
                expect($other->command(['action' => 'update', 'id' => $id, 'fields' => ['NAME' => 'Foreign edit']])['result'])->toBeTrue()
                    ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Foreign edit')
                    ->and(CIBlockElement::GetByID($f['event'])->Fetch()['NAME'])->toBe('Same name')
                    ->and($writer->read(7))->toBe(['ok' => true, 'result' => false])
                    ->and(CIBlockElement::GetByID($f['event'])->Fetch()['NAME'])->toBe('Same name')
                    ->and($owner->command(['action' => 'finish'])['ok'])->toBeTrue();
            } finally {
                $owner->close();
                $writer->close();
                $other->close();
            }
        });
    });
});
