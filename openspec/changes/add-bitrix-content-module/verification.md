# Проверка Контентного Модуля

Дата: 20 ноября 2026 года. Это промежуточный отчёт, не приёмка всего change.
Задачи 1.3 и 1.4 проверены ранее; ниже добавлены результаты проверок 1.1, 1.2, 2.1, 2.2 и 2.4.
Итоговый прогресс хранится в `tasks.md`.

## Контракты И Клиент

- `bun run lint:contracts`: PASS, все четыре зарегистрированных API.
  Прежние 17 lint-ignore не менялись.
- `bun run --cwd packages/api-client generate`: PASS, generated output обновлён
  только генератором; рукописный transport и public exports не расширены.
- `bun run generate:check`: PASS, все 35 generated файлов актуальны.
- `bun run --cwd packages/api-client typecheck`: PASS.
- `bun run --cwd packages/api-client test:unit`: PASS вне sandbox, 40 тестов.
  В sandbox пять generation-тестов падали из-за `spawnSync bun EPERM`;
  повтор вне sandbox проверил их без изменения тестов.
- Web consumer typecheck: PASS с публичными несекретными origins из
  `apps/web/.env.example`. Первый запуск без env закономерно отклонён validation.
- `bunx --no-install oxfmt --check packages/contracts packages/api-client apps/cms/README.md`:
  PASS. Generated output отдельно не форматировался.

Оба API отдельно собраны установленным Redocly во временные JSON-файлы вне Git:

```sh
packages/contracts/node_modules/.bin/redocly bundle cms@v1 \
  --config packages/contracts/redocly.yaml --ext json \
  --output /tmp/eventhub-bitrix-content-cms.json
packages/contracts/node_modules/.bin/redocly bundle eventhub@v1 \
  --config packages/contracts/redocly.yaml --ext json \
  --output /tmp/eventhub-bitrix-content-eventhub.json
```

Обе команды прошли. Дополнительный обход JSON разрешил все 64 `$ref` CMS и
38 `$ref` EventHub, а также все 13 и 19 JSON Pointer соответствующих coverage.
Wire-схемы не дублируются тестами или Markdown payload-таблицами.
Независимый read-only review координатора не обнаружил блокирующих дефектов
в contract/checksum/security scope.

## CMS

PHP-команды выполнялись только в собственном runtime
`eventhub-scaffold-bitrix-cms-content-20261120b`, на выделенной тестовой БД.
Путь private env не фиксируется в репозитории.

- `php vendor/bin/php-cs-fixer check --diff`: PASS, 48 файлов.
- `php vendor/bin/phpstan analyse --no-progress`: PASS, штатные analysis paths
  собственного кода; это не отдельный анализ тестовых helpers.
- `php -d sys_temp_dir=/tmp -d short_open_tag=1 -d opcache.revalidate_freq=0 -d memory_limit=512M vendor/bin/pest`:
  PASS, полный CMS suite: 38 тестов, 311 assertions, включая Unit/Integration/Runtime.
- HTTP suite: 5 тестов, 30 assertions. Настоящие form/bulk запросы подтверждают
  W/R/D и veto изменения/массового отключения/удаления.
- Первоначальный отказ W из-за файлового ACL не считался доказательством
  ограничений инфоблока. После явного согласия пользователя тестовая группа
  временно получает только R на admin files; остальные назначения сохраняются.
  Проверены восстановление после исключения и прежний SHA-256 отдельным
  PHP-процессом после полного suite:
  `42887787c40274ebdcc257a5ccfd00cbb57e40ebdf1b24c0d9b7a161bcdddc32`.
- `IblockCompatibilityTest` прошёл полностью; результат characterization
  описан в `apps/cms/README.md`. Бизнес-защиты EventHub ещё не реализованы.

Эти тесты подтверждают compatibility gate 1.1, но не бизнес-роли и не
конкурентную согласованность будущих снимков.

`sprint.migration` 5.16.1 установлен штатным installer после явного согласия
пользователя. App-local Composer manifest/lock фиксирует точную версию.
Добавлены два пакета: Sprint 5.16.1 и composer/installers 2.3.0;
psr/log 3.0.2 перенесён из dev в runtime без обновления версии.
Upstream commit `783d15fa106794cff9597697ff2a469c7556b298`, MIT.
Перед первым installer проверено отсутствие всех пяти targets:

- `bitrix/admin/sprint_migrations.php`
- `bitrix/gadgets/sprint.migration/dashboard/index.php`
- `bitrix/gadgets/sprint.migration/dashboard/includes/errors.php`
- `bitrix/gadgets/sprint.migration/dashboard/includes/interface.php`
- `bitrix/gadgets/sprint.migration/dashboard/includes/style.php`

Повтор `migrations install` прошёл без повторного вызова installer, с проверкой
версии/health и пяти SHA-256 относительно locked dependency. Wrapper-команда
`migrations up` прошла дважды после исправления безопасной границы вывода.
В обоих случаях собственный `local` read-only, ядро не обновлялось.

`MigrationCompatibilityTest` подтверждает применение минимальной миграции,
одну запись history и сохранность вручную изменённого значения при повторе.
Использованы отдельные случайные option/table, cleanup в `finally`.
Эта fixture сама по себе не закрывает задачу 2.2; её проверка описана отдельно ниже.

Независимый review обнаружил два дефекта, исправленные до закрытия gate:

- Upstream Console печатает exception/trace и прямой вывод до внешнего catch.
  Теперь штатные installer/Console выполняются дочерним worker, stdout/stderr
  направлены в `/dev/null` process descriptors, наружу только fixed summary.
  Fixture действительно печатает sentinel через echo, fwrite в оба потока
  и exception без boundary; с boundary exit 1 без sentinel/trace.
- Безусловный Composer autoload нарушал bootstrap без vendor. Регрессионный
  isolated checkout сначала завершился exit 255; после optional autoload
  базовый init проходит, а migrations явно отказывают без dependencies.
  Реальный vendor/runtime для этой проверки не удалялся и не переименовывался.

Повторный read-only review не обнаружил блокирующих замечаний; независимый
review не подменяет перечисленные собственные runtime-прогоны.
`list`/`config` намеренно сообщают только результат выполнения, не детали.

`composer validate --no-interaction`: PASS с предупреждением об exact pin 5.16.1.
`validate --strict` ранее дал exit 1 только из-за этого предупреждения;
pin сохранён как явная граница подтверждённой совместимости.
`bash -n apps/cms/bin/cms.sh`, `check-artifacts.sh` и
`check-recovery-guards.sh`: PASS. Последние два проверяют guards/fixtures,
не новый реальный restore.

### Техническая Структура (2.1)

Установщик создаёт четыре собственные InnoDB-таблицы для защиты удаления,
метаданных/документов снимков и привязок организаторов. Регистрация модуля
следует за успешным созданием схемы; повтор не дублирует два обработчика.
`ModuleStorageTest` проверяет частичное состояние без одной таблицы с сохранением
существующей строки снимка, работу защит после повтора и полный opaque OrganizerId.
Lifecycle/permissions также проверяют отказ без администратора и сохранение
технических таблиц при разрешённом uninstall.

Первый regression opaque ID дал RED: legacy `CHAR(36)/ascii_bin` усекал значение
и заменял Unicode. Исправленная `VARCHAR(128)/utf8mb4_bin` сохраняет 128 Unicode
codepoints, включая четырёхбайтовые символы, и различает регистр. Известная legacy
колонка расширяется добавочным `ALTER`, без пересоздания таблицы и потери старой
привязки; неизвестный формат отклоняется. Тест проверяет старую строку, roundtrip,
сравнение регистра и повторный install. `ITEM_COUNT`/`ITEM_UUID` относятся ко всем
видам снимка, не только мероприятиям; известные старые имена меняются с сохранением.

Проверки частичной/legacy-схемы временно переименовывают только собственную таблицу
в выделенной простаивающей тестовой БД и возвращают её в `finally`; они не подходят
для product или параллельных запросов. Повторный read-only review координатора
принял исправление OrganizerId, новых блокирующих замечаний нет. После него
повторены полный suite 36/201, PHPStan и format 45/0; отдельный PHP-процесс снова
подтвердил исходный SHA-256 ACL, указанный выше.

Маркер защиты пока создаёт тест, а не публикация. Это не закрывает атомарную
защиту публикации/удаления/uninstall (2.3/3.5), сборку снимков (5.2) или IAM.

### Контентная Миграция (2.2)

`ContentStructure20261120000001` создаёт тип `eventhub`, пять инфоблоков, связи,
RU/EN-свойства и пустые ограниченные группы. Подробности хранения и команда
обновления находятся в README CMS. `down` отказывает, не удаляя контент.
Числовые ID связей разрешаются в текущем окружении. Миграция не создаёт аккаунтов,
не назначает системных ролей и не меняет module/file ACL. Organizer не получает
raw доступа к инфоблокам; защищённые действия остаются задачей 4.2.

`ContentMigrationTest`: RED до появления версии, затем GREEN 2 теста,
110 assertions. Проверены пять типов сущностей, типы/множественность свойств,
связи, draft default, отсутствие индексации, persisted права и пустые группы.
Повтор history не дублирует запись; повтор самого `up` сохраняет ID, контент
и вручную изменённую подпись свойства. Реальный отказ в
`OnBeforeIBlockPropertyAdd` оставляет частичную структуру без history; повтор
после снятия отказа достраивает её, сохраняя ранее созданные ID и ручную правку.

