<?php

declare(strict_types=1);

namespace Modules\Web\Quadlets\Requests;

use Closure;
use Domain\Quadlets\DataObjects\QuadletSourceData;
use Domain\Quadlets\Enums\QuadletType;
use Domain\Quadlets\Support\UnitFile;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Quadlet files written in Pods. Names are plain file names, or a drop-in next to one of the Quadlets
 * (hello.container.d/memory.conf), so lpod never writes outside the Quadlet directory.
 */
class QuadletFilesRequest extends FormRequest
{
    /**
     * A Quadlet unit's file name, or of a file units use, such as hello.container or hello.env, or a
     * drop-in a repository ships next to a Quadlet, such as hello.container.d/memory.conf: not
     * lpod's own, the proxy routes' or a local one (*.local.conf), which belongs to the host.
     */
    public static function fileNamePattern(): string
    {
        $extensions = implode('|', [QuadletType::pattern(), ...QuadletSourceData::SupportingExtensions]);
        $types = QuadletType::pattern();

        return "/^[A-Za-z0-9][A-Za-z0-9_.@-]{0,127}\\.(({$extensions})|({$types})\\.d\\/(?!lpod-|pods-routes-|pods-sablier\\.conf$)(?![A-Za-z0-9_.-]*\\.local\\.conf$)[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\\.conf)$/";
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
            'files.*.name' => ['required', 'string', 'distinct', 'regex:'.self::fileNamePattern(), $this->dropInHasQuadlet(...)],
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

    /**
     * A drop-in is written next to its Quadlet once that is installed, so the Quadlet comes along.
     */
    protected function dropInHasQuadlet(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! UnitFile::isDropIn($value)) {
            return;
        }

        $quadlet = UnitFile::quadletOf($value);

        if (! in_array($quadlet, array_column((array) $this->input('files', []), 'name'), true)) {
            $fail(__(':name is a drop-in for :quadlet, which isn\'t among the files.', ['name' => $value, 'quadlet' => $quadlet]));
        }
    }
}
