<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateTranslationPreferencesRequest;
use App\Models\EuroCrossAuditLog;
use App\Models\EuroCrossChatMessage;
use App\Models\EuroCrossManualPayment;
use App\Models\EuroCrossSettings;
use App\Models\EuroCrossTransaction;
use App\Models\EuroCrossTranslationUsage;
use App\Models\EuroCrossVatSettings;
use App\Models\EuroCrossWebhook;
use App\Models\User;
use App\Services\TranslationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ClientDashboardController extends Controller
{
    public function index(Request $request, string $module = 'overview'): View
    {
        $settings = $this->settings();
        $module = in_array($module, [
            'overview', 'translation', 'vat', 'billing', 'keys', 'chatbot', 'settings',
        ], true) ? $module : 'overview';

        $data = match ($module) {
            'translation' => $this->translationData($settings),
            'vat' => $this->vatData($settings),
            'billing' => $this->billingData($settings),
            'keys' => ['keys' => $settings->apiKeys()->latest()->get()],
            'chatbot' => ['messages' => $this->chatMessages($settings)],
            'settings' => ['vatSettings' => EuroCrossVatSettings::firstOrCreate(['shop_id' => $settings->id])],
            default => $this->overviewData($settings),
        };

        return view('dashboard', array_merge([
            'module' => $module,
            'settings' => $settings,
            'user' => Auth::user(),
            'modules' => [
                'overview' => ['fa-gauge-high', 'Overview'],
                'translation' => ['fa-language', 'Translation'],
                'vat' => ['fa-file-invoice', 'VAT & Compliance'],
                'billing' => ['fa-credit-card', 'Billing'],
                'keys' => ['fa-key', 'API Keys'],
                'chatbot' => ['fa-robot', 'Chatbot'],
                'settings' => ['fa-gear', 'Settings'],
            ],
        ], $data));
    }

    public function __construct(private TranslationService $translationService) {}

    public function updateTranslationPreferences(UpdateTranslationPreferencesRequest $request): RedirectResponse
    {
        $settings = $this->settings();
        $validated = $request->validated();
        $oldValues = $settings->only(['target_languages', 'glossary_terms']);

        $settings->forceFill([
            'target_languages' => array_values($validated['target_languages']),
            'glossary_terms' => array_values($validated['glossary_terms'] ?? []),
        ])->save();

        EuroCrossAuditLog::create([
            'shop_id' => $settings->id,
            'action' => 'translation_preferences_updated',
            'entity_type' => 'eurocross_settings',
            'entity_id' => $settings->id,
            'old_value' => json_encode($oldValues),
            'new_value' => json_encode($settings->only(['target_languages', 'glossary_terms'])),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('dashboard.module', 'translation')
            ->with('status', 'Translation preferences saved. In WordPress, open EuroCross AI > Settings and click "Refresh plan and languages" to apply them now (otherwise they update within 12 hours).');
    }

    public function generateKey(Request $request): RedirectResponse
    {
        $settings = $this->settings();

        // All plans including Free can generate keys; quotas/rate limits are enforced by the API.

        $token = 'ecx_live_'.Str::random(48);

        $settings->apiKeys()->create([
            'provider' => 'eurocross',
            'key_name' => 'WordPress plugin',
            'encrypted_key' => $token,
            'key_hash' => hash('sha256', $token),
            'active' => true,
        ]);

        return redirect()->route('dashboard.module', 'keys')
            ->with('new_api_key', $token);
    }

    private function settings(): EuroCrossSettings
    {
        /** @var User $user */
        $user = Auth::user();

        return $user->euroCrossSettings()->firstOrCreate([
            'billing_email' => $user->email,
        ], [
            'locale' => 'en',
            'plan' => 'starter',
            'trial' => true,
            'trial_started_at' => now(),
            'trial_expires' => now()->addDays((int) config('payment.trial.days', 7)),
            'grace_expires' => now()->addDays((int) config('payment.trial.days', 7) + 3),
        ]);
    }

    /** @return array<string, mixed> */
    private function overviewData(EuroCrossSettings $settings): array
    {
        $usage = EuroCrossTranslationUsage::where('shop_id', $settings->id)
            ->whereBetween('usage_date', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()])
            ->selectRaw('COALESCE(SUM(tokens_used),0) tokens, COALESCE(SUM(strings_translated),0) strings, COALESCE(SUM(words_translated),0) words, COALESCE(SUM(ai_cost),0) cost')
            ->first();

        return [
            'usage' => $usage,
            'access' => $settings->accessStatus(),
            'wordsUsed' => (int) ($usage->words ?? 0),
            'wordsLimit' => $settings->planWordLimit(),
        ];
    }

    /** @return array<string, mixed> */
    private function translationData(EuroCrossSettings $settings): array
    {
        return [
            'usage' => EuroCrossTranslationUsage::where('shop_id', $settings->id)
                ->latest('usage_date')->limit(30)->get(),
            'availableLanguages' => $this->translationService->languages(),
            'selectedLanguageCodes' => array_column($this->translationService->allowedLanguages($settings), 'code'),
            'languageLimit' => $settings->planLanguageLimit(),
        ];
    }

    /** @return array<string, mixed> */
    private function vatData(EuroCrossSettings $settings): array
    {
        $vatSettings = EuroCrossVatSettings::firstOrCreate(['shop_id' => $settings->id]);

        return [
            'vatSettings' => $vatSettings,
            'transactions' => EuroCrossTransaction::where('shop_id', $settings->id)->latest()->limit(20)->get(),
        ];
    }

    /** @return array<string, mixed> */
    private function billingData(EuroCrossSettings $settings): array
    {
        $webhooks = EuroCrossWebhook::where('shop_id', $settings->id)
            ->latest()
            ->limit(15)
            ->get(['id', 'provider', 'event', 'event_id', 'processed', 'processed_at', 'error', 'retry_count', 'created_at']);

        $manualPayments = EuroCrossManualPayment::query()
            ->where(function ($query) use ($settings): void {
                $query->where('shop_id', $settings->id);
                if (filled($settings->billing_email)) {
                    $query->orWhereRaw('lower(email) = ?', [strtolower((string) $settings->billing_email)]);
                }
            })
            ->latest()
            ->limit(10)
            ->get(['id', 'event_id', 'sale_id', 'subscription_id', 'email', 'plan', 'status', 'note', 'created_at']);

        $billingAudit = EuroCrossAuditLog::where('shop_id', $settings->id)
            ->where(function ($query): void {
                $query->where('action', 'like', 'gumroad_%')
                    ->orWhere('action', 'like', '%subscription%')
                    ->orWhere('action', 'like', '%plan%')
                    ->orWhere('action', 'like', '%checkout%');
            })
            ->latest()
            ->limit(15)
            ->get(['id', 'action', 'entity_type', 'entity_id', 'old_value', 'new_value', 'created_at']);

        return [
            'transactions' => EuroCrossTransaction::where('shop_id', $settings->id)->latest()->limit(30)->get(),
            'webhooks' => $webhooks,
            'manualPayments' => $manualPayments,
            'billingAudit' => $billingAudit,
        ];
    }

    /** @return Collection */
    private function chatMessages(EuroCrossSettings $settings)
    {
        return EuroCrossChatMessage::where('shop_id', $settings->id)->latest()->limit(50)->get();
    }
}
