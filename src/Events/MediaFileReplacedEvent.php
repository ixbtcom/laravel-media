<?php

declare(strict_types=1);

namespace Elegantly\Media\Events;

use Elegantly\Media\Models\Media;
use Elegantly\Media\Trash\MediaTrashEntry;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Файл записи заменён по прежнему пути; прежний файл лежит в корзине.
 */
class MediaFileReplacedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(public Media $media, public MediaTrashEntry $entry)
    {
        //
    }
}
