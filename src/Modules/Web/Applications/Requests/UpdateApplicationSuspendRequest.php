<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Requests;

use Domain\Applications\DataObjects\SuspendIdleCommandData;
use Domain\Applications\DataObjects\SuspendSettingsData;
use Domain\Applications\Rules\IsSuspendTimeSpan;
use Domain\Quadlets\DataObjects\ManifestData;
use Domain\Quadlets\DataObjects\ManifestSuspendData;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * The settings of the suspend dialog, checked as lpod checks them. Which containers are the
 * application's, and not its main one, only lpod can tell.
 */
class UpdateApplicationSuspendRequest extends FormRequest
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
            'containers' => ['required', 'array', 'list', 'min:1', 'max:'.ManifestSuspendData::MaximumContainers],
            'containers.*' => ['string', 'distinct', 'regex:'.ManifestData::ContainerPattern],
            'after' => ['required', 'string', new IsSuspendTimeSpan],
            'idle_container' => ['nullable', 'string', 'required_with:idle_command', 'regex:'.ManifestData::ContainerPattern],
            'idle_command' => ['nullable', 'string', 'required_with:idle_container', 'max:'.SuspendIdleCommandData::MaximumLength, 'not_regex:/[\r\n\x00]/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'containers.required' => __('Pick at least one container to pause.'),
            'idle_command.not_regex' => __('The idle command is one line.'),
        ];
    }

    public function settings(string $visits): SuspendSettingsData
    {
        $idleContainer = $this->string('idle_container')->toString();

        /** @var list<string> $containers */
        $containers = array_values($this->array('containers'));

        return new SuspendSettingsData(
            containers: $containers,
            after: trim($this->string('after')->toString()),
            idle_command: $idleContainer !== '' ? new SuspendIdleCommandData(
                container: $idleContainer,
                command: $this->string('idle_command')->toString(),
            ) : null,
            visits: $visits,
        );
    }
}
