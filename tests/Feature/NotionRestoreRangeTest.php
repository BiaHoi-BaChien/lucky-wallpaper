<?php

namespace Tests\Feature;

use App\Jobs\ProcessNotionSync;
use App\Models\SyncRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotionRestoreRangeTest extends TestCase
{
    use RefreshDatabase;

    public static function validRanges(): array
    {
        return [
            'incremental' => [[]],
            'one day' => [['date_from' => '2026-08-01', 'date_to' => '2026-08-01']],
            'several days' => [['date_from' => '2026-08-01', 'date_to' => '2026-08-31']],
        ];
    }

    #[DataProvider('validRanges')]
    public function test_restore_queues_the_requested_range_only(array $range): void
    {
        config(['lucky.notion.token' => 'test']);
        Queue::fake();

        $this->actingAs(User::factory()->create())
            ->post('/notion-syncs', $range + ['status' => 'succeeded'])
            ->assertSessionHasNoErrors();

        $run = SyncRun::query()->sole();
        $this->assertDatabaseHas('sync_runs', [
            'id' => $run->id,
            'status' => 'queued',
            'date_from' => $range['date_from'] ?? null,
            'date_to' => $range['date_to'] ?? null,
        ]);
        Queue::assertPushed(ProcessNotionSync::class, fn (ProcessNotionSync $job): bool => $job->runId === $run->id);
    }

    public static function invalidRanges(): array
    {
        return [
            'missing start' => [['date_to' => '2026-08-31'], 'date_from'],
            'missing end' => [['date_from' => '2026-08-01'], 'date_to'],
            'invalid calendar date' => [['date_from' => '2026-02-29', 'date_to' => '2026-03-01'], 'date_from'],
            'outside database range' => [['date_from' => '0999-12-31', 'date_to' => '1000-01-01'], 'date_from'],
            'reversed' => [['date_from' => '2026-08-02', 'date_to' => '2026-08-01'], 'date_to'],
        ];
    }

    #[DataProvider('invalidRanges')]
    public function test_invalid_range_does_not_start_a_restore(array $range, string $field): void
    {
        config(['lucky.notion.token' => 'test']);
        Queue::fake();

        $this->actingAs(User::factory()->create())
            ->post('/notion-syncs', $range)
            ->assertSessionHasErrors($field);

        $this->assertDatabaseCount('sync_runs', 0);
        Queue::assertNotPushed(ProcessNotionSync::class);
    }
}
