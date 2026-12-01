<?php

declare(strict_types=1);

namespace Elegantly\Media\Trash;

use RuntimeException;

class MediaTrashException extends RuntimeException
{
    public function __construct(public readonly MediaTrashReason $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function because(MediaTrashReason $reason, string $message): self
    {
        return new self($reason, $message);
    }
}
