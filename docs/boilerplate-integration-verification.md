# Boilerplate Integration Checkpoint

Дата: 2026-11-17. Ветка `integration/boilerplate`; `master` не изменён.
Это общая промежуточная база, а не завершение шести OpenSpec changes.

## Включённые Checkpoints

| Владелец                  | Feature HEAD | Merge     |
| ------------------------- | ------------ | --------- |
| Quality tooling           | `19dd032`    | `8d0cbb9` |
| Contracts / API client    | `144912e`    | `e89e171` |
| Web                       | `c33cc54`    | `e7bc9cf` |
| UI / Storybook            | `351e80c`    | `cf86229` |
| Symfony / product Compose | `dd64d0f`    | `c1fa170` |
| Bitrix CMS                | `e65c29c`    | `0408c85` |

Код перенесён через Git, без копирования файлов соседних worktree. Конфликты
были только в `bun.lock`: зависимости добавлялись из объединённых manifests
поверх проверенных разрешений общей базы, без обновления посторонних пакетов.
Окончательный lock учитывает все workspaces; feature-lock не принят целиком.

## Review И Исправления

Независимое review выполнено для tooling/client, frontend и PHP/runtime.
Повторное review закрыло замечания в четырёх областях:

- `351e80c`: реальные `data-orientation` Separator и callback `Button.className`;
  SSR/browser regressions. При интеграции children переданы отдельным аргументом
  `createElement`, чтобы сохранить общий `react/no-children-prop`.
- `dd64d0f`: native PDO connect/startup timeout PostgreSQL; regression принимает
  TCP/startup и задерживает ответ, проверяет безопасный 503 в test/prod.
- `e65c29c`: native CMS session cookie получила Secure; проверяются реальные
  заголовки nginx/FPM, HttpOnly, SameSite=Lax и отсутствие Domain.
- `61b4d58`: root Vitest selectors учитывают суффиксы nested project names;
  regression вызывает настоящие unit/browser/Storybook/integration scripts.
  До исправления три новых сценария падали, после исправления прошли.

При подключении codegen также убрано избыточное экранирование regex cookie:
все 256 однобайтовых символов дали прежний результат, 40 тестов клиента прошли.
Поддерживаемые API/CMS JSON/YAML/Markdown файлы отформатированы общим oxfmt.
Hooks при integration-коммитах не отключались: pre-commit и commit-msg прошли.

## Свежая Проверка Общей Базы

- `bun install --frozen-lockfile --ignore-scripts`: exit 0, без изменений lock.
  SHA-256 до/после: `fc8243ba919f3f0089029a1259371a1c05eba66fdd5eba7a9372b5aa697b8428`.
- `bun run check:push`: exit 0 с Web env из `.env.example`;
  format, lint, все workspace/root/infra typechecks и три Redocly API прошли.
  Существующие 17 Redocly ignores не изменены.
- Root unit: 8 файлов, 91 тест. Root browser/Storybook: 6 файлов, 16 тестов.
  `vitest list --filesOnly --json` подтвердил каждый файл ровно один раз:
  Web 2 unit + 1 browser, client 3 unit, UI 2 unit + 5 stories, legacy 1 unit.
- Targeted infra quality/typecheck/discovery: 3 файла, 21 тест, exit 0.
  Docker lifecycle/webhook suite в эту команду не входил.
- `packages/api-client generate:check`: 23 generated-файла актуальны, exit 0.
- OpenSpec strict validation: все 7 активных changes прошли.
- Изолированный API suite из integration cwd: Pest 37/37, 232 assertions;
  PHPStan max и CS Fixer прошли. Миграция up/down/up, DB/AMQP/SMTP,
  concurrency, dev/prod cache и negative tooling fixtures прошли.
  Удалены только ресурсы созданных этим прогоном одноразовых проектов.
- API Compose dev/prod/dependency config и Composer strict validate прошли;
  после oxfmt повторены Compose/Composer checks, изменения были форматными.
- CMS Compose с фиктивными env и без принятия лицензии: config exit 0.
  Независимый запрос к существующему app-local CMS подтвердил HTTP 200 и
  Secure/HttpOnly/SameSite=Lax/host-only native cookie без вывода session ID.
  Повторная установка CMS в integration не выполнялась. Полный CMS Pest 8/61
  остаётся результатом владельца из его app-local runtime, не общей acceptance.

