<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * environments.sleeping_applications held the names of the applications whose routes went through
 * Sablier. It now maps each of them to its Quadlets that sleep, so the Containers and Pods lists can
 * show which ones. An application's Quadlets aren't known until Pods delivers its routes again, which
 * pods:sync does every night, so they start empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->convert(fn (array $sleeping): array => array_is_list($sleeping) ? array_fill_keys($sleeping, []) : $sleeping);
    }

    public function down(): void
    {
        $this->convert(fn (array $sleeping): array => array_is_list($sleeping) ? $sleeping : array_map(strval(...), array_keys($sleeping)));
    }

    /**
     * @param  Closure(array<array-key, mixed>): array<array-key, mixed>  $convert
     */
    protected function convert(Closure $convert): void
    {
        DB::table('environments')->whereNotNull('sleeping_applications')->orderBy('id')->each(function (object $environment) use ($convert): void {
            $sleeping = json_decode((string) $environment->sleeping_applications, true);

            if (! is_array($sleeping) || $sleeping === []) {
                return;
            }

            DB::table('environments')->where('id', $environment->id)->update(['sleeping_applications' => json_encode($convert($sleeping))]);
        });
    }
};
