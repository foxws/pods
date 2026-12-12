<?php

declare(strict_types=1);

namespace Modules\Web\Settings\Requests;

use Domain\Shared\Enums\HostRefresh;
use Domain\Shared\Enums\Locale;
use Domain\Shared\Enums\Logging;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class ApplicationSettingsRequest extends FormRequest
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
            'site_name' => ['sometimes', 'string', 'max:255'],
            'timezone' => ['sometimes', 'timezone'],
            'default_locale' => ['sometimes', new Enum(Locale::class)],
            'allow_registration' => ['sometimes', 'boolean'],
            'host_refresh' => ['sometimes', 'integer', Rule::enum(HostRefresh::class)],
            'logging' => ['sometimes', Rule::enum(Logging::class)],
        ];
    }
}
