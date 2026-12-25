# S3 Media

Версия: 0.19.3. Плагин WordPress: новые медиафайлы (оригинал и все размеры, которые создаёт
WordPress) сохраняются локально и загружаются в S3-совместимое хранилище (например, REG.RU). Публичные URL, `srcset`,
REST `/wp/v2/media` переключаются на S3 только после полной проверки generation.
После подтверждённой загрузки (все объекты generation прошли PUT + HEAD-verify) локальные оригинал и размеры удаляются; `define( 'S3M_DELETE_LOCAL', false )` или фильтр `s3m_delete_local` оставляют их.

**Репозиторий публичный: никаких реальных ключей, токенов и паролей в нём нет и быть не
должно.** Ключи S3 задаются только константами в `wp-config.php` (или фильтрами), в БД
они не хранятся. На странице настроек есть инструкция, куда их вписать.

## Установка и настройка

1. Скопировать каталог `s3-media` в `wp-content/plugins/` и активировать плагин.
2. Все настройки задаются **константами в `wp-config.php`** (до строки "That is all, stop editing!").
   В базе данных плагин настройки не хранит и страница настроек их не записывает.

```php
// включить загрузку новых медиафайлов в S3 (без этого плагин ничего не загружает)
define( 'S3M_ENABLED', true );

// S3-совместимое хранилище
define( 'S3M_ENDPOINT', 'https://s3.example.com' );   // без завершающего /
define( 'S3M_REGION', 'us-east-1' );
define( 'S3M_BUCKET', 'my-bucket' );
define( 'S3M_PREFIX', 'media/' );                      // необязательно; пусто = корень bucket

// ключ least-privilege: только PUT/GET/HEAD/DELETE объектов под S3M_PREFIX
define( 'S3M_ACCESS_KEY', 'ACCESS_KEY_ID' );
define( 'S3M_SECRET_KEY', 'SECRET_ACCESS_KEY' );
```

| Константа | Обязательна | Назначение |
| --- | --- | --- |
| `S3M_ENABLED` | нет (по умолчанию false) | включить загрузку новых медиафайлов |
| `S3M_ENDPOINT` | да | endpoint S3-совместимого хранилища, `https://...` |
| `S3M_REGION` | да | регион подписи, например `us-east-1` |
| `S3M_BUCKET` | да | имя bucket |
| `S3M_PREFIX` | нет | префикс ключей, например `media/`; пусто - корень bucket |
| `S3M_ACCESS_KEY` | да | access key |
| `S3M_SECRET_KEY` | да | secret key |

Ключ лучше выпускать отдельный: только PUT/GET/HEAD/DELETE объектов под выбранным
префиксом, без листинга bucket. Публичное чтение - только у этого префикса.

3. «Настройки → S3 Media» - две вкладки: «Статус» (значения из констант, очередь,
   кнопка «Проверить соединение») и «Миграция изображений» (статистика, dry-run, партии).
   Страница ничего не сохраняет и секретов не показывает.

Проверка соединения — подписанный GET несуществующего ключа: `HTTP 404 NoSuchKey` значит, что
endpoint, регион и подпись верны (ключ-проба отсутствует — это нормально). `403` — подпись
принята, но нет доступа; `SignatureDoesNotMatch` — неверный secret; `NoSuchBucket` — bucket
или регион неверны; ответ без кода S3 — это не S3-endpoint.

### Необязательные константы

- `S3M_PUBLIC_URL` — свой публичный базовый URL (CDN, nginx-origin, напр. `https://cdn.example.com/media`): ключи и схема хранения те же, меняется только публичный URL объектов. Без константы — `endpoint/bucket/key` как раньше.
- `S3M_USE_LOCAL` = `true` — локальный мок S3 для разработки: объекты пишутся в `wp-content/uploads/s3/<key>` обычными файлами, без сети и ключей; URL — `uploads/s3/...`.

### Альтернатива константам: фильтры

Если удобнее задать значения из mu-plugin, есть фильтры с теми же именами:
`s3m_enabled`, `s3m_endpoint`, `s3m_region`, `s3m_bucket`, `s3m_prefix`,
`s3m_access_key`, `s3m_secret_key`. Константа всегда главнее фильтра.

### Перенос со старых версий

В 0.2.0-0.4.0 часть настроек (и, в 0.3.0, ключи) могла сохраниться в опции `s3m_settings`
в БД. При первом же запуске 0.5.0 плагин её удаляет; перенесите значения в `wp-config.php`.

