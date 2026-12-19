<?php

declare(strict_types=1);

namespace Elegantly\Media\Trash;

use Carbon\CarbonInterface;
use Closure;
use Elegantly\Media\Events\MediaFileReplacedEvent;
use Elegantly\Media\Events\MediaRestoredEvent;
use Elegantly\Media\Events\MediaTrashedEvent;
use Elegantly\Media\Helpers\File;
use Elegantly\Media\Models\Media;
use Elegantly\Media\TemporaryDirectory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\File as HttpFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Throwable;

/**
 * Замена файла записи Media по её текущему пути и удаление записи с сохранением прежнего
 * файла и снимка строки в закрытой корзине.
 *
 * Операции не оборачивать во внешнюю транзакцию: её откат вернёт строки, но не файлы.
 */
class MediaTrash
{
    /**
     * Кладёт новый файл на место прежнего под тем же именем; прежний уходит в корзину.
     *
     * @param  array<array-key, mixed>  $context
     *
     * @throws MediaTrashException
     */
    public function replace(Media $media, UploadedFile|HttpFile $file, array $context = []): MediaTrashEntry
    {
        $this->guardEnabled();

        [$fresh, $entry] = $this->withLock($this->mediaId($media), function () use ($media, $file, $context): array {
            $fresh = $this->freshMedia($this->mediaId($media))
                ?? throw MediaTrashException::because(MediaTrashReason::Conflict, 'Записи больше нет.');

            $this->guard($fresh);

            return [$fresh, $this->applyReplace($fresh, $file, $context, checkMime: true)];
        });

        event(new MediaFileReplacedEvent($fresh, $entry));

        return $entry;
    }

    /**
     * Переносит файл и снимок записи в корзину и удаляет запись.
     *
     * @param  array<array-key, mixed>  $context
     *
     * @throws MediaTrashException
     */
    public function trash(Media $media, array $context = []): MediaTrashEntry
    {
        $this->guardEnabled();

        $entry = $this->withLock($this->mediaId($media), function () use ($media, $context): MediaTrashEntry {
            $fresh = $this->freshMedia($this->mediaId($media))
                ?? throw MediaTrashException::because(MediaTrashReason::Conflict, 'Записи больше нет.');

            $this->guard($fresh);

            $entry = $this->createEntry($fresh, MediaTrashAction::Delete, $context);
            $this->copyToTrash($fresh, $entry);

            try {
                // Своя транзакция: исключение наблюдателя приложения возвращает строку.
                $deleted = $fresh->getConnection()->transaction(fn (): ?bool => $fresh->delete());

                if ($deleted !== true) {
                    throw MediaTrashException::because(MediaTrashReason::Conflict, 'Удаление записи отменено слушателем.');
                }
            } catch (Throwable $e) {
                $error = 'Удаление строки: '.$e->getMessage();

                if ($this->freshMedia($entry->media_id) !== null && ! $this->objectExists($entry->original_disk, $entry->original_path)) {
                    $restoreError = $this->copyFromTrash($entry);
                    $error .= $restoreError === null ? '' : '; возврат файла: '.$restoreError;
                }

                $this->fail($entry, $error);

                throw $e;
            }

            // Диски s3* не бросают исключений, а хук удаления не смотрит на результат.
            if ($this->objectExists($entry->original_disk, $entry->original_path)) {
                $this->deleteObject($entry->original_disk, $entry->original_path);

                if ($this->objectExists($entry->original_disk, $entry->original_path)) {
                    $message = 'Запись удалена, но файл остался на диске и ещё доступен по публичному адресу.';
                    $this->fail($entry, $message);

                    throw MediaTrashException::because(MediaTrashReason::OriginalNotRemoved, $message);
                }
            }

            $entry->update(['state' => MediaTrashState::Stored]);

            return $entry;
        });

        event(new MediaTrashedEvent($entry));

        return $entry;
    }