Acceptance работает только в dedicated idle test DB с исходно отсутствующими
типом `eventhub` и обоими кодами групп. При занятом namespace он отказывает
до изменений. В `finally` удаляет только созданные им структуры и отдельную
случайную history-таблицу, не запускает product `down`, reset или restore.
Mutation-check: временная замена W маркетолога на X у пустой test-owned группы
дала ожидаемый FAIL на сохранённых правах; исходное W восстановлено.
`Cms::boot` вызывается штатным `beforeAll`, как в соседних integration-тестах.
Первоначальный bootstrap внутри первого теста восстанавливал error handler
между тестами: на следующем обнаруживался upstream warning Sprint при discovery
новой версии. Со штатным bootstrap отдельно и в полном suite предупреждений
нет; vendor и error reporting не правились, suppressions не добавлялись.
Нативный XML_ID ядро оставляет обязательным; UUID enforcement ещё не реализован.

Context7 не нашёл Sprint Migration; документация свойств/события Битрикс получена.
Точные add-if-missing helpers, конфигурация и VersionManager сверены с locked
исходниками 5.16.1, применимые события и обязательность XML_ID — с core 26.150.0.
Независимый read-only review не нашёл блокирующих замечаний в пределах 2.2.
После review полный CMS suite: 38/311 PASS; PHPStan PASS; format 48/0 PASS;
независимый процесс подтвердил исходный ACL. `git diff --check` PASS.

Add-if-missing не исправляет конфликтующую существующую структуру. Проверка
типов, связей и прав контентной готовностью остаётся задачей 2.4. Настоящие
формы/UUID, серверная публикация, media validation, IAM и демонстрационное
наполнение этой миграцией не считаются реализованными.

## Структурная Готовность 2.4

Отдельный `content-ready` проверяет структуру без изменения базового `ready`,
liveness или bootstrap. `ContentReadiness` проверяет пять инфоблоков, native
defaults, persisted ACL, группы, метаданные свойств/связей и InnoDB.
`StorageReadiness` сверяет типы/длины/collation/NOT NULL, необходимые PK/unique
и FK страниц снимка. Отказ фиксированный, без raw diagnostics и ремонта.
Это CLI structural gate, не доказательство готовности будущих HTTP endpoints.

Первоначальный RED: 8 отказов из-за отсутствующего действия. После реализации
8/59 PASS. Независимый read-only review выявил ложную готовность при совпадении
имён технических колонок с несовместимыми типами либо отсутствием ограничений.
Дополнительные регрессии воспроизвели 6 ложноположительных результатов;
missing-column уже отклонялся. После исправления targeted suite: 15/108 PASS.
Временная подмена касается только собственных таблиц: оригинал сохраняется
переименованием и возвращается в `finally`. Для DOCUMENT сначала создаётся
правильный FK, чтобы отсутствие связи не маскировало дефект типа.

Свежие проверки после исправления:

- Полный CMS suite: 53 теста, 419 assertions, PASS без warnings/deprecations.
- PHPStan собственного кода: PASS; iblock добавлен только в symbol discovery.
- CS Fixer: 51 файл, 0 fixable; PASS.
- Независимый PHP-процесс подтвердил исходный SHA-256 `/bitrix/.access.php`:
  `42887787c40274ebdcc257a5ccfd00cbb57e40ebdf1b24c0d9b7a161bcdddc32`.
- Повторное read-only review: новых блокирующих замечаний нет.
- `git diff --check`: PASS.

После этого задача 2.4 отмечена; 2.3 остаётся открытой до надёжного пути
первой публикации с необратимым marker и конкурентной защитой.

## Идентичность 3.1

Добавлены scoped native handlers генерации UUID v4 при создании и проверки
неизменяемости при редактировании. Копия получает новый UUID независимо от
присланного XML_ID. `AdminForm` делает штатный UUID control read-only, когда он
включён настройкой CMS, без изменения глобальных настроек в production.
Симметричные lifecycle регистрации расширены до пяти обработчиков.
Context7-документация и фактическое ядро подтверждают `UuidGenerator::generateV4`.

Начальные три RED получены до реализации. После неё целевые integration/HTTP
сценарии прошли 3 теста, 54 assertions: все пять сущностей, копирование,
неизменяемость и отказ до других полей, raw/case aliases XML_ID, сохранение
поведения постороннего инфоблока, RU/EN формы, настоящий POST native copy.
POST копирования направляется на `action` самой формы с `copyID`, а не на
GET URL исходного элемента: последний в ядре является Update, не Add.
Это HTTP/DOM-проверка, не ручная browser acceptance.

Read-only review потребовал проверить границу IBLOCK_ID. На точном core
выявлен реальный обход: canonical `IBLOCK_ID` при Update заменяется старым,
позже удаляется перед SQL; raw `~IBLOCK_ID` остаётся и способен перенести
посторонний элемент в `eventhub`, сохранив произвольный XML_ID. Add с обоими
ключами использует canonical значение, как подтверждает characterization.
Новый regression RED проверяет именно фактический перенос, а не только
возвращаемое значение. В `finally` возвращается только собственный тестовый
элемент; чужой контент для проверки не используется.

Надёжный запрет произвольного SQL expression в `~IBLOCK_ID` до scope lookup
затрагивает raw Update и посторонних инфоблоков. Пользователь явно согласовал
эту общую политику. Guard добавлен до lookup; запрещены также case alias,
no-op и null. Обычные external Add/canonical Update сохраняют поведение.

Исторический полный CMS suite до исправления: 56 PASS, 1 FAIL,
479 assertions. Единственный FAIL — regression фактического raw-переноса
из постороннего инфоблока; весь suite не считается успешным. После прогона
отдельная проверка SHA-256 `/var/www/html/bitrix/.access.php` подтвердила
точное совпадение с исходным ACL. Форматирование трёх изменённых Markdown
файлов прошло проверку.

Свежая сессия проверила сохранённый guard, не переписывая его:

- Targeted `ContentIdentityTest`: 4 PASS / 85 assertions, включая точное
  восстановление global/site `show_xml_id`. Cleanup использует `site_id=''`,
  чтобы отсутствие global option не удаляло site-specific настройки.
- Полный CMS suite после последней правки: 57 PASS / 504 assertions,
  без warnings/deprecations. PHPStan PASS, CS Fixer 57 файлов / 0 fixable.
- Настоящий изолированный Chromium: RU/EN формы, readonly UUID, native copy
  через Apply, независимое подтверждение нового UUID в БД, исходный UUID
  неизменен; native form login/reload/UI logout прошли.
- Временный loopback TLS proxy использовал отдельный NSS trust в `/tmp`;
  `ignoreHTTPSErrors=false`, системные trust/hosts/firewall не менялись.
  Первые попытки operator harness не считались PASS: исправлены буферизация
  CLI fixture, ожидание навигации и сохранение TLS Host/redirect port.
- Визуально проверены RU/EN screenshots. Console не объявляется чистой:
  штатные `.default/{compatible,modules,index,check-list-style}.css`
  получают 403 от существующего dot-path nginx guard. Ядро и guard не менялись;
  pageerror не зарегистрирован, собственный readonly control отображается.
- Fixture проверила точное восстановление настройки и ACL в `finally`.
  Отдельный PHP-процесс после gate подтвердил исходный SHA-256 ACL,
  0 global `show_xml_id` rows (исходное отсутствие) и 0 eventhub fixture blocks.

Операторные scripts/screenshots/result находятся вне Git в приватном `/tmp`;
credentials, cookies, CSRF и raw HTML не публиковались. После этих проверок
3.1 отмечена. Публикация/необратимый marker/concurrent locking (2.3/3.5),
валидация и остальные controls по отдельным задачам пока не закрыты.

## Безопасный Текст И Media 3.4

Добавлены scoped `ContentSafety` и whitelist `RichText` на pinned
`CBXSanitizer`. Контрактные теги/ссылки очищаются перед native Add/Update.
Прямые property setters отклоняют небезопасные значения исключением до записи,
не пытаются использовать игнорируемый `return false` или менять payload по ссылке.
Установщик симметрично регистрирует/снимает девять обработчиков; повтор проверен.
Чужие инфоблоки сохраняют прежний HTML.

Первоначальный RED: 7 FAIL / 1 PASS. Последующие отдельные регрессии выявили
сохранённый native HTML type при Update без type, переключение plain text
в HTML, тихую native обрезку длинного plain text. Исправления проверены
перечитыванием RU/EN свойств и native полей, не только возвращаемым результатом.

Read-only review координатора инициировал дополнительные characterization:

- Смешанный wrapper `VALUE/TEXT` действительно обходил nested validation.
  Теперь неоднозначная структура отклоняется для Add/Update/обоих setters,
  по коду и ID, у мероприятий и спикеров.
- Расширение entities после очистки действительно превышало native лимит
  и приводило к исключению direct setter уже после изменения основных полей.
  Лимит проверяется также после очистки, поэтому отказ происходит до записи.
- `content` мог заменить проверенные локальные bytes при сохранении.
  File metadata теперь ограничена допустимыми native полями.
  Add с `old_file` мог удалить иной собственный тестовый файл; отдельный RED
  подтвердил это. Теперь ID разрешён только для текущего изображения, у Add 0.