## Что происходит с новой загрузкой

1. WordPress создаёт attachment и все размеры. `wp_generate_attachment_metadata`
   регистрирует generation: `_s3m` (postmeta, JSON-массив) получает generation,
   список файлов и S3-ключей. Метаданные передаются в регистрацию напрямую (фильтр
   выполняется до сохранения метаданных), поэтому в generation входят оригинал и
   все размеры. Новые загрузки сразу ставятся на синхронную загрузку (PUT + verify).
2. Generation ставится в очередь (`s3m_jobs`), WP-Cron каждую минуту
   обрабатывает очередь (один воркер, lease 5 минут, до 4 попыток с backoff).
3. Для каждого объекта: PUT (`Content-Type` картинки, `Cache-Control: public,
   max-age=31536000, immutable`), затем HEAD-проверка: HTTP 200, размер и Content-Type
   совпали. Только когда подтверждены **все** объекты, generation получает статус
   `uploaded` и становится активной.
4. Пока статус не `uploaded`, все URL остаются локальными. После - фильтры отдают S3:
   `wp_get_attachment_url`, `wp_get_attachment_image_src`,
   `wp_calculate_image_srcset`, `rest_prepare_attachment` (`source_url`,
   `media_details.sizes[].source_url`). Штатные `_wp_attached_file` и
   `_wp_attachment_metadata` не меняются.

Ключ объекта: `<S3M_PREFIX><YYYY>/<MM>/<attachment_id>/<generation>/<имя-файла>`, например при
`S3M_PREFIX = media/`: `media/2026/12/47936/g3/cover-300x200.webp`. Префиксы `pdf/` и
`image/` плагин не трогает, если вы сами не выбрали их в `S3M_PREFIX`.

## Библиотека файлов и выбор изображений

В режиме списка «Медиа → Библиотека файлов» добавлена колонка **S3** с состоянием
вложения: «в S3» (uploaded), «в очереди», «ошибка», «локально». URL картинок в
библиотеке, медиа-модалке и REST уже идут на S3 через фильтры плагина.

Выбор обложки в записи и вставка изображения в пост идут через одну медиа-модалку
WordPress и REST `/wp/v2/media`. Для пользователей без права `edit_others_posts`
(авторы) эти запросы ограничены их **собственными** загрузками: фильтры
`ajax_query_attachments_args` и `rest_attachment_query` добавляют `author = текущий
пользователь`. Редактор и администратор видят все изображения.

### Фильтр и ручная отправка

Над списком медиафайлов - фильтр `S3 / Локально` (параметр `s3m_storage`): «В S3»
показывает вложения с подтверждённой загрузкой, «Локально» - остальные (нет mapping или
статус не uploaded). У локальных изображений в строке есть действие **«Отправить в S3»**
(или массовое действие с тем же названием): вложение регистрируется и ставится в очередь/
загружается; уже загруженные в S3 не затрагиваются.

## Статусы

`local_only` → `queued` → `uploading` → `uploaded`; при ошибке - `failed`
(локальный URL остаётся рабочим, повторяется по backoff). Удаление:
`deleting`/`deleted`/`delete_failed`; замена - новая generation, старая остаётся
активной до подтверждения новой. `uploaded` без полного verify не выставляется.

## Публичный API (версия 1.0)

После `plugins_loaded` доступна функция `s3m()` (класс
`S3Media\Storage`). Методы получают ID вложения и возвращают массивы; внутрь
исключения не выходят.

| Метод | Назначение |
|---|---|
| `register_attachment( $id, [ 'post_id', 'source', 'idempotency_key' ] )` | Зарегистрировать generation по реальным файлам; повтор идемпотентен |
| `offload_attachment( $id, [ 'async' => true, 'force' => false ] )` | Поставить в очередь или (async=false) выполнить сейчас; возвращает snapshot |
| `status( $id )` | Снимок статуса |
| `wait_for_offload( $id, $seconds = 0 )` | Ждать подтверждения не дольше таймаута; 0 - сразу snapshot |
| `replace_attachment( $id, [ 'async' => true ] )` | Новая generation из текущих локальных файлов; старая активна до успеха новой |
| `delete_attachment( $id, [ 'generation' => '...' ] )` | Удалить S3-объекты (все generation или указанную); идемпотентно |
| `get_remote_url( $id, $size = 'full' )` | Публичный URL проверенного размера или null |
| `is_available()` | Бэкенд включён и ключи заданы |

