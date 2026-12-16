<?php

declare(strict_types=1);

namespace Domain\Quadlets\Casts;

use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;

/**
 * A container Quadlet's name as lpod takes it, without .container, for a pods.yml that writes it
 * with one, such as hello-horizon.container. A list keeps each container once.
 */
class ContainerQuadletName implements Cast
{
    public const string Extension = '.container';

    /**
     * @param  array<string, mixed>  $properties
     * @param  CreationContext<BaseData<mixed, mixed, array-key>>  $context
     */
    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): mixed
    {
        if (is_array($value)) {
            return array_values(array_unique(array_map(self::strip(...), $value)));
        }

        return self::strip($value);
    }

    protected static function strip(mixed $name): mixed
    {
        return is_string($name) && str_ends_with($name, self::Extension) ? substr($name, 0, -strlen(self::Extension)) : $name;
    }
}