- `SetPropertyValues` с lowercase кодом действительно сохранял unsafe HTML.
  Проверка использует ID из фактического списка выбранных ядром свойств,
  а не собственную копию SQL resolver. Регрессия проверяет lowercase,
  leading zeros, numeric suffix и знак плюс; безопасная запись тем же
  selector сохраняет штатное поведение.

Точная граница на `main 26.150.0`:
`bitrix/modules/iblock/classes/mysql/iblockelement.php:1858`
объявляет `SetPropertyValues`; выбор свойств по SQL/cast находится перед
event. Строки 2004–2005 вызывают `OnIBlockElementSetPropertyValues` с
`ELEMENT_ID, IBLOCK_ID, PROPERTY_VALUES, PROPERTY_CODE, ar_prop, arDBProps`.
Пятый аргумент — уже выбранный список свойств, до цикла сохранения.
`classes/general/iblockelement.php:7622–7623` вызывает Ex-event с исходным
payload до file handling и записи свойств. Proprietary source не копируется
в репозиторий. Документация Context7 была проверена; спорные детали подтверждены
этим установленным core, не документацией более новой версии.

Изображения проверяются по bytes, фактическому размеру до 5 МиБ, MIME,
расширению, размерам до 24 млн пикселей и декодируемости. Проверены PNG/JPEG/WebP,
SVG/исполняемые/составные расширения, поддельный MIME/size, URL вместо local file,
повреждённый raster, metadata overrides, native copy и сохранение старого файла.
Пустой `b_file` без name/del/description сам native Update удаляет до hook:
characterization подтверждает no-op без переназначения изображения.
Overrides с description доходят до проверки и отклоняются.
HTTPS и allowlisted origin при экспорте остаются будущим gate 5.x, не доказаны
этими upload-тестами.

Свежие проверки после последнего alias fix:

- Полный CMS suite: 71 PASS / 704 assertions, без warnings/deprecations.
  Предыдущий полный PASS 70/691 не подменяет этот последний прогон.
- PHPStan PASS; CS Fixer 62 файла / 0 fixable, PASS.
- Отдельный PHP-процесс подтвердил точный исходный SHA-256 ACL,
  отсутствие global `show_xml_id` и отсутствие fixture blocks.
  Первая попытка probe без Loader iblock завершилась ошибкой, не считалась PASS;
  исправленный отдельный процесс явно вывел подтверждение всех трёх проверок.
- Повторный read-only review не выявил новых подтверждённых дефектов alias fix;
  координатор runtime не запускал. Его review не заменяет указанные проверки.

## Ввод Времени 3.3

`EventTime` разрешает местное время по PHP tzdb, независимо от часов браузера
и server timezone. Strict roundtrip отклоняет календарную нормализацию,
timezone transitions выявляют gaps/folds, fold требует явного подходящего
смещения. Проверены Moscow/Honolulu/UTC, Novosibirsk, Kathmandu, Berlin,
Lord Howe, Apia и историческое секундное смещение Paris. Момент хранится
canonical UTC. `ContentTime` проверяет Add/Update и оба direct setters,
включая фактические native aliases и строгие wrappers.

Native controls показывают local/zone/offset и явный флаг изменения. `EDIT=N`
читает stored UTC, а не скрытый submitted value. Add/copy используют explicit
момент; смена пояса площадки сама не переносит мероприятие. Отказ сохраняет
ввод и RU/EN native error. Static JS встроен в форму после реального 403
при попытке Asset URL: deny `/local/` не ослаблялся.

После RED частичного Update сохранены omitted moments до native full setter.
Запрос review о `PROPERTY_VALUES=[]` проверен на pinned core: пустой массив
не меняет оба момента, хотя NAME меняется; явные `[]`, null, VALUE-null,
VALUE-empty и local-empty очищают выбранный момент черновика, сохраняя второй.
Это existing-native characterization; production fix для empty set не нужен.
Targeted ContentTime: 5 PASS / 130 assertions.

Обнаруженный отдельный RED локализации показал пустой native LAST_ERROR:
Loc ищет case-sensitive имя класса. RU/EN ContentIdentity/ContentSafety
language files переименованы соответственно классам; regression вызывает
реальные rejected Update и проверяет понятные ошибки. Targeted 2 PASS /14.

Свежие проверки после characterization:

- Full CMS suite: 82 PASS /879 assertions, exit 0.
- PHPStan PASS; CS Fixer 68 файлов /0 fixable; git diff --check PASS.
- Настоящий isolated Chromium gate: RU/EN local edit, timezone mutation,
  fold rejection/explicit offset, native copy/new UUID и неизменный момент,
  login/logout, screenshots RU/EN/mobile. Browser timezone Pacific/Honolulu,
  TLS verification включена, private NSS trust только в `/tmp`.
  Первый browser run с неработавшим external JS не считался PASS.
- Pageerror 0; известные `.default` CSS 403 сохраняются. Native админка
  имеет прежний широкий layout, это не новый responsive интерфейс.
- После suites отдельный PHP process подтвердил точный исходный ACL,
  отсутствие временного global show_xml_id и fixture blocks.
  Probe, ошибочно запущенный одновременно с RED publication suite, не
  считался PASS; повтор после завершения suite подтвердил восстановление.

Private operator scripts/screenshots/result находятся вне Git; secrets и
raw admin HTML не публиковались. 3.3 отмечена; 3.2/3.5 остаются открыты.

## Валидация, Публикация И Lifecycle 3.2/3.5/2.3

Серверная валидация проверяет prospective native Add/Update и оба property
setters до изменения значений. Сохраняются незавершённые черновики; публикация
и ранее опубликованные скрытые/архивные записи требуют полноты RU/EN, связей,
целочисленных цены/вместимости и корректного открытия регистрации.
Справочники проверяются через зависимые мероприятия, включая indirect city.
Пустая HTML-разметка не считается переводом. Одинаковые явно заданные имена
допустимы. Cover del-array без upload снимает требование alt для отсутствующего
изображения. ARCHIVED enum разрешается по его фактическому XML_ID с проверкой
принадлежности; ACTIVE=Y/ARCHIVED=Y и архив непубликовавшегося draft отклоняются.

Numeric PRICE_KOPECKS в закреплённом ядре округлял допустимый контрактом максимум.
Добавочная precision migration N→S сохраняет ID/подпись/UUID/editor data,
проверяет исторические значения до DDL и возобновляется после частичной записи.
Отдельный interruption test остановился после N→S и первого setter:
raw значения `100, 200.0000, 300.0000`, после повтора `100, 200, 300`.
Конкурентный setter со старыми metadata отказывает без записи; точный retry
сохраняет `9007199254740991`. Первоначальные RED этого race и cover deletion
сменились targeted GREEN 3/30.

Marker создаёт реальная публикация до ACTIVE SQL, не fixture. Native published
Add сначала сохраняется N и активируется guarded Update. Независимое соединение
в before-activation observer увидело N; искусственный veto активации оставил N
с консервативным marker. Скрытие/архив/повтор не снимают защиты и не требуют
доступности Symfony. Native form/bulk hide/republish/mixed delete проверены HTTP.
Удаление справочников с существующими ссылками запрещено. При marker удаление
всех пяти own blocks запрещено консервативно до native type-delete sibling steps.
Uninstall отказывает до снятия регистраций/опций; без marker сохраняет настоящий
редакторский контент и чужие настройки, reinstall сохраняет ID и правку.
Lifecycle имеет 24 симметричные регистрации.

Один DB-scoped lock сериализует mutations/delete/uninstall/DDL, а не отдельные
несвязанные locks. Два реальных PHP worker используют barriers: ожидание
подтверждается MySQL PROCESSLIST User lock для известного connection ID.
Проверены обе стороны publication/delete с внешним commit и rollback,
publication/iblock-delete, reference/dictionary delete или incomplete edit,
publication/uninstall и precision upgrade/editor. Состояние перечитывается
после acquire, включая актуальную регистрацию модуля вместо stale cache.

Lock живёт до реального закрытия nonpersistent native connection, не after-event
и не RELEASE_LOCK. Reentry проверяет owner без recursive refs. Raw/D7 RR
transactions с уже прочитанным snapshot, autocommit=0, reconnect/ownership loss,
timeout, существующие savepoints и outer commit/close boundaries покрыты.
Первый acquire в чужой transaction отказывает без её commit/rollback.
Pinned Percona не имеет `@@in_transaction`; app DB права не расширялись.
Fail-closed probe допускает idle только при errno 1305 на RELEASE после успешного
случайного SAVEPOINT. Installer/DDL дополнительно требуют idle у владельца lock.
Оба implicit-commit regressions сначала дали настоящий RED, затем targeted
GREEN 5/35 вместе с iblock race и timeout.

Дополнительный regression сломанного mysqli resource дал RED 3 раза:
наружу выходил Error вместо безопасного DomainException. После boundary fix
полный ContentLockTest: 11 PASS /97 assertions. Mutation-check с отключённой
фиксацией marker дал ожидаемый FAIL при фактически активном Add без marker;
исходный код восстановлен и проверен последующим полным suite.

Свежие проверки перед отметкой этих задач:

- Полный CMS suite: **129 PASS /1482 assertions**, exit 0, 300.00 секунд.
  Это suite до отдельной реализации demo, не сквозная CMS → Web приёмка.
- Первый полный прогон: 128 PASS /1 FAIL /1468 assertions. BootstrapTest
  удерживал idle lock родителя во время child configure, получая timeout.
  Явный standalone regression воспроизвёл отказ; Runtime test helper теперь
  заканчивает idle unit of work закрытием соединения, как AdminHttp.
  Production lock не ослаблялся. Targeted BootstrapTest: 2 PASS /25.