Snapshot: `attachment_id, status, generation, uploaded_count, total_count, remote_url,
remote_urls_by_size, error, attempts, updated_at, api_version` (`1.0`).

События: `s3m_registered`, `s3m_offload_completed`,
`s3m_offload_failed`, `s3m_replaced`,
`s3m_deleted` - каждый с `($attachment_id, $snapshot)` (у `replaced`
второй аргумент - старая generation).

## REST

Пространство `s3-media/v1`, право `upload_files` + `edit_post` для вложения
(Application Password или cookie+nonce):

- `GET /wp-json/s3-media/v1/attachments/<id>/status`
- `POST /wp-json/s3-media/v1/attachments/<id>/offload` (`async` в теле, по умолчанию true)
- `POST /wp-json/s3-media/v1/attachments/<id>/replace`
- `POST /wp-json/s3-media/v1/attachments/<id>/delete`

## WP-CLI

```
wp s3-media status [<id>] [--format=json]
wp s3-media offload <id>
wp s3-media offload --all --dry-run [--limit=20]
wp s3-media offload --all --apply [--limit=20] [--sleep=1]
wp s3-media verify <id>
wp s3-media retry <id>
wp s3-media replace <id>
wp s3-media delete <id>
```

`--all --dry-run` ничего не пишет и печатает число ещё не зарегистрированных image
вложений; `--apply` ставит в очередь не больше `--limit` за запуск.

## Удаление вложения и деактивация

- `delete_attachment` (WP) вызывает удаление S3-объектов этой записи; при ошибке
  задание остаётся в очереди со статусом `delete_failed`. Локальные файлы удаляет
  WordPress штатно.
- Деактивация плагина снимает фильтры URL (сайт сразу на локальных файлах), очередь
  останавливается, таблица и meta сохраняются для следующего включения.
- Полное удаление - `uninstall.php`: удаляет таблицу очереди и опции; postmeta
  `_s3m` остаётся (это карта S3-ключей - удалите вручную, если нужно).

## Обновления

Плагин обновляется через стандартный механизм WordPress: апдейтер
`WSSM_GitHub_Updater` (сгенерирован из `tools/shared/updater`) читает теги/релизы
публичного репозитория `https://github.com/Gnoztis/s3-media`. Токен не требуется.

## Автоматическая миграция изображений записей

Миграция запускается сама: WP-Cron-событие `s3m_backfill_tick` раз в минуту регистрирует
до 20 кандидатов (фильтр `s3m_backfill_per_tick`, 1–100) и ставит загрузку в очередь; очередь
загружает и проверяет объекты, после `uploaded` локальные файлы удаляются. Кнопок в админке
нет — вкладка «Миграция изображений» только показывает счётчики (всего / зарегистрировано /
кандидатов).

**Только изображения записей:** берутся вложения с `post_parent` — записью типа `post`
(обложка записи и картинки, загруженные в запись). Страницы, другие типы записей,
неприкреплённые файлы медиатеки не трогаются. Новые загрузки через `wp_generate_attachment_metadata`
подчиняются тому же правилу. Если S3 выключен или не настроен, тик ничего не делает.

## Ограничения

- Массовый backfill запускается вручную: вкладка «Миграция изображений» в админке или
  `wp s3-media offload --all --dry-run`, затем `--apply` с лимитом. Автоматически не стартует.
- `rollback` переключением generations не реализован; откат достигается `replace`/деактивацией
  (локальных копий после `uploaded` уже нет, если не задано `S3M_DELETE_LOCAL = false`).
- После `uploaded` локальные файлы удаляются по умолчанию; `S3M_DELETE_LOCAL = false`
  (или фильтр `s3m_delete_local`) оставляет их как резерв.
- Yoast: отдельное og-изображение плагин не подменяет. URL, совпадающий с обычным
  featured, проходит штатные фильтры WordPress.


## Файлы вне медиатеки (0.15.0)

s3m_storage() умеет загружать произвольные файлы из wp-content/uploads (минифицированные CSS/JS, WebP-сайдкары, шрифты, аватары):

    $r = s3m_storage()->offload_file( $path, "text/css" ); // status uploaded|failed|local_only, url, key, error
    $url = s3m_storage()->file_url( $path ); // пусто, если локально
    s3m_storage()->delete_file( $path );

Ключ = S3M_PREFIX + относительный путь в uploads; mapping - опция s3m_files. Загрузка синхронная (PUT + HEAD-verify), после успеха локальный файл удаляется; при ошибке остаётся локально со статусом failed. Файлы вне uploads отклоняются.