Сохраняется Node warning `DEP0205`; проверкам он не препятствовал.

Аудит `commitlint --from 45e1660 --to HEAD` выявил 13 feature-коммитов со
строками body длиннее 100 символов: в этих worktree на момент commit не было
общего конфига. Их русские Conventional Commit subjects корректны. Это не
успешный history lint: новые integration-коммиты проходят commit-msg, но старая
локальная история не переписывалась и правила ради неё не ослаблялись.

## Что Остаётся

- Web должен подключить реальные UI/client, TanStack Form и выполнить SSR /
  browser acceptance с API. Сейчас эти пакеты доступны в общей Git-базе.
- Backend владеет объединённым product Compose / HTTPS и проверкой двух API
  instances, CORS/CSRF/cookie и сохранности API/CMS после dependency reset.
- CMS владеет согласованным down/up/restore и своей частью product acceptance.
  Существующие runtime, данные, private env и vendor artifact сохранены.
- Tooling владеет root scripts/hooks для реальных PHP/codegen/product проверок
  и итоговым lockfile следующей итерации. Текущий `check:push` ещё не включает
  PHP, freshness и product E2E: выше они проверены отдельно, где это указано.
- UI/client помогают своим потребителям; не дублируют изменения Web/Compose.

Известный foundation Docker-to-host webhook timeout не исправлен и тяжёлый
suite не повторялся. Общие HTTPS/SSR/browser isolation не объявляются пройденными.
Push, merge в master и архивирование OpenSpec не выполнялись.

## Передача Владельцам

Все шесть чистых feature-веток обновлены fast-forward до checkpoint `8989660`.
Их собственные implementation-коммиты остались в истории, общие исходники
и manifests теперь одинаковы. Runtime, private env и данные не сбрасывались.
Следующая итерация распределена по владельцам выше, без ожидания публикации
соседнего кода: Web и product Compose могут развиваться параллельно, tooling
подключает уже существующие команды, CMS завершает app-local recovery.

## Вторая Интеграция: 17 Ноября 2026

Этот раздел обновляет состояние первой сборки выше. В `integration/boilerplate`
поверх общей базы `e34b4fc` объединены новые проверенные checkpoints:

| Область           | Feature checkpoint | Merge     |
| ----------------- | ------------------ | --------- |
| Tooling / hooks   | `d9b6396`          | `f1c401c` |
| Web               | `eb62f9e`          | `fa357a4` |
| Bitrix CMS        | `0a2ddb5`          | `cd13613` |
| Backend / product | `0068cb0`          | `ec23c03` |

UI/client уже присутствовали в общей базе. Git-конфликтов не было; замороженная
установка после объединения manifests не изменила lock. Его SHA-256:
`39065a73c5268dd762b3aa5f8c6c90129ec354d7ff39afaa134a619808305359`.
Feature-worktree пока не обновлены до этой второй сборки: перед fast-forward
нужно проверить отсутствие активной записи и локальных изменений у владельцев.

### Review И Общая Связка

Независимое review обнаружило ошибку product preflight: у `cms-php` наследовался
entrypoint `php-fpm`, поэтому проверка через `php -r` не выполнялась как задумано.
Владелец исправил запуск на `--entrypoint php` в `0068cb0` и добавил настоящий
изолированный regression для четырёх состояний restore set. Повторное review
закрыло замечание до merge.

Координатор подключил переданные HTTPS/preflight runners к root scripts и общей
проверке. Regression проверяет порядок, доставленный runner и fail-fast при его
ошибке: до wiring три сценария падали, после изменения все пять проходят.
Pre-push не получил тяжёлых product side effects.

Реальная HTTPS acceptance расширена проверкой формы с generated клиентом,
гостевого SSR и SSR CSRF-контекста двух независимых браузерных сессий.
Проверяются raw HTML/RSC на утечку session ID и рандомизированных CSRF tokens,
отказ чужого CSRF token и отсутствие hydration errors. Review выявило, что
поиск только старого token пропускает его новую маску; проверка исправлена,
негативные assertions распознают оба настоящих token. Повторное review
не оставило P1/P2 в этой связке.

SSR `available` означает доступность CSRF-контекста, а не authenticated identity
или доказательство передачи конкретного SID. Публичного identity-контракта
пока нет, поэтому такая acceptance здесь не заявляется.

### Свежая Проверка Второй Сборки

