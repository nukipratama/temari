<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\PlannedSession;
use App\Models\RaceGoal;
use App\Services\Run\Plan\PacingStrategy;
use Illuminate\Foundation\Http\FormRequest;
use Override;

class UpdatePacingRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        $owned = $this->route('race') !== null
            ? RaceGoal::query()->whereKey($this->route('race'))
            : PlannedSession::query()->whereKey($this->route('plannedSession'));

        return $owned->where('user_id', $user->id)->exists();
    }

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
