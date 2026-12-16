<?php

declare(strict_types=1);

use Elegantly\Media\Enums\MediaState;
use Elegantly\Media\Events\MediaAddedEvent;
use Elegantly\Media\Events\MediaFileStoredEvent;
use Elegantly\Media\Models\Media;
use Elegantly\Media\Tests\Models\TestCollections;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

it('rejects replacing existing media metadata at save time', function (bool $quiet): void {
    $media = Media::factory()->create(['metadata' => ['title' => 'stored']]);
    $media->metadata = ['title' => 'replacement'];

    expect(fn () => $quiet ? $media->saveQuietly() : $media->save())
        ->toThrow(LogicException::class, 'Use patchMetadata() to edit saved media metadata.');

    expect($media->fresh()->metadata)->toBe(['title' => 'stored']);
})->with(['save' => false, 'saveQuietly' => true]);

it('writes and removes deep metadata keys without overwriting sibling values', function (): void {
    $media = Media::factory()->create(['metadata' => null]);
    $stale = $media->fresh();

    $media->patchMetadata([
        'image_processing.prepare.state' => 'pending',
        'image_processing.prepare.error' => null,
    ]);
    $stale->patchMetadata([
        'image_processing.crops.100x200.state' => 'ready',
        'image_processing.prepare.received' => true,
    ], forget: ['image_processing.prepare.state']);

    expect($media->fresh()->metadata)->toBe([
        'image_processing' => [
            'prepare' => ['error' => null, 'received' => true],
            'crops' => ['100x200' => ['state' => 'ready']],
        ],
    ])->and($stale->isDirty('metadata'))->toBeFalse();
});

it('uses persisted before and after metadata in the updated event', function (): void {
    $media = Media::factory()->create(['metadata' => ['title' => 'old']]);
    $stale = $media->fresh();
    $stale->name = 'unsaved';
    $observed = [];
    Media::updated(function (Media $updated) use (&$observed): void {
        $observed[] = [
            $updated->wasChanged('metadata'),
            $updated->wasChanged('name'),
            $updated->getOriginal('metadata'),
            $updated->metadata,
        ];
    });

    $media->patchMetadata(['ai_generator' => 'existing']);
    $stale->patchMetadata(['title' => 'new'], quiet: false);

    expect($observed)->toBe([[
        true,
        false,
        ['title' => 'old', 'ai_generator' => 'existing'],
        ['title' => 'new', 'ai_generator' => 'existing'],
    ]])->and($stale->isDirty('metadata'))->toBeFalse()
        ->and($stale->isDirty('name'))->toBeTrue();
});

it('saves thumbhash without restoring a stale metadata document', function (): void {
    $media = Media::factory()->create(['metadata' => ['title' => 'old']]);
    $fresh = $media->fresh();
    $fresh->patchMetadata(['title' => 'concurrent']);

    expect($media->applyImageMeta(['thumbhash' => 'hash']))->toBeTrue();
    $media->saveQuietly();

    expect($media->fresh()->metadata)->toBe(['title' => 'concurrent', 'thumbhash' => 'hash']);
});

it('preserves metadata written after storing the pending file', function (): void {
    $media = pendingMediaForMetadataPatchTest();
    Event::listen(MediaFileStoredEvent::class, function () use ($media): void {
        $media->fresh()->patchMetadata(['title' => 'concurrent']);
    });

    expect($media->finalizePending())->toBeTrue();

    $media->refresh();
    expect($media->state)->toBe(MediaState::Ready)
        ->and($media->metadata)->toBe(['title' => 'concurrent']);
});

it('keeps pending metadata if the ready transition is rejected', function (): void {
    $media = pendingMediaForMetadataPatchTest();
    Event::fake([MediaAddedEvent::class]);
    Media::updating(static function (Media $updated): ?bool {
        return $updated->state === MediaState::Ready ? false : null;
    });

    expect($media->finalizePending())->toBeFalse();

    $media->refresh();
    expect($media->state)->toBe(MediaState::Failed)
        ->and($media->metadata)->toHaveKey('pending_temp');
    Event::assertNotDispatched(MediaAddedEvent::class);
});

it('writes the pending file target without restoring metadata removed at creation', function (): void {
    Media::created(static function (Media $created): void {
        $created->fresh()->patchMetadata([], forget: ['legacyUrl']);
    });

    $media = pendingMediaForMetadataPatchTest(['legacyUrl' => 'https://example.test/old.jpg']);

    expect($media->metadata)->not->toHaveKey('legacyUrl')
        ->and($media->metadata['pending_temp']['target_path'])->toBe($media->uuid.'/metadata-patch.jpg');
});

function pendingMediaForMetadataPatchTest(array $metadata = []): Media
{
    Storage::fake('temp');
    Storage::fake('media');
    Storage::disk('temp')->putFileAs('editorjs-tmp', UploadedFile::fake()->image('patch.jpg', 16, 9), 'patch.jpg');

    $owner = new TestCollections;
    $owner->save();

    return $owner->addPendingMedia(
        tempDisk: 'temp',
        tempPath: 'editorjs-tmp/patch.jpg',
        collectionName: 'multiple',
        name: 'metadata-patch',
        disk: 'media',
        metadata: $metadata,
    );
}

it('stores null instead of an empty object after removing the last metadata key', function (): void {
    $media = Media::factory()->create(['metadata' => ['title' => 'only']]);

    $media->patchMetadata([], forget: ['title']);

    expect($media->fresh()->metadata)->toBeNull()
        ->and(DB::table('media')->where('id', $media->id)->value('metadata'))->toBeNull();
});

it('stores null when media is created with empty metadata', function (): void {
    $media = Media::factory()->create(['metadata' => []]);

    expect($media->fresh()->metadata)->toBeNull()
        ->and(DB::table('media')->where('id', $media->id)->value('metadata'))->toBeNull();
});
