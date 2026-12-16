<?php

declare(strict_types=1);

namespace Elegantly\Media\Models;

use Carbon\Carbon;
use Closure;
use Elegantly\Media\Concerns\InteractWithFiles;
use Elegantly\Media\Contracts\InteractWithMedia;
use Elegantly\Media\Database\Factories\MediaFactory;
use Elegantly\Media\Enums\MediaConversionState;
use Elegantly\Media\Enums\MediaState;
use Elegantly\Media\Enums\MediaType;
use Elegantly\Media\Events\MediaAddedEvent;
use Elegantly\Media\Events\MediaFileStoredEvent;
use Elegantly\Media\FileDownloaders\HttpFileDownloader;
use Elegantly\Media\Helpers\File;
use Elegantly\Media\MediaCollection;
use Elegantly\Media\PathGenerators\AbstractPathGenerator;
use Elegantly\Media\StoredFile;
use Elegantly\Media\Support\MediaRightsEvidence;
use Elegantly\Media\TemporaryDirectory;
use Elegantly\Media\Traits\HasUuid;
use Elegantly\Media\UrlFormatters\AbstractUrlFormatter;
use Exception;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\File as HttpFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;
use UnexpectedValueException;

/**
 * @property int $id
 * @property string $uuid
 * @property string $collection_name
 * @property ?string $collection_group
 * @property ?int $relation_id
 * @property ?string $relation_type
 * @property ?string $average_color
 * @property ?int $order_column
 * @property ?MediaState $state
 * @property ?array<array-key, mixed> $metadata
 * @property ?InteractWithMedia<Media> $model
 * @property ?string $model_type
 * @property ?int $model_id
 * @property EloquentCollection<int, MediaConversion> $conversions
 * @property-read ?Media $parentMedia
 * @property-read EloquentCollection<int, Media> $relatedMedia
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ?string $url
 */
class Media extends Model
{
    /** @use HasFactory<MediaFactory> */
    use HasFactory;

    use HasUuid;
    use InteractWithFiles {
        getUrl as traitGetUrl;
        getTemporaryUrl as traitGetTemporaryUrl;
    }

    /**
     * @var array<int, string>
     */
    protected $guarded = [];

    protected $appends = ['url'];

    /** @var array<string, true> */
    private static array $deletingRelatedMedia = [];

    /**
     * @return array<string, string>
     */
    public function casts(): array
    {
        return [
            'type' => MediaType::class,
            'state' => MediaState::class,
            'metadata' => 'array',
            'relation_id' => 'integer',
            'duration' => 'float',
            'aspect_ratio' => 'float',
        ];
    }

    /** @return bool */
    public function save(array $options = [])
    {
        if ($this->exists && $this->isDirty('metadata')) {
            $this->onDirectMetadataWrite();
        }

        return parent::save($options);
    }

    protected function onDirectMetadataWrite(): void
    {
        if (config()->boolean('media.strict_metadata_writes', false)) {
            throw new LogicException('Use patchMetadata() to edit saved media metadata.');
        }
    }

    /**
     * NULL ≡ ready: существующие строки созданы до появления state и не бэкфиллятся.
     */
    public function isReady(): bool
    {
        return $this->state === null || $this->state === MediaState::Ready;
    }

    public function isPending(): bool
    {
        return $this->state === MediaState::Pending;
    }