- PHPStan собственного кода: PASS. CS Fixer: 86 файлов /0 fixable, PASS,
  включая уже написанные, ещё не принятые demo tests.
- Изолированный Chromium повторно прошёл RU/EN time edit, fold rejection/
  offset, native copy, login/reload/logout при Pacific/Honolulu и включённой
  TLS verification. Скриншоты RU/EN просмотрены; известные `.default` CSS403
  остаются, pageerror 0. Browser gate не подтверждает IAM или Web.
- После завершения suites/browser отдельный PHP process подтвердил точный
  исходный SHA-256 ACL, отсутствие global show_xml_id и fixture blocks.
- `git diff --check`, `bash -n`, artifact/recovery guard tests: PASS.
  Guard fixtures не являются новым restore.

Context7 повторно не нашёл Sprint Migration; API VersionManager/VersionConfig
для следующего demo проверяется по установленному pinned 5.16.1 source.
Предыдущие review замечания проверены приведёнными regressions. Новое сообщение
координатору с результатами не доставлено: mailbox вернул terminal_not_found.
Независимый повторный review после этих последних правок не заявляется.

## Демонстрационный Набор 3.6

Продолжение после восстановления сессии проверило уже сохранённую demo-версию,
не переписывая её. `ContentDemo20261120000003` запускается отдельным `demo`,
не обычным `up`; CLI и версия требуют точный opt-in и выделенное имя тестовой БД.
Набор включает RU/EN, два города/пояса, спикера, тему, платное/бесплатное,
будущее открытие, скрытое, архивное и неполный draft. Пять полных мероприятий
проходят настоящую публикацию. Аккаунты, IAM-роли и назначения не создаются.

Стабильные CODE сохраняют UUID и редакторскую правку при повторе самого `up`.
Sprint использует отдельную history; реальный дочерний CLI дважды создаёт
одну запись history. Ошибка в середине откатывает весь граф вместе с markers,
повтор проходит. README содержит отдельную команду и ограничения.

Свежий targeted demo: 10 PASS /85 assertions. Полный CMS suite до добавления
следующих service/snapshot классов: **139 PASS /1567 assertions**, 318.05 секунд.
PHPStan PASS, CS Fixer 87 файлов /0 fixable. После завершения последующих
targeted suites отдельный процесс снова подтвердил точный исходный ACL,
отсутствие global `show_xml_id` и test-owned namespace. Этот baseline не
выдаётся за проверку новых служебных endpoints или за CMS → Web интеграцию.

Повторная отправка фактических результатов координатору на исходный mailbox
вернула `terminal_not_found`; проверка входящих текущего terminal не дала сообщений.
Runtime остаётся под единоличным управлением текущего агента.

## Служебный API, Текущие Назначения И Снимки 4.3/5.1/5.2/5.3

`public/content.php` проверяет отдельный read Bearer до CMS bootstrap, не
принимает browser cookies и reverse-direction credential. Ответы имеют
no-store, безопасные Problem Details/requestId и не создают browser session.
При review найден пропущенный обязательный WWW-Authenticate: unit regression
дал RED, после исправления ServiceApi suite 18 PASS /67 assertions.

Native worker ограничен supervisor: 1.8 секунды wall clock, ограниченный stdout,
stderr не транслируется. Проверены зависший OnPageStart, прямой вывод sentinel/
credential, 13-МиБ flood и настоящий SQL stall при удерживаемой другим процессом
таблице свойств. Последний тест вернул безопасный 503 до 2.3 секунды, не оставил
header/delivery/page, после снятия блокировки повтор успешно собрал снимок.
Отдельный SQL stall targeted: 1 PASS /12 assertions.

Снимок читает InnoDB в read-only RR consistent view, проверяет ревизию и
отсутствие mutation owner до/после чтения. Сборка сериализована DB-scoped
named lock без очереди. JSON bytes материализуются транзакционно; UUID-порядок,
отсортированные связи, page SHA-256 и aggregate checksum проверены.
Never-published draft не мешает экспорту; скрытый/архивный контент сохраняется.
Смена city отдельным native PHP worker между чтениями не меняет прежние страницы.
Тесты проверяют TTL 300 секунд, mismatched/unknown/expired handle, неправильную
страницу, broken graph и превышение page budget без публикации нового handle.

Текущий manifest кешируется не более 5 секунд для той же ревизии/pageSize.
Изменения пяти видов и обоих native property paths инвалидируют кеш.
Mutation-check без условия REVISION дал ожидаемый FAIL на city update;
условие восстановлено и последующий полный suite прошёл. Batched source test
сравнивает 1 и 17 мероприятий: число запросов одинаково, N+1 не появился.
Raster media повторно проверяется по local bytes и stored metadata, экспорт
требует явный HTTPS origin; invalid origins и несовпавший FILE_SIZE отклоняются.

Current assignments не используют snapshot/role cache. Review выявил чтение
во время чужой незавершённой native mutation: новый regression дал RED.
Теперь writer owner, revision change и stale caller transaction дают отказ.
Targeted assignments/HTTP после исправления: 6 PASS /58 assertions.

Свежие проверки до следующего этапа organizer adapter:

- Full CMS Pest: **172 PASS /1849 assertions**, exit 0, 362.44 секунды.
  Предыдущий 170/1825 был до последних двух regressions и не заменяет этот.
- Native nginx/FPM acceptance с временными раздельными ключами:
  **1 PASS /27 assertions**, после удаления previous key **1 PASS /26**.
  Существующий cms-php временно пересоздан только в собственном project,
  затем исходное отсутствие трёх ключей проверено заново. Private env не менялся,
  те же CMS volumes сохранены; reset/restore/bootstrap/license не выполнялись.
- PHPStan служебного CMS-кода PASS; CS Fixer 104 файла /0 fixable, PASS.
  Новые organizer adapter классы требуют следующего собственного полного gate.
- `bun run lint:contracts` и `bun run generate:check` PASS: четыре source API,
  generated output свежий. Contract ignore baseline не расширялся.
- Artifact/recovery guard suites PASS; это не новый runtime restore.
- После завершения всех CMS suites отдельный PHP process подтвердил точный
  исходный ACL hash, отсутствие global show_xml_id и fixture namespace.
- `git diff --check` PASS. Независимый новый review не заявляется:
  исходный coordinator mailbox по-прежнему возвращает terminal_not_found.

README содержит конфигурацию, ротацию и безопасную диагностику. Эта приёмка
проверяет producer CMS и его текущие назначения, не IAM role decision,
потребитель Symfony, заказы, outbox или CMS → Web deadline.

## Роли И Организаторы 4.1/4.2

`OrganizerDirectory` обращается к source EventHub OpenAPI через проверяющий TLS
HTTPS adapter. Поиск ограничен, IDs сохраняются как exact opaque строки,
redirect/cookie/global HTTP hooks и кеш роли не используются. Весь проверяемый
набор до 100 IDs проходит один worker с общим deadline 1.8 секунды, а не
100 независимых полных таймаутов. Неверный, отозванный, oversized, stalled или
несовместимый ответ не даёт разрешения. Настоящий EventHub/IAM endpoint этим
не реализован.

Администратор связывает активный CMS account с подтверждённым ID, не меняя
группы и не выдавая EventHub роли. Маркетолог выбирает несколько назначений
внутри native admin shell. Native форма хранит проверенный набор и ссылку
на выбор; copy заново подтверждает переносимые IDs и создаёт новый UUID.
Неизменённые назначения и удаление всего набора не требуют доступности IAM.

`ContentAccess` перечитывает активность аккаунта/групп и периоды членства,
привязку и актуальное назначение. Старая CMS session не служит кешем прав.
Организатору разрешены только capacity/hide своих событий под общей блокировкой;
сочетание откатывается целиком при native veto. Одноразовые property/hide scopes
снимаются в finally. Гость, чужой организатор, native write/property/Add/Delete
и bulk не получают эти scopes. Структурные удаления доступны только CMS admin.
POST проверяет native CSRF и точный набор полей; ошибки не раскрывают исключения.

Два найденных обхода получили проверяемые regressions:

- Старый preflight одного CIBlockElement мог пережить завершённую операцию и
  вернуть отозванное standalone setter назначение. Регрессия сначала дала FAIL.
  Теперь каждый новый preflight удаляет старую prepared entry до сравнения,
  сохраняя exact reuse только внутри одной native Add/Update.
- Пустой набор checkbox не присылает `selected`; native SetPropertyValuesEx
  с `[]` не очищал множественное свойство. Два настоящих HTTP regression дали
  **2 FAIL /40 assertions**: назначения оставались, прежний организатор менял
  capacity после якобы выполненного отзыва. Теперь только точный пустой список
  передаётся как native `false`. Повтор: **2 PASS /41 assertions**, 10.87 секунды.
  Проверены очистка маркетологом при outage и последующий отказ старой сессии
  после очистки администратором при действующей IAM fixture-роли.

После исправления общий organizer targeted suite:
**20 PASS /157 assertions**, exit 0, 39.03 секунды.
Независимый read-only reviewer повторно проверил P1 fix и обе HTTP regressions,
новых замечаний не сообщил; runtime/PHP/browser сам не запускал.
Ранее mutation-check с отключённым whitelist действительно изменил capacity
и дал FAIL; whitelist восстановлен до итоговых прогонов.

