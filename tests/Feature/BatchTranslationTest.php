<?php

namespace Tests\Feature;

use App\Models\EuroCrossApiKey;
use App\Models\EuroCrossSettings;
use App\Services\TranslationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BatchTranslationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.openai.key' => 'test-key', 'services.deepl.key' => null]);
    }

    public function test_many_strings_are_sent_to_the_ai_in_few_requests(): void
    {
        Http::fake(function (Request $request) {
            $strings = $this->stringsIn($request);

            return Http::response($this->answer(json_encode(array_map(fn (string $text): string => 'FR '.$text, $strings))));
        });

        $texts = array_map(fn (int $number): string => 'Text '.$number, range(1, 30));
        $result = app(TranslationService::class)->batchTranslate($texts, 'fr', 'en');

        $this->assertTrue($result['success']);
        $this->assertCount(30, $result['results']);
        $this->assertSame('FR Text 1', $result['results'][0]['translated']);
        $this->assertSame('FR Text 30', $result['results'][29]['translated']);
        Http::assertSentCount(2);
    }

    public function test_unusable_batch_answer_falls_back_to_one_by_one(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request['messages'][0]['content'], 'JSON array')) {
                return Http::response($this->answer('["only one"]'));
            }

            return Http::response($this->answer('FR '.trim(str_replace(['<source>', '</source>'], '', $request['messages'][1]['content']))));
        });

        $result = app(TranslationService::class)->batchTranslate(['Add to cart', 'Checkout'], 'fr', 'en');

        $this->assertTrue($result['success']);
        $this->assertSame('FR Add to cart', $result['results'][0]['translated']);
        $this->assertSame('FR Checkout', $result['results'][1]['translated']);
        Http::assertSentCount(3);
    }

    public function test_batch_answer_wrapped_in_reasoning_and_code_fence_is_accepted(): void
    {
        Http::fake([
            '*/chat/completions' => Http::response($this->answer("<think>plan</think>\n```json\n[\"Ajouter au panier\", \"Commander\"]\n```")),
        ]);

        $result = app(TranslationService::class)->batchTranslate(['Add to cart', 'Checkout'], 'fr', 'en');

        $this->assertSame(['Ajouter au panier', 'Commander'], array_column($result['results'], 'translated'));
        Http::assertSentCount(1);
    }

    public function test_endpoint_keeps_partial_results_and_only_bills_translated_words(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request['messages'][0]['content'], 'JSON array')) {
                return Http::response(['error' => 'busy'], 500);
            }

            return str_contains($request['messages'][1]['content'], 'Broken')
                ? Http::response(['error' => 'busy'], 500)
                : Http::response($this->answer('Bonjour le monde'));
        });

        $settings = EuroCrossSettings::factory()->activeSubscription('growth')->create();
        EuroCrossApiKey::factory()->for($settings, 'shop')->accessToken('ecx_live_batch_token')->create();

        $this->withHeaders(['X-API-Key' => 'ecx_live_batch_token'])
            ->postJson('/eurocross/translate/batch', [
                'texts' => ['Hello world', 'Broken text here please'],
                'target_lang' => 'fr',
            ])
            ->assertOk()
            ->assertJsonPath('data.translated_texts', 1)
            ->assertJsonPath('data.results.0.translated', 'Bonjour le monde')
            ->assertJsonPath('data.results.1.success', false);

        $this->assertSame(2, (int) $settings->translationUsage()->sum('words_translated'));
    }

    public function test_shops_never_receive_demo_labels_when_no_ai_key_is_configured(): void
    {
        config(['services.openai.key' => null, 'services.deepl.key' => null]);

        $settings = EuroCrossSettings::factory()->activeSubscription('growth')->create();
        EuroCrossApiKey::factory()->for($settings, 'shop')->accessToken('ecx_live_batch_token')->create();
        $this->withHeaders(['X-API-Key' => 'ecx_live_batch_token']);

        $this->postJson('/eurocross/translate', ['text' => 'Add to cart', 'target_lang' => 'fr'])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertDontSee('[French]');

        $this->postJson('/eurocross/translate/batch', ['texts' => ['Add to cart'], 'target_lang' => 'fr'])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertDontSee('[French]');

        $this->assertSame(0, (int) $settings->translationUsage()->sum('words_translated'));
    }

    /**
     * @return array<int, string>
     */
    private function stringsIn(Request $request): array
    {
        $content = str_replace(['<source>', '</source>'], '', $request['messages'][1]['content']);

        return json_decode(trim($content), true);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(string $content): array
    {
        return [
            'choices' => [['message' => ['content' => $content]]],
            'usage' => ['total_tokens' => 100],
        ];
    }
}
