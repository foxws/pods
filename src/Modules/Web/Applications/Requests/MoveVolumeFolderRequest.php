<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Requests;

use Domain\Quadlets\DataObjects\VolumeFolderData;
use Domain\Shared\Enums\HostResource;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Another folder for a bind volume the application's pods.yml asks a folder for. Which volumes
 * those are, Pods reads from the host.
 */
class MoveVolumeFolderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('operate', $this->route('environment'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'volume' => ['required', 'string', 'regex:'.HostResource::Volume->regex()],
            'folder' => ['required', 'string', 'max:1024', 'regex:'.VolumeFolderData::FolderPattern, 'not_regex:'.VolumeFolderData::RelativeSegmentPattern],
        ];
    }
}
