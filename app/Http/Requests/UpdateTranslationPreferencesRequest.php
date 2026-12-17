<?php

namespace App\Http\Requests;

use App\Models\EuroCrossSettings;
use App\Services\TranslationService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTranslationPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Turn the one-term-per-line textarea into an array of terms.
     */
    protected function prepareForValidation(): void
    {
        $glossary = $this->input('glossary_terms');

        if (is_string($glossary)) {
            $this->merge([
                'glossary_terms' => collect(preg_split('/\r\n|\r|\n/', $glossary) ?: [])
                    ->map(fn (string $term): string => trim($term))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all(),
            ]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'target_languages' => ['required', 'array', 'min:1', 'max:'.max(1, $this->languageLimit())],
            'target_languages.*' => ['required', 'string', 'distinct', Rule::in(app(TranslationService::class)->languageCodes())],
            'glossary_terms' => ['sometimes', 'array', 'max:100'],
            'glossary_terms.*' => ['string', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_languages.max' => 'Your plan includes up to :max languages. Upgrade to add more.',
            'target_languages.min' => 'Choose at least one language.',
            'target_languages.required' => 'Choose at least one language.',
            'glossary_terms.max' => 'You can protect up to :max terms.',
        ];
    }

    public function languageLimit(): int
    {
        $settings = $this->user()?->euroCrossSettings;

        return $settings instanceof EuroCrossSettings ? $settings->planLanguageLimit() : 0;
    }
}
