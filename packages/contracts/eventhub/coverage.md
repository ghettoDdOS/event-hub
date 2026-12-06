# Покрытие технического API

Источники: `openspec/changes/archive/2026-11-19-setup-contract-codegen` (proposal/design/spec),
design scaffold-backend/scaffold-web основного checkout от 2026-11-17;
явные решения пользователя об OAS 3.1 и проверке по статусу. Wire-решения
нового технического API авторены в source OpenAPI в рамках этого change.
Backend подтвердил wire-согласование; реальный client smoke выполнен
и записан в `openspec/changes/archive/2026-11-19-setup-contract-codegen/verification.md`.
Окончательное подтверждение web и общая quality-интеграция ещё ожидаются.

Target — JSON Pointer временного JSON bundle `eventhub@v1`.

| Requirement | Source                                  | Target                                                         | Status          | Reason                                                                                          |
| ----------- | --------------------------------------- | -------------------------------------------------------------- | --------------- | ----------------------------------------------------------------------------------------------- |
| TECH-001    | User OAS 3.1 decision; design           | #/openapi                                                      | represented     | Exact tested version 3.1.1                                                                      |
| TECH-002    | design minimal technical API            | #/paths/~1health~1live/get                                     | represented     | Liveness                                                                                        |
| TECH-003    | design minimal technical API            | #/paths/~1health~1ready/get                                    | represented     | Readiness                                                                                       |
| TECH-004    | design CSRF context                     | #/paths/~1api~1csrf/get                                        | represented     | Session context                                                                                 |
| TECH-005    | backend session design/config           | #/components/securitySchemes/session                           | represented     | Named cookie                                                                                    |
| TECH-006    | design no-store                         | #/paths/~1api~1csrf/get/responses/200/headers/Cache-Control    | represented     | Required no-store directive with safe companions                                                |
| TECH-007    | design RFC 9457 extensions              | #/components/schemas/Problem                                   | represented     | Shared problem schema                                                                           |
| TECH-008    | design request correlation              | #/paths/~1health~1ready/get/responses/200/headers/X-Request-ID | represented     | Required safe ID                                                                                |
| TECH-009    | backend readiness design                | #/paths/~1health~1ready/get/responses/503                      | represented     | Safe failure                                                                                    |
| TECH-010    | backend session/CORS/CSRF design        | #/info/description                                             | documented-only | Runtime cookie attributes, exact origin and CSRF enforcement require backend/browser acceptance |
| TECH-011    | design liveness no session/dependencies | #/paths/~1health~1live/get/description                         | documented-only | Runtime behavior requires backend smoke                                                         |
| TECH-012    | design bounded readiness checks         | #/paths/~1health~1ready/get/description                        | documented-only | Bounds/dependency checks require backend integration                                            |

Нет unknown/conflict в авторенном contract scope. Эта coverage-таблица сама
по себе не доказывает runtime acceptance. Payload/path tables здесь не дублируются; source OpenAPI —
единственный wire-контракт. Структура YAML проверяется Redocly, schema unit tests
для повторения OpenAPI не создаются.

## Закрытый Справочник Организаторов

Добавлен по задаче 1.4 change `add-bitrix-content-module`. Это контракт будущей
интеграции с IAM, не реализованный справочник. Технические операции и browser
session/CSRF не изменены. Target — JSON Pointer bundle `eventhub@v1`.

| Requirement | Source                            | Target                                                     | Status          | Reason                                                     |
| ----------- | --------------------------------- | ---------------------------------------------------------- | --------------- | ---------------------------------------------------------- |
| IAM-CMS-001 | integration: выбор устойчивого ID | #/paths/~1internal~1cms~1v1~1organizers/get                | represented     | Ограниченный поиск действующих организаторов               |
| IAM-CMS-002 | integration: текущая роль         | #/paths/~1internal~1cms~1v1~1organizers~1{organizerId}/get | represented     | Проверка выбранного аккаунта, без e-mail inference         |
| IAM-CMS-003 | design: раздельные credentials    | #/components/securitySchemes/cmsOrganizerDirectory         | represented     | Service-only полномочия, не browser auth                   |
| IAM-CMS-004 | integration: минимизация данных   | #/components/schemas/Organizer                             | represented     | Только данные выбора, без участников или системных мутаций |
| IAM-CMS-005 | design: ограниченный поиск        | #/components/schemas/OrganizerSearch                       | represented     | Продолжение не заменяет проверку текущей роли              |
| IAM-CMS-006 | integration: отказ при сбое IAM   | #/paths/~1internal~1cms~1v1~1organizers/get/responses/503  | represented     | Нет разрешающего fixture или stale fallback                |
| IAM-CMS-007 | design: изоляция browser          | #/info/description                                         | documented-only | Runtime CORS, TLS и журналирование проверяются отдельно    |

### Требуемый Публичный Интерфейс IAM

Будущий backend receiver должен зависеть от публичного интерфейса модуля IAM,
не от его таблиц или внутренних repositories. Интерфейс обеспечивает:

- Поиск действующих организаторов по имени или точному устойчивому ID,
  с ограниченной выдачей и стабильным продолжением.
- Проверку конкретного устойчивого ID с текущим состоянием аккаунта и ролью
  организатора. Отзыв роли должен учитываться следующим запросом.
- Возврат только устойчивого ID и отображаемого имени; e-mail не используется
  для автоматической привязки и не раскрывается справочником.
- Различение недоступности IAM и отсутствия подходящего аккаунта внутри
  backend, с безопасным отображением в ошибки исходного OpenAPI.
- Ограниченное время выполнения и отсутствие выдачи ролей, создания аккаунтов,
  SSO или доступа к участникам через этот read-интерфейс.

