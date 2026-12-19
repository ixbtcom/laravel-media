<?php

declare(strict_types=1);

use Elegantly\Media\Database\Factories\MediaConversionFactory;
use Elegantly\Media\Database\Factories\MediaFactory;
use Elegantly\Media\Enums\MediaState;
use Elegantly\Media\Events\MediaAddedEvent;
use Elegantly\Media\Events\MediaFileReplacedEvent;
use Elegantly\Media\Events\MediaRestoredEvent;
use Elegantly\Media\Events\MediaTrashedEvent;
use Elegantly\Media\Models\Media;
use Elegantly\Media\Trash\MediaTrash;
use Elegantly\Media\Trash\MediaTrashAction;
use Elegantly\Media\Trash\MediaTrashEntry;
use Elegantly\Media\Trash\MediaTrashException;
use Elegantly\Media\Trash\MediaTrashReason;
use Elegantly\Media\Trash\MediaTrashState;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File as FileFacade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToWriteFile;

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('media-trash');

    config()->set('media.trash.disk', 'media-trash');
    config()->set('media.trash.lock_store', 'array');

    if (! Schema::hasColumn('media', 'relation_id')) {
        Schema::table('media', function (Blueprint $table): void {
            $table->unsignedBigInteger('relation_id')->nullable();
            $table->string('relation_type', 64)->nullable();
        });
    }
});

/**
 * Диск с управляемыми сбоями, как боевые s3-диски (`throw => false`): запись и удаление
 * возвращают false без исключения. `halfWrites` - сколько следующих записей оборвать на половине,
 * `failWrites` - сколько отклонить целиком, `failDeletes` - отклонять ли удаление.
 */
