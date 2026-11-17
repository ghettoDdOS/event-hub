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
