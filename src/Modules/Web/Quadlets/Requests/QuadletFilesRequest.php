<?php

declare(strict_types=1);

namespace Modules\Web\Quadlets\Requests;

use Domain\Quadlets\DataObjects\QuadletSourceData;
use Domain\Quadlets\Enums\QuadletType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Quadlet files written in Pods. Names are plain file names, so lpod never writes outside the Quadlet directory.
 */
class QuadletFilesRequest extends FormRequest
{
    /**
     * A Quadlet unit's file name, or of a file units use, such as hello.container or hello.env.
     */
    public static function fileNamePattern(): string
    {
        $extensions = implode('|', [QuadletType::pattern(), ...QuadletSourceData::SupportingExtensions]);

        return "/^[A-Za-z0-9][A-Za-z0-9_.@-]{0,127}\\.({$extensions})$/";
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
            'files' => ['required', 'array', 'min:1', 'max:50'],
            'files.*.name' => ['required', 'string', 'distinct', 'regex:'.self::fileNamePattern()],
            'files.*.content' => ['required', 'string', 'max:262144'],
        ];
    }

    /**
     * @return list<array{name: string, content: string}>
     */
    public function files(): array
    {
        return array_values(array_map(fn (array $file): array => [
            'name' => (string) $file['name'],
            'content' => (string) $file['content'],
        ], $this->validated('files')));
    }
}
