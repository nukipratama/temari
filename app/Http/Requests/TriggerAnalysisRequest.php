<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Override;
use App\Services\AI\AnalysisType;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * Validates the loose inputs on the analysis-trigger endpoint: the `{type}`
 * route segment (must be a known {@see AnalysisType} backing value that is
 * still narrated, so never {@see AnalysisType::RunInsight} or {@see AnalysisType::PlanClampVoice}) and the
 * `discriminator` query string, which is constrained to the closed set the
 * resolved type actually uses ({@see AnalysisType::discriminatorRules()}).
 * `{subjectId}` is already constrained to digits by the route's `whereNumber`,
 * so it is bounded here as a positive integer for defence in depth.
 */
class TriggerAnalysisRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Per-subject ownership is enforced in the controller against the
        // resolved AnalysisType, which needs the validated type first.
        return true;
    }

    /**
     * Fold the route segments into the validation payload so `type` and
     * `subjectId` are validated alongside the `discriminator` query input.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function validationData(): array
    {
        return [
            ...$this->query(),
            'type' => $this->route('type'),
            'subjectId' => $this->route('subjectId'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::enum(AnalysisType::class)->except([AnalysisType::RunInsight, AnalysisType::PlanClampVoice])],
            'subjectId' => ['required', 'integer', 'min:1'],
            'discriminator' => $this->discriminatorRules(),
        ];
    }

    /**
     * The closed set of discriminators the resolved type accepts. An unresolvable
     * type stays permissive here so the `type` rule owns the failure and the
     * `unknown_analysis_type` contract below is what the caller sees.
     *
     * @return list<string|In>
     */
    private function discriminatorRules(): array
    {
        $type = AnalysisType::tryFrom((string) $this->route('type'));

        return $type?->discriminatorRules() ?? ['nullable'];
    }

    public function discriminator(): ?string
    {
        $value = $this->safe()->string('discriminator')->toString();

        return $value === '' ? null : $value;
    }

    /**
     * Preserve the endpoint's established error contract: an unknown analysis
     * type returns `{"error": "unknown_analysis_type"}` (422) exactly as the
     * controller did before validation was extracted, while any other invalid
     * input falls back to the framework's default 422 envelope.
     */
    #[Override]
    protected function failedValidation(Validator $validator): void
    {
        if (array_key_exists('type', $validator->errors()->toArray())) {
            throw new HttpResponseException(
                response()->json(['error' => 'unknown_analysis_type'], 422),
            );
        }

        parent::failedValidation($validator);
    }
}
