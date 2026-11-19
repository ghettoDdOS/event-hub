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
