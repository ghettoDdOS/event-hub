# TypeScript presets

Дополняет корневой `AGENTS.md`. Пакет содержит только JSON configs, без runtime,
сборки и собственных test/typecheck scripts. Не добавляй фиктивные проверки.

## Границы presets

- `base.json`: strict/noEmit, общий target/module/moduleResolution.
- `node.json`: Node types, без DOM, стираемые TypeScript types для native stripping.
- `react.json`: DOM и React JSX для библиотек/Vite.
- `next.json`: React preset с JSX preserve и Next plugin.

Consumers расширяют публичные exports `@eventhub/typescript-config/*.json`,
а не корневой `tsconfig.json`. У каждого TS workspace собственные include/root
и непустой script `typecheck`; root runner обнаруживает их автоматически.
Contracts YAML и этот JSON-only пакет не требуют пустых TS projects.

Не ослабляй strict/noEmit ради одного потребителя и не добавляй React/DOM
в Node preset. Локальные исключения должны быть обоснованы в consumer config.
Изменения presets затрагивают весь workspace; не обновляй версии TypeScript
или lockfile попутно. Команды pre-push не должны записывать incremental cache.

## Проверка

Из корня:

```sh
bun run fmt:check -- packages/typescript-config
bun run typecheck
```

Root typecheck проверяет все TS workspaces и root/infra tooling.
При изменении JSX/module settings дополнительно собери Web и Storybook:
один `tsc` не доказывает совместимость framework build.
