# Web: каталог, оформление и диагностика

Next.js 16.4.5, React/React DOM 19.3.1, TypeScript 7.0.2, next-intl 4.14.9,
Tailwind 4.3.5, env-nextjs 0.13.11 и Zod 4.4.3. Проверены Node 26.13.1 и Bun 1.4.4;
app-local engines требует Node >=24. Next требует >=20.9, выбранные React и next-intl
входят в его peer ranges. Точные зависимости фиксирует локальный `bun.lock` worktree;
его объединение с остальными changes выполняется последовательно.

Используются реальные `@eventhub/ui` и `@eventhub/api-client` из общей Git-базы
`e34b4fc`. Техническая страница содержит RU/EN shell, форму проверки readiness
на TanStack Form 1.33.5 + Zod и серверное чтение CSRF-контекста существующей сессии.
Каталог показывает опубликованные мероприятия и состояние записи. С деталки
можно перейти к оформлению, а со страницы платного заказа — в шлюз.
Нет BFF, TanStack Query или production fixture routes.

## Запуск на хосте

Из корня worktree:

```sh
bun install --frozen-lockfile --ignore-scripts
export NEXT_PUBLIC_API_URL=https://api.eventhub.example.test
export API_INTERNAL_URL=http://api-http:8080
bun run --cwd apps/web dev --port 3218
```

Открыть `http://127.0.0.1:3218/ru`. Каталог находится на `/ru` и `/en`,
деталка на `/{locale}/events/{eventId}`, независимая диагностика на `/{locale}/technical`.
Для каталога и деталки нужен доступный Symfony API с принятым поколением CMS.
Адрес без префикса перенаправляется на RU,
включая query. Header `Accept-Language` и cookie не выбирают язык.
Переключатель сохраняет путь и повторяющиеся query-параметры; используются обычные
ссылки с полноценной навигацией. Неизвестные языковые коды возвращают 404.

Оба адреса обязательны и проверяются как HTTP(S) origin при build/dev и production start:
без credentials, пути кроме `/`, query и fragment. Например, `http://api-http:8080`
и `https://api.eventhub.example.test/` допустимы, адрес с `/v1` — нет.
Это согласовано с проверенным интерфейсом `@eventhub/api-client`.
Browser вызывает публичный API напрямую. Публичный URL фиксируется при сборке;
при запуске указывать то же значение. Внутренний URL задаётся отдельно при запуске.
`public.ts` и `server.ts` — отдельные entry points; `server.ts` защищён `server-only`.
Не создавать общий barrel с серверными настройками для Client Components.
`.env.example` содержит пример значений, автоматического skip validation нет.

`WEB_ORIGIN` задаёт публичный origin ссылок и Telegram-превью. Он должен совпадать
с `WEB_ORIGIN` Symfony; без настройки применяется действующая схема product:
из `https://api.eventhub.…` убирается `api.`, внешний порт сохраняется. Для отдельного
localhost-домена укажите явный origin. Входной `Host` для превью не используется.

Ссылка на подборку хранит `q`, `cityId`, `topicId`, `fromDate`, `toDate`,
`onlyAvailable` и нестандартный `pageSize`. Даты включительны по времени площадки.
Курсор находится только в текущем просмотре: смена языка или фильтров начинает
выдачу заново, а устаревший курсор вызывает один автоматический возврат к началу.
Варианты городов и тем берутся из опубликованных событий в API и могут подгружаться
дальше отдельно от текущей выборки.

Production на хосте:

```sh
bun run --cwd apps/web build
PORT=3217 bun run --cwd apps/web start
```

`start` валидирует env до открытия порта, копирует static assets в standalone output
и запускает сгенерированный Next server. Валидация runtime отдельно собирается Bun
для Node, чтобы не зависеть от dev node_modules. При изменении исходников нужен новый build.
Dev и production проверки запускаются последовательно; не удалять `.next` у работающего dev.

## Проверки для tooling-владельца

Маршруты оформления (вместо `:locale` подставить `ru` или `en`):

- `/:locale/login`, `/:locale/register`, `/:locale/resend-verification` и
  `/:locale/forgot-password` ведут в сценарии аккаунта. `/:locale/verify-email` и
  `/:locale/reset-password` открываются из штатных писем Symfony; код из fragment
  передаётся только в теле запроса при отправке формы.
- `/:locale/events/:eventId/booking` открывает форму для подтверждённого
  аккаунта; `/:locale/orders/:orderId` показывает состояние только владельцу.
  Переход из шлюза не подтверждает оплату: Web читает состояние из API.

