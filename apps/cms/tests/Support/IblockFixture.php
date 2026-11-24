<?php

declare(strict_types=1);

namespace EventHub\Content\Tests\Support;

use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;

final class IblockFixture
{
    public int $iblockId = 0;
    public int $propertyId = 0;
    private string $typeId = '';
    private array $handlers = [];

    public static function run(callable $test, int $storageVersion = 1): void
    {
        $fixture = new self();
        try {
            $fixture->create($storageVersion);
            $test($fixture);
        } finally {
            $fixture->close();
        }
    }

    public function element(string $name = 'Original'): int
    {
        $element = new \CIBlockElement();
        $id = $element->Add([
            'IBLOCK_ID' => $this->iblockId,
            'NAME' => $name,
            'ACTIVE' => 'Y',
            'PROPERTY_VALUES' => ['GATE_VALUE' => 'initial'],
        ]);
        if (!$id) {
            throw new \RuntimeException('Compatibility fixture element could not be created');
        }

        return (int) $id;
    }

    public function value(int $elementId): string
    {
        $property = \CIBlockElement::GetProperty(
            $this->iblockId,
            $elementId,
            [],
            ['CODE' => 'GATE_VALUE'],
        )->Fetch();

        return (string) $property['VALUE'];
    }

    public function handle(string $event, callable $callback): void
    {
        $this->handlers[] = [
            $event,
            EventManager::getInstance()->addEventHandlerCompatible('iblock', $event, $callback),
        ];
    }

    private function create(int $storageVersion): void
    {
        Cms::boot();
        if (!Loader::includeModule('iblock')) {
            throw new \RuntimeException('Compatibility gate requires the installed iblock module');
        }
        $typeId = 'eh_gate_' . bin2hex(random_bytes(6));
        $type = new \CIBlockType();
        if (!$type->Add([
            'ID' => $typeId,
            'SECTIONS' => 'N',
            'IN_RSS' => 'N',
            'LANG' => ['ru' => ['NAME' => 'Compatibility fixture'], 'en' => ['NAME' => 'Compatibility fixture']],
        ])) {
            throw new \RuntimeException('Compatibility fixture type could not be created');
        }
        $this->typeId = $typeId;
        $order = 'sort';
        $direction = 'asc';
        $site = \CSite::GetList($order, $direction)->Fetch();
        $iblock = new \CIBlock();
        $this->iblockId = (int) $iblock->Add([
            'IBLOCK_TYPE_ID' => $this->typeId,
            'CODE' => $this->typeId,
            'NAME' => 'Compatibility fixture',
            'SITE_ID' => $site['LID'],
            'VERSION' => $storageVersion,
            'GROUP_ID' => [1 => 'X', 2 => 'R'],
        ]);
        if (!$this->iblockId) {
            throw new \RuntimeException('Compatibility fixture infoblock could not be created');
        }
        $property = new \CIBlockProperty();
        $this->propertyId = (int) $property->Add([
            'IBLOCK_ID' => $this->iblockId,
            'NAME' => 'Compatibility value',
            'CODE' => 'GATE_VALUE',
            'PROPERTY_TYPE' => 'S',
            'MULTIPLE' => 'N',
            'ACTIVE' => 'Y',
        ]);
        if (!$this->propertyId) {
            throw new \RuntimeException('Compatibility fixture property could not be created');
        }
    }

    private function close(): void
    {
        foreach ($this->handlers as [$event, $handler]) {
            EventManager::getInstance()->removeEventHandler('iblock', $event, $handler);
        }
        if ($this->iblockId && !\CIBlock::Delete($this->iblockId)) {
            throw new \RuntimeException('Compatibility fixture infoblock cleanup failed');
        }
        if ($this->typeId !== '' && !\CIBlockType::Delete($this->typeId)) {
            throw new \RuntimeException('Compatibility fixture type cleanup failed');
        }
    }
}
