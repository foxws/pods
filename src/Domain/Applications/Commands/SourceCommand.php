<?php

declare(strict_types=1);

namespace Domain\Applications\Commands;

use Domain\Applications\Actions\LinkApplicationSource;
use Domain\Applications\Exceptions\CannotLinkApplicationSourceException;
use Domain\Applications\Models\Installation;
use Domain\Environments\Models\Environment;
use Domain\Users\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;
use Integrations\Lpod\Exceptions\LpodException;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;

/**
 * Links the application Pods is installed as to the release install.sh installed it from, so Pods keeps
 * its source like that of any application it installed: its pods.yml (such as the suspend settings for
 * pods-queue), and updates on the Source card. install.sh runs it after every install and update, which
 * moves the source to the new release. A source someone linked by hand, such as a fork, stays.
 */
class SourceCommand extends Command implements Isolatable
{
    /**
     * @var string
     */
    protected $signature = 'pods:source
        {--reference= : The tag or branch install.sh installed Pods from, its PODS_REF}';

    /**
     * @var string
     */
    protected $description = 'Link the pods application to the Pods release install.sh installed it from';

    public function handle(LinkApplicationSource $linkApplicationSource): int
    {
        $environment = Environment::query()->local()->first();

        if ($environment === null) {
            error('The local environment isn\'t registered yet: run pods:install first.');

            return self::FAILURE;
        }

        $repository = (string) config('catalog.pods.repository');
        $path = (string) config('catalog.pods.path');
        $reference = (string) ($this->option('reference') ?: config('catalog.pods.reference'));

        $installation = $environment->installations()->where('application', ProxyCommand::PodsApplication)->first();

        if ($installation?->repository !== null && ($installation->repository !== $repository || $installation->path !== $path)) {
            info("Pods keeps the source it was linked to: {$installation->repository}.");

            return self::SUCCESS;
        }

        try {
            $installation = $linkApplicationSource($environment, ProxyCommand::PodsApplication, $repository, $reference, $path);
        } catch (CannotLinkApplicationSourceException|LpodException $exception) {
            error($exception->getMessage());

            return self::FAILURE;
        }

        $this->recordFinishedSteps($installation, $environment);

        info("Linked Pods to {$reference}.");

        return self::SUCCESS;
    }

    /**
     * Marks the setup steps install.sh ran itself as done, so the application page doesn't offer them
     * again: connecting the local host once Pods reached it, and creating the owner once there is one.
     */
    protected function recordFinishedSteps(Installation $installation, Environment $environment): void
    {
        $manifest = $installation->manifest();

        $isDone = [
            'connect' => $environment->last_seen_at !== null,
            'owner' => User::query()->role('super-admin')->exists(),
        ];

        foreach ($isDone as $step => $done) {
            $hasSucceeded = ($installation->setup[$step]['exit_code'] ?? null) === 0;

            if ($done && ! $hasSucceeded && $manifest?->setupStep($step) !== null) {
                $installation->recordSetupStep($step, 0);
            }
        }
    }
}