Следующий полный suite прошёл **192 PASS /2006 assertions**, 406.44 секунды,
но отдельный post-suite probe обнаружил оставшиеся test-only
DirectoryRequestGuard hooks. Поэтому этот прогон не считался окончательным
доказательством восстановления runtime. По pinned EventManager.unregister
подтверждено точное сравнение не только include path, но и serialized
`toMethodArg`. В helper отсутствовал последний `[$path]`.
Новые nested-callback regressions для успеха и исключения сначала дали
**2 FAIL /6 assertions**, после точного unregister — **2 PASS /8 assertions**.
Проверяется не только удаление внутреннего hook, но и сохранение внешнего.
IDs сравниваются как boolean, private arguments не попадают в failure diff.
Отдельно через native EventManager снята 31 устаревшая собственная регистрация:
проверены точные class/method/include path/arguments и отсутствие private
fixture-файла; неизвестные или действующие регистрации cleanup отказывается
трогать. Чужие строки не удалялись.
Повтор общего organizer targeted suite: **22 PASS /165 assertions**,
exit 0, 39.26 секунды.
Независимый read-only reviewer проверил точное matching arguments и обе
nested-callback regressions, замечаний не сообщил. Его review не доказывает
отсутствие старых hooks: для этого сохранён отдельный runtime probe.

Полный повтор после hook fix: **194 PASS /2014 assertions**, 406.97 секунды.
Независимый post-suite process подтвердил все 10 state checks, включая отсутствие
test request hooks. Следующая проверка границы exact opaque ID выявила ещё один
дефект, поэтому этот full не подменяет окончательный прогон после его исправления:
native `PROPERTY_ORGANIZERS` фильтр использовал CI collation и показывал чужое
название при IDs, различавшихся регистром. Detail/change уже сравнивали строки
строго, но этого было недостаточно для списка.
Настоящий HTTP regression с двумя case-distinct IDs, содержащими кавычку,
и 22 чужими событиями дал **1 FAIL /27 assertions**. `assignedEvents` теперь
сравнивает значение как binary до ORDER/LIMIT/OFFSET; возвращает только 20 своих
строк и признак продолжения, не раскрывая количество чужих совпадений.
Native схема и collation не менялись. CMS editor/admin сохраняют штатный список.
Повтор проверил изоляцию обеих сторон, вторую страницу, SQL escaping и отказ
чужому detail: **1 PASS /39 assertions**, 7.27 секунды.
Общий organizer suite после этого исправления: **23 PASS /204 assertions**,
46.30 секунды. PHPStan после явного MysqliConnection guard PASS;
CS Fixer 123 файла /0 fixable, PASS.
RU/EN organizer browser gate заново прошёл вход в событие через список,
native copy, capacity/hide, outage, UI-очистку назначений и отзыв доступа.
Первый операторный selector ошибочно ожидал `event` последним query parameter;
после исправления selector на фактический URL полный повтор завершился exit 0.

Свежие операторные gates после P1 fix:

- Изолированный Chromium прошёл RU/EN admin binding, клавиатурный multiselect,
  native copy с новым UUID и сохранёнными подтверждёнными назначениями,
  capacity/hide, outage refusal и настоящий отзыв через снятие всех checkbox
  администратором. PHP fixture только проверяет пустые persisted назначения,
  не очищает их вместо UI. Login/reload/logout и exact restoration проверены.
- Первый повтор остановился из-за live `.nth()` locator в операторном скрипте:
  после снятия первого checkbox индекс второго больше не существовал.
  Это не PASS. Скрипт исправлен на выбор первого оставшегося checked control;
  следующий полный browser gate завершился exit 0.
- Отдельный time gate повторно прошёл RU/EN local edit, fold rejection/offset,
  native copy и неизменность сохранённого момента при Pacific/Honolulu.
  TLS verification включена, private NSS trust только во временном каталоге.
- RU/EN/mobile screenshots просмотрены. Собственные organizer controls
  помещаются в 390px viewport; native Bitrix shell сохраняет широкий layout.
  Pageerror 0; прежние `.default` CSS403 не скрывались и guard не ослаблялся.
- Native nginx/FPM rotation: **1 PASS /27 assertions**, после удаления previous
  key **1 PASS /26**. Пересоздавался только собственный cms-php с теми же томами.
  Исходное отсутствие трёх service keys подтверждено после finally; private
  env не менялся. Это не новый restore и не проверка реального IAM.
- PHPStan PASS; CS Fixer **123 файла /0 fixable**, PASS.
- `bun run lint:contracts`, `bun run generate:check`, api-client typecheck PASS.
  Четыре source API, прежние 17 ignores, 35 generated файлов свежие.
  Api-client unit tests вне sandbox: **40 PASS**, три файла.
- Artifact/recovery guard suites и `bash -n` PASS. Проверка archive fixtures
  не является фактическим новым восстановлением CMS.

После исправления hook cleanup organizer browser gate повторён целиком:
exit 0, включая UI-очистку всех назначений и отказ прежнему организатору.
Следующий отдельный PHP process прошёл все 10 state checks: точный ACL hash,
отсутствие global show_xml_id, fixture type/groups/accounts, test request hooks
и native compatibility types, зарегистрированный модуль с ровно 24 handlers,
исходное отсутствие service keys. Это post-browser проверка, не замена
post-suite probe. Native FPM rotation после неё повторно прошёл те же 27/26
assertions с восстановлением исходных ключей и прежних томов.

Private browser evidence хранится вне Git. Credentials, cookies, CSRF и
snapshot tokens не публиковались. Отправка handle
`term_73e53dd6-761e-49f4-aa96-08acccd93b77` и фактического targeted результата
на исходный mailbox координатора снова вернула `terminal_not_found`;
сообщение не доставлено. Проверка входящих текущего terminal: сообщений нет.

## Повторный CMS Gate После Возобновления

Продолжение 20 ноября прочитало сохранённую реализацию и актуальные artifacts:
исходный прогресс уже составлял 18/31, а не ранние 7/31. UUID/raw guard,
публикация, блокировки и adapter не переписывались.

Первый новый полный прогон завершился exit 2: **94 PASS /101 FAIL /442 assertions**.
Content acceptance отказал из-за занятого файлового lock. Read-only диагностика
подтвердила живой PHP Pest с открытым descriptor этого lock. Процесс и lock
не удалялись и не завершались принудительно; владелец закончил работу сам.
После этого отдельный probe подтвердил все 10 исходных state checks перед
повтором. Этот отказ не считается проверкой бизнес-поведения.

Свежие проверки сохранённого exact opaque-ID исправления:

- Полный CMS Pest: **195 PASS /2053 assertions**, exit 0, **411.98 секунды**.
  Включены Unit/Integration/Runtime, native forms, publication/deletion races
  и регрессия case-distinct organizer IDs до пагинации.
- Отдельный organizer suite: **23 PASS /204 assertions**, exit 0,
  **46.36 секунды**; четыре Directory/Assignments/Permissions/AdminHttp файла.
- PHPStan PASS; CS Fixer **123 файла /0 fixable**, PASS.
- Organizer Chromium gate завершился exit 0: RU/EN, admin binding, keyboard
  multiselect, native copy, capacity/hide, outage refusal и UI-отзыв назначений.
  Time Chromium gate отдельно завершился exit 0: RU/EN local edit, DST fold
  rejection/explicit offset, native copy и Pacific/Honolulu.
  TLS verification включена, trust/profile изолированы; screenshots просмотрены.
  Pageerror 0; известные native CSS403 не скрывались и ACL не расширялся.
- Независимые процессы после full suite и после каждого browser gate подтвердили
  все 10 state checks: точный исходный ACL hash, отсутствие global show_xml_id,
  fixture namespace/accounts/groups и test hooks, 24 module handlers и исходное
  отсутствие service keys.
- Повторный read-only review exact assignment query и HTTP regression не нашёл
  блокирующих дефектов; reviewer runtime не запускал.
- `bun run lint:contracts`, `bun run generate:check`, api-client typecheck PASS;
  api-client unit **40 PASS**, три файла, вне sandbox.
- Oxfmt затронутых Markdown, `git diff --check`, `bash -n`,
  artifact/recovery guard suites PASS. Последние не означают новый restore.

Эти результаты закрывают CMS adapter/authorization задачи 4.1 и 4.2.
Реальный IAM (4.4), Symfony consumer/read-модель (6.*), сквозные 7.1/7.2
и окончательные общие 7.3/7.4 остаются открыты. Разрешённый API runtime
PHP 8.5/PostgreSQL не предоставлен, новый или чужой runtime не использовался.
Повторная отправка фактического статуса на исходный mailbox координатора
вернула `terminal_not_found`; адресованное текущему terminal `check` дало
`No messages`. Коммитов, push, reset/restore/license/core updates не было.

## API Content: Проверки 23 Ноября 2026

После явного согласия пользователя на отдельный API runtime создан собственный
project `eventhub-content-api-20261123-dc214cf1`: PHP 8.5.12, PostgreSQL 17,
RabbitMQ и SMTP/Toxiproxy fixtures. CMS volumes/network/settings не подключены,
host ports не опубликованы. Private env находится вне Git, содержимое не выводилось.
Зависимости установлены по `apps/api/composer.lock` без изменения lock.
Ни IAM, ни Booking, ни Web/relay от имени соседнего change не реализовывались.

