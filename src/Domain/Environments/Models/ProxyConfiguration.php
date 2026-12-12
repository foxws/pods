<?php

declare(strict_types=1);

namespace Domain\Environments\Models;

use Database\Factories\ProxyConfigurationFactory;
use Foxws\Essentials\Casts\AsDateTime;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How a host's Pods proxy gets its certificates, which ports it publishes and which image it runs:
 * what the user decided, kept by Pods, which writes the proxy's Caddyfile and drop-in from it. The
 * token of the DNS challenge is never here: it's only on the host, as a Podman secret.
 *
 * @property string $mode letsencrypt, local, wildcard or http
 * @property string|null $email
 * @property string|null $domain the wildcard site's, in the wildcard mode
 * @property string|null $dns_provider in the wildcard mode
 * @property string|null $resolvers in the wildcard mode
 * @property int $http_port
 * @property int|null $https_port null in the http mode
 * @property string|null $image the image instead of ProxySettingsData::defaultImage()
 * @property bool $managed false while the Caddyfile is a hand-written one Pods read the settings from
 * @property-read Environment $environment
 */
class ProxyConfiguration extends Model
{
    /** @use HasFactory<ProxyConfigurationFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'environment_id',
        'mode',
        'email',
        'domain',
        'dns_provider',
        'resolvers',
        'http_port',
        'https_port',
        'image',
        'managed',
    ];

    protected function casts(): array
    {
        return [
            'http_port' => 'integer',
            'https_port' => 'integer',
            'managed' => 'boolean',
            'created_at' => AsDateTime::class,
            'updated_at' => AsDateTime::class,
        ];
    }

    protected static function newFactory(): ProxyConfigurationFactory
    {
        return ProxyConfigurationFactory::new();
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    public function isWildcard(): bool
    {
        return $this->mode === 'wildcard';
    }

    /**
     * @return array{mode: string, email: ?string, domain: ?string, dns_provider: ?string, resolvers: ?string, http_port: int, https_port: ?int, image: ?string}
     */
    public function settings(): array
    {
        return [
            'mode' => $this->mode,
            'email' => $this->email,
            'domain' => $this->domain,
            'dns_provider' => $this->dns_provider,
            'resolvers' => $this->resolvers,
            'http_port' => $this->http_port,
            'https_port' => $this->https_port,
            'image' => $this->image,
        ];
    }
}
