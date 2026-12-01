# Проверки реализации

## 1 декабря 2026: аккаунт (1.2)

Исправлена тестовая выдача Problem Details: Playwright `route.fulfill({ json })`
подменял Content-Type на `application/json`. Для ошибки теперь явно задан
`contentType: "application/problem+json"`; alert ищется внутри main, отдельно от
Next route announcer. До исправления сценарий повторного proof падал на desktop
и mobile, после исправления проходит.

Форма отправки письма хранит адрес успешной отправки в React state, а не читает
ref при render. Это устраняет ошибку `react(refs)` и сохраняет повторную отправку.

Фактически выполнены:

- `NEXT_PUBLIC_API_URL=https://api.eventhub.example.test API_INTERNAL_URL=http://api-http:8080 bun run --cwd apps/web build` — PASS.
- `NEXT_PUBLIC_API_URL=https://api.eventhub.example.test API_INTERNAL_URL=http://api-http:8080 bun run --cwd apps/web typecheck` — PASS.
- `bun run --cwd apps/web test:unit` — 73 PASS.
- `bun run --cwd apps/web test:browser` — 23 PASS.
- `WEB_E2E_PORT=4354 WEB_E2E_API_PORT=4355 bun run --cwd apps/web test:e2e --workers=1` — 38 PASS, desktop/mobile.
- `bun run --cwd packages/api-client test:unit --maxWorkers=1` — 107 PASS.
- Scoped oxlint/oxfmt для формы и account-proof E2E; `git diff --check` — PASS.

E2E проверяет production Web с тестовым API: регистрацию, подтверждение в другой
вкладке, отклонение повторного proof, повтор recovery-письма, reset пароля,
отсутствие proof в HTTP URL и RU-каталог без контекста.
Это не реальная Symfony/SMTP/HTTPS-интеграция и не закрывает 4.1.

Первый параллельный расширенный E2E получил Chromium `Target crashed` в mobile;
полный последовательный прогон без retries прошёл. В sandbox сборка и generation
tests упирались в EPERM; проверки повторены с разрешением вне sandbox.
Turbopack сохранил ошибку sandbox в cache; каталог cache сохранён в `/tmp`,
после чего production build прошёл. Чужие runtime не останавливались,
Docker/volumes не менялись.

## 1 декабря 2026: оформление и заказ (2.1–2.3)

Подключены отдельные self/group маршруты и приватная страница заказа.
Регрессионный browser-тест ошибки поля сначала падал без сообщения, после
исправления проверяет локализованную ошибку, сохранённый ввод и фокус email.
Production E2E проверяет гостя без команды бронирования, запись из профиля без
полей, отдельную группу, бесплатный успех, ожидание до подтверждения API,
истечение брони и чужой заказ без персональных данных.

Фактически повторно выполнены после последних изменений:

- Web production build и typecheck — PASS.
- `bun run --cwd apps/web test:unit` — 76 PASS.
- `bun run --cwd apps/web test:browser --maxWorkers=1` — 33 PASS.
- `WEB_E2E_PORT=4354 WEB_E2E_API_PORT=4355 bun run --cwd apps/web test:e2e --workers=1` — 50 PASS, desktop/mobile.
- Scoped oxlint и oxfmt для оформления и новых тестов — PASS.

Параллельный browser-прогон оборвался на соединении Chromium (30 тестов прошли,
3 не завершились); последовательный прогон всех 33 прошёл без retries.
Скриншоты production E2E: `/tmp/eventhub-self-desktop.png`,
`/tmp/eventhub-self-mobile.png`, `/tmp/eventhub-group-desktop.png`,
`/tmp/eventhub-group-mobile.png`. Проверено отсутствие горизонтального overflow.

Fixture E2E не закрывает настоящую HTTPS-приёмку 4.1.
Скринридер не проверен, 4.2 остаётся открытой.

## 1 декабря 2026: адрес возврата (3.1)

`PaymentCreationIntent` сохраняет для нового намерения
`WEB_ORIGIN/{locale}/orders/{orderId}`. Входные HTTP-контракты не менялись.
Перед правкой production интеграционный тест падал: ожидал страницу заказа,
получал адрес каталога. После правки на отдельной PostgreSQL в Docker:

- RU и EN: точные байты нового намерения, hash и локализованный адрес; повтор
  после смены Web origin и notification URL сохраняет исходную операцию — PASS.
- Legacy intent с адресом каталога: две попытки worker передают шлюзу ровно
  сохранённые байты и тот же Idempotency-Key — PASS.
