<?php

declare(strict_types=1);

namespace Elegantly\Media\Trash;

enum MediaTrashReason: string
{
    case TrashDisabled = 'trash_disabled';
    case NotReady = 'not_ready';
    case HasConversions = 'has_conversions';
    case HasRelated = 'has_related';
    case IsDirectory = 'is_directory';
    case NoFile = 'no_file';
    case Busy = 'busy';
    case MimeMismatch = 'mime_mismatch';
    case TrashWriteFailed = 'trash_write_failed';
    case WriteFailed = 'write_failed';
    case OriginalNotRemoved = 'original_not_removed';
    case NotRestorable = 'not_restorable';
    case Conflict = 'conflict';
}