Фокусные fixture-проверки после production build:
`bun run --cwd apps/web test:e2e account.spec.ts account-proof.spec.ts booking.spec.ts`.
Для настоящих писем, сессии, шлюза и webhook нужен отдельный HTTPS-стенд;
fixture-прогон не заменяет проверку на нём.

Изолированный production-прогон Web и Symfony с Mailpit, тестовым шлюзом и
синтетическим снимком каталога из корня checkout:

```sh
ACCEPTANCE_HTTPS_PORT=19443 bash apps/api/bin/test-product-https.sh booking
```

Укажите свободный loopback-порт своего ворктри. Runner создаёт свои Compose
проекты, включает штатные фоновые очереди и удерживает настоящее подписанное
уведомление до проверки состояния заказа при возврате из шлюза. Контейнеры
останавливаются после теста; тома сохраняются. Настройки доверия хоста не
меняются. Реальную CMS и скринридер этот прогон не проверяет.

Фактический результат 4 декабря 2026 года: команда выше завершилась с кодом `0`
в проектах `eventhub-product-https-7cllqmpv` и `eventhub-product-https-7cllqmpv-deps`
(Next.js 16.4.5, Symfony 8.1, Chromium из Playwright 1.65.1). На EN desktop
и RU mobile прошли подтверждение и сброс через Mailpit, вход с возвратом,
бесплатное и платное оформление, возврат до подписанного webhook и обновление
после него, чтение истёкшего заказа, `404` чужому аккаунту, повтор с тем же
ID заказа и отказ `409` без уменьшения числа свободных мест.

Отдельный прогон доступности 4 декабря 2026 года: GNOME Orca 46.1 и
Firefox из Playwright 1.65.1 (EN desktop и RU с viewport iPhone 13).
HTTPS-прогон `eventhub-product-https-hmg5pbsx` завершился с кодом `0`.
Проверены переходы и отправка форм через
`Tab`/`Enter`, недействительная ссылка, отказ по вместимости, бесплатное
подтверждение и ожидание/подтверждение до и после webhook. Orca передал
тексты ошибок и ожидания в Speech Dispatcher без команды чтения всей
страницы; подтверждение было доступно в том числе через эту команду.
При webhook узел области статуса сохранился. Фразы проверялись по
выходу на синтез eSpeak NG, без физического аудиовыхода.

В дополнительном прогоне с Chromium (`eventhub-product-https-qfylxtka`)
Orca передал все проверяемые фразы на EN. На RU прозвучали ошибка ссылки,
ошибка поля, отказ по вместимости и бесплатное подтверждение, но синтез
ожидания и подтверждения платного заказа не подтвердился, хотя оба
текста отобразились. Эмуляция мобильного экрана не заменяет проверку
на физическом телефоне с VoiceOver или TalkBack.

На выделенном стенде пройдите один и тот же сценарий на `/ru` и `/en`:

1. Создайте тестовый аккаунт, откройте ссылку из SMTP дважды и убедитесь, что
   первое открытие без отправки формы не расходует код. После подтверждения
   повторная отправка с тем же кодом должна быть отклонена. Проверьте сброс
   пароля таким же способом, включая вход без сохранённого маршрута.
2. Оформите бесплатную и платную запись с деталки. Для платной вернитесь
   из шлюза до webhook и убедитесь, что подтверждения нет; доставьте webhook
   и проверьте итоговый статус. Проверьте также истёкшую бронь и чужой заказ.
3. Повторите команду после потери ответа и отправьте группу, которая не
   помещается. Сверьте число заказов и участников с данными Symfony.
4. Повторите ошибки полей, ожидание оплаты и подтверждение на телефоне,
   с клавиатурой и скринридером. Запишите версии, команды и результаты,
   не сохраняя коды из писем, сессионные данные или тела приватных ответов.

Команды из корня checkout, env — как выше:

```sh
bun run --cwd apps/web fmt:check
bun run --cwd apps/web typecheck
bun run --cwd apps/web test:unit
bun run --cwd apps/web test:browser
bun run --cwd apps/web build
WEB_E2E_PORT=3217 bun run --cwd apps/web test:e2e
```

