# Tasks

## 1. Пакет UI

- [ ] 1.1 Проверить совместимые React/Tailwind/shadcn Base UI версии и scaffold `packages/ui` с локальным tsconfig и source exports; подтвердить typecheck и единственный React runtime у consumer.
- [ ] 1.2 Добавить семантические токены, стили и `cn()` с focused unit-тестом объединения классов; проверить unit-suite и импорт стилей через публичный export.
- [ ] 1.3 Через shadcn CLI и актуальную документацию добавить Button/Input/Field/Dialog на Base UI; проверить публичные exports, client boundaries и отсутствие смешанных primitive libraries.

## 2. Каталог

- [ ] 2.1 Создать `apps/docs-ui` на Storybook React/Vite с TypeScript-конфигами и собственным tsconfig; проверить автономные dev/build без API/CMS и секретов.
- [ ] 2.2 Подключить истории рядом с UI-компонентами и общие стили/декораторы; проверить отображение состояний controls/docs для каждого стартового компонента.
- [ ] 2.3 Документировать запуск/сборку и правило размещения историй в README каталога; воспроизвести команды и подтвердить отсутствие копий UI-компонентов.

## 3. Проверки поведения

- [ ] 3.1 Подтвердить совместимость Storybook Vitest addon с Vitest 5.1.0 и браузерным provider до фиксации зависимостей; проверить запуск хотя бы одной interaction story без downgrade общего раннера.
- [ ] 3.2 Добавить истории-проверки доступного имени поля, ошибок, ввода и disabled Button; выполнить их в Vitest Browser Mode.
- [ ] 3.3 Добавить keyboard/focus/close/return-focus проверки Dialog и автоматический a11y-аудит применимых состояний; подтвердить browser-suite без screenshot assertions.
- [ ] 3.4 Подключить package-local suite к общим quality-командам без дублирования истории вторым тестом; подтвердить запуск из package и root.

## 4. Интеграция

- [ ] 4.1 После появления web подтвердить реальные source exports, стили и интерактивность UI в Next.js production build/start; не заменять это успехом Storybook.
- [ ] 4.2 Проверить format/lint/typecheck/unit/browser и статическую сборку docs-ui, передать manifests/lockfile изменения владельцу tooling и сохранить фактический результат.
