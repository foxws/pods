<?php

declare(strict_types=1);

namespace Domain\Shared\Concerns;

/**
 * For data objects made with from() from what lpod prints. lpod, written in Go, prints null for
 * a value it doesn't have, such as an empty list, and an older lpod leaves out keys a newer one
 * prints. Leaving the nulls out lets the constructor's defaults apply in both cases, and a
 * nullable property without a default is null.
 */
trait ReadsLpodPayloads
{
    /**
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     */
    public static function prepareForPipeline(array $properties): array
    {
        return array_filter($properties, fn (mixed $value): bool => $value !== null);
    }
}
