# Shared UI

Source package на React 19, Tailwind 4 и shadcn `base-nova` (Base UI).
Button/Input/Field/Dialog получены официальным shadcn CLI. Select/Checkbox,
Badge и Empty адаптированы из реестра `base-nova`. Label/Separator используются
внутри кита. React/ReactDOM — peer dependencies.
Отдельной сборки пакета нет; приложение обрабатывает TSX и Tailwind.

```tsx
import { Button } from "@eventhub/ui/button";
import { Field, FieldLabel, FieldDescription, FieldError } from "@eventhub/ui/field";
import { Input } from "@eventhub/ui/input";

import "@eventhub/ui/styles.css";

<Field data-invalid>
  <FieldLabel htmlFor="email">Email</FieldLabel>
  <FieldDescription id="email-help">Used for notifications.</FieldDescription>
  <Input
    id="email"
    type="email"
    autoComplete="email"
    aria-invalid
    aria-describedby="email-help email-error"
  />
  <FieldError id="email-error">Enter a valid email address.</FieldError>
</Field>;
```

Потребитель связывает label/description/error явными уникальными ID и передаёт
локализованные тексты. Валидация и состояние формы принадлежат приложению.
Dialog требует DialogTitle; custom trigger/close компонуются через `render`.
Для перевода встроенной кнопки Close передайте `showCloseButton={false}` и
свой DialogClose. Focus trap, Escape и возврат фокуса обеспечивает Base UI.

Публичные subpaths перечислены в `package.json`. Интерактивные компоненты имеют
`use client`; `cn` и CSS доступны отдельно. Внутреннего barrel и wildcard exports
нет. Семантические переменные определены в styles;
Tailwind явно сканирует workspace components через `@source`.

Запуск тестов и каталога описан в [README каталога](../../apps/docs-ui/README.md).