- Итого целевой прогон: 3 PASS, 63 assertions.
- Dev cache warmup и PHPStan по API — PASS.
- CS Fixer с `.php-cs-fixer.dist.php` для сервиса и теста — PASS.
- API-client typecheck и unit — PASS, 110 тестов.
- `git diff --check` — PASS.

Целевой временный runner: `/tmp/eventhub-booking-payment-check.sh`; PostgreSQL
использовал tmpfs, собственные контейнер и сеть удалены после прогона.
Попытка полного `composer test` в этой минимальной топологии дала 298 PASS,
24 FAIL, 6 SKIP: отсутствовали RabbitMQ и SMTP/Toxiproxy, обязательные для
BackgroundAmqp/Commands/Consumer, Mailer, Messenger, Notification,
RescheduleImport, Health, Registration и двух сценариев CreateBooking
(readiness и доставка письма). Это не полный API PASS.

Затем выполнен штатный `bash apps/api/bin/test-isolated.sh` с собственными
Compose projects, RabbitMQ и SMTP/Toxiproxy: 233 PASS, 89 FAIL, 6 SKIP.
Лог: `/tmp/eventhub-booking-full-api-20261201.log`.
Повторилось ранее известное расхождение схемы: нет
`background_outbox.delivery_intent_id` и `notification_delivery.subject`.
Runner после применения всех миграций откатывает базовые миграции sessions и
background; более поздние ALTER-миграции остаются отмеченными выполненными и
не восстанавливают колонки при повторном migrate. Это отличается от целевого
прогона на свежей БД без такого rollback. Также есть ошибка соединения AMQP.
Штатный runner остановился до PHPStan/CS Fixer; их PASS выше получен отдельно.
Временные проекты и их volumes удалены его EXIT cleanup.

Полную HTTPS-приёмку 4.1 не заявляем: сначала требуется исправить подготовку
схемы изолированного runner. Его код и миграции в этой работе не менялись.

## 1 декабря 2026: исправление подготовки изолированной приёмки

В `apps/api/bin/test-isolated.sh` проверка отката базовых таблиц перенесена
перед расширяющими их миграциями: первый migrate ограничен версией
`Version20261123120000`, после обоих down выполняется migrate до последней версии.
Сами миграции и продуктовые правила не менялись.

Первый повтор: 321 PASS, 1 FAIL, 6 SKIP, 3299 assertions.
Лог: `/tmp/eventhub-booking-api-recheck-20261201.log`.
Ошибки отсутствующих колонок больше не воспроизводятся. Единственный FAIL —
`BackgroundAmqpTest`, сценарий задержанного confirm через Toxiproxy:
прокси находится в dependency-сети, а RabbitMQ — только в product-сети.
Runner теперь подключает только свой RabbitMQ к своей dependency-сети с alias
`rabbitmq`; соседние проекты и глобальные Compose-модели не меняются.

Повтор с обоими исправлениями: 322 PASS, 6 SKIP; PHPStan, CS Fixer и
негативные tooling fixtures прошли. Сам runner завершился с кодом 127 перед
broker-restart: его комментарии были отредактированы во время исполнения,
из-за чего Bash продолжил чтение с неверного смещения. Этот запуск не считается
полным PASS. Лог: `/tmp/eventhub-booking-api-green-20261201.log`.
Потребовался повтор без изменений исполняемого shell-файла.

Окончательный `bash apps/api/bin/test-isolated.sh` завершился с кодом 0:

- Pest: 322 PASS, 6 SKIP, 3307 assertions.
- Dev/prod cache warmup, PHPStan: PASS.
- CS Fixer: 0 из 252 файлов требуют исправления.
- Негативные tooling fixtures: ожидаемо отклонены.
- После перезапуска RabbitMQ восстановлены три рабочих сообщения и permanent
  failure envelope: PASS.
- Собственные временные контейнеры, сети и тома удалены EXIT cleanup.

Лог: `/tmp/eventhub-booking-api-final-20261201.log`.
Шесть предусмотренных suite skips не снимались; отдельный payment-gateway
runtime этим runner не запускается. Это снимает блокировку подготовки API,
но не закрывает UI/SMTP/gateway HTTPS-путь 4.1 или скринридерную проверку 4.2.

## 1 декабря 2026: настоящий HTTPS и UI оформления (часть 4.1)