Unit-тестам не нужны env, сеть или сервер. Browser Mode использует Chromium,
реальный API-client с подменой fetch и тестовый public origin из app-local конфига.
Production E2E запускает standalone Web и отдельный loopback upstream
`tests/fixtures/api.ts` через Node с поддержкой TypeScript (проверен Node 26.13.1).
SSR использует этот upstream; browser readiness и последовательность availability
подменяются через `page.route` с доступным JS заголовком `X-Request-ID`.
Это fixture acceptance, не проверка
настоящего CORS/CSRF/TLS Symfony. Конфиг не переиспользует занятые порты,
retries выключены. Выбирать свободные `WEB_E2E_PORT` (3217)
и `WEB_E2E_API_PORT` (3227).
Установка браузера при необходимости: `bunx playwright install chromium`.
Скриншотных baseline нет. Корневые scripts/config/hooks и общая lint-политика
принадлежат quality; отдельный фиктивный lint script здесь не добавлен.

Vitest-проекты называются `web:unit` и `web:browser`; их root привязан к каталогу
конфига, а не к cwd. Из корня можно выполнить оба проекта напрямую:

```sh
bunx --no-install vitest run --config apps/web/vitest.config.ts
```

Из `apps/web` работают `bun run test:unit` и `bun run test:browser`.
Generated `next-env.d.ts`, `.next`, `.vitest`, test results и отчёты раннеров
исключены из Git;
Next-команды восстанавливают декларации типов при необходимости.

## Живая приёмка каталога

Для [задачи 3.2](../../openspec/changes/archive/2026-11-30-add-eventhub-web-catalog/tasks.md)
запустите `bash apps/api/bin/test-product-https.sh` из корня репозитория.
Сценарий каталога в этом runner проверяет production Web, общий HTTPS-прокси
и реальный Symfony с Booking на тестовых данных. `test:e2e` с подменным
API и HTTPS-проверки одной только технической страницы его не заменяют.

Для 4.1 и 4.2 нужен изолированный HTTPS-стенд с подключённым Битриксом.
На нём повторите проверки публичного каталога и выполните замеры и проверки
отказа ниже. Используйте отдельные тестовые данные и браузерные профили.
Не переносите cookies и токены в отчёт.

1. Откройте `/ru` и `/en` и страницу опубликованного мероприятия. Сверьте
   исходный HTML и метаданные в обоих языках. В открытой вкладке проверьте
   прямой `GET /api/events/{eventId}/availability` на публичный origin Symfony.
   Займите место через Booking в другом профиле: на странице остаток должен
   измениться после успешного опроса без перезагрузки и без мутации от просмотра.
2. На одном и том же URL через общий прокси сначала проверьте снятое мероприятие
   для оформляющего без собственного места и участника с действующей записью;
   затем для участника с истёкшей или отменённой записью и для гостя. Для каждого
   запроса сверяйте HTTP-статус, `noindex`, HTML и метаданные. Пользователь без
   основания не должен получать скрытое содержимое; неизвестный идентификатор
   должен давать `404`.
3. В Битриксе по очереди измените мероприятие, спикера, площадку, город и тему,
   затем перенесите и снимите мероприятие. Для каждой операции зафиксируйте
   момент успешного сохранения и первый изменившийся ответ по обычным RU/EN URL
   каталога и деталки, где видна правка. Используйте те же URL и активные кеши,
   без параметров обхода кеша. Сравните каждый замер с пределом 30 секунд и после
   снятия повторите проверку гостевого ответа.
4. Отдельно, в согласованном окне, прервите связь Symfony с CMS после успешного
   принятия публикации. Сверьте ответы API и Web до отказа, во время и после
   восстановления; Web должен показывать ранее принятые данные, пока их отдаёт
   Symfony, а после восстановления показывать новые. Если не отвечает сам
   Symfony, Web должен показать ошибку, а не пустую выдачу или `404`.

После прогона приложите к change фактические команды, версии, HTTP-статусы и
время замеров. Не засчитывайте проверку, если изменение не было принято CMS
или запрос шёл мимо общего прокси.

## Передача backend-интегратору

Контекст сборки — корень репозитория. Dockerfile и Dockerfile.dockerignore — app-local.

```sh
docker build -f apps/web/Dockerfile --target production \
  --build-arg NEXT_PUBLIC_API_URL=https://api.eventhub.example.test \
  --build-arg API_INTERNAL_URL=http://api-http:8080 \
  -t eventhub-web-local .
docker run --rm -p 127.0.0.1:3219:3000 \
  -e NEXT_PUBLIC_API_URL=https://api.eventhub.example.test \
  -e API_INTERNAL_URL=http://api-http:8080 eventhub-web-local
```

Для dev выбрать target `development`, задать те же env и порт контейнера 3000.
Production работает пользователем `node`; контейнер слушает `0.0.0.0:3000`.
`PORT` и `WEB_HOST` доступны для изменения listen address.
Smoke URL `/ru/technical` без сессионной cookie проверяет Web без обращения к API.
Значения build args — адреса, не секреты. Общий Compose, HTTPS, сети и домены
интегрирует backend change в свою продуктовую модель, этот change их не меняет.

