<?php

namespace App\Http\Requests\CreativeDesk;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Shared Dashboard filter plus pagination controls for Editor Contribution Monitoring (SAV-8 / SAV-29).
 */
class CreativeDeskDashboardEditorContributionRequest extends CreativeDeskDashboardFilterRequest
{
    public const DEFAULT_PER_PAGE = 10;

    public const MAX_PER_PAGE = 100;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'page' => ['bail', 'nullable', 'integer', 'min:1'],
            'per_page' => ['bail', 'nullable', 'integer', 'between:1,'.self::MAX_PER_PAGE],
        ];
    }

    public function page(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'min' => ':attribute minimal :min.',
            'between' => ':attribute harus antara :min sampai :max.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'page' => 'Halaman',
            'per_page' => 'Jumlah per halaman',
        ];
    }
}
