<?php

declare(strict_types=1);

namespace Domain\Applications\Exceptions;

use RuntimeException;

/**
 * A folder move Pods refuses before it asks the host to change anything.
 */
class CannotMoveVolumeFolderException extends RuntimeException
{
    public static function notAsked(string $application, string $volume): self
    {
        return new self("{$volume} isn't a bind volume the pods.yml of {$application} asks a folder for.");
    }

    public static function overridden(string $volume, string $dropIn): self
    {
        return new self("{$dropIn} sets the Device= of {$volume} after Pods' drop-in, so a move wouldn't count. Remove it from the Quadlet files tab first.");
    }
}
