# Входной Gate CMS

Дата: 2026-11-17. Ветка `feat/scaffold-bitrix-cms`, база
`e19bfd7795f56ea92882b498fa54a7a87479a25d`.
Все исследования выполнялись в этом worktree.

## Условия И Источник

Первоначальная остановка была лицензионной: EULA связывает скачивание/установку
с принятием условий. После неё пользователь явно написал в исходной сессии:
«Я согласен с условиями 1С Битрикс». Только затем были выполнены скачивание
и два чистых CLI install. Регистрация demo, получение ключа и активация не выполнялись.

- Страница: <https://www.1c-bitrix.ru/download/cms.php>.
- EULA: <https://www.1c-bitrix.ru/download/files/law/eula_bus.pdf>.
- Полученный официальный demo «Старт»: <https://www.1c-bitrix.ru/download/start_encode.tar.gz>.
- Документация: <https://docs.1c-bitrix.ru/pages/get-started/install-distr.html>.
- Архив вне Git: `/tmp/eventhub-scaffold-bitrix-cms-research/start_encode.tar.gz`.
- SHA-256: `ac3e80ba2f02d00b9a14a5f74423832154f5517f9e72cca4818529fba1ad2f01`.
- `bitrix/modules/main/classes/general/version.php`: main `26.150.0`,
  дата версии `2026-02-19 16:40:00`.

URL обновляемый: новый файл с этого URL не считается той же поставкой.
Используется сохранённый artifact с указанной checksum. Иной checksum требует
нового исследования installer; автоматического upgrade нет.

## Проверенная Комбинация

| Компонент            | Результат                                                                                                          |
| -------------------- | ------------------------------------------------------------------------------------------------------------------ |
| PHP                  | 8.4.27, Linux CLI                                                                                                  |
| PHP image            | `quay.io/bitrix24/php:8.4.27-fpm-v1-alpine`                                                                        |
| PHP digest           | `sha256:dd20f8d4cd02252c245e865bb1cc96b8fafae3592d3903c6df84c35e8acec7e2`                                          |
| СУБД                 | Percona Server for MySQL 8.4.11, не PostgreSQL                                                                     |
| DB image             | `quay.io/bitrix24/percona-server:8.4.11-v1-rhel`                                                                   |
| DB digest            | `sha256:2f479009a32b200e02687cc5343b4ac05926980a0f8033a1d3d487a3cfc6aa38`                                          |
| Требования installer | Штатный этап requirements пройден                                                                                  |
| Основные extensions  | mysqli/mysqlnd, mbstring, openssl, gd, dom/libxml, xml, SimpleXML, curl, session, iconv, intl, zip, zlib, fileinfo |
| PHP options          | `short_open_tag=1`, `memory_limit=512M`, `opcache.revalidate_freq=0`                                               |
| MariaDB / иные PHP   | Не проверены, совместимость не утверждается                                                                        |

## Unattended Install

Исследованы реальный обфусцированный wizard и доступные исходники utils/classes.
Публичный стабильный CLI API установки не найден. Адаптер исполняет неизменённый
`index.php` дистрибутива через CLI, разбирает DOM формы и штатные stage-ответы
wizard. Каждый этап выполняется отдельным PHP-процессом, потому что vendor
AJAX-этапы вызывают exit(). Браузер и заранее подготовленная БД не используются.

Этапы: welcome → agreement → check_license_key (без регистрации) → requirements →
create_database → create_modules → update_modules → create_admin → select_wizard.
Демонстрационный бизнес-сайт не устанавливается. Readiness проверяется загрузкой
реального prolog, регистрацией main и входом созданного администратора.
Адаптер привязан к checksum; неизвестный этап и отсутствие прогресса означают отказ.

Повторяемая исследовательская команда:

```sh
bash apps/cms/research/run-gate.sh UNIQUE_SUFFIX \
  /tmp/eventhub-scaffold-bitrix-cms-research/start_encode.tar.gz \
  /tmp/eventhub-scaffold-bitrix-cms-research/gate.env
```

Приватный env содержит `CMS_GATE_DB_PASSWORD`, `CMS_GATE_ADMIN_PASSWORD`;
значения не входят в исходники. Команда требует отсутствующих site/database томов
и не удаляет существующие. Проекты имеют префикс `eventhub-scaffold-bitrix-cms-`.
Портов и browser wizard нет. Команда в конце останавливает контейнеры,
сохраняя тома. Секретные промежуточные файлы остаются только на исследовательском
site volume; публиковать его содержимое нельзя.

Два чистых результата зафиксированы в исходной сессии:

| Проект                               | Результат                                                                                  |
| ------------------------------------ | ------------------------------------------------------------------------------------------ |
| `eventhub-scaffold-bitrix-cms-gate1` | main 26.150.0, PHP 8.4.27, DB 8.4.11, admin_authenticated=true, 19 модулей, 1 пользователь |
| `eventhub-scaffold-bitrix-cms-gate2` | тот же результат, вся установка одной командой, без ручной подготовки БД, exit 0           |

В продолжении сессии подтверждены D7-загрузка `EventHub\Content\Module`,
install/uninstall/install, идемпотентность, сохранение чужой настройки и RU/EN.
PHPStan использует исходники этого main только для symbol discovery, без
анализа/форматирования ядра и без глобальных suppressions. Отдельная отрицательная
fixture проверила обнаружение `return.type`.

## Текущая Граница Проверки

Повторный свежий запуск `gate3` в продолжении сессии **не выполнялся**:
automatic approval review отклонил команду, поскольку не посчитал согласие,
прочитанное из истории другой сессии, доверенным разрешением на принятие EULA.
Обход отказа не предпринимался. Затем пользователь явно разрешил новую установку
в текущей сессии; выполнен новый app-local install `runtime1`, а не повтор gate3.

Новый `apps/cms/compose.yaml` и `bin/cms.sh` прошли чистую установку:
main 26.150.0, свой модуль и admin authentication готовы. Проверены повторный
bootstrap, private settings, раздельные mounts, HTTP login через nginx/FPM,
отказ до Docker при отсутствующем/изменённом artifact. Закрыты 2.1/2.2.
Задача 2.3 дополнительно проверена реальным SIGTERM bootstrap между vendor-этапами:
новый проект `eventhub-scaffold-bitrix-cms-interruption-20261117a`, непустая БД,
нет ready marker. Повторный bootstrap отказал с `Partial installation`, не меняя
таблицы, число модулей/пользователей, settings и installer state. Проект остановлен,
тома сохранены. Down/up и восстановление (2.4) ещё не проверены.
Полный product Compose, HTTPS/cookie acceptance и общие hooks принадлежат другим
владельцам: 4.3/4.4 тоже не закрыты.

Основной checkout, dependency-only Compose, foundation и чужие сервисы/тома
не изменялись. Ядро, uploads, runtime settings, дистрибутив и секреты остаются
вне поставки. Feature-ветка синхронизирована fast-forward с общей базой
`45e1660c98457a3b9091af9406b1b1cdd6dbdaa9`. Пользователь затем разрешил локальные
implementation-коммиты checkpoint; push, архивирование OpenSpec и общая интеграция
не выполняются в этой ветке.

Документация проверялась через Context7 с `library` перед `docs`:
Bitrix `/llmstxt/1c-bitrix_ru_llms_txt`, PHPStan `/phpstan/phpstan`;
проверки спорных API дополнительно выполнены по исходникам main 26.150.0.
