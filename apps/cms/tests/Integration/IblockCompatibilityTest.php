<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\ModuleManager;
use EventHub\Content\Tests\Support\Cms;
use EventHub\Content\Tests\Support\IblockFixture;

beforeAll(fn() => Cms::boot());

it('has transactional storage for the content tables used by the snapshot reader', function (): void {
    IblockFixture::run(function (IblockFixture $fixture): void {
        $fixture->element();
        $tables = Application::getConnection()->query(
            "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND (TABLE_NAME IN ('b_iblock', 'b_iblock_element', 'b_iblock_property',
                   'b_iblock_element_property', 'b_file')
                   OR TABLE_NAME IN ('b_iblock_element_prop_s{$fixture->iblockId}',
                       'b_iblock_element_prop_m{$fixture->iblockId}'))",
        )->fetchAll();
        expect(ModuleManager::getVersion('main'))->toBe('26.150.0')
            ->and($tables)->toHaveCount(7);
        foreach ($tables as $table) {
            expect($table['ENGINE'])->toBe('InnoDB', $table['TABLE_NAME']);
        }
    }, 2);
});

it('can veto combined field and property updates before either is saved', function (int $storageVersion): void {
    IblockFixture::run(function (IblockFixture $fixture): void {
        $id = $fixture->element();
        $fixture->handle('OnBeforeIBlockElementUpdate', static function (array &$fields) use ($id): bool {
            if ((int) $fields['ID'] === $id) {
                $GLOBALS['APPLICATION']->ThrowException('Compatibility update denied');

                return false;
            }

            return true;
        });
        $element = new CIBlockElement();
        expect($element->Update($id, [
            'NAME' => 'Changed',
            'PROPERTY_VALUES' => ['GATE_VALUE' => 'changed'],
        ]))->toBeFalse()
            ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Original')
            ->and($fixture->value($id))->toBe('initial');
    }, $storageVersion);
})->with([1, 2]);

it('checks the veto for each element of a bulk update', function (): void {
    IblockFixture::run(function (IblockFixture $fixture): void {
        $first = $fixture->element('First');
        $second = $fixture->element('Second');
        $fixture->handle('OnBeforeIBlockElementUpdate', static function (array &$fields) use ($second): bool {
            if ((int) $fields['ID'] === $second) {
                $GLOBALS['APPLICATION']->ThrowException('Compatibility bulk update denied');

                return false;
            }

            return true;
        });
        $element = new CIBlockElement();
        expect($element->Update($first, ['NAME' => 'Allowed']))->toBeTrue()
            ->and($element->Update($second, ['NAME' => 'Denied']))->toBeFalse()
            ->and(CIBlockElement::GetByID($first)->Fetch()['NAME'])->toBe('Allowed')
            ->and(CIBlockElement::GetByID($second)->Fetch()['NAME'])->toBe('Second');
    });
});

it('does not treat false from a direct property event as a validation veto', function (
    int $storageVersion,
    string $setter,
    string $event,
): void {
    IblockFixture::run(function (IblockFixture $fixture) use ($setter, $event): void {
        $id = $fixture->element();
        $fixture->handle($event, static fn(): bool => false);
        if ($setter === 'SetPropertyValuesEx') {
            CIBlockElement::SetPropertyValuesEx($id, $fixture->iblockId, ['GATE_VALUE' => 'changed']);
        } else {
            CIBlockElement::SetPropertyValues($id, $fixture->iblockId, 'changed', 'GATE_VALUE');
        }
        expect($fixture->value($id))->toBe('changed');
    }, $storageVersion);
})->with([
    [1, 'SetPropertyValues', 'OnIBlockElementSetPropertyValues'],
    [2, 'SetPropertyValues', 'OnIBlockElementSetPropertyValues'],
    [1, 'SetPropertyValuesEx', 'OnIBlockElementSetPropertyValuesEx'],
    [2, 'SetPropertyValuesEx', 'OnIBlockElementSetPropertyValuesEx'],
]);

it('can stop a direct property mutation with an exception before its value changes', function (
    int $storageVersion,
    string $setter,
    string $event,
): void {
    IblockFixture::run(function (IblockFixture $fixture) use ($setter, $event): void {
        $id = $fixture->element();
        $fixture->handle($event, static function (int $elementId) use ($id): void {
            if ($elementId === $id) {
                throw new DomainException('Compatibility property write denied');
            }
        });
        $write = static function () use ($setter, $fixture, $id): void {
            if ($setter === 'SetPropertyValuesEx') {
                CIBlockElement::SetPropertyValuesEx($id, $fixture->iblockId, ['GATE_VALUE' => 'changed']);
            } else {
                CIBlockElement::SetPropertyValues($id, $fixture->iblockId, 'changed', 'GATE_VALUE');
            }
        };
        expect($write)->toThrow(DomainException::class, 'Compatibility property write denied')
            ->and($fixture->value($id))->toBe('initial');
    }, $storageVersion);
})->with([
    [1, 'SetPropertyValues', 'OnIBlockElementSetPropertyValues'],
    [2, 'SetPropertyValues', 'OnIBlockElementSetPropertyValues'],
    [1, 'SetPropertyValuesEx', 'OnIBlockElementSetPropertyValuesEx'],
    [2, 'SetPropertyValuesEx', 'OnIBlockElementSetPropertyValuesEx'],
]);

it('vetoes selected element deletes without removing their properties', function (): void {
    IblockFixture::run(function (IblockFixture $fixture): void {
        $allowed = $fixture->element('Allowed');
        $protected = $fixture->element('Protected');
        $fixture->handle('OnBeforeIBlockElementDelete', static function (int $id) use ($protected): bool {
            if ($id === $protected) {
                $GLOBALS['APPLICATION']->ThrowException('Compatibility delete denied');

                return false;
            }

            return true;
        });
        expect(CIBlockElement::Delete($allowed))->toBeTrue()
            ->and(CIBlockElement::Delete($protected))->toBeFalse()
            ->and(CIBlockElement::GetByID($allowed)->Fetch())->toBeFalse()
            ->and($fixture->value($protected))->toBe('initial');
    });
});

it('vetoes deletion of the infoblock before its elements are removed', function (): void {
    IblockFixture::run(function (IblockFixture $fixture): void {
        $id = $fixture->element();
        $fixture->handle('OnBeforeIBlockDelete', static function (int $iblockId) use ($fixture): bool {
            if ($iblockId === $fixture->iblockId) {
                $GLOBALS['APPLICATION']->ThrowException('Compatibility infoblock delete denied');

                return false;
            }

            return true;
        });
        expect(CIBlock::Delete($fixture->iblockId))->toBeFalse()
            ->and(CIBlockElement::GetByID($id)->Fetch()['NAME'])->toBe('Original')
            ->and($fixture->value($id))->toBe('initial');
    });
});
