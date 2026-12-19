<?php

declare(strict_types=1);

namespace Elegantly\Media\Trash;

enum MediaTrashAction: string
{
    case Replace = 'replace';
    case Delete = 'delete';
    case CopyrightHold = 'copyright_hold';
}