## Runtime-границы

`app/[locale]` — тонкие routing adapters; `src/_app` — layout и стили;
`src/_pages/technical` — композиция, model формы и чтение контекста;
`src/shared` — env, API factories и i18n.
Public API страницы — `index.ts`, i18n — свой `index.ts`, env разделён по runtime.
Пустых `entities`, `features`, `widgets` нет. Button/Input/Field и CSS импортируются
из UI-пакета без копирования. API entry points `shared/api/browser.ts` и
`shared/api/server.ts` разделены по runtime; общего barrel с server-only кодом нет.

Форма проверяет UI-only `requestId` через Standard Schema, затем явно вызывает
`checkSchema.parse(value)` и передаёт trimmed значение как `X-Request-ID`
в существующий GET `/health/ready`. Это не JSON payload нового endpoint.
Кнопка блокируется только во время запроса, поле становится readonly,
невалидная отправка переводит фокус в поле. Problem Details переводятся в
локальные сообщения; неизвестные поля и upstream diagnostics не показываются.
После отказа ввод сохраняется; unmount отменяет запрос.

Server factory создаётся на каждый запрос, читает только `eventhub_session` через
async Next cookies и использует runtime `API_INTERNAL_URL`. Чужие cookies,
Authorization и forwarded headers не передаются. Generated transport применяет
`no-store` и `redirect: error`. Общего клиента, персонального кеша и static
prerender этих маршрутов нет.

Гость без cookie получает локальное состояние без CSRF-запроса: SSR не создаёт
сессию, чью Set-Cookie нельзя безопасно передать из Server Component.
При существующей cookie сервер проверяет `/api/csrf`, но отбрасывает token и
Set-Cookie, сериализуя только состояние available/unavailable. Наличие CSRF
контекста не означает вход: оформление проверяет аккаунт отдельно через Identity.
Web не вызывает `/_test/session`.

## Опциональный Sentry

`@sentry/nextjs` 11.14.0 подключён вручную через Next instrumentation hooks.
По умолчанию оба runtime выключены: отсутствующий, пустой или пробельный DSN
не загружает SDK и не отправляет события. Аккаунт, отдельный сервис и auth token
для build/start не нужны.

- `NEXT_PUBLIC_SENTRY_DSN` включает browser SDK и фиксируется при build.
  App-local Dockerfile принимает одноимённый необязательный build arg.
- `SENTRY_DSN` включает только Node.js server SDK во время запуска.
  Он не экспортируется в public env. Edge/proxy monitoring не подключён.

Browser подключает только global errors/unhandled rejections и React
`global-error`; server использует `onRequestError` для ошибок Next request/RSC.
Асинхронная загрузка browser SDK не задерживает hydration: native ошибки до её
завершения могут быть пропущены, а React capture ждёт готовности SDK.
Ошибка загрузки optional browser chunk не создаёт unhandled rejection.

Tracing, propagation headers, replay, session tracking и default integrations
не включаются. Сбор user info, cookies, HTTP headers/body, query parameters и
локальных переменных стека явно отключён через `dataCollection`. Error message
и stack остаются данными ошибки: перед реальным opt-in нужна проверка политики
их обработки. Build plugin/source-map upload/tunnel не подключены.

Проверки этого checkpoint выполняются только с выключенной интеграцией:

```sh
export SENTRY_DSN=
export NEXT_PUBLIC_SENTRY_DSN=
bun run --cwd apps/web build
bun run --cwd apps/web test:e2e
```

E2E принудительно очищает оба runtime DSN; public значение в сборке также должно
быть пустым. Новый сценарий блокирует любые внешние browser requests и проверяет
hydration/validation без SDK global. Enabled wiring проверено только с in-memory
SDK double и строкой, не являющейся DSN; реальная доставка событий не проверялась.

## Следующий checkpoint

Общая HTTPS Web/API acceptance уже PASS по отчёту координатора
`docs/boilerplate-integration-verification.md`, раздел «Вторая интеграция».
В Sentry checkpoint она не повторялась; foundation/Compose вне этой проверки.
Оставшиеся checkboxes 4.1–4.3 сверяются отдельно с общей acceptance.
Backend-параметры: публичный
`https://api.eventhub.example.test` (с TLS port при нестандартном порте),
внутренний `http://api-http:8080`, Cookie Domain `eventhub.example.test`.
Финальный общий lockfile интегрирует tooling; здесь только собственные зависимости.
Полная готовность web и бизнес-сценариев не заявляется.
