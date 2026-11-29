<?php

declare(strict_types=1);

namespace Domain\Applications\Models;

use Database\Factories\ApplicationRouteFactory;
use Domain\Applications\Collections\ApplicationRouteCollection;
use Domain\Applications\QueryBuilders\ApplicationRouteQueryBuilder;
use Domain\Environments\Models\Environment;
use Foxws\Essentials\Casts\AsDateTime;
use Illuminate\Database\Eloquent\Attributes\CollectedBy;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A hostname the proxy sends to a container of an application: what the user decided, kept by
 * Pods. Until Pods renders the proxy's config itself, lpod's "APP routes set" delivers it.
 *
 * @property string $application
 * @property string $role
 * @property string $host
 * @property string $upstream
 * @property bool $main
 * @property string|null $via
 * @property int $position
 * @property-read Environment $environment
 */
#[CollectedBy(ApplicationRouteCollection::class)]
#[UseEloquentBuilder(ApplicationRouteQueryBuilder::class)]
class ApplicationRoute extends Model
{
    /** @use HasFactory<ApplicationRouteFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'environment_id',
        'application',
        'role',
        'host',
        'upstream',
        'main',
        'via',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'main' => 'boolean',
            'position' => 'integer',
            'created_at' => AsDateTime::class,
            'updated_at' => AsDateTime::class,
        ];
    }

    protected static function newFactory(): ApplicationRouteFactory
    {
        return ApplicationRouteFactory::new();
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }
}
