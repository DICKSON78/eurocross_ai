<?php

namespace Tests\Feature;

use App\Models\EuroCrossQuotaReservation;
use App\Models\EuroCrossWebhook;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduledCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_model_prune_removes_stale_reservations_only(): void
    {
        $old = now()->subDays(40);

        $expired = EuroCrossQuotaReservation::factory()->create(['status' => 'reserved', 'expires_at' => $old->copy()->addDay()]);
        $released = EuroCrossQuotaReservation::factory()->create(['status' => 'released']);
        $committed = EuroCrossQuotaReservation::factory()->create(['status' => 'committed']);
        $stillActive = EuroCrossQuotaReservation::factory()->create(['status' => 'reserved', 'expires_at' => now()->addHour()]);
        $recentReleased = EuroCrossQuotaReservation::factory()->create(['status' => 'released']);

        EuroCrossQuotaReservation::query()
            ->whereKey([$expired->id, $released->id, $committed->id, $stillActive->id])
            ->update(['created_at' => $old]);

        $this->artisan('model:prune', ['--model' => [EuroCrossQuotaReservation::class]])->assertSuccessful();

        $this->assertModelMissing($expired);
        $this->assertModelMissing($released);
        $this->assertModelMissing($committed);
        $this->assertModelExists($stillActive);
        $this->assertModelExists($recentReleased);
    }

    public function test_model_prune_removes_old_processed_webhooks_only(): void
    {
        $oldProcessed = $this->webhook(processed: true, event: 'a');
        $oldUnprocessed = $this->webhook(processed: false, event: 'b');
        $recentProcessed = $this->webhook(processed: true, event: 'c');

        EuroCrossWebhook::query()
            ->whereKey([$oldProcessed->id, $oldUnprocessed->id])
            ->update(['created_at' => now()->subDays(200)]);

        $this->artisan('model:prune', ['--model' => [EuroCrossWebhook::class]])->assertSuccessful();

        $this->assertModelMissing($oldProcessed);
        $this->assertModelExists($oldUnprocessed);
        $this->assertModelExists($recentProcessed);
    }

    public function test_cleanup_commands_are_scheduled_daily(): void
    {
        $commands = collect(app(Schedule::class)->events())
            ->map(fn (Event $event): string => (string) $event->command);

        $this->assertTrue($commands->contains(fn (string $command): bool => str_contains($command, 'model:prune')));
        $this->assertTrue($commands->contains(fn (string $command): bool => str_contains($command, 'queue:prune-failed')));
    }

    private function webhook(bool $processed, string $event): EuroCrossWebhook
    {
        return EuroCrossWebhook::query()->create([
            'provider' => 'gumroad',
            'event' => 'sale',
            'event_id' => $event,
            'payload' => ['id' => $event],
            'processed' => $processed,
            'signature' => 'sig',
        ]);
    }
}