PHP-интерфейс IAM:
[`OrganizerDirectory`](../../../apps/api/src/Module/Identity/OrganizerDirectory.php),
методы `search` и `verify`. Он проверен на выделенном PostgreSQL.
Наличие PHP-интерфейса, OpenAPI, generated типов или fixture не закрывает
сквозную интеграционную приёмку.

CMS consumer этого контракта проверяется `OrganizerDirectoryTest` через
certificate-verified HTTPS fixture: ограниченный поиск, exact opaque identity,
минимальный ответ, текущий отзыв, несовместимый ответ и deadline.
`OrganizerAssignmentsTest`, `OrganizerPermissionsTest` и
`OrganizerAdminHttpTest` проверяют локальную привязку и действия CMS без выдачи
системных ролей. Это доказательство границы CMS adapter, не реализация
EventHub endpoint или публичного интерфейса IAM. Фактические результаты
находятся в `openspec/changes/add-bitrix-content-module/verification.md`.

## Оформление И Чтение Заказа

Задача 4.1 change `add-eventhub-business-api`: `event-booking`, D3–D7 и D13.

| Requirement                                                                    | Target                                                                                 | Status      |
| ------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------- | ----------- |
| Групповое оформление с проверенным адресом, текущей ценой и ключом намерения   | `#/paths/~1api~1orders/post`                                                           | represented |
| Неизменный результат повтора, бесплатное подтверждение и срочная платная бронь | `#/paths/~1api~1orders/post/responses/201`                                             | represented |
| Новая цена без заказа и ограничение суммы одним платежом                       | `#/paths/~1api~1orders/post/responses/409`, `#/paths/~1api~1orders/post/responses/422` | represented |
| Приватный доступ оформляющего, актуальные сроки и действия                     | `#/paths/~1api~1orders~1{orderId}/get`                                                 | represented |

Клиентские тесты проверяют generated schemas и status-aware transport.
Они не доказывают работу Symfony endpoint, PostgreSQL-транзакции,
применение новых условий Content, выделение мест или вызов шлюза.

## Каталог И Остатки

Задача 5.1 change `add-eventhub-business-api`: `event-catalog` и D14.

| Requirement                                                                         | Target                                               |
| ----------------------------------------------------------------------------------- | ---------------------------------------------------- |
| Один принятый снимок, язык, поиск, venue-local даты и scoped cursor                 | `#/paths/~1api~1events/get`                          |
| Локализованные связанные документы и безопасный withdrawn stub                      | `#/paths/~1api~1events~1{eventId}/get/responses/200` |
| Остаток и правила открытия по серверному времени без резервирования                 | `#/paths/~1api~1events~1{eventId}~1availability/get` |
| Неизвестный UUID отличается от снятой публикации; персональные ответы не кешируются | `#/paths/~1api~1events~1{eventId}/get/responses`     |

Generated types и schemas проверены на границах ввода и выдачи. Контракт не
подтверждает наличие Symfony routes, корректность SQL-фильтров или обновление Web.

## Подготовка Платежа И Callback

Задача 6.1 change `add-eventhub-business-api`: `order-payments`, D8–D9.

| Requirement                                                                          | Target                                          |
| ------------------------------------------------------------------------------------ | ----------------------------------------------- |
| Подготовка и исход платежа доступны только владельцу без запуска новой попытки       | `#/paths/~1api~1orders~1{orderId}~1payment/get` |
| Подписанный callback с полями провайдера, durable acknowledgement и collision policy | `#/paths/~1webhooks~1gateway/post`              |

Тело callback ссылается на Notification schema платёжного двойника, не
дублирует её. Подпись, byte limit, идемпотентность приёма и порядок переходов
проверяются отдельно в HTTP и сквозных тестах API.

## Отмена Регистраций

Задача 7.1 change `add-eventhub-business-api`: `registration-cancellation`
и D11. `#/paths/~1api~1orders~1{orderId}~1cancellations/post` фиксирует
полную и выборочную отмену с текущими полномочиями и ключом намерения.
Ответ `200` описывает уже освобождённые места и исходное решение о возврате,
но не подтверждает поступление денег. Транспорт клиента проверяет точный
статус ответа и не повторяет запрос автоматически. Runtime отмены и
финансовый worker учитываются отдельно.

## Личные И Организационные Кабинеты

Задача 9.1 change `add-eventhub-business-api`: `participant-workspaces` и D15.
Личные списки разделены между `#/paths/~1api~1me~1orders/get` и
`#/paths/~1api~1me~1registrations/get`. Вторая проекция не включает цену
заказа, данные плательщика, соседние записи или платёжный URL.
`#/paths/~1api~1events~1{eventId}~1participants/get` задаёт фильтр и
предупреждение о вместимости; cursor не заменяет проверку назначения.
`#/paths/~1api~1admin~1operations~1{operationId}/get` даёт действующему
администратору локальную стадию и ограниченную историю доставок операции
без персональных данных и ответов провайдера.
`#/paths/~1api~1admin~1operations~1{operationId}~1retry/post` принимает только
повтор исходной операции. Все ответы персональные, без кеширования и индексации.
CSV и ручные финансовые или регистрационные изменения не представлены.
Это описание контракта, не приёмка Symfony и private CMS authorization.

Задача 1.1 change `add-eventhub-web-workspaces` добавляет
`#/paths/~1api~1workspace~1events/get`: текущие назначения проверяются на
каждой странице, администратор читает принятую модель независимо от CMS.
`#/paths/~1api~1orders~1{orderId}~1cancellation-previews/post` описывает
расчёт без побочных эффектов и раскрытие суммы только оформляющему.
Существующий `cancelBookingOrder` принимает необязательное подтверждение:
при несовпадении условий команда не изменяет заказ, а принятый повтор
возвращает исходный результат. Серверное поведение проверяется отдельно.
