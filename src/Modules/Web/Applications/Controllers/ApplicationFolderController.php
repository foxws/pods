<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Controllers;

use Domain\Applications\Actions\MoveVolumeFolder;
use Domain\Applications\Exceptions\CannotMoveVolumeFolderException;
use Domain\Environments\Models\Environment;
use Domain\Quadlets\DataObjects\VolumeFolderData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Modules\Web\Applications\Requests\MoveVolumeFolderRequest;
use Modules\Web\Environments\Concerns\WritesToHost;

class ApplicationFolderController implements HasMiddleware
{
    use WritesToHost;

    public static function middleware(): array
    {
        return [
            new Middleware('auth'),
            new Middleware('verified'),
        ];
    }

    public function update(MoveVolumeFolderRequest $request, Environment $environment, string $application, MoveVolumeFolder $moveVolumeFolder): RedirectResponse
    {
        $volume = $request->string('volume')->toString();
        $folder = VolumeFolderData::normalize($request->string('folder')->toString());

        try {
            $this->toHost(
                fn () => $moveVolumeFolder($environment, $application, $volume, $folder),
                success: __(':volume moved', ['volume' => $volume]),
                description: __(':application mounts :folder now. The folder itself wasn\'t touched.', ['application' => $application, 'folder' => $folder]),
                failure: __(':volume not moved', ['volume' => $volume]),
            );
        } catch (CannotMoveVolumeFolderException $exception) {
            toast(title: __(':volume not moved', ['volume' => $volume]), description: $exception->getMessage(), type: 'error');
        }

        return back();
    }
}
