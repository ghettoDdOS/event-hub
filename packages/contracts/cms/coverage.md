# Покрытие Закрытого CMS API

Источник требований — `openspec/changes/add-bitrix-content-module`, спецификации
`cms-content` и `cms-content-integration`, разделы 5–6 design и задача 1.3.
Wire-контракт находится только в `openapi/`; таблица ниже не повторяет payload.
Target — JSON Pointer временного JSON bundle `cms@v1`.

| Requirement | Source                                    | Target                                                                      | Status          | Reason                                                         |
| ----------- | ----------------------------------------- | --------------------------------------------------------------------------- | --------------- | -------------------------------------------------------------- |
| CMS-001     | integration: закрытый контракт            | #/components/securitySchemes/cmsRead                                        | represented     | Отдельная read-only service-auth, не CMS/EventHub session      |
| CMS-002     | integration: согласованный снимок         | #/paths/~1internal~1content~1v1~1snapshots/post                             | represented     | Выдаётся только полностью собранный снимок                     |
| CMS-003     | integration: ограниченная пагинация       | #/paths/~1internal~1content~1v1~1snapshots~1{snapshotId}~1pages~1{page}/get | represented     | Неизменяемые страницы одного снимка                            |
| CMS-004     | design: целостность и истечение           | #/components/schemas/Snapshot                                               | represented     | Манифест, срок действия, полнота и контрольные суммы           |
| CMS-005     | content: пять сущностей с UUID            | #/components/schemas/SnapshotPage                                           | represented     | Типизированный поток и разрешимые внутренние ссылки            |
| CMS-006     | content: одна идентичность RU/EN          | #/components/schemas/LocalizedText                                          | represented     | Явные переводы без fallback                                    |
| CMS-007     | content: безопасный форматированный текст | #/components/schemas/LocalizedRichText                                      | represented     | Серверная очистка требует отдельных runtime-тестов             |
| CMS-008     | content: ограниченные media               | #/components/schemas/Media                                                  | represented     | Проверка фактического файла остаётся runtime-задачей           |
| CMS-009     | content: условия и скрытое содержимое     | #/components/schemas/Event                                                  | represented     | Черновики исключены, ранее опубликованный контент сохраняется  |
| CMS-010     | integration: актуальное назначение        | #/paths/~1internal~1content~1v1~1events~1{eventId}~1organizers/get          | represented     | Не использует снимок как источник разрешения                   |
| CMS-011     | integration: безопасные ошибки            | #/components/schemas/Problem                                                | represented     | Машинные коды и безопасная корреляция                          |
| CMS-012     | integration: неизвестная версия           | #/info/description                                                          | documented-only | Общий отказ для неподдерживаемой версии маршрута и схемы       |
| CMS-013     | design: TLS, ротация, лимиты              | #/info/description                                                          | documented-only | Не доказывает конфигурацию сервера, журналов или сети          |
| CMS-014     | web-workspaces: назначения организатора   | #/paths/~1internal~1content~1v1~1organizers~1{organizerId}~1events/get      | represented     | Служебный доступ, пагинация и актуальные назначения без снимка |

`represented` означает наличие требования в исходном контракте, а не готовность
CMS endpoint. Redocly проверяет структуру и `$ref`; bundle проверяется без
сохранения сгенерированного контракта в Git. Контрактных unit-тестов,
дублирующих YAML, нет.

Producer CMS проверен `ServiceApiTest`, `ServiceHttpTest`,
`ContentSnapshotTest`, `ContentSnapshotCacheTest`, `CurrentAssignmentsTest`
и отдельным native nginx/FPM acceptance. Результаты и ограничения:
`openspec/changes/add-bitrix-content-module/verification.md`.
Проверены согласованные immutable bytes, native concurrent edit, текущий
отзыв, ротация, TLS media origin и ограниченный worker. Это не подтверждает
применение в Symfony или TLS-конфигурацию будущего deployment.
Изолированные тесты CMS не закрывают реальные IAM, места, заказы и Web.
Измерение 30 секунд требует всей цепочки CMS → Symfony → Web.
