<?php

declare(strict_types=1);

namespace Modules\Web\Applications\Requests;

use Domain\Quadlets\Enums\QuadletType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A drop-in of one of an application's Quadlets, named as lpod's APP files names it. lpod's own
 * drop-ins (lpod-*.conf) and Pods' for the proxy's routes (pods-routes-*.conf, pods-sablier.conf) belong to what writes
 * them, so they can't be named here.
 */
class DropInRequest extends FormRequest
{
    /**
     * QUADLET.TYPE.d/FILE.conf, for a type that takes drop-ins.
     */
    public static function namePattern(): string
    {
        return '/^[A-Za-z0-9][A-Za-z0-9_.@-]{0,127}\.('.QuadletType::pattern().')\.d\/(?!lpod-|pods-routes-|pods-sablier\.conf$)[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\.conf$/';
    }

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
            'name' => ['required', 'string', 'regex:'.self::namePattern()],
            'restart' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => __('Use letters, digits, dots, dashes and underscores, without lpod- or pods-routes- at the start, and not pods-sablier.conf.'),
        ];
    }
}