    /**
     * Записать метаданные изображения, полученные из imagor `/meta`
     * (размеры, ThumbHash и основной цвет приходят одним запросом).
     * Пустые значения не затирают уже сохранённые.
     *
     * @param  array{width?: int, height?: int, mime?: string|null, thumbhash?: string|null, average_color?: array{r?: int, g?: int, b?: int}|null}  $meta
     * @return bool были ли изменения
     */
    public function applyImageMeta(array $meta): bool
    {
        $changed = false;

        $width = (int) ($meta['width'] ?? 0);
        $height = (int) ($meta['height'] ?? 0);
        if ($width > 0 && $height > 0 && ((int) $this->width !== $width || (int) $this->height !== $height)) {
            $this->width = $width;
            $this->height = $height;
            $this->aspect_ratio = round($width / $height, 2);
            $changed = true;
        }

        $thumbhash = $meta['thumbhash'] ?? null;
        if (is_string($thumbhash) && $thumbhash !== '' && ($this->metadata['thumbhash'] ?? null) !== $thumbhash) {
            if ($this->exists) {
                $this->patchMetadata(['thumbhash' => $thumbhash]);
            } else {
                $this->metadata = [...($this->metadata ?? []), 'thumbhash' => $thumbhash];
            }
            $changed = true;
        }

        $color = $meta['average_color'] ?? null;
        if (is_array($color) && isset($color['r'], $color['g'], $color['b'])) {
            $hex = sprintf('#%02x%02x%02x', (int) $color['r'], (int) $color['g'], (int) $color['b']);
            if ($this->average_color !== $hex) {
                $this->average_color = $hex;
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Записывает пути существующей записи в порядке $set, затем удаляет пути из $forget.
     * Сегменты пути — ключи объектов. Запись потомка создаёт объект вместо отсутствующего
     * или необъектного родителя. Атрибут metadata перечитывается с write-соединения.
     *
     * @param  array<string, mixed>  $set
     * @param  list<string>  $forget
     */
    public function patchMetadata(array $set, array $forget = [], bool $quiet = true): static
    {
        if (! $this->exists) {
            throw new LogicException('Metadata can only be patched on saved media.');
        }

        if ($set === [] && $forget === []) {
            return $this;
        }

        $connection = $this->getConnection();
        $jsonValue = match ($connection->getDriverName()) {
            'mysql' => 'CAST(? AS JSON)',
            'sqlite' => 'JSON(?)',
            default => throw new LogicException('Media metadata patches require MySQL or SQLite.'),
        };
        $updatedAt = $this->usesTimestamps() ? $this->getUpdatedAtColumn() : null;
        $columns = $updatedAt === null ? ['metadata'] : ['metadata', $updatedAt];

        $key = $this->getKeyForSaveQuery();
        if (! is_int($key) && ! is_string($key)) {
            throw new LogicException('A media key is needed to patch metadata.');
        }

        [$original, $stored] = $connection->transaction(function () use ($connection, $columns, $updatedAt, $jsonValue, $set, $forget, $key): array {
            $row = $this->metadataRowQuery();
            // Снимок «до» и выбор недостающих родителей относятся к той же строке, которую меняем.
            $original = (clone $row)->lockForUpdate()->first($columns);
            if ($original === null) {
                throw (new ModelNotFoundException)->setModel(static::class, [$key]);
            }

            $grammar = $connection->getQueryGrammar();
            $table = $grammar->wrapTable($this->getTable());
            $id = $grammar->wrap($this->getKeyName());
            $metadata = $grammar->wrap('metadata');
            [$expression, $bindings] = $this->metadataPatchSql($original->metadata, $metadata, $jsonValue, $set, $forget);
            $assignments = "{$metadata} = {$expression}";
            if ($updatedAt !== null) {
                $assignments .= ', '.$grammar->wrap($updatedAt).' = ?';
                $bindings[] = $this->freshTimestampString();
            }
            $bindings[] = $key;

            $connection->update("UPDATE {$table} SET {$assignments} WHERE {$id} = ?", $bindings);

            $after = $row->first($columns);
            if ($after !== null && self::isEmptyMetadataJson($after->metadata)) {
                $connection->update("UPDATE {$table} SET {$metadata} = NULL WHERE {$id} = ?", [$key]);
                $after = $row->first($columns);
            }

            return [(array) $original, (array) $after];
        });

        foreach ($stored as $attribute => $value) {
            $this->attributes[$attribute] = $value;
            $this->original[$attribute] = $original[$attribute];
        }

        try {
            if (! $quiet) {
                $this->changes = array_filter(
                    $stored,
                    static fn (mixed $value, string $attribute): bool => $value !== $original[$attribute],
                    ARRAY_FILTER_USE_BOTH,
                );
                if (array_key_exists('previous', get_object_vars($this))) {
                    $this->previous = array_intersect_key($original, $this->changes);
                }
                if ($this->wasChanged('metadata')) {
                    $this->fireModelEvent('updated', false);
                }
            }
        } finally {
            $this->syncOriginalAttributes(array_keys($stored));
        }

        return $this;
    }

    private static function isEmptyMetadataJson(mixed $value): bool
    {
        return is_string($value) && json_decode($value, true) === [];
    }

    private function metadataRowQuery(): Builder
    {
        return $this->getConnection()->table($this->getTable())
            ->useWritePdo()
            ->where($this->getKeyName(), $this->getKeyForSaveQuery());
    }

    /**
     * @param  array<string, mixed>  $set
     * @param  list<string>  $forget
     * @return array{string, list<string>}
     */
    private function metadataPatchSql(?string $original, string $column, string $jsonValue, array $set, array $forget): array
    {
        $document = json_decode($original ?? 'null', flags: JSON_THROW_ON_ERROR);
        $expression = $column;
        if ($document === null || $document === []) {
            $document = new stdClass;
            $expression = 'JSON_OBJECT()';
        }
        if (! ($document instanceof stdClass)) {
            throw new UnexpectedValueException('Media metadata must be a JSON object.');
        }

        $bindings = [];
        $assignments = [];
        foreach ($set as $key => $value) {
            $segments = self::metadataPathSegments((string) $key);
            $leaf = array_pop($segments);
            $parent = $document;
            $path = '$';

            foreach ($segments as $segment) {
                $path .= self::metadataMemberPath($segment);
                if (! (($parent->{$segment} ?? null) instanceof stdClass)) {
                    $parent->{$segment} = new stdClass;
                    $assignments[] = '?, JSON_OBJECT()';
                    $bindings[] = $path;
                }
                $parent = $parent->{$segment};
            }

            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $parent->{$leaf} = json_decode($json, flags: JSON_THROW_ON_ERROR);
            $assignments[] = "?, {$jsonValue}";
            $bindings[] = $path.self::metadataMemberPath($leaf);
            $bindings[] = $json;
        }
        if ($assignments !== []) {
            $expression = 'JSON_SET('.$expression.', '.implode(', ', $assignments).')';
        }

        if ($forget !== []) {
            $paths = array_map(static function (string $key): string {
                return '$'.implode(array_map(self::metadataMemberPath(...), self::metadataPathSegments($key)));
            }, $forget);
            $expression = 'JSON_REMOVE('.$expression.', '.implode(', ', array_fill(0, count($paths), '?')).')';
            $bindings = [...$bindings, ...$paths];
        }

        return [$expression, $bindings];
    }

    private static function metadataMemberPath(string $segment): string
    {
        return '.'.json_encode($segment, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return non-empty-list<string> */
    private static function metadataPathSegments(string $path): array
    {
        $segments = explode('.', $path);
        if (in_array('', $segments, true)) {
            throw new InvalidArgumentException('Metadata paths cannot have empty segments.');
        }

        return $segments;
    }

    public function rightsEvidence(): MediaRightsEvidence
    {
        return MediaRightsEvidence::fromMetadata($this->metadata);
    }

    public static function booted()
    {
        static::saving(function (Media $media): void {
            // Пустой объект не несёт данных: колонка хранит NULL, как у записей без метаданных.
            if ($media->metadata === []) {
                $media->metadata = null;
            }
        });

        static::deleting(function (Media $media) {
            $connection = $media->getConnection();
            $table = $media->getTable();
            $hasRelationColumns = $connection->getSchemaBuilder()
                ->hasColumns($table, ['relation_id', 'relation_type']);
            $schemaKey = spl_object_id($connection).':'.$table;

            if ($hasRelationColumns) {
                $mediaKey = $schemaKey.':'.$media->id;
                self::$deletingRelatedMedia[$mediaKey] = true;

                try {
                    foreach ($media->relatedMedia()->getQuery()->useWritePdo()->get() as $relatedMedia) {
                        $relatedKey = $schemaKey.':'.$relatedMedia->id;

                        if (! isset(self::$deletingRelatedMedia[$relatedKey])) {
                            $relatedMedia->delete();
                        }
                    }
                } finally {
                    unset(self::$deletingRelatedMedia[$mediaKey]);
                }
            }

            $media->loadMissing('conversions');
            $media->conversions->each(fn ($conversion) => $conversion->delete());

            if (data_get($media->metadata, 'directory') === true) {
                $media->deleteDirectory();
            } else {
                $media->deleteFile();
            }

            $media->deletePendingTempFile();
        });
    }

    /**
     * Удаляет temp-файл незавершённой (pending/failed) загрузки, если он есть.
     * Вызывается при удалении Media любым путём (deleteImage, pendingMediaDeletion).
     */
    public function deletePendingTempFile(): void
    {
        $temp = $this->metadata['pending_temp'] ?? null;

        if (! is_array($temp) || ! isset($temp['disk'], $temp['path']) || ! $this->pendingTempBelongsToCurrentNode($temp)) {
            return;
        }

        try {
            Storage::disk($temp['disk'])->delete($temp['path']);
        } catch (\Throwable $e) {
            logger()->warning('Media deletePendingTempFile failed', [
                'media_id' => $this->id,
                'uuid' => $this->uuid,
                'disk' => $temp['disk'],
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Финализация pending-Media: идемпотентно копирует temp-файл на финальный диск,
     * заполняет файловые поля, переводит state в ready и ТОЛЬКО ПОСЛЕ этого кидает
     * MediaAddedEvent (на него подписан прогрев размеров CDN).
     *
     * Гонки (defer / dehydrate / sweep / delete) разрешаются Cache::lock по uuid.
     * Возвращает true, когда Media готова (включая no-op на уже ready), false — когда
     * финализация не удалась либо local-temp принадлежит другой ноде. В последнем
     * случае state не меняется: владелец обработает запись в своей очереди.
     */
    public function finalizePending(): bool
    {
        if ($this->isReady()) {
            return true;
        }

        $lock = Cache::lock("media-finalize-{$this->uuid}", 60);

        if (! $lock->get()) {
            // Кто-то уже финализирует (или удаляет) — не соревнуемся.
            return false;
        }

        try {
            $this->refresh();

            if ($this->isReady()) {
                return true;
            }

            $temp = $this->metadata['pending_temp'] ?? null;

            if (! is_array($temp) || ! isset($temp['disk'], $temp['path'])) {
                $this->state = MediaState::Failed;
                $this->save();

                // Повторная пометка уже-failed строки — no-op save (нет dirty-атрибутов),
                // updated_at не бампается, и часовой backoff sweep'а не работает:
                // строка ретраилась бы каждый прогон. touch() возвращает backoff.
                if (! $this->wasChanged()) {
                    $this->touch();
                }

                logger()->error('Media finalizePending: temp file missing', [
                    'media_id' => $this->id,
                    'uuid' => $this->uuid,
                    'pending_temp' => $temp,
                ]);

                return false;
            }

            if (! $this->pendingTempBelongsToCurrentNode($temp)) {
                return false;
            }

            if (! Storage::disk($temp['disk'])->exists($temp['path'])) {
                // У legacy-строк нет владельца ноды. На общей MySQL отсутствие
                // файла локально не доказывает его потерю: он может лежать на
                // соседнем сервере. Новые local-temp всегда получают node.
                if (! isset($temp['node'])) {
                    return false;
                }

                $this->state = MediaState::Failed;
                $this->save();

                if (! $this->wasChanged()) {
                    $this->touch();
                }

                logger()->error('Media finalizePending: temp file missing', [
                    'media_id' => $this->id,
                    'uuid' => $this->uuid,
                    'pending_temp' => $temp,
                ]);

                return false;
            }

            $targetDisk = $temp['target_disk']
                ?? config()->string('media.disk', config()->string('filesystems.default', 'local'));

            // Опции записи (например Content-Disposition для скачиваемых
            // вложений) кладутся при создании pending: сюда исполнение
            // приходит уже без исходного запроса.
            $writeOptions = $this->metadata['write_options'] ?? null;
            $writeOptions = is_array($writeOptions) && $writeOptions !== [] ? $writeOptions : null;
            $targetPath = isset($temp['target_path']) && is_string($temp['target_path'])
                ? $temp['target_path']
                : null;
            $targetDirectory = $targetPath !== null ? dirname($targetPath) : null;
            $targetName = $targetPath !== null
                ? pathinfo(basename($targetPath), PATHINFO_FILENAME)
                : $this->name;

            // Один вызов на оба случая: локальный temp даёт путь в файловой
            // системе, удалённый копируется из диска в диск. ⛔ Тащить объект с
            // S3 во временный файл и заливать обратно нельзя — двойной трафик и
            // таймаут PHP на крупном ролике.
            $this->storeFile(
                file: new StoredFile($temp['disk'], $temp['path']),
                destination: $targetDirectory === '.' ? null : $targetDirectory,
                name: $targetName,
                disk: $targetDisk,
                options: $writeOptions,
            );

            $this->getConnection()->transaction(function (): void {
                static::withoutTimestamps(fn () => $this->patchMetadata([], forget: ['pending_temp']));
                $this->state = MediaState::Ready;
                if (! $this->save()) {
                    throw new LogicException('The media ready transition was cancelled.');
                }
            });

            // Temp-файл НЕ удаляем: блок в открытом редакторе ссылается на temp-URL
            // до пересохранения формы — удаление сломало бы превью. Осиротевшие
            // temp-файлы (>24ч, без pending_temp-ссылок) убирает cleanup-джоба.

            try {
                event(new MediaAddedEvent($this));
            } catch (\Throwable $e) {
                logger()->error('Media finalizePending: MediaAddedEvent failed', [
                    'media_id' => $this->id,
                    'uuid' => $this->uuid,
                    'error' => $e->getMessage(),
                ]);
            }

            return true;
        } catch (\Throwable $e) {
            // Сбой перевода в ready сохраняет pending_temp в БД. Синхронизируем
            // только metadata: несохранённые файловые поля нужны статусу failed.
            $this->attributes['metadata'] = $this->metadataRowQuery()->value('metadata');
            $this->syncOriginalAttribute('metadata');
            $this->state = MediaState::Failed;
            $this->save();

            logger()->error('Media finalizePending failed', [
                'media_id' => $this->id,
                'uuid' => $this->uuid,
                'error' => $e->getMessage(),
            ]);

            return false;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<array-key, mixed>  $temp
     */
    private function pendingTempBelongsToCurrentNode(array $temp): bool
    {
        if (! isset($temp['node'])) {
            return true;
        }

        $configuredNode = config('media.local_node');

        if (! is_string($configuredNode) || ! is_string($temp['node'])) {
            return false;
        }

        $localNode = trim($configuredNode);

        return $localNode !== '' && hash_equals($temp['node'], $localNode);
    }

    /**
     * @return Attribute<null|string, never>
     */
    protected function url(): Attribute
    {
        return Attribute::get(fn () => $this->getUrl());
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function model(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<static, $this>
     */
    public function parentMedia(): BelongsTo
    {
        return $this->belongsTo(static::class, 'relation_id');
    }

    /**
     * @return HasMany<static, $this>
     */
    public function relatedMedia(): HasMany
    {
        return $this->hasMany(static::class, 'relation_id');
    }

    /**
     * @return HasMany<MediaConversion, $this>
     */
    public function conversions(): HasMany
    {
        /** @var class-string<MediaConversion> */
        $mediaConversionModel = config()->string('media.media_conversion_model');

        return $this->hasMany($mediaConversionModel)->chaperone();
    }

    // Storing File ----------------------------------------------------------

    /**
     * @param  string|UploadedFile|HttpFile|StoredFile|resource  $file
     * @param  null|(Closure(UploadedFile|HttpFile $file):(UploadedFile|HttpFile))  $before
     * @param  array<array-key, mixed>|null  $options
     */
    public function storeFile(
        mixed $file,
        ?string $destination = null,
        ?string $name = null,
        ?string $disk = null,
        ?Closure $before = null,
        ?array $options = null,
    ): static {

        // Источник уже в хранилище. Локальный отдаёт путь в файловой системе и
        // идёт общим путём (там же снимаются размеры и длительность); удалённый
        // копируется из диска в диск, не проходя через приложение.
        if ($file instanceof StoredFile) {
            $localFile = $file->toHttpFile();

            return $localFile
                ? $this->storeFileFromHttpFile($localFile, $destination, $name, $disk, $before, $options)
                : $this->storeFileFromStorage($file, $destination, $name, $disk, $options);
        }

        if ($file instanceof UploadedFile || $file instanceof HttpFile) {
            return $this->storeFileFromHttpFile($file, $destination, $name, $disk, $before, $options);
        }

        if (! is_string($file) || filter_var($file, FILTER_VALIDATE_URL)) {
            /** @var static $value */
            $value = TemporaryDirectory::callback(function ($temporaryDirectory) use ($file, $destination, $name, $disk, $before, $options) {

                $path = HttpFileDownloader::download(
                    file: $file,
                    destination: $temporaryDirectory->path()
                );

                return $this->storeFileFromHttpFile(new HttpFile($path), $destination, $name, $disk, $before, $options);
            });

            return $value;
        }

        return $this->storeFileFromHttpFile(new HttpFile($file), $destination, $name, $disk, $before);
    }

    /**
     * @param  null|(Closure(UploadedFile|HttpFile $file, \Spatie\TemporaryDirectory\TemporaryDirectory $temporaryDirectory):(UploadedFile|HttpFile))  $before
     * @param  array<array-key, mixed>|null  $options
     */
    public function storeFileFromHttpFile(
        UploadedFile|HttpFile $file,
        ?string $destination = null,
        ?string $name = null,
        ?string $disk = null,
        ?Closure $before = null,
        ?array $options = null,
        ?string $extension = null,
    ): static {

        /** @var class-string<AbstractPathGenerator> */
        $pathGenerator = config('media.default_path_generator');

        // Ensure the model has an ID before generating the path
        // (IdPathGenerator uses auto-increment ID as directory name)
        if (! $this->exists && $destination === null) {
            $this->size ??= 0;
            $this->save();
        }

        $destination ??= (new $pathGenerator)->media($this)->value();
        $name ??= File::name($file) ?? Str::random(6);
        $disk ??= config()->string('media.disk', config()->string('filesystems.default', 'local'));

        TemporaryDirectory::callback(function ($temporaryDirectory) use ($file, $destination, $name, $disk, $before, $options, $extension) {
            if ($before) {
                $file = $before($file, $temporaryDirectory);
            }

            $store = fn (string $target): string|null|false => $this->putFile(
                disk: $target,
                destination: $destination,
                file: $file,
                name: $name,
                options: $options,
                extension: $extension,
            );

            $primaryError = null;

            try {
                $path = $store($disk);
            } catch (\Throwable $e) {
                $path = null;
                $primaryError = $e;
            }

            if (! $path) {
                $this->storeOnFallbackDisk($store, $file, $disk, $destination, $primaryError);
            }

            $this->save();

        });

        event(new MediaFileStoredEvent($this));

        return $this;
    }

    /**
     * Основной диск коллекции не принял файл: один повтор на резервный диск
     * коллекции. Без резерва (или когда он и есть упавший диск) - прежняя ошибка.
     *
     * @param  Closure(string $disk): (string|null|false)  $store
     */
    protected function storeOnFallbackDisk(
        Closure $store,
        UploadedFile|HttpFile $file,
        string $disk,
        string $destination,
        ?\Throwable $primaryError,
    ): void {
        $message = "Storing Media File '{$file->getPath()}' to disk '{$disk}' at '{$destination}' failed.";
        $collection = $this->fallbackCollection();
        $fallbackDisk = $collection?->fallbackDisk;

        if ($fallbackDisk === null || $fallbackDisk === $disk) {
            throw $primaryError ?? new Exception($message);
        }

        $fallbackError = null;

        try {
            $path = $store($fallbackDisk);
        } catch (\Throwable $e) {
            $path = null;
            $fallbackError = $e;
        }

        if (! $path) {
            $this->disk = $disk;
            $this->path = null;
            $fallbackReason = $fallbackError?->getMessage() ?? 'write returned false';

            logger()->error('Media fallback disk failed', [
                'uuid' => $this->uuid,
                'collection' => $this->collection_name,
                'disk' => $disk,
                'fallback_disk' => $fallbackDisk,
                'error' => $primaryError?->getMessage(),
                'fallback_error' => $fallbackReason,
            ]);

            throw new Exception(
                "{$message} Fallback disk '{$fallbackDisk}' failed too: {$fallbackReason}",
                previous: $primaryError,
            );
        }

        logger()->warning('Media stored to fallback disk', [
            'uuid' => $this->uuid,
            'collection' => $this->collection_name,
            'disk' => $disk,
            'fallback_disk' => $fallbackDisk,
            'error' => $primaryError?->getMessage(),
        ]);

        if ($collection->onFallbackStored === null) {
            return;
        }

        // Файл уже на резерве и disk строки фактический: сбой владельца не
        // отменяет запись, а следующий отказ основного диска повторит колбэк.
        try {
            ($collection->onFallbackStored)($this, $disk, $fallbackDisk);
        } catch (\Throwable $e) {
            logger()->error('Media fallback disk callback failed', [
                'uuid' => $this->uuid,
                'collection' => $this->collection_name,
                'fallback_disk' => $fallbackDisk,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function fallbackCollection(): ?MediaCollection
    {
        if ($this->model_type === null) {
            return null;
        }

        // Владельца читаем через writer: очередь не держит read-your-writes (ProxySQL).
        $owner = $this->relationLoaded('model') ? $this->model : $this->model()->useWritePdo()->first();

        return $owner instanceof InteractWithMedia
            ? $owner->getMediaCollection($this->collection_name)
            : null;
    }

    /**
     * Перенос объекта из чужого хранилища без локального файла: у S3 это
     * серверная копия, у остальных — поток из диска в диск. Замеры (ширина,
     * длительность) здесь недоступны — их даёт вызывающий код там, где они нужны.
     *
     * @param  null|array<array-key, mixed>  $options
     */
    protected function storeFileFromStorage(
        StoredFile $file,
        ?string $destination = null,
        ?string $name = null,
        ?string $disk = null,
        ?array $options = null,
    ): static {
        /** @var class-string<AbstractPathGenerator> */
        $pathGenerator = config('media.default_path_generator');

        // Путь генерируется от id, поэтому строка обязана существовать заранее.
        if (! $this->exists && $destination === null) {
            $this->size ??= 0;
            $this->save();
        }

        $destination ??= (new $pathGenerator)->media($this)->value();
        $disk ??= config()->string('media.disk', config()->string('filesystems.default', 'local'));

        $path = $this->putFileFromDisk(
            sourceDisk: $file->disk,
            sourcePath: $file->path,
            disk: $disk,
            destination: $destination,
            name: $name ?? $this->name ?? Str::random(6),
            options: $options,
        );

        // Серверной копии не вышло (разные провайдеры, чужой драйвер): тянем
        // объект во временный файл. Дороже, зато оттуда снимаются размеры и
        // длительность — картинке они нужны.
        if (! $path) {
            /** @var static $value */
            $value = TemporaryDirectory::callback(function ($temporaryDirectory) use ($file, $destination, $name, $disk, $options) {
                $stream = Storage::disk($file->disk)->readStream($file->path);

                if (! is_resource($stream)) {
                    throw new Exception("Unable to read media file '{$file->path}' from disk '{$file->disk}'.");
                }

                $local = $temporaryDirectory->path(basename($file->path));

                try {
                    $target = fopen($local, 'wb');

                    if (! is_resource($target)) {
                        throw new Exception('Unable to create a temporary media file.');
                    }

                    try {
                        stream_copy_to_stream($stream, $target);
                    } finally {
                        fclose($target);
                    }
                } finally {
                    fclose($stream);
                }

                return $this->storeFileFromHttpFile(
                    file: new HttpFile($local),
                    destination: $destination,
                    name: $name,
                    disk: $disk,
                    options: $options,
                    extension: $file->extension() ?: null,
                );
            });

            return $value;
        }

        $this->save();

        event(new MediaFileStoredEvent($this));

        return $this;
    }

    // \ Storing File ----------------------------------------------------------

    // Managing Conversions ----------------------------------------------------------

    /**
     * @param  null|string|string[]  $fallback
     * @param  null|MediaConversionState|MediaConversionState[]  $state
     */
    public function getConversion(
        string $name,
        null|MediaConversionState|array $state = null,
        null|string|array $fallback = null,
    ): ?MediaConversion {

        $state = Arr::wrap($state);

        $conversion = $this->conversions->firstWhere(function ($mediaConversion) use ($name, $state) {
            if ($state && ! in_array($mediaConversion->state, $state)) {
                return false;
            }

            return $mediaConversion->conversion_name === $name;
        });

        if ($conversion) {
            return $conversion;
        }

        if (is_string($fallback)) {
            return $this->getConversion($fallback, $state);
        }

        if (is_array($fallback) && $firstFallback = array_shift($fallback)) {
            return $this->getConversion(
                name: $firstFallback,
                state: $state,
                fallback: $fallback
            );
        }

        return null;
    }

    /**
     * @param  array<array-key, float|int|string>  $keys
     * @param  null|(Closure(null|int $previous): int)  $sequence
     * @return EloquentCollection<int, static>
     */
    public static function reorder(array $keys, ?Closure $sequence = null, string $using = 'id'): EloquentCollection
    {
        /** @var EloquentCollection<int, static> */
        $models = static::query()
            ->whereIn($using, $keys)
            ->get();

        $models = $models->sortBy(function (Media $model) use ($keys, $using) {
            return array_search($model->{$using}, $keys);
        })->values();

        $previous = $sequence ? null : -1;

        foreach ($models as $model) {

            $model->order_column = $sequence ? $sequence($previous) : ($previous + 1);

            $previous = $model->order_column;

            $model->save();
        }

        return $models;
    }

    // Attributes Getters ----------------------------------------------------------------------

    /**
     * Retreive the path of a conversion or nested conversion
     * Ex: $media->getPath('poster.480p')
     *
     * @param  null|bool|string|array<int, string>  $fallback
     */
    public function getPath(
        ?string $conversion = null,
        null|bool|string|array $fallback = null,
    ): ?string {
        $path = null;

        if ($conversion) {
            $path = $this->getConversion($conversion, MediaConversionState::Succeeded)?->path;
        } elseif ($this->path) {
            $path = $this->path;
        }

        if ($path) {
            return $path;
        } elseif ($fallback === true) {
            return $this->getPath();
        } elseif (is_string($fallback)) {
            return $this->getPath(
                conversion: $fallback,
            ) ?? $fallback;
        } elseif (is_array($fallback)) {
            return $this->getPath(
                conversion: array_shift($fallback),
                fallback: $fallback,
            );
        }

        return null;
    }

    /**
     * Retreive the url of a conversion or nested conversion
     * Ex: $media->getUrl('poster.480p')
     *
     * @param  null|bool|string|array<int, string|bool>  $fallback
     * @param  null|array<array-key, mixed>  $parameters
     * @param  null|class-string<AbstractUrlFormatter>  $formatter
     */
    public function getUrl(
        ?string $conversion = null,
        null|bool|string|array $fallback = null,
        ?array $parameters = null,
        ?string $formatter = null,
    ): ?string {

        $url = null;

        if ($conversion) {
            $mediaConversion = $this->getConversion(
                name: $conversion,
                state: MediaConversionState::Succeeded,
            );

            if ($mediaConversion) {
                $url = $mediaConversion->getUrl(
                    parameters: $parameters,
                    formatter: $formatter,
                );
            }

        } elseif ($this->path) {
            /** @var null|string $url */
            $url = $this->traitGetUrl(
                parameters: $parameters,
                formatter: $formatter
            );
        }

        if ($url) {
            return $url;
        } elseif ($fallback === true) {
            return $this->getUrl(
                parameters: $parameters,
                formatter: $formatter,
            );
        } elseif (is_string($fallback)) {
            return $this->getUrl(
                conversion: $fallback,
                parameters: $parameters,
                formatter: $formatter,
            ) ?? $fallback;
        } elseif (is_array($fallback)) {
            $fallbackValue = array_shift($fallback);

            if ($fallbackValue === true) {
                return $this->getUrl(
                    parameters: $parameters,
                    formatter: $formatter,
                );
            } elseif (is_string($fallbackValue)) {
                return $this->getUrl(
                    conversion: $fallbackValue,
                    fallback: $fallback,
                    parameters: $parameters,
                    formatter: $formatter,
                );
            }

        }

        return null;
    }

    /**
     * Retreive the temporary url of a conversion or nested conversion
     * Ex: $media->getTemporaryUrl('poster.480p', now()->addHour())
     *
     * @param  null|bool|string|array<int, string>  $fallback
     * @param  array<array-key, mixed>  $options
     * @param  null|array<array-key, mixed>  $parameters
     * @param  null|class-string<AbstractUrlFormatter>  $formatter
     */
    public function getTemporaryUrl(
        \DateTimeInterface $expiration,
        ?string $conversion = null,
        array $options = [],
        null|bool|string|array $fallback = null,
        ?array $parameters = null,
        ?string $formatter = null
    ): ?string {

        $url = null;

        if ($conversion) {
            $url = $this->getConversion($conversion, MediaConversionState::Succeeded)?->getTemporaryUrl($expiration, $options, $parameters, $formatter);
        } elseif ($this->path) {
            /** @var null|string $url */
            $url = $this->traitGetTemporaryUrl($expiration, $options, $parameters, $formatter);
        }

        if ($url) {
            return $url;
        } elseif ($fallback === true) {
            return $this->getTemporaryUrl(
                expiration: $expiration,
                options: $options,
                parameters: $parameters,
                formatter: $formatter,
            );
        } elseif (is_string($fallback)) {
            return $this->getTemporaryUrl(
                expiration: $expiration,
                conversion: $fallback,
                options: $options,
                parameters: $parameters,
                formatter: $formatter,
            );
        } elseif (is_array($fallback)) {
            return $this->getTemporaryUrl(
                expiration: $expiration,
                conversion: array_shift($fallback),
                options: $options,
                fallback: $fallback,
                parameters: $parameters,
                formatter: $formatter,
            );
        }

        return null;
    }

    /**
     * @param  null|bool|string|int|array<int, string>  $fallback
     */
    public function getWidth(
        ?string $conversion = null,
        null|bool|string|int|array $fallback = null,
    ): ?int {
        $width = null;

        if ($conversion) {
            $width = $this->getConversion($conversion, MediaConversionState::Succeeded)?->width;
        } else {
            $width = $this->width;
        }

        if ($width) {
            return $width;
        } elseif ($fallback === true) {
            return $this->getWidth();
        } elseif (is_string($fallback)) {
            return $this->getWidth(
                conversion: $fallback,
            );
        } elseif (is_array($fallback)) {
            return $this->getWidth(
                conversion: array_shift($fallback),
                fallback: $fallback,
            );
        } elseif (is_int($fallback)) {
            return $fallback;
        }

        return null;
    }

    /**
     * @param  null|bool|string|int|array<int, string>  $fallback
     */
    public function getHeight(
        ?string $conversion = null,
        null|bool|string|int|array $fallback = null,
    ): ?int {
        $height = null;

        if ($conversion) {
            $height = $this->getConversion($conversion, MediaConversionState::Succeeded)?->height;
        } else {
            $height = $this->height;
        }

        if ($height) {
            return $height;
        } elseif ($fallback === true) {
            return $this->getHeight();
        } elseif (is_string($fallback)) {
            return $this->getHeight(
                conversion: $fallback,
            );
        } elseif (is_array($fallback)) {
            return $this->getHeight(
                conversion: array_shift($fallback),
                fallback: $fallback,
            );
        } elseif (is_int($fallback)) {
            return $fallback;
        }

        return null;
    }

    /**
     * @param  null|bool|string|array<int, string>  $fallback
     */
    public function getName(
        ?string $conversion = null,
        null|bool|string|array $fallback = null,
    ): ?string {
        $name = null;

        if ($conversion) {
            $name = $this->getConversion($conversion, MediaConversionState::Succeeded)?->name;
        } else {
            $name = $this->name;
        }

        if ($name) {
            return $name;
        } elseif ($fallback === true) {
            return $this->getName();
        } elseif (is_string($fallback)) {
            return $this->getName(
                conversion: $fallback,
            ) ?? $fallback;
        } elseif (is_array($fallback)) {
            return $this->getName(
                conversion: array_shift($fallback),
                fallback: $fallback,
            );
        }

        return null;
    }

    /**
     * @param  null|bool|string|array<int, string>  $fallback
     */
    public function getFileName(
        ?string $conversion = null,
        null|bool|string|array $fallback = null,
    ): ?string {
        $fileName = null;

        if ($conversion) {
            $fileName = $this->getConversion($conversion, MediaConversionState::Succeeded)?->file_name;
        } else {
            $fileName = $this->file_name;
        }

        if ($fileName) {
            return $fileName;
        } elseif ($fallback === true) {
            return $this->getFileName();
        } elseif (is_string($fallback)) {
            return $this->getFileName(
                conversion: $fallback,
            ) ?? $fallback;
        } elseif (is_array($fallback)) {
            return $this->getFileName(
                conversion: array_shift($fallback),
                fallback: $fallback,
            );
        }

        return null;
    }

    /**
     * @param  null|bool|string|int|array<int, string>  $fallback
     */
    public function getSize(
        ?string $conversion = null,
        null|bool|string|int|array $fallback = null,
    ): ?int {
        $size = null;

        if ($conversion) {
            $size = $this->getConversion($conversion, MediaConversionState::Succeeded)?->size;
        } else {
            $size = $this->size;
        }

        if ($size) {
            return $size;
        } elseif ($fallback === true) {
            return $this->getSize();
        } elseif (is_string($fallback)) {
            return $this->getSize(
                conversion: $fallback,
            );
        } elseif (is_array($fallback)) {
            return $this->getSize(
                conversion: array_shift($fallback),
                fallback: $fallback,
            );
        } elseif (is_int($fallback)) {
            return $fallback;
        }

        return null;
    }

    /**
     * @param  null|bool|string|float|array<int, string>  $fallback
     */
    public function getAspectRatio(
        ?string $conversion = null,
        null|bool|string|float|array $fallback = null,
    ): ?float {
        $aspectRatio = null;

        if ($conversion) {
            $aspectRatio = $this->getConversion($conversion, MediaConversionState::Succeeded)?->aspect_ratio;
        } else {
            $aspectRatio = $this->aspect_ratio;
        }

        if ($aspectRatio) {
            return $aspectRatio;
        } elseif ($fallback === true) {
            return $this->getAspectRatio();
        } elseif (is_string($fallback)) {
            return $this->getAspectRatio(
                conversion: $fallback,
            );
        } elseif (is_array($fallback)) {
            return $this->getAspectRatio(
                conversion: array_shift($fallback),
                fallback: $fallback,
            );
        } elseif (is_float($fallback)) {
            return $fallback;
        }

        return null;
    }

    /**
     * @param  null|bool|string|array<int, string>  $fallback
     */
    public function getMimeType(
        ?string $conversion = null,
        null|bool|string|array $fallback = null,
    ): ?string {
        $mimeType = null;

        if ($conversion) {
            $mimeType = $this->getConversion($conversion, MediaConversionState::Succeeded)?->mime_type;
        } else {
            $mimeType = $this->mime_type;
        }

        if ($mimeType) {
            return $mimeType;
        } elseif ($fallback === true) {
            return $this->getMimeType();
        } elseif (is_string($fallback)) {
            return $this->getMimeType(
                conversion: $fallback,
            ) ?? $fallback;
        } elseif (is_array($fallback)) {
            return $this->getMimeType(
                conversion: array_shift($fallback),
                fallback: $fallback,
            );
        }

        return null;
    }

    // End attributes getters ----------------------------------------------------------------------

    // Spatie Compatibility Shim -------------------------------------------------------------------

    /**
     * Get a custom property value (Spatie-compatible).
     * Maps to elegantly's `metadata` JSON column using dot notation.
     *
     * @param  mixed  $default
     * @return mixed
     */
    public function getCustomProperty(string $name, $default = null)
    {
        return data_get($this->metadata, $name, $default);
    }

    /**
     * Set a custom property value (Spatie-compatible).
     *
     * @deprecated Use patchMetadata() on saved media.
     *
     * @param  mixed  $value
     */
    public function setCustomProperty(string $name, $value): static
    {
        $metadata = $this->metadata ?? [];
        Arr::set($metadata, $name, $value);
        $this->metadata = $metadata;

        return $this;
    }

    /**
     * Get the full URL (Spatie-compatible alias for getUrl).
     */
    public function getFullUrl(string $conversion = ''): ?string
    {
        return $this->getUrl($conversion ?: null);
    }

    // \ Spatie Compatibility Shim -----------------------------------------------------------------
}