function faultyDisk(string $name): object
{
    $root = sys_get_temp_dir().'/laravel-media-faulty-'.$name;
    FileFacade::deleteDirectory($root);

    $adapter = new class($root) extends LocalFilesystemAdapter
    {
        public int $halfWrites = 0;

        public int $failWrites = 0;

        public bool $failDeletes = false;

        /** @var array<int, array<array-key, mixed>> */
        public array $writeOptions = [];

        public function writeStream(string $path, $contents, Config $config): void
        {
            $this->writeOptions[] = $config->toArray();

            if ($this->failWrites > 0) {
                $this->failWrites--;

                throw UnableToWriteFile::atLocation($path, 'disk is down');
            }

            if ($this->halfWrites > 0) {
                $this->halfWrites--;
                $bytes = (string) stream_get_contents($contents);
                parent::write($path, substr($bytes, 0, intdiv(strlen($bytes), 2)), $config);

                throw UnableToWriteFile::atLocation($path, 'connection lost');
            }

            parent::writeStream($path, $contents, $config);
        }

        public function delete(string $path): void
        {
            if ($this->failDeletes) {
                throw UnableToDeleteFile::atLocation($path, 'disk is down');
            }

            parent::delete($path);
        }
    };

    Storage::set($name, new FilesystemAdapter(new Filesystem($adapter), $adapter, ['root' => $root, 'throw' => false]));

    return $adapter;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function storedMedia(array $attributes = [], string $disk = 'media', ?UploadedFile $file = null): Media
{
    /** @var Media $media */
    $media = MediaFactory::new()->make($attributes);
    $media->storeFile(file: $file ?? UploadedFile::fake()->image('foo.jpg', width: 16, height: 9), disk: $disk);
    $media->save();

    return $media;
}

function trashReason(Closure $operation): ?MediaTrashReason
{
    try {
        $operation();
    } catch (MediaTrashException $e) {
        return $e->reason;
    }

    return null;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function trashEntry(array $attributes = []): MediaTrashEntry
{
    return MediaTrashEntry::query()->create([
        'media_id' => 1,
        'media_uuid' => '11111111-1111-1111-1111-111111111111',
        'action' => MediaTrashAction::Delete,
        'state' => MediaTrashState::Stored,
        'snapshot' => ['id' => 1, 'path' => 'a/b.jpg'],
        'original_disk' => 'media',
        'original_path' => 'a/b.jpg',
        'trash_disk' => 'media-trash',
        'trash_path' => 'x/b.jpg',
        'size' => 10,
        'copied_at' => now(),
        'context' => null,
        'error' => null,
        'expires_at' => now()->addDays(30),
        'restored_at' => null,
        'purged_at' => null,
        ...$attributes,
    ]);
}

it('keeps trash entries in its own table', function () {
    expect(Schema::hasColumns('media_trash_entries', [
        'id', 'uuid', 'media_id', 'media_uuid', 'action', 'state', 'snapshot', 'original_disk', 'original_path',
        'trash_disk', 'trash_path', 'size', 'copied_at', 'context', 'error', 'expires_at', 'restored_at',
        'purged_at', 'created_at', 'updated_at',
    ]))->toBeTrue();

    $entry = MediaTrashEntry::query()->findOrFail(trashEntry()->id);

    expect($entry->snapshot)->toBe(['id' => 1, 'path' => 'a/b.jpg'])
        ->and($entry->uuid)->not->toBeEmpty()
        ->and($entry->action)->toBe(MediaTrashAction::Delete)
        ->and($entry->state)->toBe(MediaTrashState::Stored);
});

it('tells whether an entry can be restored', function (array $attributes, bool $expected) {
    expect(trashEntry($attributes)->isRestorable())->toBe($expected);
})->with([
    'stored' => [[], true],
    'applying' => [['state' => MediaTrashState::Applying], true],
    'failed with copy' => [['state' => MediaTrashState::Failed], true],
    'preparing' => [['state' => MediaTrashState::Preparing, 'copied_at' => null], false],
    'restored' => [['state' => MediaTrashState::Restored], false],
    'purged' => [['state' => MediaTrashState::Purged], false],
    'failed without copy' => [['state' => MediaTrashState::Failed, 'copied_at' => null], false],
    'expired' => [['expires_at' => '2020-01-01 00:00:00'], false],
    'held state' => [['state' => MediaTrashState::Held], false],
    'copyright hold action' => [['action' => MediaTrashAction::CopyrightHold, 'state' => MediaTrashState::Stored], false],
    'copyright hold and held' => [['action' => MediaTrashAction::CopyrightHold, 'state' => MediaTrashState::Held], false],
]);

// trash() и purge() -----------------------------------------------------------

it('moves the file and the row snapshot to the trash', function () {
    Event::fake([MediaTrashedEvent::class]);
    $media = storedMedia();
    $content = Storage::disk('media')->get($media->path);

    $entry = app(MediaTrash::class)->trash($media, ['user_id' => 7]);

    Storage::disk('media')->assertMissing($media->path);
    Storage::disk('media-trash')->assertExists("{$entry->uuid}/foo.jpg");

    expect(Storage::disk('media-trash')->get($entry->trash_path))->toBe($content)
        ->and(Media::query()->find($media->id))->toBeNull()
        ->and($entry->state)->toBe(MediaTrashState::Stored)
        ->and($entry->action)->toBe(MediaTrashAction::Delete)
        ->and($entry->snapshot['uuid'])->toBe($media->uuid)
        ->and($entry->snapshot['path'])->toBe($media->path)
        ->and($entry->context)->toBe(['user_id' => 7])
        ->and($entry->copied_at)->not->toBeNull()
        ->and((int) round(now()->diffInDays($entry->expires_at)))->toBe(30);

    Event::assertDispatchedTimes(MediaTrashedEvent::class, 1);
});

it('refuses records the trash cannot hold', function (string $case, MediaTrashReason $reason) {
    $media = storedMedia();

    match ($case) {
        'trash disabled' => config()->set('media.trash.disk', null),
        'pending upload' => $media->update(['state' => MediaState::Pending]),
        'conversion' => MediaConversionFactory::new()->create(['media_id' => $media->id]),
        'child record' => MediaFactory::new()->create(['relation_id' => $media->id, 'relation_type' => 'poster']),
        'is a child' => $media->update(['relation_id' => MediaFactory::new()->create()->id, 'relation_type' => 'poster']),
        'directory' => $media->patchMetadata(['directory' => true]),
        'no file' => Storage::disk('media')->delete($media->path),
    };

    expect(trashReason(fn () => app(MediaTrash::class)->trash($media)))->toBe($reason)
        ->and(Media::query()->find($media->id))->not->toBeNull()
        ->and(MediaTrashEntry::query()->count())->toBe(0)
        ->and(Storage::disk('media-trash')->allFiles())->toBe([]);
})->with([
    ['trash disabled', MediaTrashReason::TrashDisabled],
    ['pending upload', MediaTrashReason::NotReady],
    ['conversion', MediaTrashReason::HasConversions],
    ['child record', MediaTrashReason::HasRelated],
    ['is a child', MediaTrashReason::HasRelated],
    ['directory', MediaTrashReason::IsDirectory],
    ['no file', MediaTrashReason::NoFile],
]);

it('reports a record that is already gone as a conflict', function () {
    $media = storedMedia();
    Media::query()->whereKey($media->id)->delete();

    expect(trashReason(fn () => app(MediaTrash::class)->trash($media)))->toBe(MediaTrashReason::Conflict);
});

it('leaves the record untouched when the trash copy fails', function () {
    faultyDisk('media-trash')->failWrites = 1;
    $media = storedMedia();

    expect(trashReason(fn () => app(MediaTrash::class)->trash($media)))->toBe(MediaTrashReason::TrashWriteFailed)
        ->and(Media::query()->find($media->id))->not->toBeNull();

    Storage::disk('media')->assertExists($media->path);

    $entry = MediaTrashEntry::query()->sole();

    expect($entry->state)->toBe(MediaTrashState::Failed)
        ->and($entry->copied_at)->toBeNull()
        ->and($entry->isRestorable())->toBeFalse();
});

it('keeps the file when deleting the row throws', function () {
    Event::listen('eloquent.deleted: '.Media::class, fn () => throw new RuntimeException('observer failed'));
    $media = storedMedia();
    $content = Storage::disk('media')->get($media->path);

    expect(fn () => app(MediaTrash::class)->trash($media))->toThrow(RuntimeException::class, 'observer failed');

    $entry = MediaTrashEntry::query()->sole();

    expect(Media::query()->find($media->id))->not->toBeNull()
        ->and(Storage::disk('media')->get($media->path))->toBe($content)
        ->and(Storage::disk('media-trash')->get($entry->trash_path))->toBe($content)
        ->and($entry->state)->toBe(MediaTrashState::Failed)
        ->and($entry->error)->toContain('observer failed');
});

it('keeps the file when the caller transaction is rolled back after a failed delete', function () {
    Event::listen('eloquent.deleted: '.Media::class, fn () => throw new RuntimeException('observer failed'));
    $media = storedMedia();
    $content = Storage::disk('media')->get($media->path);

    DB::beginTransaction();
    expect(fn () => app(MediaTrash::class)->trash($media))->toThrow(RuntimeException::class);
    DB::rollBack();

    expect(Media::query()->find($media->id))->not->toBeNull()
        ->and(Storage::disk('media')->get($media->path))->toBe($content)
        ->and(Storage::disk('media-trash')->allFiles())->toHaveCount(1);
});

it('does not report success while the original file is still on the disk', function () {
    $adapter = faultyDisk('media');
    $media = storedMedia();
    $adapter->failDeletes = true;

    expect(trashReason(fn () => app(MediaTrash::class)->trash($media)))->toBe(MediaTrashReason::OriginalNotRemoved)
        ->and(MediaTrashEntry::query()->sole()->state)->toBe(MediaTrashState::Failed);
});

it('refuses a second operation on the same record', function () {
    $media = storedMedia();
    Cache::store('array')->lock("media:file-op:{$media->id}", 10)->get();

    expect(trashReason(fn () => app(MediaTrash::class)->trash($media)))->toBe(MediaTrashReason::Busy)
        ->and(trashReason(fn () => app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.jpg'))))->toBe(MediaTrashReason::Busy);

    Storage::disk('media')->assertExists($media->path);
});

it('purges a trashed file early and keeps the entry', function () {
    $entry = app(MediaTrash::class)->trash(storedMedia());

    app(MediaTrash::class)->purge($entry);

    Storage::disk('media-trash')->assertMissing($entry->trash_path);

    expect($entry->refresh()->state)->toBe(MediaTrashState::Purged)
        ->and($entry->purged_at)->not->toBeNull();
});

it('does not mark an entry purged while its file is still in the trash', function () {
    $adapter = faultyDisk('media-trash');
    $entry = app(MediaTrash::class)->trash(storedMedia());
    $adapter->failDeletes = true;

    expect(trashReason(fn () => app(MediaTrash::class)->purge($entry)))->toBe(MediaTrashReason::TrashWriteFailed)
        ->and($entry->refresh()->state)->toBe(MediaTrashState::Stored)
        ->and($entry->error)->not->toBeNull();

    Storage::disk('media-trash')->assertExists($entry->trash_path);
});

// replace() -------------------------------------------------------------------

it('replaces the file at the same path and keeps the previous one in the trash', function () {
    Event::fake([MediaFileReplacedEvent::class, MediaAddedEvent::class]);
    $media = storedMedia(['metadata' => ['thumbhash' => 'abc']]);
    $old = Storage::disk('media')->get($media->path);
    $new = UploadedFile::fake()->image('other-name.jpg', width: 40, height: 20);

    $entry = app(MediaTrash::class)->replace($media, $new, ['reason' => 'typo']);
    $fresh = Media::query()->findOrFail($media->id);

    expect(Storage::disk('media')->get($media->path))->toBe($new->getContent())
        ->and(Storage::disk('media-trash')->get($entry->trash_path))->toBe($old)
        ->and($entry->state)->toBe(MediaTrashState::Stored)
        ->and($entry->action)->toBe(MediaTrashAction::Replace)
        ->and($entry->snapshot['width'])->toBe(16)
        ->and($fresh->only(['path', 'file_name', 'name', 'uuid', 'disk']))->toBe($media->only(['path', 'file_name', 'name', 'uuid', 'disk']))
        ->and($fresh->metadata)->toBe(['thumbhash' => 'abc'])
        ->and($fresh->width)->toBe(40)
        ->and($fresh->height)->toBe(20)
        ->and($fresh->aspect_ratio)->toBe(2.0)
        ->and($fresh->size)->toBe($new->getSize());

    Event::assertDispatchedTimes(MediaFileReplacedEvent::class, 1);
    Event::assertNotDispatched(MediaAddedEvent::class);
});

it('rejects a file of another type before writing anything', function () {
    Event::fake([MediaFileReplacedEvent::class]);
    $media = storedMedia();
    $old = Storage::disk('media')->get($media->path);

    expect(trashReason(fn () => app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.png'))))
        ->toBe(MediaTrashReason::MimeMismatch)
        ->and(Storage::disk('media')->get($media->path))->toBe($old)
        ->and(Storage::disk('media-trash')->allFiles())->toBe([])
        ->and(MediaTrashEntry::query()->count())->toBe(0);

    Event::assertNotDispatched(MediaFileReplacedEvent::class);
});

it('compares extensions when the record has no mime type', function () {
    $media = storedMedia();
    $media->update(['mime_type' => null, 'extension' => 'JPEG']);

    expect(trashReason(fn () => app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.png'))))
        ->toBe(MediaTrashReason::MimeMismatch);

    app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.jpg', width: 30, height: 30));

    expect(Media::query()->findOrFail($media->id)->width)->toBe(30);
});

it('puts the previous file back when the new one is written partially', function () {
    $adapter = faultyDisk('media');
    $media = storedMedia();
    $old = Storage::disk('media')->get($media->path);
    $adapter->halfWrites = 1;

    expect(trashReason(fn () => app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.jpg', width: 40, height: 20))))
        ->toBe(MediaTrashReason::WriteFailed);

    $entry = MediaTrashEntry::query()->sole();

    expect(Storage::disk('media')->get($media->path))->toBe($old)
        ->and(Media::query()->findOrFail($media->id)->width)->toBe(16)
        ->and($entry->state)->toBe(MediaTrashState::Failed)
        ->and($entry->isRestorable())->toBeTrue();
});

it('puts the previous file back when saving the row throws', function () {
    Event::fake([MediaFileReplacedEvent::class]);
    $media = storedMedia();
    $old = Storage::disk('media')->get($media->path);
    Event::listen('eloquent.saved: '.Media::class, fn () => throw new RuntimeException('observer failed'));

    expect(fn () => app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.jpg', width: 40, height: 20)))
        ->toThrow(RuntimeException::class, 'observer failed');

    $entry = MediaTrashEntry::query()->sole();

    expect(Storage::disk('media')->get($media->path))->toBe($old)
        ->and(Media::query()->findOrFail($media->id)->width)->toBe(16)
        ->and($entry->state)->toBe(MediaTrashState::Failed)
        ->and(Storage::disk('media-trash')->get($entry->trash_path))->toBe($old);

    Event::assertNotDispatched(MediaFileReplacedEvent::class);
});

it('writes the new file with the write options of the record', function () {
    $adapter = faultyDisk('media');
    $media = storedMedia(['metadata' => ['write_options' => ['CacheControl' => 'max-age=60']]]);
    $adapter->writeOptions = [];

    app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.jpg'));

    expect($adapter->writeOptions)->toHaveCount(1)
        ->and($adapter->writeOptions[0])->toMatchArray(['CacheControl' => 'max-age=60']);
});

it('replaces a record stored under a custom path', function () {
    $media = storedMedia();
    Storage::disk('media')->move($media->path, 'legacy/dir/pic.jpg');
    $media->update(['path' => 'legacy/dir/pic.jpg']);
    $media->patchMetadata(['path' => 'legacy/dir']);
    $new = UploadedFile::fake()->image('new.jpg', width: 40, height: 20);

    $entry = app(MediaTrash::class)->replace($media, $new);

    expect(Storage::disk('media')->get('legacy/dir/pic.jpg'))->toBe($new->getContent())
        ->and(Storage::disk('media')->allFiles())->toBe(['legacy/dir/pic.jpg'])
        ->and($entry->trash_path)->toBe("{$entry->uuid}/pic.jpg");
});

it('leaves the file alone when the previous one cannot be copied to the trash', function () {
    $media = storedMedia();
    $old = Storage::disk('media')->get($media->path);
    faultyDisk('media-trash')->failWrites = 1;

    expect(trashReason(fn () => app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.jpg'))))
        ->toBe(MediaTrashReason::TrashWriteFailed)
        ->and(Storage::disk('media')->get($media->path))->toBe($old)
        ->and(MediaTrashEntry::query()->sole()->state)->toBe(MediaTrashState::Failed);
});

it('records both failures when the previous file cannot be put back', function () {
    $adapter = faultyDisk('media');
    $media = storedMedia();
    $old = Storage::disk('media')->get($media->path);
    $adapter->failWrites = 2;

    expect(trashReason(fn () => app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.jpg'))))
        ->toBe(MediaTrashReason::WriteFailed);

    $entry = MediaTrashEntry::query()->sole();

    expect($entry->error)->toContain('Запись нового файла')->toContain('возврат прежнего файла')
        ->and($entry->isRestorable())->toBeTrue()
        ->and(Storage::disk('media-trash')->get($entry->trash_path))->toBe($old);
});

it('removes the written file when the record was deleted during the replacement', function () {
    $media = storedMedia();
    // Штатное удаление мимо замка: строка исчезает между перечитыванием и сохранением.
    Event::listen('eloquent.saving: '.Media::class, fn (Media $saving) => DB::table('media')->where('id', $saving->id)->delete());

    expect(trashReason(fn () => app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.jpg', width: 40, height: 20))))
        ->toBe(MediaTrashReason::Conflict);

    Storage::disk('media')->assertMissing($media->path);

    expect(MediaTrashEntry::query()->sole()->state)->toBe(MediaTrashState::Failed);
});

// restore() -------------------------------------------------------------------

it('restores the previous file after a replacement', function () {
    Event::fake([MediaRestoredEvent::class, MediaFileReplacedEvent::class]);
    $media = storedMedia();
    $old = Storage::disk('media')->get($media->path);
    $new = UploadedFile::fake()->image('new.jpg', width: 40, height: 20);
    $entry = app(MediaTrash::class)->replace($media, $new);
    // Тип записи за это время могли поправить вручную: своему прежнему файлу сверка не нужна.
    Media::query()->whereKey($media->id)->update(['mime_type' => 'image/webp']);

    $restored = app(MediaTrash::class)->restore($entry, ['user_id' => 7]);
    $second = MediaTrashEntry::query()->whereKeyNot($entry->id)->sole();

    expect(Storage::disk('media')->get($media->path))->toBe($old)
        ->and($restored->width)->toBe(16)
        ->and($restored->mime_type)->toBe('image/jpeg')
        ->and($entry->refresh()->state)->toBe(MediaTrashState::Restored)
        ->and($entry->restored_at)->not->toBeNull()
        ->and($entry->context)->toBe(['restore' => ['user_id' => 7]])
        ->and($second->state)->toBe(MediaTrashState::Stored)
        ->and($second->context)->toBe(['user_id' => 7])
        ->and(Storage::disk('media-trash')->get($second->trash_path))->toBe($new->getContent());

    Storage::disk('media-trash')->assertExists($entry->trash_path);
    Event::assertDispatchedTimes(MediaRestoredEvent::class, 1);
    Event::assertDispatchedTimes(MediaFileReplacedEvent::class, 1);
});

it('restores a deleted record with the same id, uuid and metadata', function () {
    Event::fake([MediaRestoredEvent::class, MediaAddedEvent::class]);
    $media = storedMedia(['metadata' => ['thumbhash' => 'abc', 'image_processing' => ['prepare' => ['state' => 'completed']]]]);
    $before = Media::query()->findOrFail($media->id)->getRawOriginal();
    $content = Storage::disk('media')->get($media->path);
    $entry = app(MediaTrash::class)->trash($media);
    MediaFactory::new()->create();

    $restored = app(MediaTrash::class)->restore($entry);
    $row = Media::query()->findOrFail($media->id);

    expect($restored->id)->toBe($media->id)
        ->and($row->getRawOriginal())->toEqual($before)
        ->and($row->metadata)->toBe(['thumbhash' => 'abc', 'image_processing' => ['prepare' => ['state' => 'completed']]])
        ->and(Storage::disk('media')->get($media->path))->toBe($content)
        ->and($entry->refresh()->state)->toBe(MediaTrashState::Restored)
        ->and(MediaFactory::new()->create()->id)->toBeGreaterThan($media->id);

    Event::assertDispatchedTimes(MediaRestoredEvent::class, 1);
    Event::assertNotDispatched(MediaAddedEvent::class);
});

it('finishes an interrupted delete that left the row without its file', function () {
    Event::fake([MediaRestoredEvent::class]);
    $adapter = faultyDisk('media');
    $media = storedMedia();
    $content = Storage::disk('media')->get($media->path);
    Event::listen('eloquent.deleted: '.Media::class, function () use ($adapter) {
        // Хук уже стёр файл; возврат из копии тоже не удаётся.
        $adapter->failWrites = 1;

        throw new RuntimeException('observer failed');
    });

    expect(fn () => app(MediaTrash::class)->trash($media))->toThrow(RuntimeException::class);

    $entry = MediaTrashEntry::query()->sole();
    Storage::disk('media')->assertMissing($media->path);

    expect($entry->state)->toBe(MediaTrashState::Failed)
        ->and($entry->error)->toContain('observer failed')->toContain('возврат файла')
        ->and($entry->isRestorable())->toBeTrue();

    $restored = app(MediaTrash::class)->restore($entry);

    expect($restored->id)->toBe($media->id)
        ->and(Media::query()->count())->toBe(1)
        ->and(Storage::disk('media')->get($media->path))->toBe($content)
        ->and($entry->refresh()->state)->toBe(MediaTrashState::Restored);

    Event::assertDispatchedTimes(MediaRestoredEvent::class, 1);
});

it('finishes an interrupted delete that left the file without its row', function () {
    $adapter = faultyDisk('media');
    $media = storedMedia();
    $content = Storage::disk('media')->get($media->path);
    $adapter->failDeletes = true;

    expect(trashReason(fn () => app(MediaTrash::class)->trash($media)))->toBe(MediaTrashReason::OriginalNotRemoved);

    $entry = MediaTrashEntry::query()->sole();
    $restored = app(MediaTrash::class)->restore($entry);

    expect($restored->uuid)->toBe($media->uuid)
        ->and(Media::query()->findOrFail($media->id)->path)->toBe($media->path)
        ->and(Storage::disk('media')->get($media->path))->toBe($content)
        ->and($entry->refresh()->state)->toBe(MediaTrashState::Restored);
});

it('restores a replacement from a failed entry', function () {
    $media = storedMedia();
    $old = Storage::disk('media')->get($media->path);
    Event::listen('eloquent.saved: '.Media::class, function (Media $saved) {
        if ($saved->width === 40) {
            throw new RuntimeException('observer failed');
        }
    });

    expect(fn () => app(MediaTrash::class)->replace($media, UploadedFile::fake()->image('new.jpg', width: 40, height: 20)))
        ->toThrow(RuntimeException::class);

    $entry = MediaTrashEntry::query()->sole();
    app(MediaTrash::class)->restore($entry);

    expect(Storage::disk('media')->get($media->path))->toBe($old)
        ->and($entry->refresh()->state)->toBe(MediaTrashState::Restored)
        ->and(MediaTrashEntry::query()->count())->toBe(2);
});

it('keeps the entry restorable when the file cannot be returned from the trash', function () {
    $adapter = faultyDisk('media');
    $media = storedMedia();
    $entry = app(MediaTrash::class)->trash($media);
    $adapter->failWrites = 1;

    expect(trashReason(fn () => app(MediaTrash::class)->restore($entry)))->toBe(MediaTrashReason::WriteFailed)
        ->and(Media::query()->count())->toBe(0)
        ->and($entry->refresh()->state)->toBe(MediaTrashState::Stored);

    Storage::disk('media')->assertMissing($media->path);
    Storage::disk('media-trash')->assertExists($entry->trash_path);
});

it('does not restore a replacement while the trash is off', function () {
    $media = storedMedia();
    $new = UploadedFile::fake()->image('new.jpg', width: 40, height: 20);
    $entry = app(MediaTrash::class)->replace($media, $new);
    config()->set('media.trash.disk', null);

    expect(trashReason(fn () => app(MediaTrash::class)->restore($entry)))->toBe(MediaTrashReason::TrashDisabled)
        ->and(Storage::disk('media')->get($media->path))->toBe($new->getContent());
});

it('refuses to restore over an occupied id, uuid or path', function (string $case) {
    $media = storedMedia();
    $entry = app(MediaTrash::class)->trash($media);

    match ($case) {
        'id' => MediaFactory::new()->create(['id' => $media->id]),
        'uuid' => MediaFactory::new()->create(['uuid' => $media->uuid]),
        'path' => Storage::disk('media')->put($media->path, 'someone else'),
    };
    $files = Storage::disk('media')->allFiles();

    expect(trashReason(fn () => app(MediaTrash::class)->restore($entry)))->toBe(MediaTrashReason::Conflict)
        ->and(Storage::disk('media')->allFiles())->toBe($files)
        ->and(Media::query()->count())->toBe($case === 'path' ? 0 : 1)
        ->and($entry->refresh()->state)->toBe(MediaTrashState::Stored);
})->with(['id', 'uuid', 'path']);

it('removes the returned file when inserting the row fails', function () {
    $media = storedMedia();
    $entry = app(MediaTrash::class)->trash($media);
    Event::listen('eloquent.created: '.Media::class, fn () => throw new RuntimeException('observer failed'));

    expect(fn () => app(MediaTrash::class)->restore($entry))->toThrow(RuntimeException::class, 'observer failed');

    Storage::disk('media')->assertMissing($media->path);

    expect(Media::query()->count())->toBe(0)
        ->and($entry->refresh()->state)->toBe(MediaTrashState::Stored);
});

it('refuses entries that can no longer be restored', function (string $case) {
    $media = storedMedia();
    $entry = app(MediaTrash::class)->trash($media);

    match ($case) {
        'expired' => $entry->update(['expires_at' => now()->subMinute()]),
        'purged' => app(MediaTrash::class)->purge($entry),
        'restored' => app(MediaTrash::class)->restore($entry),
        'file lost' => Storage::disk('media-trash')->delete($entry->trash_path),
    };

    expect(trashReason(fn () => app(MediaTrash::class)->restore($entry)))->toBe(MediaTrashReason::NotRestorable);
})->with(['expired', 'purged', 'restored', 'file lost']);

it('refuses to restore while the record is locked', function () {
    $entry = app(MediaTrash::class)->trash(storedMedia());
    Cache::store('array')->lock("media:file-op:{$entry->media_id}", 10)->get();

    expect(trashReason(fn () => app(MediaTrash::class)->restore($entry)))->toBe(MediaTrashReason::Busy)
        ->and(trashReason(fn () => app(MediaTrash::class)->purge($entry)))->toBe(MediaTrashReason::Busy);
});

// prune() и media:trash-prune ---------------------------------------------------

it('prunes expired entries only', function () {
    $trash = app(MediaTrash::class);
    $stored = $trash->trash(storedMedia());
    $restored = $trash->trash($deleted = storedMedia());
    $trash->restore($restored);
    $failed = $trash->trash(storedMedia());
    $failed->update(['state' => MediaTrashState::Failed]);
    $alive = $trash->trash(storedMedia());
    $preparing = trashEntry(['state' => MediaTrashState::Preparing, 'copied_at' => null, 'media_id' => 999]);
    MediaTrashEntry::query()->whereKeyNot($alive->id)->update(['expires_at' => now()->subMinute()]);

    $this->artisan('media:trash-prune', ['--dry-run' => true])->expectsOutput('4')->assertSuccessful();
    expect(Storage::disk('media-trash')->allFiles())->toHaveCount(4);

    $this->artisan('media:trash-prune', ['--limit' => 1])->expectsOutput('1')->assertSuccessful();
    expect($stored->refresh()->state)->toBe(MediaTrashState::Purged)
        ->and($restored->refresh()->state)->toBe(MediaTrashState::Restored);

    expect($trash->prune())->toBe(3)
        ->and(Storage::disk('media-trash')->allFiles())->toBe([$alive->trash_path])
        ->and($restored->refresh()->state)->toBe(MediaTrashState::Purged)
        ->and($failed->refresh()->state)->toBe(MediaTrashState::Purged)
        ->and($preparing->refresh()->state)->toBe(MediaTrashState::Purged)
        ->and($alive->refresh()->state)->toBe(MediaTrashState::Stored);

    Storage::disk('media')->assertExists($deleted->path);
});

it('skips locked entries and keeps going after a failure', function () {
    $adapter = faultyDisk('media-trash');
    $trash = app(MediaTrash::class);
    $locked = $trash->trash(storedMedia());
    $broken = $trash->trash(storedMedia());
    MediaTrashEntry::query()->update(['expires_at' => now()->subMinute()]);
    Cache::store('array')->lock("media:file-op:{$locked->media_id}", 10)->get();
    $adapter->failDeletes = true;

    expect($trash->prune())->toBe(0)
        ->and($locked->refresh()->error)->toBeNull()
        ->and($broken->refresh()->error)->not->toBeNull()
        ->and($broken->state)->toBe(MediaTrashState::Stored);
});

it('reaches entries behind the ones it cannot purge', function () {
    $trash = app(MediaTrash::class);
    $stuck = $trash->trash(storedMedia());
    $next = $trash->trash(storedMedia());
    MediaTrashEntry::query()->update(['expires_at' => now()->subMinute()]);
    Cache::store('array')->lock("media:file-op:{$stuck->media_id}", 10)->get();

    expect($trash->prune(limit: 1))->toBe(1)
        ->and($next->refresh()->state)->toBe(MediaTrashState::Purged)
        ->and($stuck->refresh()->state)->toBe(MediaTrashState::Stored);
});

it('refuses to restore or purge copyright hold entries', function (MediaTrashAction $action, MediaTrashState $state) {
    $entry = trashEntry([
        'action' => $action,
        'state' => $state,
        'trash_path' => "hold/{$action->value}-{$state->value}.jpg",
        'expires_at' => now()->addYear(),
    ]);
    Storage::disk('media-trash')->put($entry->trash_path, 'archive-content');

    expect($entry->isRestorable())->toBeFalse()
        ->and(trashReason(fn () => app(MediaTrash::class)->restore($entry)))->toBe(MediaTrashReason::NotRestorable)
        ->and(trashReason(fn () => app(MediaTrash::class)->purge($entry)))->toBe(MediaTrashReason::Conflict)
        ->and($entry->refresh()->state)->toBe($state)
        ->and($entry->purged_at)->toBeNull()
        ->and($entry->restored_at)->toBeNull();

    Storage::disk('media-trash')->assertExists($entry->trash_path);
})->with([
    'copyright hold and held' => [MediaTrashAction::CopyrightHold, MediaTrashState::Held],
    'copyright hold and stored' => [MediaTrashAction::CopyrightHold, MediaTrashState::Stored],
    'delete and held' => [MediaTrashAction::Delete, MediaTrashState::Held],
]);

it('never prunes copyright hold or held entries even with past expires_at', function () {
    $trash = app(MediaTrash::class);
    $past = now()->subDay();

    $holdHeld = trashEntry([
        'media_id' => 101,
        'action' => MediaTrashAction::CopyrightHold,
        'state' => MediaTrashState::Held,
        'trash_path' => 'hold/both.jpg',
        'expires_at' => $past,
    ]);
    $holdStored = trashEntry([
        'media_id' => 102,
        'action' => MediaTrashAction::CopyrightHold,
        'state' => MediaTrashState::Stored,
        'trash_path' => 'hold/action-only.jpg',
        'expires_at' => $past,
    ]);
    $deleteHeld = trashEntry([
        'media_id' => 103,
        'action' => MediaTrashAction::Delete,
        'state' => MediaTrashState::Held,
        'trash_path' => 'hold/state-only.jpg',
        'expires_at' => $past,
    ]);
    $expired = trashEntry([
        'media_id' => 104,
        'action' => MediaTrashAction::Delete,
        'state' => MediaTrashState::Stored,
        'trash_path' => 'trash/expired.jpg',
        'expires_at' => $past,
    ]);

    foreach ([$holdHeld, $holdStored, $deleteHeld, $expired] as $entry) {
        Storage::disk('media-trash')->put($entry->trash_path, 'content');
    }

    expect($trash->expiredCount())->toBe(1);
    $this->artisan('media:trash-prune', ['--dry-run' => true])->expectsOutput('1')->assertSuccessful();

    expect($trash->prune())->toBe(1)
        ->and($holdHeld->refresh()->state)->toBe(MediaTrashState::Held)
        ->and($holdStored->refresh()->state)->toBe(MediaTrashState::Stored)
        ->and($deleteHeld->refresh()->state)->toBe(MediaTrashState::Held)
        ->and($expired->refresh()->state)->toBe(MediaTrashState::Purged);

    Storage::disk('media-trash')->assertExists($holdHeld->trash_path);
    Storage::disk('media-trash')->assertExists($holdStored->trash_path);
    Storage::disk('media-trash')->assertExists($deleteHeld->trash_path);
    Storage::disk('media-trash')->assertMissing($expired->trash_path);
});

it('exits quietly when the trash is off or its table is missing', function () {
    config()->set('media.trash.disk', null);
    $this->artisan('media:trash-prune')->expectsOutputToContain('Корзина выключена')->assertSuccessful();

    config()->set('media.trash.disk', 'media-trash');
    Schema::rename('media_trash_entries', 'media_trash_entries_hidden');

    try {
        $this->artisan('media:trash-prune')->expectsOutputToContain('Таблицы media_trash_entries нет')->assertSuccessful();
    } finally {
        Schema::rename('media_trash_entries_hidden', 'media_trash_entries');
    }
});
