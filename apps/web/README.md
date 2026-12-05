# Web: каталог и техническая диагностика

Next.js 16.4.5, React/React DOM 19.3.1, TypeScript 7.0.2, next-intl 4.14.9,
Tailwind 4.3.5, env-nextjs 0.13.11 и Zod 4.4.3. Проверены Node 26.13.1 и Bun 1.4.4;
app-local engines требует Node >=24. Next требует >=20.9, выбранные React и next-intl
входят в его peer ranges. Точные зависимости фиксирует локальный `bun.lock` worktree;
его объединение с остальными changes выполняется последовательно.

Используются реальные `@eventhub/ui` и `@eventhub/api-client` из общей Git-базы
`e34b4fc`. Техническая страница содержит RU/EN shell, форму проверки readiness
на TanStack Form 1.33.5 + Zod и серверное чтение CSRF-контекста существующей сессии.
Каталог показывает опубликованные мероприятия и состояние записи без оформления и оплаты.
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
контекста не означает authenticated identity. Текущий контракт не содержит
операции чтения identity или мутации; Web не вызывает `/_test/session`.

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

## Рабочие и личные разделы

- `/{locale}/workspace/events` — доступные рабочие мероприятия с пагинацией.
  При смене языка список открывается с начала: курсор API привязан к языку.
- `/{locale}/workspace/events/{eventId}/participants` — участники мероприятия.
  `status` фильтрует записи; смена статуса сбрасывает курсор,
  а следующая страница сохраняет действующий фильтр.
- `/{locale}/workspace/operations/{operationId}` — диагностика исходной
  финансовой операции для администратора, с последней стадией, безопасной
  причиной и историей доставки. После явного подтверждения Symfony проверяет
  допустимость повтора; `202` означает только принятие запроса. Экран читает
  актуальную стадию заново, её также можно обновить вручную.
- `/{locale}/workspace/orders` — оформленные текущим аккаунтом заказы.
  Список ссылается на `/{locale}/orders/{orderId}` из `add-eventhub-web-booking`;
  Web этой ветки не дублирует страницу заказа.
- `/{locale}/workspace/registrations` — пагинированный список собственных
  записей, включая участие в заказе коллеги. Список не показывает данные
  оформляющего, состав заказа или сумму возврата. Показывает время площадки
  и, если оно отличается, местное время браузера. Без данных площадки
  момент начала отображается в UTC без подписи «Время площадки».

Отмена на странице записи или существующей странице заказа требует явного
подтверждения серверного предпросмотра. Устаревший предпросмотр заменяется
актуальным без автоматического подтверждения. Освобождение места и обработка
возврата показываются как отдельные состояния.

Доступ проверяет Symfony на каждом чтении. Страницы не кешируются и закрыты
от индексации. Отказ или недоступность CMS заменяют таблицу сообщением, без
ранее показанных строк или подробностей upstream.

Для проверки из корня выбери два свободных loopback-порта:

```sh
export WEB_E2E_PORT=43173 WEB_E2E_API_PORT=43174
export NEXT_PUBLIC_API_URL=https://api.eventhub.example.test
export API_INTERNAL_URL=http://127.0.0.1:$WEB_E2E_API_PORT
bun run --cwd apps/web build
bun run --cwd apps/web test:e2e workspace
```

Этот прогон использует тестовый API; он не заменяет проверку с реальными
Symfony и CMS по HTTPS.

### Совместная приёмка кабинетов

Для задачи 3.1 нужен выделенный full HTTPS-стенд с отдельными Compose-проектами,
томами, тестовыми данными и свободными портами. Подготовку Битрикса согласуйте
с владельцем по [CMS handoff](../cms/research/product-handoff.md).

1. Откройте личные и рабочие разделы на RU и EN. В действующей сессии
   организатора отзовите назначение в CMS и повторите чтение: отозванное
   мероприятие должно исчезнуть из выдачи, а список его участников должен
   стать недоступен без ранее показанных строк.
2. При недоступной CMS повторите чтение организатором и администратором.
   Организатор должен увидеть сообщение о временной недоступности вместо
   прежних данных, администратор должен сохранить доступ к рабочей выдаче.
3. Отмените собственную запись участника и отдельно заказ оформляющего через
   серверный предпросмотр. На подтверждённой платной записи проверьте, что
   освобождение места видно до завершения возврата.
4. Вызовите повтор разрешённого сбойного возврата от имени администратора.
   Сверьте исходную операцию в Web, Symfony и тестовом шлюзе: принятие повтора
   ещё не означает завершённый возврат.

Для задачи 3.2 повторите проверку на физическом телефоне, с клавиатурой и
включённым скринридером. В диалоге отмены проверьте объявление заголовка,
условий и обновлённого предпросмотра, начальный фокус на безопасной кнопке,
удержание фокуса внутри диалога и возврат по `Escape`. Проверьте раздельное
объявление статусов места и возврата, чтение таблиц с заголовками строк и
столбцов и доступность сообщения после отказа без оставшихся защищённых строк.

В отчёте укажите ревизию, сценарии и результат, для ручных проверок также
устройство, браузер и скринридер. Мобильная эмуляция и проверка ролей
элементов в Playwright не заменяют этот прогон.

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

## Аккаунт участника

Локализованные маршруты: `/{locale}/sign-in`, `/{locale}/register`,
`/{locale}/resend-verification`, `/{locale}/forgot-password`,
`/{locale}/verify-email`, `/{locale}/reset-password`.

Ссылки из писем передают одноразовый код во fragment. Web убирает fragment из
адресной строки, держит код в памяти и передаёт его API только при отправке формы.
В браузере для продолжения в другой вкладке сохраняется только разрешённый
локальный маршрут на срок до 30 минут; после успешного использования он удаляется.
Без этого контекста вход возвращает в каталог языка ссылки.

Проверка Web с тестовым API после production-сборки:
`bun run --cwd apps/web test:e2e account-proof booking-account`.
Она не заменяет приёмку с реальными Symfony, SMTP и HTTPS.

## Запись и заказ

С деталки доступны отдельные маршруты `/{locale}/events/{eventId}/book/self`
и `/{locale}/events/{eventId}/book/group`. Запись на себя берёт имя и email из
приватной сессии в браузере, без полей ввода; перед командой профиль перечитывается.
Групповая форма принимает от одного до трёх участников, включая только коллег.
Гость сначала проходит вход, без резервирования мест.

Неизменённый повтор после потерянного ответа сохраняет ключ идемпотентности.
Изменившаяся цена требует отдельного подтверждения; при отказе введённые данные
сохраняются. Ошибки полей показываются локализованно с фокусом первого поля.

Приватная страница `/{locale}/orders/{orderId}` читает заказ только через API
владельца. Ожидающий заказ обновляется каждые пять секунд, при скрытии вкладки
запрос отменяется. Параметры возврата шлюза не подтверждают запись: итог и ссылка
оплаты берутся из API. Истёкшая бронь и бесплатный подтверждённый заказ не
предлагают оплату. После истечения сессии приватное содержимое скрывается.

Проверки после production-сборки:

```sh
bun run --cwd apps/web test:unit
bun run --cwd apps/web test:browser --maxWorkers=1
WEB_E2E_PORT=4354 WEB_E2E_API_PORT=4355 bun run --cwd apps/web test:e2e --workers=1
```

E2E запускает отдельный fixture API, а не Symfony. Реальные SMTP, webhook,
возврат шлюза и HTTPS проверяются отдельно по change `add-eventhub-web-booking`.