    /**
     * Возвращает состояние до действия: после замены - прежний файл, после удаления - строку и файл.
     *
     * @param  array<array-key, mixed>  $context
     *
     * @throws MediaTrashException
     */
    public function restore(MediaTrashEntry $entry, array $context = []): Media
    {
        [$media, $entry] = $this->withLock($entry->media_id, function () use ($entry, $context): array {
            $entry = $this->freshEntry($entry);

            if ($entry !== null && ($entry->action === MediaTrashAction::CopyrightHold || $entry->state === MediaTrashState::Held)) {
                throw MediaTrashException::because(MediaTrashReason::NotRestorable, 'Архивная запись по авторским правам не подлежит восстановлению.');
            }

            if ($entry === null || ! $entry->isRestorable() || ! $this->objectExists($entry->trash_disk, $entry->trash_path)) {
                throw MediaTrashException::because(MediaTrashReason::NotRestorable, 'Запись корзины нельзя восстановить: срок истёк, файл очищен или уже восстановлен.');
            }

            $media = $entry->action === MediaTrashAction::Replace
                ? $this->restoreReplaced($entry, $context)
                : $this->restoreDeleted($entry);

            $entry->update([
                'state' => MediaTrashState::Restored,
                'restored_at' => now(),
                'context' => $context === [] ? $entry->context : [...($entry->context ?? []), 'restore' => $context],
            ]);

            return [$media, $entry];
        });

        event(new MediaRestoredEvent($media, $entry));

        return $media;
    }

