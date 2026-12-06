<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Run\Plan\PacingStrategy;
use Illuminate\Foundation\Http\FormRequest;
use Override;

class UpdatePacingRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'position' => ['required', 'integer', 'between:'.-PacingStrategy::MAX_POSITION.','.PacingStrategy::MAX_POSITION],
        ];
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function messages(): array
    {
        return [
            'position.between' => 'Pacing can spread the target at most 3% either way.',
        ];
    }
}
