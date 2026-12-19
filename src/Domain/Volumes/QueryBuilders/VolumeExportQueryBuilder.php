<?php

declare(strict_types=1);

namespace Domain\Volumes\QueryBuilders;

use Domain\Volumes\Enums\VolumeExportStatus;
use Domain\Volumes\Models\VolumeExport;
use Illuminate\Database\Eloquent\Builder;

/**
 * @template TModel of VolumeExport
 *
 * @extends Builder<TModel>
 */
class VolumeExportQueryBuilder extends Builder
{
    /**
     * Exports that wait for a worker or run.
     *
     * @return $this
     */
    public function unfinished(): static
    {
        return $this->whereIn('status', [VolumeExportStatus::Pending, VolumeExportStatus::Running]);
    }

    /**
     * Exports of the given volumes.
     *
     * @param  list<string>  $volumes
     * @return $this
     */
    public function ofVolumes(array $volumes): static
    {
        return $this->whereIn('volume', $volumes);
    }
}