| Проверка                                 | Результат                                     |
| ---------------------------------------- | --------------------------------------------- |
| Frozen Bun install                       | exit 0, lock без изменений                    |
| Root unit                                | 100/100, 10 файлов                            |
| Root browser / Storybook                 | 23/23, 7 файлов                               |
| Targeted infra / tooling / hooks         | 45/45, 8 файлов                               |
| Workspace / root / infra typecheck       | exit 0                                        |
| Root oxfmt / oxlint                      | exit 0, 320 форматируемых файлов              |
| Redocly                                  | 3 API, существующие 17 ignores без изменений  |
| Kubb freshness                           | 23 generated-файла актуальны                  |
| OpenSpec strict validation               | 7 changes прошли                              |
| PHP unit                                 | API 4/4, 16 assertions; CMS 1/1, 4 assertions |
| API PHPStan                              | exit 0                                        |
| PHP CS Fixer read-only                   | API 37 / CMS 26 файлов, без исправлений       |
| CMS recovery guards                      | exit 0, CMS не запускалась                    |
| Storybook / Next production build        | exit 0                                        |
| Production fixture Web E2E               | 14/14 desktop/mobile, без skips/retries       |
| Browser bundle boundary                  | private origin / fixture markers не найдены   |
| Product Compose config / safety refusals | exit 0                                        |
| Изолированный настоящий CMS preflight    | 4/4, без CMS                                  |
| Production API HTTP smoke                | exit 0                                        |
| Production Web/API HTTPS acceptance      | exit 0                                        |

Production HTTP smoke проверил закрытый fixture route, cookie/CORS/health и
сохранность runtime/volume. Финальный лог:
`/tmp/eventhub-integration-api-prod-20261117.log`.

HTTPS runner использовал настоящий production Web Docker image и API, две
replicas с общей PostgreSQL-сессией, credentialed CORS/CSRF/cookie boundary,
отключение одной replica и сохранность API после dependency reset и product
down/up. Финальный лог:
`/tmp/eventhub-integration-https-final-20261117.log`.
Удалены только одноразовые ресурсы этого прогона. CMS не запускалась.

Сохраняются предупреждения Storybook о размере chunk и Vite `use client`;
они не подавлялись. CMS dev dependencies установлены из существующего
`composer.lock`, без установки ядра или принятия лицензии. API/CMS Composer
locks не изменены.

### Открытые Gates И Действия

`bun run check:push` завершился exit 1 на `lint:php`: нет подготовленного
собственного CMS runtime / `CMS_ENV_FILE` для integration checkout. Форматирование
и JS lint до отказа прошли. Digest исходников и Git index до/после одинаковый:
read-only поведение подтверждено, но вся цепочка не объявляется зелёной.
Полный `bun run check` не запускался; отдельные успешные suites выше его
не заменяют.

1. **CMS runtime:** владелец должен подготовить согласованный restore в новые
   изолированные volumes с `/app`, указывающим на этот `apps/cms`, передать
   совместимый private env вне Git и настроить `CMS_ENV_FILE` /
   `CMS_PROJECT_NAME`. Для integration tests нужна отдельная БД `_test`.
   Guard нельзя обходить runtime соседнего worktree.
2. **CMS HTTPS / admin / persistence:** согласовать короткое окно с владельцем:
   остановить исходную CMS перед запуском восстановленной и остановить цель
   перед возвратом исходной. Одновременные лицензированные копии не запускать.
   Порядок описан в `apps/cms/research/product-handoff.md`. Владелец ранее
   проверил app-local cold recovery; это не общая product acceptance.
   Его private restore set находится в `/tmp/eventhub-cms-cold-backup-20261117d`;
   постоянное безопасное хранилище нужно выбрать отдельно, `/tmp` не архив.
3. **Foundation host-webhook:** остаётся timeout Docker-to-host
   `172.17.0.1:18083`. Нужна целевая диагностика доступности и согласованное
   исправление host networking/firewall, без ослабления hooks. Тяжёлый
   foundation suite здесь повторно не запускался.
4. **Web Sentry:** необязательная задача 3.5 остаётся нереализованной; она
   не блокирует Git-интеграцию. Владельцам также нужно сверить оставшиеся
   OpenSpec checkboxes с общей acceptance, не закрывая CMS gates по smoke.

Push, merge в master, архивирование OpenSpec, копирование private env и сброс
ресурсов владельцев не выполнялись. Исходный CMS runtime сохранён.
