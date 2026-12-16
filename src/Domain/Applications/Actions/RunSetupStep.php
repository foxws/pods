<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\Models\Installation;
use Domain\Containers\DataObjects\ContainerExecResultData;
use Domain\Quadlets\DataObjects\ManifestSetupStepData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\LpodClient;
use SensitiveParameter;

class RunSetupStep
{
    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * Runs a setup step of the stored pods.yml in its container, and remembers how it ended.
     * The step names the container by its Quadlet, and lpod runs the command in the container its unit runs.
     *
     * @param  array<string, string>  $values  the step's inputs
     *
     * @throws LpodException when the Quadlet's container isn't there or doesn't run, or lpod couldn't run the command
     */
    public function __invoke(Installation $installation, ManifestSetupStepData $step, #[SensitiveParameter] array $values): ContainerExecResultData
    {
        $result = $this->lpod->exec(
            $installation->environment,
            "{$step->container}.container",
            $step->arguments($values),
            input: $step->stdin($values),
            user: $step->user,
            workdir: $step->workdir,
            quadlet: true,
        );

        $installation->recordSetupStep($step->name, $result->exit_code);

        return $result;
    }
}
