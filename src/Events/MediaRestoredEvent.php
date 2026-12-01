<?php

declare(strict_types=1);

namespace Elegantly\Media\Events;

use Elegantly\Media\Models\Media;
use Elegantly\Media\Trash\MediaTrashEntry;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Запись возвращена к состоянию до замены или удаления.
 */
class MediaRestoredEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(public Media $media, public MediaTrashEntry $entry)
    {
        //
    }
}
