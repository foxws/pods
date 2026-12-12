<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Requests;

use Domain\Environments\Models\Environment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class DestroyApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string', 'in:'.$this->route('application')],
            'volumes' => ['boolean'],
            'images' => ['boolean'],
            'secrets' => ['boolean'],
        ];
    }

    /**
     * An application can't be removed while Pods installs or removes it.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var Environment $environment */
                $environment = $this->route('environment');
                $application = (string) $this->route('application');

                if ($environment->applicationTasks()->of($application)->unfinished()->exists()) {
                    $validator->errors()->add('confirmation', __('Pods is installing or removing :application already.', ['application' => $application]));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirmation.in' => __('Type the name of the application to confirm.'),
        ];
    }
}
