# Tasks

## 1. Входная проверка установки

- [x] 1.1 Получить официальный demo Start artifact и проверить условия получения/использования, checksum, версию main и совместимые PHP/extensions/СУБД; сохранить результат без ядра и секретов в Git.
- [x] 1.2 Изучить реальный installer выбранного artifact и доказать установку без браузерного мастера на одноразовых томах; результатом является повторяемая команда и готовая CMS, иначе остановить change с конкретным блокером.
- [x] 1.3 Зафиксировать проверенную комбинацию PHP/СУБД/образов и способ передачи дистрибутива; воспроизвести входную проверку второй раз без ручной подготовки БД.

## 2. Runtime и bootstrap

- [x] 2.1 Создать app-local CMS runtime и раздельное хранение ядра/собственного local/uploads/settings; проверить загрузку установленной CMS и отсутствие ядра/секретов в Git status.
- [x] 2.2 Реализовать этапы bootstrap с проверкой фактического состояния CMS/БД, созданием администратора из env и диагностикой; проверить чистый запуск и понятный отказ при неверном artifact/checksum.
- [x] 2.3 Проверить повторный запуск без сброса пароля/данных и прерывание между установочными этапами; интеграционный тест подтверждает продолжение либо безопасную остановку без destructive reset.
- [x] 2.4 Описать запуск/остановку/явный reset/восстановление в app README, передать сервисы/тома backend-интегратору; воспроизвести команды и проверить, что обычный down сохраняет данные.

## 3. Собственный модуль

- [x] 3.1 Создать `eventhub.content` с корректным ID/namespace, version, installer и штатной автозагрузкой D7 по установленному ядру; подтвердить регистрацию и Loader-загрузку модуля.
- [x] 3.2 Реализовать симметричный install/uninstall без чужих удалений; Pest integration проверяет install/uninstall/install без дублей собственных регистраций.
- [x] 3.3 Добавить RU/EN служебные ресурсы модуля без реализации контентной модели; проверить оба языка в установленной CMS.

## 4. Качество и интеграция

- [x] 4.1 Настроить собственный Composer/Pest project для выбранной CMS PHP, отдельные Unit/Integration suites и тестовую CMS DB; подтвердить запуск без зависимости от PHP-версии API.
- [x] 4.2 Подключить PHPStan с проверенными типами/bootstrap и CS Fixer для собственного кода, исключая ядро; проверить обнаружение ошибки собственного кода без глобальных suppressions.
- [x] 4.3 Передать Composer/workspace scripts tooling-владельцу и проверить PHPStan/CS Fixer/Pest из app cwd и общих команд.
- [x] 4.4 После общей Compose-интеграции подтвердить HTTPS CMS host, отдельную авторизацию и отсутствие cookie EventHub на CMS; проверить чистую установку и повторный запуск полного окружения.

Сверка 2026-11-18 до согласованного окна: реальные app-local и общие PHP-команды прошли на общей базе
из CMS worktree с собственным runtime, private env и `/app` mount.
Integration Pest 3/23, безопасный Runtime HTTP-файл 2/10 и root check:push
не подменяют полный Runtime suite или product acceptance. В integration cwd
собственная CMS на тот момент ещё не была подготовлена. Результаты и ограничения:
`apps/cms/research/verification.md`, `docs/boilerplate-integration-verification.md`.

После разрешения пользователя 18 ноября в integration cwd выполнен full-product
restore на четыре новых тома с предварительной сверкой inventory. Проверены
доверенный HTTPS, отдельный CMS login/authenticated reload/UI logout, отсутствие
EventHub cookie на CMS, сохранение прежнего пароля и контрольных данных после
dependency reset и product down/up. Root check:push из integration cwd прошёл.
4.4 остаётся открытой только в части чистой установки после Compose-интеграции:
исторические app-local fresh installs из 1.2/1.3 и новый restore не подменяют
этот сценарий. Installer/configure повторно не запускались; нужен отдельный
согласованный fresh-install acceptance, без молчаливого изменения требования.

Позднее 18 ноября, после отдельного разрешения пользователя, выполнена чистая
установка на новых томах из integration checkout `fe33c27`, повторный bootstrap
и full-production Web/API2/CMS acceptance. После исправления операторных browser
assertions и обязательного Web env продолжение на том же установленном target
без переустановки подтвердило HTTPS/login/reload/logout, отсутствие EventHub cookie
на CMS, сохранность данных после product down/up и полный CMS Runtime 4/34.
Root check:push прошёл; исходный проект `eventhub` восстановлен, runtime1 остался
остановленным, четыре его read-only inventory не изменились. 4.4 закрыта, CMS 14/14.
Это не успешный полный root check и не новый recovery-grade backup; подробности
и текущий baseline: `docs/boilerplate-integration-verification.md`.
