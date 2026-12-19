<?php

declare(strict_types=1);

namespace Elegantly\Media\Trash;

enum MediaTrashState: string
{
    /** Строка корзины создана, копии прежнего файла ещё нет. */
    case Preparing = 'preparing';

    /** Копия проверена, действие над записью не завершено. */
    case Applying = 'applying';

    case Stored = 'stored';
    case Failed = 'failed';
    case Restored = 'restored';
    case Purged = 'purged';
    case Held = 'held';
}
