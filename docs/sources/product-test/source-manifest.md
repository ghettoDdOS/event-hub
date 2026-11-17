# Происхождение исходников

Источник: `/home/user/Work/product-test`, проверен 17 ноября 2026 года.
Основание: реестр решений в пакете планирования. Внешний каталог нужен только
при первоначальном переносе, не при сборке или запуске проверок.

Хеши ниже относятся к исходным файлам на момент переноса, а не к текущим
файлам репозитория. Перенесённые JS, задание и README форматируются общим
`oxfmt`; побайтовое совпадение с источником не требуется. У трёх приложений
также заменён импорт `./common` на `../../../packages/mock-support/common.js`.
Новый `.env.example` дополняет исходный пример адресами и настройками упаковки.

```json
{
  "source": "/home/user/Work/product-test",
  "verified": "2026-11-17",
  "files": [
    {
      "source": "ТЗ для кандидата.md",
      "destination": "docs/sources/product-test/assignment.md",
      "sha256": "096023f5bc8ab09eed503f8ae9784271adb5147dd8fffdca6110965d23e514c8"
    },
    {
      "source": "README.md",
      "destination": "docs/sources/product-test/README.md",
      "sha256": "607c95865d489e7161308c58ceb8a1be5f6ee809d8e6814531f0d3f67a1080b1"
    },
    {
      "source": "doubles/src/common.js",
      "destination": "packages/mock-support/common.js",
      "sha256": "445061a86790b6c52ec11ee5e7173e5809df9a17c4769014a0c31eba1fc22b0d"
    },
    {
      "source": "doubles/src/gateway.js",
      "destination": "apps/payment-gateway/src/gateway.js",
      "sha256": "0737ed494e962f42e03ea7b58b9f0cc070c37719e6724313b3b18c4212ace447"
    },
    {
      "source": "doubles/src/partner.js",
      "destination": "apps/partner-api/src/partner.js",
      "sha256": "5452eb1a01d056349cf3507866c6bf7cde314e6598ae8c6df7fa6cc200fc0447"
    },
    {
      "source": "doubles/src/mail-chaos.js",
      "destination": "apps/mail-chaos/src/mail-chaos.js",
      "sha256": "08da24d80a1ee8f22e57b870aac3cdb1d9692632389bd83a956cdb9ea9f133f0"
    },
    {
      "source": ".env.example",
      "destination": null,
      "sha256": "61832b1a9d7e0c8d1587e6992b1884db14c5c177ae37b67a117090e75983c48f"
    },
    {
      "source": "toxiproxy/toxiproxy.json",
      "destination": "infra/docker/toxiproxy/toxiproxy.json",
      "sha256": "db1bd7419c824b1c492fefc4c70b427ef85838558262b4adf2b90d840ca5cf1f"
    }
  ]
}
```
