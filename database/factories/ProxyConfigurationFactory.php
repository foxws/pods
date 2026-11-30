<?php

declare(strict_types=1);

namespace Database\Factories;

use Domain\Environments\Models\Environment;
use Domain\Environments\Models\ProxyConfiguration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProxyConfiguration>
 */
class ProxyConfigurationFactory extends Factory
{
    protected $model = ProxyConfiguration::class;

    public function definition(): array
    {
        return [
            'environment_id' => Environment::factory(),
            'mode' => 'local',
            'email' => null,
            'domain' => null,
            'dns_provider' => null,
            'resolvers' => null,
            'http_port' => 80,
            'https_port' => 443,
            'image' => null,
            'managed' => true,
        ];
    }

    /**
     * Certificates through a DNS challenge, for a wildcard site under the domain.
     */
    public function wildcard(string $domain = 'home.example.com'): static
    {
        return $this->state([
            'mode' => 'wildcard',
            'domain' => $domain,
            'dns_provider' => 'cloudflare',
        ]);
    }
}
