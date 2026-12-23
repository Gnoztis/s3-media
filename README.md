# S3 Media

Версия: 0.1.0. Плагин WordPress: новые медиафайлы (оригинал и все размеры, которые создаёт
WordPress) сохраняются локально и загружаются в S3 REG.RU. Публичные URL, `srcset`,
REST `/wp/v2/media` переключаются на S3 только после полной проверки generation.
Локальный файл в MVP не удаляется.

**Репозиторий публичный: никаких реальных ключей, токенов и паролей в нём нет и быть не
должно.** Ключи S3 задаются только на сайте, в `wp-config.php`.

## Установка

1. Скопировать каталог `s3-media` в `wp-content/plugins/` и активировать плагин.
2. Прописать в `wp-config.php` (реальные значения - только там):

```php
define( 'WP1275_S3_MEDIA_ACCESS_KEY', 'ACCESS_KEY_ID' );
define( 'WP1275_S3_MEDIA_SECRET_KEY', 'SECRET_ACCESS_KEY' );
```

Ключ нужен least-privilege: только PUT/GET/HEAD/DELETE объектов под префиксом
`wp-media/` в bucket `s3-1275`. Публичное чтение - только у этого префикса.

3. «Настройки → S3 Media»: включить «Загружать новые медиафайлы в S3», нажать
   «Проверить соединение».

Константы и фильтры конфигурации:

| Что | Константа (необязательно) | Значение по умолчанию |
|---|---|---|
| Endpoint | `WP1275_S3_MEDIA_ENDPOINT` | `https://s3.regru.cloud` |
| Регион | `WP1275_S3_MEDIA_REGION` | `us-east-1` |
| Bucket | `WP1275_S3_MEDIA_BUCKET` | `s3-1275` |
| Префикс | `WP1275_S3_MEDIA_PREFIX` | `wp-media/` (другой префикс игнорируется) |

Фильтры: `wp1275_s3_media_endpoint`, `_region`, `_bucket`, `_prefix`, `_access_key`,
`_secret_key`, `_wait_timeout`, `_worker_budget`.

## Что происходит с новой загрузкой

1. WordPress создаёт attachment и все размеры. `wp_generate_attachment_metadata`
   регистрирует generation: `_wp1275_s3_media` (postmeta, JSON-массив) получает
   generation, список файлов и S3-ключей.
2. Generation ставится в очередь (`wp1275_s3_media_jobs`), WP-Cron каждую минуту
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

Ключ объекта: `wp-media/<YYYY>/<MM>/<attachment_id>/<generation>/<имя-файла>`, например
`wp-media/2026/12/47936/g3/cover-300x200.webp`. Префиксы `pdf/` и `image/` плагин не
трогает.

## Статусы

`local_only` → `queued` → `uploading` → `uploaded`; при ошибке - `failed`
(локальный URL остаётся рабочим, повторяется по backoff). Удаление:
`deleting`/`deleted`/`delete_failed`; замена - новая generation, старая остаётся
активной до подтверждения новой. `uploaded` без полного verify не выставляется.

## Публичный API (версия 1.0)

После `plugins_loaded` доступна функция `wp1275_s3_media()` (класс
`Wp1275\S3Media\Storage`). Методы получают ID вложения и возвращают массивы; внутрь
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

События: `wp1275_s3_media_registered`, `wp1275_s3_media_offload_completed`,
`wp1275_s3_media_offload_failed`, `wp1275_s3_media_replaced`,
`wp1275_s3_media_deleted` - каждый с `($attachment_id, $snapshot)` (у `replaced`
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
  `_wp1275_s3_media` остаётся (это карта S3-ключей - удалите вручную, если нужно).

## Обновления

Плагин обновляется через стандартный механизм WordPress: апдейтер
`WSSM_GitHub_Updater` (сгенерирован из `tools/shared/updater`) читает теги/релизы
публичного репозитория `https://github.com/Gnoztis/s3-media`. Токен не требуется.

## Ограничения MVP

- Массовый backfill существующих медиафайлов не автоматический: только
  `wp s3-media offload --all --dry-run`, затем `--apply` с лимитом.
- `rollback` переключением generations не реализован; локальные файлы остаются, откат
  достигается `replace`/деактивацией.
- Удаление локальных файлов после offload (Remove Local) не реализовано - по ТЗ MVP
  local всегда остаётся.
- Yoast: отдельное og-изображение плагин не подменяет. URL, совпадающий с обычным
  featured, проходит штатные фильтры WordPress.