    /**
     * Стирает файл из корзины досрочно. Строка корзины остаётся.
     *
     * @throws MediaTrashException
     */
    public function purge(MediaTrashEntry $entry): void
    {
        $this->withLock($entry->media_id, function () use ($entry): void {
            $fresh = $this->freshEntry($entry);

            if ($fresh === null || $fresh->state === MediaTrashState::Purged) {
                return;
            }

            if ($fresh->action === MediaTrashAction::CopyrightHold || $fresh->state === MediaTrashState::Held) {
                throw MediaTrashException::because(MediaTrashReason::Conflict, 'Архивную запись по авторским правам нельзя очистить.');
            }

            $error = $this->deleteObject($fresh->trash_disk, $fresh->trash_path);

            if ($error === null && $this->objectExists($fresh->trash_disk, $fresh->trash_path)) {
                $error = 'объект остался на диске';
            }

            if ($error !== null) {
                $fresh->update(['error' => 'Очистка корзины: '.$error]);

                throw MediaTrashException::because(MediaTrashReason::TrashWriteFailed, 'Файл не удалён из корзины: '.$error);
            }

            $fresh->update(['state' => MediaTrashState::Purged, 'purged_at' => now()]);
            $entry->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /**
     * Очищает записи с истёкшим сроком; занятые замком пропускает.
     *
     * @return int число очищенных записей
     */
    public function prune(?CarbonInterface $now = null, int $limit = 500): int
    {
        $purged = 0;

        // Обход по id, а не первая пачка: застрявшие записи в начале очереди не закрывают остальные.
        foreach ($this->expiredQuery($now)->lazyById(100) as $entry) {
            if ($purged >= $limit) {
                break;
            }

            try {
                $this->purge($entry);
                $purged++;
            } catch (MediaTrashException $e) {
                // busy - запись занята другой операцией; остальное purge() уже записал в error.
            } catch (Throwable $e) {
                $entry->update(['error' => 'Очистка корзины: '.$e->getMessage()]);
            }
        }

        return $purged;
    }

    public function expiredCount(?CarbonInterface $now = null): int
    {
        return $this->expiredQuery($now)->count();
    }

    public function isEnabled(): bool
    {
        return $this->trashDisk() !== null;
    }

    /**
     * @return Builder<MediaTrashEntry>
     */
    private function expiredQuery(?CarbonInterface $now): Builder
    {
        return MediaTrashEntry::query()
            ->where('state', '!=', MediaTrashState::Purged->value)
            ->where('state', '!=', MediaTrashState::Held->value)
            ->where('action', '!=', MediaTrashAction::CopyrightHold->value)
            ->where('expires_at', '<=', $now ?? now());
    }

    /**
     * Тело замены под уже взятым замком: им же пользуется восстановление.
     *
     * @param  array<array-key, mixed>  $context
     */
    private function applyReplace(Media $media, UploadedFile|HttpFile $file, array $context, bool $checkMime): MediaTrashEntry
    {
        if ($checkMime) {
            $this->guardSameType($media, $file);
        }

        $entry = $this->createEntry($media, MediaTrashAction::Replace, $context);
        $this->copyToTrash($media, $entry);

        $path = $entry->original_path;
        $disk = Storage::disk($entry->original_disk);
        $directory = dirname($path) === '.' ? '' : dirname($path);

        $writeError = null;

        try {
            if ($disk->putFileAs($directory, $file, basename($path), $this->writeOptions($media->metadata)) === false) {
                $writeError = 'диск отклонил запись';
            } elseif ($this->objectSize($entry->original_disk, $path) !== $file->getSize()) {
                $writeError = 'размер записанного объекта не совпал с размером файла';
            }
        } catch (Throwable $e) {
            $writeError = $e->getMessage();
        }

        if ($writeError !== null) {
            // Объект мог быть перезаписан частично: прежнее содержимое возвращается всегда.
            $this->failAndRevertFile($entry, 'Запись нового файла: '.$writeError);

            throw MediaTrashException::because(MediaTrashReason::WriteFailed, 'Новый файл не записан: '.$writeError);
        }

        try {
            $rowExists = $media->getConnection()->transaction(function () use ($media, $file): bool {
                $this->fillFileAttributes($media, $file);
                $media->save();

                // save() не сообщает, что обновил ноль строк: запись могли удалить мимо замка.
                return $media->newQuery()->useWritePdo()->whereKey($media->getKey())->exists();
            });
        } catch (Throwable $e) {
            $this->failAndRevertFile($entry, 'Сохранение строки: '.$e->getMessage());

            throw $e;
        }

        if (! $rowExists) {
            $deleteError = $this->deleteObject($entry->original_disk, $path);
            $message = 'Запись удалена во время замены.';
            $this->fail($entry, $message.($deleteError === null ? '' : ' Записанный файл не убран: '.$deleteError));

            throw MediaTrashException::because(MediaTrashReason::Conflict, $message);
        }

        $entry->update(['state' => MediaTrashState::Stored]);

        return $entry;
    }

    /**
     * @param  array<array-key, mixed>  $context
     */
    private function restoreReplaced(MediaTrashEntry $entry, array $context): Media
    {
        $media = $this->freshMedia($entry->media_id);

        if ($media === null || $media->uuid !== $entry->media_uuid) {
            throw MediaTrashException::because(MediaTrashReason::Conflict, 'Записи, файл которой заменяли, больше нет.');
        }

        $this->guard($media);

        TemporaryDirectory::callback(function ($temporaryDirectory) use ($entry, $media, $context): void {
            $local = $temporaryDirectory->path(basename($entry->trash_path));
            $source = Storage::disk($entry->trash_disk)->readStream($entry->trash_path);
            $target = fopen($local, 'wb');

            try {
                if (! is_resource($source) || ! is_resource($target)) {
                    throw MediaTrashException::because(MediaTrashReason::NotRestorable, 'Файл корзины не читается.');
                }

                stream_copy_to_stream($source, $target);
            } finally {
                $this->closeStream($source);
                $this->closeStream($target);
            }

            clearstatcache(true, $local);

            if (filesize($local) !== $entry->size) {
                throw MediaTrashException::because(MediaTrashReason::NotRestorable, 'Файл корзины прочитан не полностью.');
            }

            // Собственный прежний файл записи: сверка типа ему не нужна.
            $this->applyReplace($media, new HttpFile($local), $context, checkMime: false);
        });

        return $media;
    }

    private function restoreDeleted(MediaTrashEntry $entry): Media
    {
        /** @var class-string<Media> $model */
        $model = config()->string('media.model');
        $snapshot = $entry->snapshot;

        $rows = $model::query()->useWritePdo()
            ->where('id', $entry->media_id)
            ->orWhere('uuid', $entry->media_uuid)
            ->get();
        $fileExists = $this->objectExists($entry->original_disk, $entry->original_path);

        // Незавершённое удаление оставляет половину состояния: строку без файла или файл без строки.
        $unfinished = in_array($entry->state, [MediaTrashState::Applying, MediaTrashState::Failed], true);
        $onlyRow = $rows->count() === 1 ? $rows->first() : null;
        $sameRow = $onlyRow !== null && $onlyRow->id === $entry->media_id && $onlyRow->uuid === $entry->media_uuid
            ? $onlyRow
            : null;

        if ($rows->isNotEmpty() && ! ($unfinished && $sameRow !== null && ! $fileExists)) {
            throw MediaTrashException::because(MediaTrashReason::Conflict, 'Запись с таким id или uuid уже существует.');
        }

        $ownFile = $fileExists && $unfinished && $this->objectSize($entry->original_disk, $entry->original_path) === $entry->size;

        if ($fileExists && ! $ownFile) {
            throw MediaTrashException::because(MediaTrashReason::Conflict, 'Путь файла на диске записи уже занят.');
        }

        if (! $ownFile) {
            $copyError = $this->copyFromTrash($entry);

            if ($copyError !== null) {
                $this->deleteObject($entry->original_disk, $entry->original_path);

                throw MediaTrashException::because(MediaTrashReason::WriteFailed, 'Файл не возвращён из корзины: '.$copyError);
            }
        }

        if ($sameRow !== null) {
            return $sameRow;
        }

        $media = new $model;
        $media->exists = false;
        // Вставка с явным id: без этого Eloquent перезапишет ключ значением lastInsertId().
        $media->incrementing = false;

        try {
            $connection = $media->getConnection();
            $columns = $connection->getSchemaBuilder()->getColumns($media->getTable());
            $writableColumns = array_column(
                array_filter($columns, static fn (array $column): bool => $column['generation'] === null),
                null,
                'name',
            );
            // Снимок хранит сырой JSON и вычисляемые колонки. Их значения пересчитает БД.
            $media->setRawAttributes(array_intersect_key($snapshot, $writableColumns));
            $connection->transaction(function () use ($media): void {
                $media->save();
                $media->refresh();
            });
        } catch (Throwable $e) {
            // Объект, записанный этим вызовом, убирается; оставшийся от незавершённого удаления - нет.
            if (! $ownFile) {
                $this->deleteObject($entry->original_disk, $entry->original_path);
            }

            throw $e;
        } finally {
            $media->incrementing = true;
        }

        return $media;
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $operation
     * @return TValue
     */
    private function withLock(int $mediaId, Closure $operation): mixed
    {
        $store = Cache::store($this->lockStore())->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException('Стор media.trash.lock_store не умеет замки.');
        }

        $lock = $store->lock("media:file-op:{$mediaId}", config()->integer('media.trash.lock_seconds', 300));

        if (! $lock->get()) {
            throw MediaTrashException::because(MediaTrashReason::Busy, 'Над записью уже идёт другая операция.');
        }

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    private function freshMedia(int $id): ?Media
    {
        /** @var class-string<Media> $model */
        $model = config()->string('media.model');

        return $model::query()->useWritePdo()->find($id);
    }

    private function freshEntry(MediaTrashEntry $entry): ?MediaTrashEntry
    {
        return MediaTrashEntry::query()->useWritePdo()->find($entry->id);
    }

    private function guard(Media $media): void
    {
        $this->guardEnabled();

        if (! $media->isReady()) {
            throw MediaTrashException::because(MediaTrashReason::NotReady, 'Загрузка файла записи не завершена.');
        }

        if ($media->conversions()->exists()) {
            throw MediaTrashException::because(MediaTrashReason::HasConversions, 'У записи есть конверсии.');
        }

        // Колонок связей может не быть в схеме потребителя - так же проверяет хук удаления.
        $hasRelationColumns = array_key_exists('relation_id', $media->getAttributes());

        if ($hasRelationColumns && ($media->relation_id !== null || $media->relatedMedia()->exists())) {
            throw MediaTrashException::because(MediaTrashReason::HasRelated, 'У записи есть связанные записи.');
        }

        if (data_get($media->metadata, 'directory') === true) {
            throw MediaTrashException::because(MediaTrashReason::IsDirectory, 'Запись хранит каталог, а не один файл.');
        }

        if (! $media->disk || ! $media->path || ! $this->objectExists($media->disk, $media->path)) {
            throw MediaTrashException::because(MediaTrashReason::NoFile, 'Файла записи нет на её диске.');
        }
    }

    private function guardEnabled(): void
    {
        if (! $this->isEnabled()) {
            throw MediaTrashException::because(MediaTrashReason::TrashDisabled, 'Корзина выключена: не задан media.trash.disk.');
        }
    }

    private function guardSameType(Media $media, UploadedFile|HttpFile $file): void
    {
        if ($media->mime_type) {
            $fileMime = File::mimeType($file);

            if ($fileMime !== $media->mime_type) {
                throw MediaTrashException::because(
                    MediaTrashReason::MimeMismatch,
                    "Тип нового файла ({$fileMime}) не совпадает с типом записи ({$media->mime_type}).",
                );
            }

            return;
        }

        $normalize = static fn (?string $extension): string => str_replace('jpeg', 'jpg', strtolower((string) $extension));
        $fileExtension = $normalize(File::extension($file));
        $mediaExtension = $normalize($media->extension);

        if ($fileExtension !== $mediaExtension) {
            throw MediaTrashException::because(
                MediaTrashReason::MimeMismatch,
                "Расширение нового файла ({$fileExtension}) не совпадает с расширением записи ({$mediaExtension}).",
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $context
     */
    private function createEntry(Media $media, MediaTrashAction $action, array $context): MediaTrashEntry
    {
        $disk = (string) $media->disk;
        $path = (string) $media->path;

        $size = $this->objectSize($disk, $path)
            ?? throw MediaTrashException::because(MediaTrashReason::NoFile, 'Размер файла записи не читается.');

        $entry = new MediaTrashEntry([
            'media_id' => $this->mediaId($media),
            'media_uuid' => $media->uuid,
            'action' => $action,
            'state' => MediaTrashState::Preparing,
            'snapshot' => $media->getRawOriginal(),
            'original_disk' => $disk,
            'original_path' => $path,
            'trash_disk' => $this->trashDisk(),
            'size' => $size,
            'copied_at' => null,
            'context' => $context === [] ? null : $context,
            'error' => null,
            'expires_at' => now()->addDays(config()->integer('media.trash.retention_days', 30)),
            'restored_at' => null,
            'purged_at' => null,
        ]);
        $entry->trash_path = $entry->uuid.'/'.basename($path);
        $entry->save();

        return $entry;
    }

    private function copyToTrash(Media $media, MediaTrashEntry $entry): void
    {
        $error = null;

        try {
            if ($media->copyFileTo($entry->trash_disk, $entry->trash_path) === null) {
                $error = 'диск корзины отклонил запись';
            } elseif ($this->objectSize($entry->trash_disk, $entry->trash_path) !== $entry->size) {
                $error = 'размер копии не совпал с размером исходного файла';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        if ($error !== null) {
            $this->deleteObject($entry->trash_disk, $entry->trash_path);
            $this->fail($entry, 'Копирование в корзину: '.$error);

            throw MediaTrashException::because(MediaTrashReason::TrashWriteFailed, 'Прежний файл не сохранён в корзину: '.$error);
        }

        $entry->update(['copied_at' => now(), 'state' => MediaTrashState::Applying]);
    }

    /**
     * Возвращает файл из корзины на исходный путь со сверкой размера.
     *
     * @return ?string текст ошибки или null при успехе
     */
    private function copyFromTrash(MediaTrashEntry $entry): ?string
    {
        try {
            $stream = Storage::disk($entry->trash_disk)->readStream($entry->trash_path);

            if (! is_resource($stream)) {
                return 'файл корзины не читается';
            }

            $metadata = $entry->snapshot['metadata'] ?? null;
            $metadata = is_string($metadata) ? json_decode($metadata, true) : $metadata;

            $written = Storage::disk($entry->original_disk)->writeStream(
                $entry->original_path,
                $stream,
                $this->writeOptions(is_array($metadata) ? $metadata : null),
            );

            $this->closeStream($stream);

            if ($written === false) {
                return 'диск записи отклонил файл';
            }

            if ($this->objectSize($entry->original_disk, $entry->original_path) !== $entry->size) {
                return 'размер возвращённого файла не совпал с размером копии';
            }
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return null;
    }

    private function failAndRevertFile(MediaTrashEntry $entry, string $error): void
    {
        $revertError = $this->copyFromTrash($entry);

        $this->fail($entry, $error.($revertError === null ? '' : '; возврат прежнего файла: '.$revertError));
    }

    private function fail(MediaTrashEntry $entry, string $error): void
    {
        $entry->update(['state' => MediaTrashState::Failed, 'error' => $error]);
    }

    private function fillFileAttributes(Media $media, UploadedFile|HttpFile $file): void
    {
        $media->size = $file->getSize();
        $media->mime_type = File::mimeType($file) ?? $media->mime_type;

        try {
            if ($dimension = File::dimension($file->getPathname())) {
                $media->height = (int) $dimension->height;
                $media->width = (int) $dimension->width;
                $media->aspect_ratio = $dimension->getAspectRatio()->value;
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  ?array<array-key, mixed>  $metadata
     * @return array<array-key, mixed>
     */
    private function writeOptions(?array $metadata): array
    {
        $options = $metadata['write_options'] ?? null;

        return is_array($options) ? $options : [];
    }

    /**
     * @phpstan-impure
     */
    private function objectExists(string $disk, string $path): bool
    {
        return Storage::disk($disk)->exists($path);
    }

    /**
     * @phpstan-impure
     */
    private function objectSize(string $disk, string $path): ?int
    {
        try {
            return Storage::disk($disk)->size($path);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return ?string текст ошибки или null, если диск принял удаление
     */
    private function deleteObject(string $disk, string $path): ?string
    {
        try {
            return Storage::disk($disk)->delete($path) ? null : 'диск отклонил удаление';
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    /**
     * Адаптер мог закрыть поток сам.
     */
    private function closeStream(mixed $stream): void
    {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    private function mediaId(Media $media): int
    {
        return $media->id;
    }

    private function trashDisk(): ?string
    {
        $disk = config('media.trash.disk');

        return is_string($disk) && $disk !== '' ? $disk : null;
    }

    private function lockStore(): ?string
    {
        $store = config('media.trash.lock_store');

        return is_string($store) && $store !== '' ? $store : null;
    }
}
