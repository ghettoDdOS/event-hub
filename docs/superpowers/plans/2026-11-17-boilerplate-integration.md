# Boilerplate Integration Plan

**Goal:** собрать проверенные промежуточные реализации шести OpenSpec changes в
`integration/boilerplate`, не переносить незавершенный продукт в `master`.

**Architecture:** владельцы фиксируют свою работу в feature-ветках; координатор
последовательно объединяет их через Git. Общая база затем поступает владельцам
для продолжения оставшихся задач без копирования файлов соседних worktree.

**Tech Stack:** Bun workspaces, Vitest, Lefthook, OpenAPI/Kubb, Next.js/Base UI,
Symfony/Pest и отдельный runtime Битрикса.

**Spec:** шесть каталогов в `openspec/changes`: `setup-quality-tooling`,
`setup-contract-codegen`, `scaffold-ui-kit`, `scaffold-web`, `scaffold-backend`,
`scaffold-bitrix-cms`.

## Global Constraints

- Conventional Commits с русскими subject; push и merge в master не выполнять.
- Не архивировать changes и не закрывать задачи без фактической проверки.
- Root scripts/configs и итоговый bun.lock принадлежат tooling; product Compose
  принадлежит backend; приложения и пакеты остаются у своих владельцев.
- Секреты, ядро/vendor Битрикса и приватные env не включать в Git.
- Не менять firewall и не сбрасывать Docker-ресурсы соседних worktree.
- Форматтеры исправляют staged-файлы; pre-push остается read-only.

## Review Focus

- Vitest находит package-local unit/browser/Storybook ровно один раз из root cwd.
- Общий lockfile учитывает все manifests, frozen install не меняет его.
- Server-only API origin и cookie не попадают в browser bundle или общий кеш.
- Dependency reset и обычный product down не удаляют API/CMS данные.
- Незавершенные HTTPS/CSRF/SSR acceptance не подменяются standalone smoke.

## Tasks

- [x] Владельцы проверили diff и создали промежуточные feature-коммиты;
      результаты и ограничения сохранены в verification reports.
- [x] Проведено независимое review tooling/client, frontend и PHP/runtime.
- [x] Шесть зафиксированных версий объединены в integration через Git.
- [x] Согласованы manifests; bun.lock пересобран из общей базы, без выбора
      одного feature-lockfile как окончательного результата.
- [x] Проверены frozen install, format, lint, typecheck, Redocly,
      codegen freshness, unit и browser discovery; результаты записаны отдельно
      от известного foundation host-webhook failure.
- [x] Общая база передана владельцам. Web подключает UI/client, backend
      собирает HTTPS/product runtime, tooling завершает реальные root checks,
      CMS продолжает bootstrap/recovery acceptance.

Независимые локальные проверки допускаются параллельно. Записи в общий
integration worktree выполняет только координатор; владельцы продолжают в своих
feature-worktree после получения общей базы.

Результаты сборки и границы acceptance: `docs/boilerplate-integration-verification.md`.

## Вторая Итерация

- [x] Выполнено независимое review checkpoints tooling, Web, CMS и backend.
- [x] Исправлен и повторно проверен настоящий CMS preflight entrypoint.
- [x] Четыре checkpoints объединены в integration без конфликтов.
- [x] Подключены реальные HTTPS/preflight runners и fail-fast regressions.
- [x] Проверены настоящий Web/API HTTPS, guest / two-session SSR CSRF context,
      generated client формы, cookie boundary, replicas и сохранность API.
- [x] Повторены frozen install, сборки, typechecks, package-local тесты,
      targeted infra, lint, contracts, freshness и PHP unit / format checks.
- [x] Проверен read-only pre-push; записан фактический отказ на CMS runtime,
      а не заявлен успешный общий pipeline.
- [ ] Владелец подготовил собственный CMS runtime / private env / `_test` DB
      для объединённого checkout и повторил CMS PHP-проверки.
- [ ] Согласовано окно без одновременных CMS copies; выполнена общая
      CMS HTTPS / admin / persistence acceptance.
- [ ] Устранён foundation Docker-to-host webhook timeout и повторён full check.
- [ ] Владельцы получили вторую общую базу после проверки idle / clean состояния.

Последние четыре пункта остаются открытыми, не подменяются успешными отдельными
smoke и не разрешают merge в master / архивирование всех changes.
