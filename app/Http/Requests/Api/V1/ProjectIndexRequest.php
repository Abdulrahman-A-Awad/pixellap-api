<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/projects?category={slug}&type=photo|video&page=N
 *
 * Only the format is validated: an unknown (or hidden) category simply returns no projects.
 */
class ProjectIndexRequest extends FormRequest
{
    public const TYPES = ['photo', 'video'];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'category' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'type' => ['nullable', 'string', 'in:'.implode(',', self::TYPES)],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ];
    }

    public function category(): ?string
    {
        $value = $this->validated('category');

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function type(): ?string
    {
        $value = $this->validated('type');

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function page(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }
}
