# Перенос HTML в Next.js 16+

Читай до завершения G1, если целевой маршрут или окружение компонента использует Next.js. Этот справочник задаёт интеграцию с фреймворком; архитектура и декомпозиция остаются в `modular-react`, а общие правила источника — в [HTML → React](./html-source-and-react.md).

## Среда и запись решений

Подтверди по манифесту, lockfile, конфигурации и существующим маршрутам:

- Фактические версии Next.js и React; ветка рассчитана на Next.js 16+. Совместимость с более ранними версиями и обновление зависимостей — отдельная задача. Для новых minor/major сверяй используемый API с документацией установленной версии.
- Владельца маршрута: App Router (`app/` или `src/app/`) либо Pages Router (`pages/` или `src/pages/`), включая смешанный проект. Наличие Next.js 16+ само по себе не означает App Router.
- Действующие layout, providers, навигационные и медиа-компоненты проекта, локализацию, алиасы, `basePath`, `assetPrefix`, правила URL и CSP для подключаемых ресурсов.
- Реальный bundler и режим результата: серверное приложение либо `output: 'export'`; настройки images, шрифтов, CSS и применимые Cache Components. Turbopack стандартен в Next.js 16, но проект может явно использовать webpack; совместимость SVG/CSS-loaders подтверждай для фактического bundler.

