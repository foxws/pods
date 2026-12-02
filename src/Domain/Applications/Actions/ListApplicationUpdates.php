<?php

declare(strict_types=1);

namespace Domain\Applications\Actions;

use Domain\Applications\Models\Installation;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\DataObjects\GitTagData;
use Domain\Quadlets\DataObjects\QuadletPathChangeData;
use Integrations\Lpod\Exceptions\LpodException;
use Integrations\Lpod\Exceptions\UnsupportedCommandException;
use Integrations\Lpod\LpodClient;

class ListApplicationUpdates
{
    /**
     * A commit as lpod quadlet changes takes it: 7 to 40 lowercase hex digits.
     */
    protected const string CommitPattern = '/^[0-9a-f]{7,40}$/';

    public function __construct(
        protected LpodClient $lpod,
    ) {}

    /**
     * The tags of the repository an application was installed from that name a newer version than
     * the tag it was installed at, newest first. Release candidates and other pre-releases are only
     * offered to an application installed at a pre-release. An application installed from a branch
     * (such as main) gets that branch, at the newest commit that changed its directory, when that
     * directory changed since the commit it has. Files that didn't come from Git have none.
     *
     * @return list<GitTagData>
     *
     * @throws LpodException
     */
    public function __invoke(Installation $installation): array
    {
        return $this->forGroup($installation->environment, [$installation])[$installation->application] ?? [];
    }

    /**
     * The newest update of each application of the environment that has one, by name. Applications
     * from the same repository and branch share one lpod call, and those at a tag of the same
     * repository share its tags, so a repository the host can't read only leaves its own out.
     *
     * @return array<string, GitTagData>
     */
    public function forEnvironment(Environment $environment): array
    {
        $groups = $environment->installations
            ->filter(fn (Installation $installation): bool => $installation->repository !== null && $installation->reference !== null)
            ->groupBy(fn (Installation $installation): string => GitTagData::versionOf((string) $installation->reference) === null
                ? "branch\n{$installation->repository}\n{$installation->reference}"
                : "tags\n{$installation->repository}");

        $updates = [];

        foreach ($groups as $group) {
            try {
                $updates += $this->forGroup($environment, array_values($group->all()));
            } catch (LpodException) {
                continue;
            }
        }

        return array_map(fn (array $tags): GitTagData => $tags[0], array_filter($updates));
    }

    /**
     * The updates of installations from one repository: all at a version tag, or all at one branch.
     *
     * @param  list<Installation>  $installations
     * @return array<string, list<GitTagData>>
     *
     * @throws LpodException
     */
    protected function forGroup(Environment $environment, array $installations): array
    {
        $first = $installations[0];

        if ($first->repository === null || $first->reference === null) {
            return [];
        }

        if (GitTagData::versionOf($first->reference) === null) {
            return $this->newerCommits($environment, $first->repository, $first->reference, $installations);
        }

        $tags = $this->lpod->tags($environment, $first->repository);

        $updates = [];

        foreach ($installations as $installation) {
            $updates[$installation->application] = $this->newerTags($tags, (string) GitTagData::versionOf((string) $installation->reference));
        }

        return $updates;
    }

    /**
     * @param  list<GitTagData>  $tags
     * @return list<GitTagData>
     */
    protected function newerTags(array $tags, string $current): array
    {
        $allowsPrereleases = GitTagData::isPrerelease($current);

        $updates = array_values(array_filter($tags, function (GitTagData $tag) use ($current, $allowsPrereleases): bool {
            $version = $tag->version();

            return $version !== null
                && ($allowsPrereleases || ! GitTagData::isPrerelease($version))
                && version_compare($version, $current, '>');
        }));

        usort($updates, fn (GitTagData $a, GitTagData $b): int => version_compare((string) $b->version(), (string) $a->version()));

        return $updates;
    }

    /**
     * The branch, for each installation whose directory (or pods.yml) changed since its commit, at
     * the newest commit that changed it. Nothing is asked past the branch's head while every
     * installation is at it. A reference that is neither a version nor a branch, such as a tag
     * named stable, has no head, and no updates. An lpod before 4.6.0, or an installation without
     * a commit, can only tell that the branch moved, so the branch's head is offered then.
     *
     * @param  list<Installation>  $installations
     * @return array<string, list<GitTagData>>
     *
     * @throws LpodException
     */
    protected function newerCommits(Environment $environment, string $repository, string $branch, array $installations): array
    {
        $head = $this->lpod->branchHead($environment, $repository, $branch);

        if ($head === null) {
            return [];
        }

        $behind = array_values(array_filter(
            $installations,
            fn (Installation $installation): bool => blank($installation->commit) || ! str_starts_with($head, (string) $installation->commit),
        ));

        $atHead = [new GitTagData(name: $branch, commit: substr($head, 0, 7))];

        $comparable = array_values(array_filter(
            $behind,
            fn (Installation $installation): bool => preg_match(self::CommitPattern, (string) $installation->commit) === 1,
        ));

        $updates = [];

        foreach ($behind as $installation) {
            $updates[$installation->application] = in_array($installation, $comparable, true) ? [] : $atHead;
        }

        if ($comparable === []) {
            return $updates;
        }

        try {
            $changes = $this->lpod->pathChanges($environment, $repository, $branch, $head, array_map(
                fn (Installation $installation): array => ['path' => $this->pathOf($installation), 'since' => (string) $installation->commit],
                $comparable,
            ));
        } catch (UnsupportedCommandException) {
            return array_fill_keys(array_map(fn (Installation $installation): string => $installation->application, $comparable), $atHead) + $updates;
        }

        foreach ($comparable as $installation) {
            $change = collect($changes)->first(fn (QuadletPathChangeData $change): bool => $change->path === $this->pathOf($installation)
                && $change->since === $installation->commit);

            if ($change?->changed === true && $change->commit !== null) {
                $updates[$installation->application] = [new GitTagData(name: $branch, commit: substr($change->commit, 0, 7))];
            }
        }

        return $updates;
    }

    protected function pathOf(Installation $installation): string
    {
        return trim((string) $installation->path, '/');
    }
}
