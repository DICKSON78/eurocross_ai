<?php

namespace App\Http\Controllers\EuroCross\Api;

use App\Http\Controllers\Controller;
use App\Models\EuroCrossSettings;
use App\Services\TranslationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class TranslationController extends Controller
{
    public function __construct(private TranslationService $translationService) {}

    public function languages(Request $request): JsonResponse
    {
        $settings = $this->shop($request);
        $allowedLanguages = $this->translationService->allowedLanguages($settings);
        $plan = $settings->plan;

        return response()->json([
            'success' => true,
            'data' => $allowedLanguages,
            'meta' => [
                'plan' => $plan,
                'plan_name' => $settings->getPlanDisplayName(),
                'status' => $settings->accessStatus()['status'],
                'access_allowed' => $settings->hasActiveAccess(),
                'limits' => [
                    'languages' => $settings->planLanguageLimit(),
                    'words' => $settings->planWordLimit(),
                    'rate_limit' => $settings->rateLimit(),
                    'vat' => (string) config("payment.plans.{$plan}.features.vat", 'basic'),
                    'chatbot' => (bool) config("payment.plans.{$plan}.features.chatbot", false),
                ],
            ],
            'all_languages' => $this->translationService->languages(),
        ]);
    }

    public function translate(Request $request): JsonResponse
    {
        $settings = $this->shop($request);
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:10000'],
            'source_lang' => ['sometimes', 'string', 'size:2'],
            'target_lang' => ['required', 'string', Rule::in($this->languageCodes($settings))],
        ]);

        $text = (string) $validated['text'];
        $targetLang = (string) $validated['target_lang'];
        $sourceLang = (string) ($validated['source_lang'] ?? 'en');
        $wordCount = $this->countWords($text);

        $quotaError = $this->ensureWithinQuota($settings, $wordCount);
        if ($quotaError !== null) {
            return $quotaError;
        }

        $translator = $this->translationService->for($settings);
        if ($translator->isDemoMode()) {
            return $this->notConfigured();
        }

        $result = $translator->translate($text, $targetLang, $sourceLang);

        if (! ($result['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'error' => $result['error'] ?? 'Translation failed.',
            ], 502);
        }

        $settings->trackUsage(
            (int) ($result['tokens'] ?? 0),
            1,
            $wordCount,
            (float) ($result['cost'] ?? 0),
        );

        return response()->json([
            'success' => true,
            'data' => [
                'original' => $text,
                'translated' => (string) ($result['translated'] ?? ''),
                'target_language' => $targetLang,
                'source_language' => $sourceLang,
                'provider' => $result['provider'] ?? 'unknown',
                'tokens' => (int) ($result['tokens'] ?? 0),
                'cost' => (float) ($result['cost'] ?? 0),
                'demo' => (bool) ($result['demo'] ?? false),
            ],
        ]);
    }

    public function translateBatch(Request $request): JsonResponse
    {
        $settings = $this->shop($request);
        $validated = $request->validate([
            'texts' => ['required', 'array', 'min:1', 'max:100'],
            'texts.*' => ['required', 'string', 'max:10000'],
            'source_lang' => ['sometimes', 'string', 'size:2'],
            'target_lang' => ['required', 'string', Rule::in($this->languageCodes($settings))],
        ]);

        /** @var array<int, string> $texts */
        $texts = array_values($validated['texts']);
        $targetLang = (string) $validated['target_lang'];
        $sourceLang = (string) ($validated['source_lang'] ?? 'en');
        $wordCount = array_sum(array_map(fn (string $text): int => $this->countWords($text), $texts));

        $quotaError = $this->ensureWithinQuota($settings, $wordCount);
        if ($quotaError !== null) {
            return $quotaError;
        }

        $translator = $this->translationService->for($settings);
        if ($translator->isDemoMode()) {
            return $this->notConfigured();
        }

        $result = $translator->batchTranslate($texts, $targetLang, $sourceLang);

        $successfulIndexes = array_keys(array_filter(
            (array) ($result['results'] ?? []),
            fn (mixed $item): bool => is_array($item) && ($item['success'] ?? false),
        ));

        if ($successfulIndexes === []) {
            return response()->json([
                'success' => false,
                'error' => implode(' | ', $result['errors'] ?? ['Batch translation failed.']),
            ], 502);
        }

        // Only strings that were actually translated count against the monthly allowance.
        $translatedWords = array_sum(array_map(fn (int $index): int => $this->countWords($texts[$index]), $successfulIndexes));

        $settings->trackUsage(
            (int) ($result['total_tokens'] ?? 0),
            count($successfulIndexes),
            $translatedWords,
            (float) ($result['total_cost'] ?? 0),
        );

        return response()->json([
            'success' => true,
            'data' => [
                'results' => $result['results'] ?? [],
                'target_language' => $targetLang,
                'source_language' => $sourceLang,
                'total_texts' => (int) ($result['total_texts'] ?? count($texts)),
                'translated_texts' => count($successfulIndexes),
                'errors' => array_values((array) ($result['errors'] ?? [])),
                'total_tokens' => (int) ($result['total_tokens'] ?? 0),
                'total_cost' => (float) ($result['total_cost'] ?? 0),
                'provider' => $result['provider'] ?? 'unknown',
            ],
        ]);
    }

    /**
     * Without an AI provider the service only labels text ("[German] ..."), which must never reach a live store.
     */
    private function notConfigured(): JsonResponse
    {
        Log::error('EuroCross has no AI provider key configured; translation requests are being refused.');

        return response()->json([
            'success' => false,
            'error' => 'The translation service is not configured yet. Your store keeps showing its original text.',
        ], 503);
    }

    /**
     * @return array<int, string>
     */
    private function languageCodes(EuroCrossSettings $settings): array
    {
        return array_column($this->translationService->allowedLanguages($settings), 'code');
    }

    private function countWords(string $text): int
    {
        $words = str_word_count($text);

        return max(1, $words > 0 ? $words : (int) ceil(mb_strlen($text) / 4));
    }

    private function ensureWithinQuota(EuroCrossSettings $settings, int $requestedWords): ?JsonResponse
    {
        $limit = $settings->planWordLimit();

        if ($limit <= 0) {
            return null;
        }

        $start = now()->startOfMonth();
        if ($settings->words_reset_at instanceof Carbon && $settings->words_reset_at->greaterThan($start)) {
            $start = $settings->words_reset_at->copy()->startOfDay();
        }

        $used = (int) $settings->translationUsage()
            ->whereBetween('usage_date', [$start->toDateString(), now()->endOfMonth()->toDateString()])
            ->sum('words_translated');

        if ($used + $requestedWords > $limit) {
            return response()->json([
                'success' => false,
                'error' => 'Monthly word allowance exceeded. Upgrade your plan, or wait for your next monthly quota reset.',
                'data' => [
                    'used' => $used,
                    'limit' => $limit,
                    'requested' => $requestedWords,
                ],
            ], 429);
        }

        return null;
    }

    private function shop(Request $request): EuroCrossSettings
    {
        $settings = $request->attributes->get('eurocross_settings');

        abort_unless($settings instanceof EuroCrossSettings, 401, 'Authenticated shop context is missing.');

        return $settings;
    }
}
