<?php

declare(strict_types=1);

namespace Elegantly\Media\Trash;

use Carbon\Carbon;
use Elegantly\Media\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Прежний файл записи Media и снимок её строки, сохранённые перед заменой или удалением.
 *
 * @property int $id
 * @property string $uuid
 * @property int $media_id
 * @property string $media_uuid
 * @property MediaTrashAction $action
 * @property MediaTrashState $state
 * @property array<string, mixed> $snapshot сырые атрибуты строки media на момент действия
 * @property string $original_disk
 * @property string $original_path
 * @property string $trash_disk
 * @property string $trash_path
 * @property int $size размер объекта на диске записи
 * @property ?Carbon $copied_at копия в корзине проверена
 * @property ?array<array-key, mixed> $context
 * @property ?string $error
 * @property Carbon $expires_at
 * @property ?Carbon $restored_at
 * @property ?Carbon $purged_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class MediaTrashEntry extends Model
{
    use HasUuid;

    protected $table = 'media_trash_entries';

    /**
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    public function casts(): array
    {
        return [
            'media_id' => 'integer',
            'action' => MediaTrashAction::class,
            'state' => MediaTrashState::class,
            'snapshot' => 'array',
            'size' => 'integer',
            'copied_at' => 'datetime',
            'context' => 'array',
            'expires_at' => 'datetime',
            'restored_at' => 'datetime',
            'purged_at' => 'datetime',
        ];
    }

    public function isRestorable(): bool
    {
        if ($this->action === MediaTrashAction::CopyrightHold || $this->state === MediaTrashState::Held) {
            return false;
        }

        return in_array($this->state, [MediaTrashState::Stored, MediaTrashState::Applying, MediaTrashState::Failed], true)
            && $this->copied_at !== null
            && $this->expires_at->isFuture();
    }
}