Добавлены две Doctrine migrations, постоянные `content_document`,
`content_sync_state` и `content_outbox`, consumer/staging/полная schema+graph
валидация, атомарное применение и CLI sync/status. Read-модель не имеет ручного CRUD.
`EventConditionsProvider::known()` не обращается в CMS и не использует TTL.
`withLocked()` выполняет будущую запись callback на том же DBAL connection
в собственной транзакции с row lock; настоящий Booking остаётся отдельным gate.
Outbox хранит ровно одно намерение изменения начала на generation/event ID,
без отправки писем или broker relay. `created_at` не считается временем commit
или доказательством состава получателей.

Прямые ссылки на новые API проверки:
[consumer](../../../apps/api/tests/Unit/ContentConsumerTest.php),
[migration/rollback](../../../apps/api/tests/Integration/ContentMigrationTest.php),
[sync/restart](../../../apps/api/tests/Integration/ContentSyncTest.php),
[HTTPS/polling](../../../apps/api/tests/Integration/ContentTransportTest.php),
[conditions race](../../../apps/api/tests/Integration/ContentConditionsTest.php),
[atomic intent/crash](../../../apps/api/tests/Integration/ContentOutboxTest.php),
[safe diagnostics](../../../apps/api/tests/Integration/ContentDiagnosticsTest.php).

Проверки в собственном API Docker через `apps/api/bin/runtime.sh` с приватными
`API_ENV_FILE` / `API_DOCKER_NETWORK`:

- `composer test`: окончательно **91 PASS /422 assertions**, exit 0,
  **24.58 секунды**; Unit/Integration/HTTP, включая прежние технические
  RabbitMQ/Mailpit suites. Внешним адресатам письма не отправлялись.
  Предыдущий полный прогон до crash-after-commit теста: 90 PASS /417.
- `php bin/console cache:warmup --env=dev`, `composer analyse`: PASS,
  PHPStan level max, без suppressions. После review точная проверка string IDs
  потребовала явного typed string списка; промежуточный PHPStan FAIL исправлен,
  последующий анализ завершился без ошибок.
- `composer format`, `composer format:check`: PASS, **64 файла /0 fixable**.
  Собственные CMS/vendor/core не форматировались.
- `ContentMigrationTest`: настоящие Doctrine CLI down/up обеих пустых миграций,
  отказ при принятом поколении/истории и при lease другого процесса.
  Migration metadata не редактировалась вручную.
- Consumer tests отвергают schema/version, translation/reference/order/UUID,
  digest/bytes/page/expiry и time/price/HTML ошибки. Прежнее поколение сохраняется
  при разрыве страницы, исчезновении принятого события, stale source timestamp
  и повторном использовании UUID другим видом. Легальный первоначальный пустой
  снимок принимается; изменение только JSON whitespace не создаёт поколение.
- `ContentTransportTest`: настоящий локальный HTTPS с временным CA только
  для тестовых клиентов, TLS verification включена. Проверены отказ без доверия,
  Bearer/snapshot headers без cookie, gzip и checksum декодированных bytes,
  redirect refusal, response/aggregate byte budgets и общий deadline.
  Настоящий `app:content:sync --loop` получил 503, затем сам принял полный снимок
  в следующем десятисекундном цикле и завершился по SIGTERM.
  Это HTTPS fixture, не реальная CMS → API интеграция.
- Два независимых sync process сериализуются на всём network/apply цикле.
  SIGKILL на download barrier освобождает session lease; reconnect запрещает
  позднее применение staging старым владельцем. Данные читаются отдельным
  PHP process после повторных сбоев и с моделируемым возрастом успеха 90 дней.
  Это проверка отсутствия TTL, а не ожидание сбоя продолжительностью 90 дней.
- `ContentConditionsTest` использует настоящую PostgreSQL row-lock гонку двух
  PHP processes и тестовую запись: принятая старая цена сохраняется, после apply
  видны hidden/новый лимит/новая цена. Callback failure откатывает запись.
  Настоящие места, подтверждение цены и заказы отсутствуют.
- `ContentOutboxTest`: SQL commit failure откатывает content+intent вместе.
  Отдельный процесс убит SIGKILL после успешного commit, до acknowledgement
  цикла: повтор оставляет generation 2 и ровно один intent.
  Targeted после добавления crash-after-commit: **3 PASS /20 assertions**.
- Диагностика различает upstream failure, invalid snapshot и storage failure,
  сохраняет последний успех и не выводит DSN/key/upstream body.

Независимый read-only review выявил два дефекта, оба сначала воспроизведены
регрессиями: **3 FAIL /20 PASS /35 assertions**. Проверка `down()` без общей
блокировки могла удалить конкурентно принятые данные; теперь transaction-level
advisory fence с тем же sync key удерживается до конца DDL transaction.
`SORT_REGULAR` отождествлял opaque `"1"` и `"01"`; после проверки типов используется
точное string сравнение, exact duplicates по-прежнему запрещены.
После исправлений targeted: **23 PASS /39 assertions**.
Follow-up review не нашёл оставшихся обязательных замечаний; reviewer не запускал
runtime и не подтверждал GREEN независимо. Поздняя SIGKILL-after-commit regression
добавлена отдельно и включена в окончательный полный прогон.
Протокол advisory locks сверялся с Context7 PostgreSQL 17; порядок транзакции
Doctrine проверен по установленному pinned source.

Общие проверки:

- `bash apps/api/bin/test-product-config.sh` вне sandbox: PASS после добавления
  проверки передачи CMS env API/worker. Отрицательные host/origin и отсутствующий
  restore set ожидаемо отклонены; CMS/product не запускались.
  Ранний sandbox запуск с Docker permission error не считается чистым PASS.
- `bun run lint:contracts`, `bun run generate:check`: PASS, четыре source API,
  прежние 17 ignores, generated output свежий (35 файлов).
- Api-client typecheck PASS; unit **40 PASS /3 файла** вне sandbox.
- Scoped Markdown format-check, `bash -n` изменённого config runner,
  `git diff --check`: PASS.

На тот момент новый полный CMS gate был **не выполнен**: согласованный
`/tmp/eventhub-bitrix-content-restore-1M3Esg/cms.env` отсутствует; команда `cms.sh test`
отказала на `realpath` до запуска PHP. Read-only `docker ps` по project
`eventhub-scaffold-bitrix-cms-content-20261120b` не нашёл контейнеров.
Чужие durable env не использовались, новый CMS/restore/bootstrap не создавался.
Поэтому свежие CMS PHPStan/Pest, RU/EN/native-copy browser и отдельная проверка
ACL/show_xml_id были недоступны. Исторические CMS 195 PASS /2053 assertions
и restoration gates выше сохраняются как история, не выдаются за новый прогон.
Тогда задача 7.3 осталась открытой; повторная проверка описана ниже.

README API и CMS обновлены для независимого sync process, раздельных credentials,
ротации, диагностики, остановки/повтора/полной сверки и недеструктивного отката.
README commands для app-local CLI проверены тестами; полный production deployment
и обновление/restore живой CMS в этой сессии не выполнялись.
Коммитов, push, reset, удаления volumes, принятия лицензии и core updates не было.

После проверок поочерёдно отмечены 6.1–6.6 и 7.4 с повторным чтением apply
instructions после каждой отметки: **27/31**. Открыты реальные IAM/Booking/Web
gates 4.4/7.1/7.2 и свежий общий CMS/API gate 7.3.
Итог доставлен действующему координатору через Orca (`msg_46f0b023f0e9`);
его mailbox terminal-only, доставка не сохраняется после закрытия терминала.
Предыдущая попытка с неверным `terminal:` prefix не доставилась и не считалась
успешной. Собственный API runtime и persistent volume оставлены без удаления.

## Внутреннее Чтение Content

6.7: `ContentReadProviderTest` сначала дал **4 FAIL** из-за отсутствующего
сервиса (после исправления порядка зависимостей тестового снимка). После
реализации на собственной PostgreSQL: **4 PASS /48 assertions**. Проверены
ключевое продолжение, повтор чтения, RU/EN и скрытый документ, пакеты по всем
видам связей, неизвестный UUID, пределы запроса, отсутствие смешивания
поколений до и после commit на втором соединении. Весь API `composer test`:
**95 PASS /470 assertions**. После уточнения PHPDoc PHPStan max: PASS (31 файл),
CS Fixer dry-run: PASS (69 файлов, 0 исправлений). Эти тесты не проверяют
публичную выдачу и доступ к скрытому контенту в готовом Catalog.

6.8: `RescheduleIntentReaderTest` сначала дал **3 FAIL** из-за отсутствующего
сервиса; вместе с `ContentOutboxTest` после реализации: **6 PASS /52 assertions**.
Проверены составной курсор в одном поколении, повторное чтение, предел 100,
пустой хвост и новый переход после него, A→B→A, чтение после запуска независимого
PHP-процесса и сохранение исходных намерений. Фиксированный идентификатор потока
`cms-content` доступен потребителю; его переиспользование для
иной истории без согласования не предусмотрено. Нет импорта в Booking, отправки
или подтверждения доставки через Content.

Итоговый API на собственной PostgreSQL и PHP 8.5: `composer test`
**98 PASS /502 assertions** (25.11 с), PHPStan max **35 файлов**, CS Fixer
**74 файла /0 fixable**. `bun run lint:contracts` и `bun run generate:check`:
PASS, четыре исходных API и 35 generated файлов, прежние 17 ignores.

## Изолированная Проверка CMS И API (7.3)

