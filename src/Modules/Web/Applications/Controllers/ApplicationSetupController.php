<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Controllers;

use Domain\Applications\Actions\RunSetupStep;
use Domain\Environments\Models\Environment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Integrations\Lpod\Exceptions\LpodException;

class ApplicationSetupController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('auth'),
            new Middleware('verified'),
        ];
    }

    /**
     * Runs a setup step from the application's stored pods.yml (its after_install or after_update),
     * such as migrating the database or creating the first admin, and flashes what the command printed.
     */
    public function store(Request $request, Environment $environment, string $application, string $step, RunSetupStep $runSetupStep): RedirectResponse
    {
        Gate::authorize('operate', $environment);

        $installation = $environment->installations()->where('application', $application)->firstOrFail();

        $setupStep = $installation->manifest()?->setupStep($step);

        abort_if($setupStep === null, 404);

        /** @var array{inputs?: array<string, string>} $validated */
        $validated = $request->validate($setupStep->rules());

        try {
            $result = $runSetupStep($installation, $setupStep, $validated['inputs'] ?? []);
        } catch (LpodException $exception) {
            toast(title: __(':step not run', ['step' => $setupStep->label]), description: $exception->getMessage(), type: 'error');

            return back();
        }

        $stdout = $this->withoutAnsi($result->stdout);
        $stderr = $this->withoutAnsi($result->stderr);

        Inertia::flash('setup', [
            'step' => $setupStep->name,
            'exit_code' => $result->exit_code,
            'output' => trim($stdout."\n".$stderr),
        ]);

        if (! $result->successful()) {
            toast(
                title: __(':step failed', ['step' => $setupStep->label]),
                description: Str::of($stderr ?: $stdout)->trim()->explode("\n")->last() ?: __('It exited with code :code.', ['code' => $result->exit_code]),
                type: 'error',
            );

            return back();
        }

        toast(
            title: __(':step done', ['step' => $setupStep->label]),
            description: __('It ran in :container.', ['container' => $setupStep->container]),
        );

        return back();
    }

    /**
     * Removes the colors and other terminal escape sequences a command prints, such as Artisan's, which a page
     * would show as text.
     */
    protected function withoutAnsi(string $output): string
    {
        return (string) preg_replace('/\e\[[0-?]*[ -\/]*[@-~]|\e\][^\a\e]*(?:\a|\e\\\\)/', '', $output);
    }
}
