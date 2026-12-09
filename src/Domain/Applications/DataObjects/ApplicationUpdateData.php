<?php

declare(strict_types=1);

namespace Domain\Applications\DataObjects;

use Domain\Quadlets\DataObjects\GitTagData;
use Domain\Quadlets\DataObjects\ManifestSetupStepData;
use Spatie\LaravelData\Data;

/**
 * What an update of an application did, for the toast that tells the owner.
 */
class ApplicationUpdateData extends Data
{
    /**
     * @param  string  $tag  the tag, or the branch, it was updated to
     * @param  list<string>  $removed  the files the tag no longer has that the update removed
     * @param  list<string>  $kept  the files the tag no longer has that stay on the host
     * @param  ?string  $timers_error  why its timers weren't set up
     * @param  bool  $started  whether its units started again, which they only do when it was running before
     * @param  list<ManifestSetupStepData>  $update_steps  the new release's after_update steps
     */
    public function __construct(
        public string $application,
        public string $tag,
        public ?string $commit,
        public array $removed,
        public array $kept,
        public ?string $timers_error,
        public bool $started,
        public array $update_steps,
    ) {}

    /**
     * Where the application is now: the tag, or the branch with its commit.
     */
    public function title(): string
    {
        if (GitTagData::versionOf($this->tag) === null && $this->commit !== null) {
            return __(':application is at :branch (:commit)', ['application' => $this->application, 'branch' => $this->tag, 'commit' => $this->commit]);
        }

        return __(':application is at :tag', ['application' => $this->application, 'tag' => $this->tag]);
    }

    /**
     * Whether it started, what happened to the files the tag no longer has, its timers, and its setup steps.
     */
    public function summary(): string
    {
        return collect([
            $this->started
                ? __('Its units are starting with the new files.')
                : __('It wasn\'t running before the update, so it stays stopped: the new files apply when you start it.'),
            $this->removed !== [] ? __('Removed what :tag no longer has: :files.', ['tag' => $this->tag, 'files' => implode(', ', $this->removed)]) : null,
            $this->kept !== [] ? __('These files aren\'t in :tag and stay on the host: :files.', ['tag' => $this->tag, 'files' => implode(', ', $this->kept)]) : null,
            $this->timers_error !== null ? __('Its timers weren\'t set up: :error', ['error' => $this->timers_error]) : null,
            $this->update_steps !== []
                ? __('Finish the update on its page: :steps.', ['steps' => implode(', ', array_map(fn (ManifestSetupStepData $step): string => $step->label, $this->update_steps))])
                : __('Run its setup steps again if the release needs it.'),
        ])->filter()->implode(' ');
    }
}
