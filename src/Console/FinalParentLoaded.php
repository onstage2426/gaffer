<?php

declare(strict_types=1);

namespace Gaffer\Console;

/**
 * Thrown in the CLI instead of PHP's fatal error when a theme class that extends a final Gaffer
 * class (or overrides a final method) is loaded: see `FinalParents::guard()`.
 *
 * @internal
 */
final class FinalParentLoaded extends \LogicException
{
    public function __construct(string $message, public readonly string $source_file, public readonly int $source_line)
    {
        parent::__construct("{$message} ({$source_file}:{$source_line})");
    }
}
