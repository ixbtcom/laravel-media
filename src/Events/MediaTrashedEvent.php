<?php

declare(strict_types=1);

namespace Elegantly\Media\Events;

use Elegantly\Media\Trash\MediaTrashEntry;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Запись удалена, её файл и снимок строки лежат в корзине.
 */
class MediaTrashedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(public MediaTrashEntry $entry)
    {
        //
    }
}
