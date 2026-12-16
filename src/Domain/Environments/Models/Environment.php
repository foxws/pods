<?php

declare(strict_types=1);

namespace Domain\Environments\Models;

use Database\Factories\EnvironmentFactory;
use Domain\Applications\Models\ApplicationRoute;
use Domain\Applications\Models\ApplicationTask;
use Domain\Applications\Models\Installation;
use Domain\Environments\Collections\EnvironmentCollection;
use Domain\Environments\QueryBuilders\EnvironmentQueryBuilder;
use Domain\Users\Concerns\HasPins;
use Domain\Volumes\Models\VolumeExport;
use Foxws\Essentials\Casts\AsDateTime;
use Foxws\Essentials\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Attributes\CollectedBy;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property array{contract: int, lpod: string, podman: string, systemd: string, scope: string, user: string, hostname: string, home?: string, unprivileged_port_start?: int|null}|null $facts
 * @property array<string, array<string, mixed>>|null $ondemand_moves suspend settings of on-demand applications taken off on-demand, by application, until suspend is on
 * @property array<string, list<string>>|null $sleeping_applications the applications whose routes Pods last sent through Sablier, each with its Quadlets that sleep (hello.container, or hello.pod and its containers), which the lists show as sleeping while they're stopped
 */
#[CollectedBy(EnvironmentCollection::class)]
#[RouteKey('ulid')]
#[UseEloquentBuilder(EnvironmentQueryBuilder::class)]
class Environment extends Model
{
    /** @use HasFactory<EnvironmentFactory> */
    use HasFactory;

    use HasPins;
    use HasUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'host',
        'port',
        'user',
        'host_key',
        'is_local',
        'facts',
        'last_seen_at',
        'routes_imported_at',
        'proxy_imported_at',
        'ondemand_moves',
        'ondemand_moved_at',
        'sleeping_applications',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'host_key',
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'is_local' => 'boolean',
            'facts' => 'array',
            'last_seen_at' => AsDateTime::class,
            'routes_imported_at' => AsDateTime::class,
            'proxy_imported_at' => AsDateTime::class,
            'ondemand_moves' => 'array',
            'sleeping_applications' => 'array',
            'ondemand_moved_at' => AsDateTime::class,
            'created_at' => AsDateTime::class,
            'updated_at' => AsDateTime::class,
        ];
    }

    protected static function newFactory(): EnvironmentFactory
    {
        return EnvironmentFactory::new();
    }

    /**
     * The settings of its Pods proxy, kept by Pods.
     *
     * @return HasOne<ProxyConfiguration, $this>
     */
    public function proxyConfiguration(): HasOne
    {
        return $this->hasOne(ProxyConfiguration::class);
    }

    /**
     * The routes of its applications, kept by Pods.
     *
     * @return HasMany<ApplicationRoute, $this>
     */
    public function applicationRoutes(): HasMany
    {
        return $this->hasMany(ApplicationRoute::class)->chaperone();
    }

    /**
     * @return HasMany<ApplicationTask, $this>
     */
    public function applicationTasks(): HasMany
    {
        return $this->hasMany(ApplicationTask::class)->chaperone();
    }

    /**
     * @return HasMany<Installation, $this>
     */
    public function installations(): HasMany
    {
        return $this->hasMany(Installation::class)->chaperone();
    }

    /**
     * @return HasMany<VolumeExport, $this>
     */
    public function volumeExports(): HasMany
    {
        return $this->hasMany(VolumeExport::class)->chaperone();
    }

    public function target(): string
    {
        return "{$this->user}@{$this->host}";
    }
}