Штатный `bash apps/api/bin/test-product-https.sh` до добавления нового UI-теста
завершился с кодом 0: настоящий production Web, Symfony/PostgreSQL, RU/EN
каталог, Identity/CSRF/CORS, повтор Booking, две API replica, failover и
сохранение сессии после обычного down/up.
Лог: `/tmp/eventhub-booking-https-20261201.log`.
Это не fixture Web API, но прежние booking-команды в нём выполнялись через fetch,
а не через формы.

Добавлен `tests/Product/browser-booking.mts`: гость переходит к входу, входит
реальной формой, возвращается к записи на себя без полей и создаёт платный заказ;
затем на ширине 390 px создаёт отдельную RU-группу из двух коллег без своего места.
Результат независимо читается у Symfony и проверяется после reload.
HTTP-ответы не перехватываются.

Первый UI-прогон выявил ограничение тестового SSR-наблюдателя: его allowlist
пропускал только CSRF и каталог, поэтому SSR оформления получал 404 при чтении
сессии. Лог: `/tmp/eventhub-booking-ui-https-20261201.log`.
В `ssr-observer.mts` разрешены только дополнительные GET чтения текущей сессии,
конкретного заказа и его платежа. Production API и transport не менялись.

Повтор `bash apps/api/bin/test-product-https.sh` с новым UI-сценарием завершился
с кодом 0. Лог: `/tmp/eventhub-booking-ui-https-final-20261201.log`.
Вход и возврат, имя/email профиля без полей, платная self-запись и reload,
мобильная RU-группа двух коллег, сумма 39800 minor units и отсутствие места
владельца — PASS. Необработанных browser errors не было; горизонтального
overflow формы на ширине 390 px не было. Остальные HTTPS/failover проверки
штатного runner также прошли. Собственные проекты остановлены, тома сохранены.

Дополнительно: Product TypeScript, scoped oxlint/oxfmt, `bash -n` обоих runner,
`git diff --check` — PASS.

4.1 остаётся открытой: ещё нужны реальный UI-путь регистрации с SMTP-письмом,
бесплатная запись, переход в шлюз, возврат до webhook, итог после webhook и
отказ по вместимости. Проверенный выше replay выполняется настоящим API fetch.
4.2 остаётся открытой: мобильная групповая форма проверена, но весь путь
с клавиатурой и скринридером ещё не пройден.

## 1 декабря 2026: SMTP, бесплатная запись и отказ по местам (часть 4.1)

Добавлен `tests/Product/browser-registration.mts` с фазами `request` и `confirm`.
Настоящие формы production Web регистрируют пользователей на RU (390 px) и EN
(1280 px). После публикации outbox и запуска notification worker тест читает
письма из собственного Mailpit, открывает реальные ссылки и проходит
подтверждение, вход и бесплатную запись. HTTP-ответы не подменяются.

Первый повтор после восстановления контекста остановился на отсутствии письма
RU: `/tmp/eventhub-booking-smtp-resume-20261201.log`.
Диагностика показала, что обе `identity.verify_email` остались `pending`, тогда
как шесть прежних уведомлений уже были `sent`. Одна команда relay публикует
не более десяти сообщений, а вместе с предыдущими probes их было двенадцать.
Runner теперь публикует две партии перед обработкой уведомлений.
Промежуточный диагностический прогон также выявил неверное имя SQL-команды;
используется штатная `dbal:run-sql`.
Лог диагностики: `/tmp/eventhub-booking-smtp-stages-final-20261201.log`.
Production-логику доставки и API для этого не меняли.

`bash apps/api/bin/test-product-https.sh` после исправления завершился с кодом 0.
Лог: `/tmp/eventhub-booking-smtp-drained-20261201.log`.

- Обе регистрации приняты через UI, до подтверждения места не заняты.
- Настоящий SMTP доставил по одному локализованному письму каждому пользователю.
- Открытие ссылки не отправляет подтверждение; fragment удаляется из адреса,
  код не появляется в HTTP URL, повтор использованного кода отклоняется.
- После подтверждения сохраняется разрешённый маршрут записи, вход проходит
  через UI; запись на себя не содержит полей и использует email профиля.
- Бесплатные заказы подтверждены Symfony, имеют одного участника и сумму 0;
  reload сохраняет результат, кнопки оплаты нет.
- Группа из двух коллег при одном оставшемся месте получает настоящий
  `409 INSUFFICIENT_CAPACITY`. Поля сохранены, остаток равен одному,
  частичной записи и ложного успеха нет.
- Прежние HTTPS, paid self/group, replay, failover и persistence probes прошли.
  Собственные контейнеры и сети остановлены, тома сохранены.

