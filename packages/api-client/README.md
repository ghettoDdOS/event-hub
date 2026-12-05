# @eventhub/api-client

Из каталога пакета:

```sh
bun run generate
bun run generate:check
bun run typecheck
bun run test:unit
bun run fmt:check
```

Зависимости устанавливаются `bun install --frozen-lockfile` из корня worktree.
`generate` сначала валидирует OpenAPI, затем запускает Kubb v5 и oxfmt.
`src/generated/` целиком принадлежит генератору, включая `.kubb/`; его output
хранится в git. Менять его вручную нельзя. Конфиг очищает только эту зону.
`src/transport/`, scripts и tests написаны вручную и генерацией не затрагиваются.

`generate:check` генерирует и форматирует во временном каталоге ОС, сравнивает
полный список и байты файлов, включая новые untracked и скрытую `.kubb/`.
Рабочие файлы не перезаписываются; временный каталог удаляется и при отказе.
Проверка не зависит от состояния git index или наличия dirty worktree.

## Использование

```ts
import { createBrowserClient, createServerClient, ApiClientError } from "@eventhub/api-client";

const browser = createBrowserClient({ baseURL: publicApiOrigin });
const controller = new AbortController();
const context = await browser.getCsrfContext({ signal: controller.signal });
await browser.getReadiness({ csrfToken: context.token });

// Создавать в контексте текущего серверного запроса.
const server = createServerClient({
  baseURL: internalApiOrigin,
  cookieHeader: currentRequest.headers.get("cookie") ?? undefined,
  fetch: (request) => fetch(request),
});
await server.getLiveness();
```

`baseURL` — HTTP(S) origin без пути, query, fragment и URL credentials.
Browser client задаёт `credentials: include`; server client — `omit` и
передаёт только `eventhub_session` из входного Cookie. Другие cookie
отбрасываются; дубли разрешённой cookie отвергаются. Не передавайте весь набор
входных заголовков как `headers`. Cookie через общие заголовки запрещена.
Переданный fetch должен соблюдать Request, в частности signal и redirect.
Автоматические redirects запрещены, финальный чужой origin также отвергается.
Все запросы используют `cache: no-store`; автоматических retries нет.

В Bun 1.4.4 native `Request` с явным Cookie сообщает `credentials: include`,
даже если конструктору передан `omit`; в Node v26.13.1 сохраняется `omit`.
SSR smoke с проверкой этого свойства выполнен под Node. Это наблюдаемое
различие runtime, а не изменение настройки клиента; Bun не следует считать
эквивалентным Node для проверки `Request.credentials`.

Методы возвращают проверенные данные либо выбрасывают `ApiClientError`.
`kind` различает `problem`, `network`, `abort`, `schema`; при наличии сохраняется
безопасный `requestId` и HTTP `status`. Для `problem` доступны `problem.code`
и `problem.errors`. Сообщение исключения не содержит raw body, URL, cookie или
исходного сетевого exception. Переданные API title/field messages — внешние данные;
показывать их следует по правилам приложения. Не логируйте cookie или CSRF context.

Для `createBookingOrder` передайте CSRF текущей сессии и ключ намерения явно.
После неизвестного исхода осознанный повтор сохраняет тело и ключ; для
актуального состояния используется `getBookingOrder`. Только при проверенном
конфликте цены `ApiClientError.currentPrice` содержит новую сумму для
подтверждения с новым ключом. Иные расширения Problem не возвращаются.
Клиент не запускает заказ автоматически. Наличие методов не означает готовность
Booking runtime, оплаты или отмены.

CSV-операции доступны через `createParticipantCsvExport`,
`getParticipantCsvExport` и `downloadParticipantCsvExport`. Создание получает
event ID, generated body с фильтром и явные CSRF/idempotency options;
курсор списка не принимается. Неизвестный исход команды требует того же ключа
и фильтра, а осознанная новая выгрузка получает новый ключ.
Скачивание возвращает `Blob`: transport проверяет отдельный статус успеха,
CSV media type и приватные заголовки до выдачи байтов. Ошибки скачивания
разбираются как Problem Details, а не превращаются в файл.
Сохраняются текущая сессия, no-store, запрет redirects и AbortSignal.
Содержимое Blob нельзя помещать в HTML, localStorage/sessionStorage или telemetry.
Наличие этих методов не подтверждает интеграцию списка участников и HTTPS-приёмку.

Для рабочих экранов вызывайте `listWorkspaceEvents`,
`listEventParticipants` и `getOperationDiagnostics` через клиент текущего
серверного запроса. Для следующей страницы сохраняйте фильтры и передавайте
`nextCursor` как `cursor`. Ошибка доступа или недоступность CMS возвращается
как `ApiClientError`, а не как пустая выдача.

Личные чтения разделены: `listOwnOrders` возвращает оформленные заказы,
`listOwnRegistrations` — записи на подтверждённый адрес участника.
Ссылка на заказ в записи не даёт прав читать представление оформляющего.

`retryOriginalOperation` отправляйте после явного подтверждения
администратором, с CSRF текущей сессии и ключом намерения. Ответ `202`
означает принятие запроса, а не завершение операции. Актуальное состояние
читайте через `getOperationDiagnostics`.

Для новой Web-отмены вызовите `previewBookingCancellation` с текущим CSRF.
После явного подтверждения отправьте то же намерение в
`confirmBookingCancellation` с полученным токеном и ключом идемпотентности.
После `CANCELLATION_PREVIEW_STALE` нужен новый предпросмотр. Прежний
`cancelBookingOrder` остаётся доступен для старых клиентов.

Публичные exports: `.` — безопасный client, ошибки и типы конфигурации;
`./types` — generated типы; `./schemas` — generated Zod schemas.
Raw generated operations не являются публичным export: они применяют общий
success union, который в Kubb не обеспечивает правильный выбор схемы для 200/204.
Рукописный transport выбирает отдельную generated schema по фактическому HTTP
статусу, проверяет media type, JSON, заголовки и отсутствие тела пустого ответа
до передачи результата generated runtime. Объявление контракта находится только
в `../contracts/eventhub/openapi/openapi.yaml` (`eventhub@v1` в Redocly).

Закрытые операции справочника организаторов объявлены для CMS → EventHub
в change `add-bitrix-content-module`. Их типы и схемы генерируются из общего
контракта, но `createBrowserClient`, `createServerClient` и корневой export
не предоставляют вызовов этих операций. Session/CSRF transport не используется
для service credentials; ключи не передаются в Web. Сам справочник и IAM
ещё не реализованы. Будущий backend adapter использует отдельный
межсервисный transport, а не deep import в обход проверок пакета.

## Передача backend/web/quality

Backend реализует source OpenAPI; web может использовать exports из примера и
compile-only consumer `tests/consumer.ts`. Приложение передаёт свои env и текущие
request cookies явно; зависимости от Next.js в пакете нет.
CORS/CSRF/HTTPS acceptance и подтверждение интеграции другими владельцами
остаются задачами интеграции. Root hooks/scripts в этой ветке не меняются;
quality-владельцу доступны локальные команды выше для последовательного подключения.
Vitest-проект называется `api-client:unit` и выбирается фильтром `--project '*:unit'`
после подключения локального конфига к root projects.