В записи переноса у каждой ссылки, группы однотипных изображений, скрипта и элемента document/head укажи исходное назначение, целевой механизм, место подключения, необходимые настройки и случай проверки. Доступность ресурса проверяй отдельно от его наличия в JSX. Изменять общий config, providers или режим rendering можно только в границах задачи; включение Compiler, Cache Components или миграция роутера не являются частью обычного переноса HTML. Основание для версионных различий — [переход на Next.js 16](https://nextjs.org/docs/app/guides/upgrading/version-16).

## Документ, маршруты и метаданные

| HTML-источник | App Router | Pages Router |
| --- | --- | --- |
| `html`, `body`, язык и общие классы документа | Существующий root layout, который владеет `html`/`body`; не добавляй их повторно в страницу. | Существующий `_document`; сохрани обязательные `Html`, `Head`, `Main`, `NextScript`. |
| Общая оболочка, providers, меню | Подходящий layout и публичные компоненты модулей; учти, что общий layout сохраняется при переходах. | `_app` и принятая в проекте композиция layout. Интерактивность не помещается в `_document`. |
| Содержимое HTML-страницы | `page` собирает модули через публичные входы; не хранит весь экран и бизнес-логику в одном файле. | Компонент маршрута собирает те же модули по соглашениям проекта. |
| Title, description, canonical, robots, Open Graph | `metadata`/`generateMetadata` и metadata files; экспорт метаданных остаётся серверным. | `next/head` и действующие механизмы проекта; различай его `Head` и `Head` из `_document`. |

Переноси реальные значения метаданных, icon, viewport и `lang`/`dir` через соответствующий механизм проекта. Разбери исходные классы `body`: локальное оформление экрана не должно менять весь документ. Исходный `<head>` не вставляется целиком в компонент. Состояния loading/error/not-found добавляй только для предусмотренного сценария и по существующим соглашениям.

Основания: [layouts и pages](https://nextjs.org/docs/app/getting-started/layouts-and-pages), [Metadata](https://nextjs.org/docs/app/getting-started/metadata-and-og-images), [Custom Document](https://nextjs.org/docs/pages/building-your-application/routing/custom-document), [Custom App](https://nextjs.org/docs/pages/building-your-application/routing/custom-app).

JSON-LD — данные, а не исполняемый скрипт UI: используй отдельный `script type="application/ld+json"` по механизму проекта, с безопасной сериализацией, включая экранирование `<`. Это не основание встраивать исходную HTML-страницу строкой. См. [JSON-LD](https://nextjs.org/docs/app/guides/json-ld).

## Модули и Server/Client Components

- В App Router страницы и layouts по умолчанию серверные. Выделяй Client Components для состояния UI, событий, Effects и браузерных интеграций; директива `'use client'` включает их граф импортов в клиентскую часть. Использование `Link` или `Image` само по себе не требует сделать родительскую страницу клиентской.
- Server/Client — отдельная ось относительно ui/application/domain/infrastructure. Следуй карте `modular-react`: страница собирает функциональные модули, UI получает готовую модель и события, браузерный виджет имеет адаптер. Раздели серверные и клиентские публичные входы, если общий реэкспорт смешивает их графы; клиентский entry не должен подтягивать серверный транспорт, Node.js API или секреты.
- Через Server → Client передавай сериализуемые React данные или композицию через `children`. Обычный обработчик создавай на клиентской стороне; Server Action допустима только как существующий или отдельно определённый серверный контракт. Серверное request-состояние не хранится в общем изменяемом singleton.
- Client Component участвует в начальном SSR. Чтение `window`, `document`, `localStorage` и инициализацию browser-only SDK выполняй в соответствующей клиентской фазе. Если библиотека несовместима с SSR, применяй предусмотренный проектом `dynamic(..., { ssr: false })` внутри Client Component с проверенным fallback; эта опция недопустима в Server Component. Устраняй причину hydration errors, сохраняя одинаковый первый render.

Основания: [Server and Client Components](https://nextjs.org/docs/app/getting-started/server-and-client-components), [use client](https://nextjs.org/docs/app/api-reference/directives/use-client), [lazy loading](https://nextjs.org/docs/app/guides/lazy-loading).

Если перенос использует параметры запроса, в App Router Next.js 16 `params`, page `searchParams`, `cookies()`, `headers()` и `draftMode()` читаются асинхронно. На сервере используй `await`; для Promise в синхронном Client Component — поддержанный React API. Не переноси синхронные примеры из Next.js 15. Для `useSearchParams` в статически пререндериваемой странице предусмотрена ближайшая `Suspense`-граница; dev может скрывать отсутствие границы, которое обнаруживает build. Не делай маршрут динамическим лишь для обхода ошибки. См. [async request APIs](https://nextjs.org/docs/app/guides/upgrading/version-16#async-request-apis-breaking-change), [useSearchParams](https://nextjs.org/docs/app/api-reference/functions/use-search-params).

## Ссылки и навигация

- Сначала разреши исходный адрес относительно документа и `<base>`, затем сопоставь его реальному маршруту. `about.html` не становится `/about` без проверки. Для внутренних переходов используй навигационный компонент проекта либо `next/link`; современный `Link` сам создаёт `<a>`, дополнительный `<a>` внутри не нужен.
- Внешние URL, `mailto:`, `tel:`, скачивание файла и переход с полной загрузкой документа обычно сохраняют нативный `<a>`. Сохрани назначение ссылки, query, hash, `target`, `rel`, `download`, доступное имя и работу модификаторов клавиатуры. Чистый якорь может оставаться `<a href="#section">`; ID и прокрутка должны работать при прямом открытии и после перехода. Действие без перехода реализуется кнопкой.
- `replace`, `scroll` и `prefetch` выбирай по требованиям поведения; не выключай их массово. Prefetch проверяй в production: в App Router `prefetch={false}` отключает и viewport, и hover prefetch, а в Pages Router hover сохраняется. `onNavigate` не эквивалентен `onClick`: скачивание, внешний переход и модификаторы имеют другую семантику.
- Сохрани роутер: клиентские hooks App Router — из `next/navigation`, Pages Router — из `next/router`. Не переноси `router.events` или Pages-only параметры в App Router. Локализованные пути/домены и активное состояние бери из routing wrapper проекта; Pages `locale` не является универсальным API App Router.
- Учитывай `basePath`: внутренний `Link` добавляет его сам; строковые пути публичных ресурсов требуют своего корректного префикса. `assetPrefix` не добавляет автоматически префикс к файлам `public`. Проверяй адреса без двойных префиксов на вложенном маршруте.

Основания: [App Link](https://nextjs.org/docs/app/api-reference/components/link), [Pages Link](https://nextjs.org/docs/pages/api-reference/components/link), [basePath](https://nextjs.org/docs/app/api-reference/config/next-config-js/basePath), [assetPrefix](https://nextjs.org/docs/app/api-reference/config/next-config-js/assetPrefix).

## Изображения, SVG и медиа

- Предпочти существующий медиа-компонент проекта либо `next/image`, когда он сохраняет поведение источника. Static import даёт размеры; `public/photo.webp` адресуется как `/photo.webp`, а не `/public/photo.webp`. Для любого строкового `src` нужны `width` и `height`, кроме режима `fill`; учти base path для локальных путей. Оптимизация remote `src` требует разрешённого `remotePatterns`; сохраняй значимые query и ограничивай pattern реально нужным источником.
- `width`/`height` задают intrinsic ratio, а отображаемый размер — CSS. Для `fill` нужен позиционированный контейнер с определённым размером/ratio. `sizes` описывает реальную ширину responsive-изображения; сохрани crop и `object-position`. Проверь alt, включая `alt=""` для декора, и резерв места до загрузки.
- `Image` формирует собственный `srcSet`; исходный набор кандидатов нельзя просто скопировать в его props. Для разных изображений на breakpoint или форматов сохрани `<picture>/<source>` через совместимый компонент, нативную разметку либо `getImageProps()`. CSS backgrounds, `video`/`poster`, SVG-спрайты и inline SVG также требуют самостоятельного решения; это не замена всех ресурсов на `Image`.
- В Next.js 16 `priority` устаревает в пользу `preload`. Для вероятного LCP выбери обоснованную стратегию `preload`, `loading="eager"` либо `fetchPriority="high"`; `preload` не сочетай с `loading`/`fetchPriority`. Не предзагружай все картинки и альтернативные варианты разных viewport. Непервичные изображения следуют стратегии lazy loading проекта.
- Для локального оптимизируемого `src` с query проверь `images.localPatterns.search`; для используемого `quality` — разрешённые `images.qualities` (в 16 стандартный набор `[75]`). Используй актуальный `remotePatterns`, а не устаревший `images.domains`. Общая настройка меняется только при необходимости выбранного механизма и в границах задачи.
- Default optimizer не передаёт authentication headers к источнику. Для защищённых URL, SVG, анимации или static export выбери совместимый механизм проекта: `unoptimized`, custom loader или нативный ресурс с объяснением. `unoptimized` не добавляет авторизацию браузеру. Не включай `dangerouslyAllowSVG` ради формального преобразования; SVG как React-компонент требует подтверждённого loader, а не предположения о наличии SVGR.

Основания: [image optimization](https://nextjs.org/docs/app/getting-started/images), [Image API](https://nextjs.org/docs/app/api-reference/components/image), [изменения Image в 16](https://nextjs.org/docs/app/guides/upgrading/version-16#nextimage-changes), [static export images](https://nextjs.org/docs/app/guides/static-exports#image-optimization).

## Скрипты и браузерные библиотеки

Собственное поведение HTML переноси в React по [правилам жизненного цикла](./html-source-and-react.md#поведение-и-жизненный-цикл). Установленная библиотека обычно импортируется из пакета; `next/script` управляет загрузкой внешнего браузерного SDK или обоснованного inline-скрипта. Сохрани необходимые `nonce`, integrity, cross-origin и `data-*` по контракту SDK и политикам проекта. Inline `Script` требует стабильного уникального `id`.

| Strategy | Когда и где использовать |
| --- | --- |
| `afterInteractive` | Стандартная загрузка после начала hydration; размести в нужной странице или общем layout. |
| `lazyOnload` | Неприоритетный SDK, который может ждать idle. |
| `beforeInteractive` | Критический скрипт всего приложения: root layout в App Router, `_document` в Pages Router. Не выбирай только потому, что исходник был в `head`. |
| `worker` | Не поддерживается App Router; в Pages экспериментален и требует подтверждённой конфигурации и совместимости. Не внедряй как обычный шаг переноса. |

Загрузка SDK и создание экземпляра виджета — разные процессы. `onLoad` относится к первой загрузке, `onReady` — к готовности и повторному mount, `onError` — к ошибке загрузки. В App Router callbacks требуют Client Component; `onLoad`/`onError` несовместимы с `beforeInteractive`. Возврат функции из `onReady` не заменяет cleanup: экземпляром и освобождением ресурсов владеет клиентский адаптер/Effect по `modular-react`.

Shared layout может сохраняться при навигации, поэтому `DOMContentLoaded`, однократная загрузка скрипта или `onReady` не являются обработчиком каждого перехода. Если сценарий зависит от URL, синхронизируй его через API соответствующего роутера, readiness SDK и нужные зависимости. Проверяй порядок зависимых SDK, повторный вход, уход и отсутствие лишних listeners/таймеров. Демонстрационная аналитика исходника не становится аналитикой приложения автоматически.

Основания: [App scripts](https://nextjs.org/docs/app/guides/scripts), [App Script API](https://nextjs.org/docs/app/api-reference/components/script), [Pages Script API](https://nextjs.org/docs/pages/api-reference/components/script).

## CSS, шрифты, формы и данные

- Импортируй CSS через существующий механизм. Общий reset/Tailwind принадлежит root приложения; локальные правила — компоненту или принятому scope. В Pages Router глобальный CSS подключается в `_app`. В App Router более глубокий global import возможен, но stylesheet остаётся после перехода; это требует проверки соседнего маршрута. Сохрани порядок каскада и проверь CSS в итоговой сборке. См. [App CSS](https://nextjs.org/docs/app/getting-started/css), [Pages CSS](https://nextjs.org/docs/pages/getting-started/css).
- Повторно используй определение шрифтов проекта. Для `next/font/local` путь относится к файлу вызова; `next/font/google` не означает runtime-подключение исходного CDN stylesheet. Сохрани семейство, веса, subsets, CSS variables и область применения; дополнительный `<link>` с тем же шрифтом создаёт повторное подключение. См. [fonts](https://nextjs.org/docs/app/getting-started/fonts).
- Форму переноси через существующий сценарий проекта, сохраняя `action`, `method`, `encType`, имена полей, submit и ошибки по его контракту. `next/form` подходит для поддержанного GET-перехода с query либо существующей Server Action; он не поддерживает props `method`, `encType`, `target`. Если они нужны, сохрани нативный `<form>` или совместимый компонент проекта. Строковый `action` задаёт GET и передаёт для file input только имя файла: для отправки `File` используй существующий сценарий загрузки. Демонстрационный POST/endpoint не создаёт backend-контракт. См. [Form](https://nextjs.org/docs/app/api-reference/components/form).
- Данные и мутации подключай через публичный API модуля и правила `modular-react`; не вводи параллельный клиент, дублирование Query-состояния или новый backend ради макета. При применимой серверной загрузке сверься с текущей моделью caching/rendering проекта: отсутствие явного fetch cache не доказывает свежесть данных при каждом запросе. При `output: 'export'` проверь генерацию каждого нужного URL и отсутствие зависимости от runtime-сервера. См. [fetch](https://nextjs.org/docs/app/api-reference/functions/fetch), [static exports](https://nextjs.org/docs/app/guides/static-exports).

## Дополнительные случаи G3

Включи применимые случаи в общую [матрицу проверки](./verification.md); для неприменимых укажи причину. Используй подтверждённые команды и `agent-browser` из основного workflow.

| Область | Подтверждение |
| --- | --- |
| Маршрут и metadata | Прямое открытие вложенного URL в итоговом окружении, query/hash, ожидаемые metadata и единственная оболочка документа; при export — наличие результата для нужного URL. |
| Навигация | Клиентский переход, back/forward, возврат на экран, якорь, локализованный/base-path URL; модификатор, target и download, если перенесены. Prefetch подтверждается в production. |
| Медиа | Успешная загрузка, выбранный responsive-ресурс, crop, alt, резерв места; рабочие public/remote пути и отсутствие ошибок optimizer на выбранных query/quality. |
| SDK и интерактивность | Первый вход, повторные действия и возвращение, готовность SDK и предусмотренная ошибка его загрузки; cleanup без дублированных экземпляров/подписок. |
| Серверная/клиентская граница | Сборка без недопустимых импортов и несериализуемых props, отсутствие runtime/hydration errors, корректные Suspense/fallback там, где используются. |
| CSS и шрифты | Каскад и начальная загрузка в собранном приложении, затем уход на затронутый существующий маршрут и возврат без утечки стилей/шрифтов. |

В Next.js 16 `next lint` удалён, а `next build` не запускает lint. Выполни отдельную действующую команду ESLint/Biome проекта; успешный build не подтверждает lint, поведение ссылки, lifecycle виджета или визуальное соответствие. Если обязательный production-прогон недоступен, оставь G3 открытым с точным ограничением.