Дополнительно прошли Product TypeScript, scoped oxlint/oxfmt, `bash -n`,
CS Fixer для PHP seed (0 из 1 файла требуют исправлений) и `git diff --check`.
Полный Pest/PHPStan в этом продолжении повторно не запускался; PHP seed
выполнен в изолированном HTTPS runtime.

4.1 остаётся открытой до перехода в настоящий тестовый шлюз, возврата до
webhook и подтверждения после него. 4.2 остаётся открытой до проверки всего
пути с клавиатурой и скринридером; мобильный Chromium не заменяет эту проверку.

## 1 декабря 2026: настоящий шлюз и отложенный webhook (4.1)

В выделенный HTTPS runner добавлены настоящий payment-gateway, его внутренний
TLS proxy и тестовый webhook inbox. Используется существующий
`journey-webhooks.php`: он сохраняет подписанные провайдером байты, не меняя их.
Случайные ключи, cookies и события живут только в каталоге временного runner.
Новый TLS host не публикует отдельного порта на машине и не требует изменений
hosts или системного доверия. Production Compose и HTTP-контракты не менялись.

`tests/Product/browser-payment.mts` использует аккаунты, только что прошедшие
настоящие Web-регистрацию, SMTP-подтверждение и бесплатную запись:

- RU на 390 px и EN на 1280 px создают новые платные заказы через self-форму.
  Повтор исходных bytes и ключа через Symfony возвращает тот же заказ.
- После выполнения payment worker появляется ссылка на настоящий HTTPS checkout.
  На host шлюза не передаётся `eventhub_session`.
- Кнопка шлюза выполняет оплату и возвращает к конкретному заказу своего языка.
  До доставки webhook заказ остаётся `held`; Web не показывает подтверждение.
- Исходное подписанное событие отправляется в реальный HTTPS endpoint Symfony.
  Сам HTTP 204 ещё не подтверждает заказ: до запуска worker он остаётся `held`.
- После relay и payment worker оба заказа имеют `confirmed`, сумму 19900 minor
  units и одного участника с email профиля. Web сохраняет подтверждение после
  reload, кнопки оплаты нет.

`bash apps/api/bin/test-product-https.sh` завершился с кодом 0.
Лог: `/tmp/eventhub-booking-gateway-https-20261201.log`.
В том же прогоне прошли SMTP/free/capacity, paid self/group, API replay,
HTTPS cookie/CORS/CSRF, две API replica, failover и обычный down/up.
Собственные контейнеры и сети остановлены; тома сохранены.

Это закрывает 4.1. Скринридерная приёмка 4.2 остаётся отдельной.

## 1 декабря 2026: клавиатура и мобильный экран (часть 4.2)

`bash apps/api/bin/test-product-https.sh` с клавиатурными сценариями завершился
с кодом 0. Лог: `/tmp/eventhub-booking-keyboard-resume-20261201.log`.
RU проверен на ширине 390 px, EN — 1280 px. Используются настоящие production
Web, Symfony, SMTP и HTTPS checkout без подмены HTTP.

- Регистрация, подтверждение письма, вход, бесплатная и платная запись на себя,
  переход в шлюз и оплата выполнены через Tab/Enter и ввод с клавиатуры.
  Helper не использует `locator.focus()`, `click()` или `fill()`.
- На каждом целевом контроле проверены достижимость через Tab, `:focus-visible`
  и наличие outline/ring. Пустая регистрация переводит фокус к имени;
  поле имеет `aria-invalid`, а `aria-describedby` указывает на сообщение
  с ролью `alert`. Данные исправлены и форма отправлена клавиатурой.
- Повтор кода письма показывает отказ. EN-группа получает настоящий отказ
  по вместимости без потери данных и без частичной записи; её поля и кнопки
  также пройдены клавиатурой.
- Возврат из шлюза до обработки webhook сохраняет ожидание. После обработки
  сервер подтверждает заказ и платёж (`confirmed` / `succeeded`), Web сохраняет
  успех после reload. Для страниц платного пути проверено отсутствие
  горизонтального overflow, необработанных browser errors не было.
- Остальные проверки HTTPS runner прошли. Собственные контейнеры и сети
  остановлены, тома сохранены.

Это не проверка всего интерфейса скринридером: настоящий скринридер и речевой
runtime в окружении не обнаружены. Проверки ARIA и фокуса не заменяют такую
приёмку. Задача 4.2 остаётся открытой; change не готов к архивированию.
