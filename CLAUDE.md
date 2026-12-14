# laravel-media

## Overview

Форк [`elegantly/laravel-media`](https://github.com/ElegantEngineeringTech/laravel-media), переименованный в `ixbtcom/laravel-media`. Гибкая медиа-библиотека для Laravel с поддержкой конверсий, FFmpeg, множественных дисков и CDN-форматирования URL.

**Namespace остаётся `Elegantly\Media`** — не менялся при форке.

## Ключевые отличия от upstream

- **Spatie compatibility layer** (`src/Compat/`) — мост между API Spatie MediaLibrary и Elegantly:
  - `PendingMediaAdder` — fluent API: `$model->addMediaFromUrl($url)->usingName('cover')->toMediaCollection('covers')`
  - `MediaCollectionBuilder` — fluent API: `$this->addMediaCollection('avatar')->useDisk('s3')->singleFile()`
  - Методы в HasMedia: `addMediaFromUrl()`, `addMediaFromDisk()`, `addMediaFromRequest()`, `addMediaCollection()`
  - Методы в Media: `getCustomProperty()`, `setCustomProperty()`, `getFullUrl()`
- **`IdPathGenerator`** — генерация путей по auto-increment ID (совместимо с Spatie `DefaultPathGenerator`): `{prefix}/{id}/filename`
- **Pending-состояние Media (async-загрузка, 2026-07-24):** enum `MediaState` (`pending|ready|failed`), nullable-колонка `state` (`NULL`≡`ready`, миграция `add_state_to_media_table`); `HasMedia::addPendingMedia()` создаёт Media БЕЗ файла (temp-ссылка в `metadata.pending_temp`, для local-диска обязательна `node` из `media.local_node`, `MediaAddedEvent` НЕ кидается); `Media::finalizePending()` идемпотентно копирует temp→финальный диск под `Cache::lock("media-finalize-{uuid}")` и fail-closed отказывается работать с temp чужой ноды; событие только после копии, post-ready side effects не откатывают state; `deletePendingTempFile()` также проверяет владельца. Не путать с Compat `PendingMediaAdder` (fluent-builder). Потребитель: async-загрузка EditorJS (`ixbtadmin/docs/architecture/editorjs-async-upload.md`)
- Убрана зависимость `spatie/pdf-to-image`, а вместе с ней (коммит `8d4ea1d`, IXBT-2874) весь генератор конверсий: `src/Converters/*`, `MediaConversionDefinition`, `MediaZipper`, artisan-команды `GenerateMediaConversions`/`RetryMediaConversions`, `Cloudflare*UrlFormatter`. Остались модель `MediaConversion` и enum `MediaConversionState`; PDF- и прочие конверсии в форке не поддерживаются
- **`Image::dimension()` без `Spatie\Image` (`src/Helpers/Image.php`, коммит `0dc44ec`):** возвращает `?Dimension`; SVG читается напрямую через `XMLReader` (`LIBXML_NONET`, до 256 КиБ заголовка, без Imagick/GD), стандартный растр — через `getimagesize()` с учётом EXIF-ориентации, прочие форматы (например, HEIC) — через header-only `Imagick::pingImage()` с возвратом `null` при `ImagickException`

## Naming swap (критично!)

| Spatie MediaLibrary | Elegantly/laravel-media |
|---|---|
| `HasMedia` (interface) | `InteractWithMedia` (contract) |
| `InteractsWithMedia` (trait) | `HasMedia` (trait) |

## Структура

```
src/
├── Compat/                    # Spatie-совместимый fluent API
│   ├── MediaCollectionBuilder.php
│   └── PendingMediaAdder.php
├── Concerns/
│   └── HasMedia.php           # Основной trait для моделей
├── Contracts/
│   └── InteractWithMedia.php  # Interface (= Spatie HasMedia)
├── Enums/                     # MediaState (pending|ready|failed), MediaConversionState, MediaType
├── FFMpeg/                    # FFMpeg wrapper
├── Models/
│   ├── Media.php              # Основная модель
│   └── MediaConversion.php    # Модель конверсии
├── PathGenerators/
│   ├── AbstractPathGenerator.php
│   ├── IdPathGenerator.php    # По ID (Spatie-совместимый)
│   └── UuidPathGenerator.php  # По UUID (default)
└── UrlFormatters/
    ├── AbstractUrlFormatter.php
    └── DefaultUrlFormatter.php
```

## Конфигурация

Файл: `config/media.php`. Ключевые настройки:

```php
'model' => Media::class,                        // Можно заменить на свою модель
'disk' => env('MEDIA_DISK', env('FILESYSTEM_DISK', 'local')), // Диск хранения
'default_url_formatter' => DefaultUrlFormatter::class,
'default_path_generator' => UuidPathGenerator::class,   // Для Spatie-совместимости: IdPathGenerator::class
```

В ixbtwire/ixbtadmin используется `IdPathGenerator` + `DefaultUrlFormatter`. Ресайз картинок - только `Ixbtcom\Common\Services\ImageService` (Media из common: `getResponsiveImageUrls()`; один вариант не шире N выбирает `ImageService::urlUpTo()`).

## Команды

```bash
composer test          # Запуск тестов (Pest)
composer analyse       # PHPStan
composer format        # Laravel Pint
composer lint          # Pint + PHPStan
```

## Важные gotchas

- **Early save при IdPathGenerator**: Media сохраняется в БД *до* генерации пути, чтобы получить ID для директории. Поле `size` получает default `0` для NOT NULL constraint
- **`loadMissing('conversions')`** вызывается при удалении Media, чтобы корректно удалить все файлы конверсий
- **Metadata path**: если в `metadata.path` есть значение, `IdPathGenerator` использует его напрямую (для мигрированных файлов)

---

## DeepSeek delegation (synced)

@~/code/claude/snippets/deepseek-routing.md