`docker ps -a` нашёл три остановленных контейнера собственного CMS project
`eventhub-scaffold-bitrix-cms-content-20261120b`, которых не было в прежнем
выводе `docker ps`. Запущены только эти контейнеры с их прежними томами.
Private env не восстанавливали и не извлекали. `bootstrap/cms.php ready`
подтвердил `main 26.150.0` и работоспособность модуля и БД; это проверка
готовности, не bootstrap, restore, принятие лицензии или обновление ядра.

- Первый полный CMS `composer test` был прерван на стандартном лимите
  Composer в 300 с. Немедленный повтор отказал из-за оставшегося namespace
  фикстуры (100 FAIL /95 PASS). После read-only сверки принадлежности прерванному
  прогону удалены только пять пустых тестовых инфоблоков, их тип, две группы
  без участников и временная таблица этого прогона. Более старая таблица
  фикстуры не затрагивалась. Ни один из этих прогонов не считается PASS.
- Полный CMS `COMPOSER_PROCESS_TIMEOUT=900 composer test` в существующем
  `cms-php` на выделенной тестовой БД: **195 PASS /2053 assertions**,
  exit 0, 440.54 с. Включены реальная публикация и конкурентное удаление,
  запрет raw-переноса, native HTTP формы RU/EN и копирование.
  Новый отдельный Chromium gate не запускался.
- После Pest отдельный read-only процесс подтвердил точный исходный
  SHA-256 `.access.php`, отсутствие глобального `show_xml_id`, тестового типа,
  групп, инфоблоков и новых временных таблиц; все 24 обработчика модуля
  зарегистрированы. Состояние site-local `show_xml_id` сверил сам тест.
- CMS PHP 8.4.27: `composer lint` PASS, `composer format:check`
  **123 файла /0 fixable**. API PHP 8.5.12 в своём runtime: `composer test`
  **98 PASS /502 assertions**, exit 0, 25.55 с; `composer analyse`
  **35 файлов**, PASS; `composer format:check` **74 файла /0 fixable**.
- `bun run lint:contracts` PASS (четыре API, 17 прежних ignores);
  `bun run generate:check` PASS (35 файлов); api-client typecheck PASS,
  unit **40 PASS** в трёх файлах вне sandbox после `spawnSync bun EPERM`
  внутри sandbox.

7.3 закрыта как изолированная проверка. Она не проверяет реальные
IAM, Booking, кабинеты и путь CMS → Symfony → Web за 30 секунд.

Перед объединением с `add-eventhub-business-api` найдена коллизия:
разные миграции Content и Background использовали `20261123120000`. Миграция
Content перенумерована в `20261123120500` без изменения SQL; `20261123121000`
сохранила номер и порядок. По read-only сравнению в двух worktree теперь
совпадает только общая исходная миграция.

Проверка с новым номером сначала упала на отсутствии версии. Обе пустые
миграции откатились штатно и применились повторно только на собственной
`eventhub_test`, без ручного изменения таблицы версий. `ContentMigrationTest`:
**4 PASS /16 assertions**, весь API `composer test`: **98 PASS /502 assertions**,
25.09 с; `composer analyse`: **35 файлов**, PASS; `composer format:check`:
**74 файла /0 fixable**. Соседний worktree и его окружение не изменялись.

## Живая Проверка CMS → IAM (4.4)

Выделенная CMS `eventhub-scaffold-bitrix-cms-content-20261120b`, Bitrix
`main 26.150.0`, Content `1cb9e4241e933b850791259a5544a25b0121589e`.
Закрытые маршруты Symfony проверены на API ревизии
`e9c62e86f4120c50c420ef6d549f3ae65ccca6d9`, с настоящими IAM ролями,
без прямого чтения таблиц IAM из CMS. Связь через временный ограниченный TCP
relay с проверкой имени TLS и отдельным доверенным сертификатом в CLI-процессе.
Запрос без Bearer вернул `401`. CMS использовала штатный `OrganizerDirectory`
с дочерним HTTP worker и `AdminPage::submit` в Bitrix CLI с настоящими
CMS-аккаунтом и БД. Это не проверка реального IAM через browser/FPM.

- **Действующая роль:** поиск нашёл тестового организатора, проверка ID
  вернула `200`. Штатные привязка и назначение прошли, организатор увеличил
  вместимость `eh-demo-paid` с 50 до 51.
- **Отзыв роли:** проверка вернула `404`, поиск перестал возвращать
  организатора. CMS сохранила привязку и назначение, но отклонила текущую
  проверку роли и действие, совмещавшее изменение вместимости и скрытие.
  Вместимость осталась 51, мероприятие осталось опубликованным. После
  возврата роли проверка вернула `200`, действие снова разрешено.
- **Недоступность IAM:** первый прогон получил `503`, но не дошёл до действия
  в CMS и не засчитан. В повторе CMS загрузилась и авторизовала тестового
  организатора до окна недоступности справочника. При живом `503` CMS
  отклонила и проверку, и изменение мероприятия; вместимость и статус не
  изменились. После восстановления справочника подтверждены `200` и разрешение
  штатного действия.
- **Очистка:** восстановлены исходные UUID, вместимость 50 и пустое
  назначение. Временный CMS-аккаунт и его привязка удалены. Удалены relay,
  файлы сценария и временные копии публичного сертификата. Обычный запуск
  в CMS-контейнере не получил адрес временного relay или непустой ключ
  справочника. `content-ready` прошёл, сохранены 5 инфоблоков и 12 демозаписей,
  включая 6 мероприятий. SHA-256 `.access.php` совпадает с исходным
  `42887787c40274ebdcc257a5ccfd00cbb57e40ebdf1b24c0d9b7a161bcdddc32`.

4.4 закрыта. Обратное обращение Symfony к CMS проверено отдельным прогоном ниже.

## Живая Проверка Назначений Symfony → CMS (API 9.3)

24 ноября 2026 года Symfony `BookingViews` в выделенном API runtime читал
назначение `eh-demo-paid` через настоящие CMS nginx/FPM и HTTPS с проверкой
CA и имени. CMS Content: `1cb9e4241e933b850791259a5544a25b0121589e`.
По сверке владельца API, проверенный consumer был незакоммиченным файлом
с Git blob `a82b65b90729fe570ff4229e3eba60622ff7969f`; API HEAD сам по себе
не идентифицирует эту реализацию. Временный HTTPS edge разрешал только GET
назначения выбранного мероприятия и не публиковал порт на хосте.

Условия мероприятия подготовлены в API штатной загрузкой синтетического
снимка. В нём намеренно оставили устаревшее назначение; текущие полномочия
проверялись только по живому ответу CMS.

- **Назначение:** CMS вернула пустой список, Symfony отказал (`403`).
  После штатного назначения подтверждённого в IAM организатора CMS
  вернула ровно его ID, та же сессия Symfony получила `200` и увидела
  одну подтверждённую регистрацию. Снятие назначения вернуло пустой
  список и `403` без обновления снимка; назначение затем восстановили.
- **Роль и отказ сервиса:** при сохранённом назначении отзыв и возврат
  роли IAM дали `403` и `200`. Отдельно отказ relay дал организатору
  `503`, администратору `200`. Во время 25-секундной штатной CMS Content
  блокировки маршрут вернул `503 CONTENT_NOT_READY`, Symfony вернул
  организатору `503 CMS_ASSIGNMENT_UNAVAILABLE` (129 мс), а администратору
  `200` (29 мс). После снятия блокировки та же сессия организатора
  снова получила `200` (190 мс). Поколение снимка и подтверждённая
  регистрация не изменились.
- **Откат:** проверены исходный UUID, вместимость 50, публикация и пустой
  список назначений. Только `cms-php` пересоздан с исходной конфигурацией;
  IDs `cms-db` и `cms-web`, прежние тома и SHA-256 `.access.php` сохранены.
  `ready` и `content-ready` прошли. В исходной конфигурации нет активного
  или предыдущего ключа чтения: старый временный CMS read key отклонён
  с `503 CONTENT_NOT_READY`, без Bearer получен `401`. Это отключение
  служебного доступа, не ротация на другой активный ключ. На стороне IAM
  отозванный ключ отдельно получил `401`. Временные контейнеры и сети
  прогона удалены.

Прогон подтверждает проверку текущего назначения, отказ организатору и
доступ администратора. Он не проверял импорт живого CMS снимка в Booking
и гонки оформления; их проверили отдельным прогоном ниже.

## Живой Прогон CMS → Symfony Booking (CMS 7.1 / API 11.1)

24 ноября 2026 года настоящий Symfony `SnapshotConsumer → ContentSynchronizer →
SnapshotStore` принял полный снимок Битрикса через закрытый HTTPS с проверкой
CA и имени. Временный edge разрешал только snapshot POST/GET и не публиковал
порты. Использованы действующий выделенный CMS с main `26.150.0` и отдельная
PostgreSQL `eventhub_business_api_gate111`, миграции до `20261124190000`.
Исходный снимок принят как поколение 1. В `eh-demo-paid` штатно меняли по
одному условию, второе событие `eh-demo-free` служило SQL-барьером и не менялось.
Между сценариями исходные `150000` коп., `50` мест и `ACTIVE=Y` восстанавливали
штатно, сверяли чтением в CMS и повторно импортировали в Symfony.

