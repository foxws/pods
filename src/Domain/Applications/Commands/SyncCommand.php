<?php

declare(strict_types=1);

namespace Domain\Applications\Commands;

use Domain\Applications\Actions\ConfigureProxy;
use Domain\Applications\Actions\DeliverRoutes;
use Domain\Applications\Actions\MoveOnDemandApplications;
use Domain\Applications\Actions\SyncInstallation;
use Domain\Applications\DataObjects\ApplicationData;
use Domain\Applications\Models\Installation;
use Domain\Environments\Models\Environment;
use Domain\Users\Enums\PinType;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

class SyncCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'pods:sync {environment? : The name or ULID of the environment, all of them when left out}';

    /**
     * @var string
     */
    protected $description = 'Check the applications Pods installed for files changed or removed outside Pods, forget pins and routes of removed applications, move on-demand applications from Pods 1.x to suspend, give a proxy from Pods 1.x its drop-in, and give the proxy the routes again where they changed, such as after Sablier started or stopped';

    public function handle(LpodClient $lpod, SyncInstallation $syncInstallation, MoveOnDemandApplications $moveOnDemandApplications, ConfigureProxy $configureProxy, DeliverRoutes $deliverRoutes): int
    {
        $failed = $this->environments()->reject(fn (Environment $environment): bool => $this->sync($lpod, $syncInstallation, $moveOnDemandApplications, $configureProxy, $deliverRoutes, $environment));

        return $failed->isEmpty() ? self::SUCCESS : self::FAILURE;
    }

    protected function sync(LpodClient $lpod, SyncInstallation $syncInstallation, MoveOnDemandApplications $moveOnDemandApplications, ConfigureProxy $configureProxy, DeliverRoutes $deliverRoutes, Environment $environment): bool
    {
        try {
            if ($configureProxy->ensureDropIn($environment)) {
                info("{$environment->name}: Pods rewrote the proxy's drop-in from its settings, with the image and the visits folder they give.");
            }

            foreach ($moveOnDemandApplications->once($environment) as $application) {
                info("{$environment->name}: {$application} runs all the time now, and pauses its background work when quiet instead of running on demand.");
            }

            $applications = array_map(fn (ApplicationData $application): string => $application->name, $lpod->applications($environment));

            $unpinned = $environment->pins()->ofType(PinType::Application)->whereNotIn('name', $applications)->delete();

            if ($unpinned > 0) {
                info("{$environment->name}: {$unpinned} pins of removed applications forgotten.");
            }

            $unrouted = $environment->applicationRoutes()->notOfAny($applications)->delete();

            if ($unrouted > 0) {
                info("{$environment->name}: {$unrouted} routes of removed applications forgotten.");
            }

            // Sites that are already right are left alone, so this only changes routes whose Sablier started
            // or stopped outside Pods, or that were changed by hand.
            $deliverRoutes->all($environment);

            $checked = 0;

            foreach ($environment->installations as $installation) {
                if (! in_array($installation->application, $applications, true)) {
                    $installation->delete();

                    warning("{$environment->name}: {$installation->application} was removed outside Pods.");

                    continue;
                }

                $checked++;

                if ($syncInstallation($installation)->isChangedOutsidePods()) {
                    warning("{$environment->name}: {$installation->application} has files changed outside Pods: ".$this->describe($installation).'.');
                }
            }
        } catch (LpodException $exception) {
            error("{$environment->name}: {$exception->getMessage()}");

            return false;
        }

        info("{$environment->name}: {$checked} applications checked.");

        return true;
    }

    protected function describe(Installation $installation): string
    {
        return collect($installation->changes ?? [])
            ->filter()
            ->map(fn (array $names, string $change): string => "{$change} ".implode(', ', $names))
            ->implode('; ');
    }

    /**
     * @return Collection<int, Environment>
     */
    protected function environments(): Collection
    {
        $search = $this->argument('environment');

        return Environment::query()
            ->where(fn ($query) => $query->withApplicationRecords()->orWhereNull('ondemand_moved_at'))
            ->searchBy($search)
            ->with('installations')
            ->ordered()
            ->get();
    }
}