| Изменение в CMS             | Импорт получил блокировку первым                 | Бронирование получило блокировку первым                       |
| --------------------------- | ------------------------------------------------ | ------------------------------------------------------------- |
| Цена `150000 → 175000` коп. | Поколения 1→2: обе новые попытки `PRICE_CHANGED` | 3→4: заказ принят по `150000`; свежая попытка `PRICE_CHANGED` |
| Снятие с публикации         | 5→6: обе новые попытки `BOOKING_CLOSED`          | 7→8: заказ принят; свежая попытка `BOOKING_CLOSED`            |
| Вместимость `50 → 1`        | 9→10: обе новые попытки `INSUFFICIENT_CAPACITY`  | 11→12: заказ принят; свежая попытка `INSUFFICIENT_CAPACITY`   |

Во всех шести сценариях проверены оба ожидаемых узла блокировки в PostgreSQL
через `pg_blocking_pids` с настоящими `CreateBooking` и `SnapshotStore`.
Отказы не создали receipt. В каждом сценарии SQL до/после подтвердил, что
у ранее принятого заказа сохранились цена/сумма, статус/срок, поколение и
число открытых periods; повтор под тем же ключом вернул прежний ответ.
Снижение вместимости ниже занятого дало остаток 0 без отмены броней.
Финальный снимок CMS принят как поколение 13 с прежними датами и условиями:
9 удержанных заказов, 9 receipts, 15 удержанных регистраций и открытых
periods, ни одной неверной суммы. 9 planned payment intents без provider IDs;
запущенных платежей, опубликованных outbox-записей, уведомлений, gateway
callbacks и маркеров переноса нет. Платёжные и почтовые workers не запускались.
Выделенная API БД сохранена для проверки.

- CMS Content: `1cb9e4241e933b850791259a5544a25b0121589e`; Git blob временного
  CMS runner: `03cc6529f1835dde2f5875e88d2907d5adaf53cb`.
- API HEAD: `c54461e4fa01d4d868e37b13999c1d89cc5228cf`. Проверенный прогон
  включал незакоммиченные файлы: `live-booking-snapshot.php`
  `b6d42adf445f61410329328883ccfbb9f18255d2`, `LiveSnapshotProbe.php`
  `72e5e3954001da86c80fa61ad834196b2e4f6bb4`, `BookingSnapshotRace.php`
  `fdc46802ea5a027c7c8f3137540b3407f03ab900`, `content-handoff-probe.php`
  `443c477ffd0e772a53ef1612c9cebfbb568c875b`, `booking-process.php`
  `f0718f5dbc5be5e2b433c2ed645b07643ce97a3c` и миграцию occupancy
  `c27c8f07a861bcdb8340b081f6ff7d505b3da1a8`. HEAD один не идентифицирует прогон.
- Откат проверен повторным чтением обоих событий. Исходная модель Compose
  сверена с работающими сервисами до и после временного overlay; пересоздан
  только `cms-php`. IDs `cms-db` и `cms-web`, тома и ACL SHA-256
  `42887787c40274ebdcc257a5ccfd00cbb57e40ebdf1b24c0d9b7a161bcdddc32` сохранены.
  `ready` и `content-ready` прошли. В исходной конфигурации без активного
  read key бывший временный Bearer получил `503 CONTENT_NOT_READY`, без Bearer
  получен `401`. Relay, edge, общий bridge и временные файлы ключей/CA удалены.

Вместе с живыми проверками 4.4 и API 9.3 это закрывает CMS 7.1.
Браузерный путь через настоящий Web и предел 30 секунд не проверялись (7.2).

## Traceability И Незавершённая Приёмка

Пути tests ниже относительны `apps/cms/tests/`, строки с `API` относятся к
`apps/api/tests/`; наличие CMS fixtures не означает
готовность внешней интеграции. Wire-traceability остаётся в source coverage
[CMS](../../../packages/contracts/cms/coverage.md) и
[EventHub](../../../packages/contracts/eventhub/coverage.md).
В строках с несколькими именами файлов каталог указан у первого.
Основные regressions этой итерации:
[native HTTP отзыв](../../../apps/cms/tests/Integration/OrganizerAdminHttpTest.php),
[preflight reuse](../../../apps/cms/tests/Integration/OrganizerAssignmentsTest.php) и
[права/rollback](../../../apps/cms/tests/Integration/OrganizerPermissionsTest.php).

| Требование                                             | Реальные проверки                                                                                                                                                               | Граница                                                               |
| ------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------- |
| Пять сущностей, связи, миграции и demo                 | Integration/ContentMigrationTest.php, ContentDemoTest.php                                                                                                                       | CMS; demo не создаёт IAM accounts                                     |
| UUID, RU/EN, native copy                               | Integration/ContentIdentityTest.php, OrganizerAdminHttpTest.php; Chromium gates                                                                                                 | Native CMS, не сайт                                                   |
| Публикация и полнота переводов                         | Integration/ContentValidationTest.php, ContentProtectionTest.php                                                                                                                | Сохраняется полнота hidden/archive                                    |
| Время и смена пояса                                    | Unit/EventTimeTest.php, Integration/ContentTimeTest.php; time browser gate                                                                                                      | UTC не зависит от browser timezone                                    |
| Безопасный текст и media                               | Integration/ContentSafetyTest.php, ContentSnapshotTest.php                                                                                                                      | Native upload и export проверяются раздельно                          |
| Роли, привязки и текущий отзыв                         | Integration/OrganizerDirectoryTest.php, OrganizerAssignmentsTest.php, OrganizerPermissionsTest.php, OrganizerAdminHttpTest.php; [живой прогон 4.4](#живая-проверка-cms--iam-44) | CMS → IAM; browser suite использует fixture                           |
| Необратимая защита и lifecycle                         | Integration/ContentProtectionTest.php, ContentLockTest.php, ContentConcurrencyTest.php, ModuleLifecycleTest.php, ModulePermissionsTest.php                                      | Настоящие публикации и межпроцессные гонки CMS, не booking            |
| Закрытый API, immutable snapshots, TTL, checksum и кеш | Unit/ServiceApiTest.php, Integration/ServiceHttpTest.php, ContentSnapshotTest.php, ContentSnapshotCacheTest.php, CurrentAssignmentsTest.php; Acceptance/ServiceFpmTest.php      | Producer CMS, не применение Symfony                                   |
| Readiness и сохранность runtime                        | Runtime/ContentReadinessTest.php, BootstrapTest.php, HttpTest.php; отдельный restoration probe                                                                                  | Тестовый runtime; новый restore не выполнялся                         |
| Durable read-модель и migration rollback               | API Integration/ContentMigrationTest.php, ContentReadModelTest.php, ContentSyncTest.php                                                                                         | Собственная PostgreSQL; без ручного CRUD                              |
| Ограниченное чтение принятого контента                 | API Integration/ContentReadProviderTest.php                                                                                                                                     | Внутреннее чтение; без HTTP и проверки прав Catalog                   |
| Consumer, sync, deadline, TLS и восстановление         | API Unit/ContentConsumerTest.php, Integration/ContentSyncTest.php, ContentTransportTest.php, ContentDiagnosticsTest.php                                                         | Настоящий HTTPS fixture, не CMS/Web                                   |
| Lock условий и атомарные намерения переноса            | API Integration/ContentConditionsTest.php, ContentOutboxTest.php; Unit/KnownConditionsTest.php                                                                                  | Два процесса/SQL commit/crash; живые гонки Booking проверены отдельно |
| Повторяемое чтение журнала переносов                   | API Integration/RescheduleIntentReaderTest.php                                                                                                                                  | Не импорт, доставка или UI-уведомления                                |
| Кабинеты, места и заказы                               | Живой прогон назначений API 9.3; живой прогон CMS → Symfony Booking 7.1                                                                                                         | 7.1 закрыта; Web не участвовал                                        |
| CMS → Symfony → Web за 30 секунд                       | Сквозной прогон через Web и его кеши не выполнен                                                                                                                                | 7.2 открыта                                                           |

README CMS обновлён для adapter/UI и безопасного обновления/отката с сохранением
UUID, markers и точной цены. Удалены устаревшие формулировки, будто producer
media export или CMS adapter ещё не существуют. Продуктовый rollback/restore
не выполнялся, инструкции будущего consumer не выдумывались.
CMS и API повторно проверены по 7.3 в собственных окружениях.

## Оставшиеся Ограничения

CMS → IAM проверена в 4.4, обратная проверка назначений и доступ администратора
при сбое проверены в API 9.3. Гонки применения условий с реальным оформлением
и сохранность принятых заказов проверены в 7.1. Для 7.2 остаётся сквозной
CMS → Symfony → Web, включая видимость обновлений за 30 секунд. Доставка
уведомлений из outbox отдельно не проверялась. Root full check не выполнялся.

Разрешение на отдельный API runtime получено 23 ноября. Первоначальный путь
к private env CMS отсутствовал; для возврата конфигурации использована
приватная копия, совпадение которой с работающими сервисами проверено до
прогона 7.1. Новый restore требует отдельного согласования и не заменяется
чужим окружением.
Consumer имеет общий byte/deadline budget, но измеренный предел 30 секунд до
ответа настоящего Web остаётся задачей 7.2 после готовности потребителей.

ACL изменялся только временно по согласованному сценарию и восстановлен точно.
Штатный Sprint installer добавил перечисленные пять файлов в собственном runtime;
прочие proprietary core, generated settings и чужие окружения не менялись.
Reset/restore/принятие лицензии в этой части работы не выполнялись. Push не выполнялся.
