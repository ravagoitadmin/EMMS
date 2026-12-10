<?php

namespace Tests\Feature;

use App\Jobs\PushLesseeToAppSheet;
use App\Models\Lessee;
use App\Services\AppSheet\AppSheetLesseePusher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every lessee change made in EMS is sent to the AppSheet "lessees" tab (l_id, l_name).
 */
class LesseeAppSheetSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('lessees', function (Blueprint $table): void {
            $table->id();
            $table->string('appsheet_id', 20)->nullable()->unique();
            $table->string('company_name')->unique();
            $table->string('contact_person')->nullable();
            $table->string('contact_number', 50)->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        config(['services.appsheet.enabled' => true, 'services.appsheet.app_id' => 'app-1', 'services.appsheet.access_key' => 'key-1']);
    }

    /** @var list<array<string, string>> the rows in the AppSheet tab */
    private array $tab = [];

    /**
     * @param  list<array<string, string>>  $tab  the rows already in the AppSheet tab
     */
    private function fakeAppSheet(array $tab = []): void
    {
        $this->tab = $tab;

        Http::fake(fn (Request $request) => Http::response(
            $request['Action'] === 'Find' ? $this->filtered($request, $this->tab) : ['Rows' => $request['Rows']],
        ));
    }

    /**
     * @param  list<array<string, string>>  $tab
     * @return list<array<string, string>>
     */
    private function filtered(Request $request, array $tab): array
    {
        $selector = $request['Properties']['Selector'] ?? null;

        if ($selector === null) {
            return $tab;
        }

        return array_values(array_filter($tab, fn (array $row): bool => str_contains($selector, '"'.$row['l_id'].'"')));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sent(string $action): array
    {
        return Http::recorded()
            ->filter(fn (array $pair): bool => $pair[0]['Action'] === $action)
            ->map(fn (array $pair): array => $pair[0]['Rows'])
            ->flatten(1)
            ->values()
            ->all();
    }

    public function test_a_new_lessee_gets_an_appsheet_id_and_is_queued_for_the_tab(): void
    {
        Queue::fake();

        $lessee = Lessee::factory()->create();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $lessee->appsheet_id);
        Queue::assertPushed(PushLesseeToAppSheet::class, fn (PushLesseeToAppSheet $job): bool => $job->lesseeId === $lessee->id);
    }

    public function test_only_a_new_name_is_queued_again(): void
    {
        $lessee = Lessee::factory()->create();
        Queue::fake();

        $lessee->update(['contact_person' => 'Someone else', 'is_active' => false]);
        Queue::assertNothingPushed();

        $lessee->update(['company_name' => 'Renamed Corp']);
        Queue::assertPushed(PushLesseeToAppSheet::class, 1);
    }

    public function test_a_deleted_lessee_is_queued_for_removal(): void
    {
        $lessee = Lessee::factory()->create();
        Queue::fake();

        $lessee->delete();

        Queue::assertPushed(PushLesseeToAppSheet::class, fn (PushLesseeToAppSheet $job): bool => $job->removedAppSheetId === $lessee->appsheet_id);
    }

    public function test_the_job_adds_a_lessee_that_is_not_in_the_tab_yet(): void
    {
        $this->fakeAppSheet();
        $lessee = Lessee::query()->create(['company_name' => 'Acme']);

        $this->assertSame([['l_id' => $lessee->appsheet_id, 'l_name' => 'Acme']], $this->sent('Add'));
        $this->assertSame([], $this->sent('Edit'));
    }

    public function test_the_job_renames_a_lessee_that_is_already_in_the_tab(): void
    {
        $this->fakeAppSheet();
        $lessee = Lessee::query()->create(['company_name' => 'Acme']);
        $this->tab = [['l_id' => $lessee->appsheet_id, 'l_name' => 'Acme']];

        $lessee->update(['company_name' => 'Acme Inc.']);

        $this->assertSame([['l_id' => $lessee->appsheet_id, 'l_name' => 'Acme Inc.']], $this->sent('Edit'));
    }

    public function test_the_job_removes_a_deleted_lessee_from_the_tab(): void
    {
        $this->fakeAppSheet();
        $lessee = Lessee::query()->create(['company_name' => 'Acme']);
        $id = $lessee->appsheet_id;
        $this->tab = [['l_id' => $id, 'l_name' => 'Acme']];

        $lessee->delete();

        $this->assertSame([['l_id' => $id]], $this->sent('Delete'));
    }

    public function test_nothing_is_sent_while_the_sending_is_switched_off(): void
    {
        config(['services.appsheet.enabled' => false]);
        Http::fake();

        Lessee::query()->create(['company_name' => 'Acme']);

        Http::assertNothingSent();
    }

    public function test_a_failing_appsheet_does_not_stop_the_lessee_from_saving(): void
    {
        Http::fake(fn () => Http::response('boom', 500));

        $lessee = Lessee::query()->create(['company_name' => 'Acme']);

        $this->assertTrue($lessee->exists);
    }

    public function test_sync_all_brings_both_sides_together_without_sending_loops(): void
    {
        Queue::fake();
        $same = Lessee::query()->create(['company_name' => 'Same']);
        $renamed = Lessee::query()->create(['company_name' => 'New Name']);
        $onlyHere = Lessee::query()->create(['company_name' => 'Only in EMS']);
        $namedLikeSheet = Lessee::query()->create(['company_name' => 'Linde']);
        $namedLikeSheet->forceFill(['appsheet_id' => null])->saveQuietly();
        $this->fakeAppSheet([
            ['l_id' => $same->appsheet_id, 'l_name' => 'Same'],
            ['l_id' => $renamed->appsheet_id, 'l_name' => 'Old Name'],
            ['l_id' => 'aaaa1111', 'l_name' => 'Only in sheet'],
            ['l_id' => 'bbbb2222', 'l_name' => 'Linde'],
        ]);

        $result = app(AppSheetLesseePusher::class)->syncAll();

        $this->assertSame(['pulled' => 2, 'pushed' => 1, 'renamed' => 1, 'skipped' => 0], $result);
        $this->assertSame('Only in sheet', Lessee::query()->where('appsheet_id', 'aaaa1111')->value('company_name'));
        $this->assertSame($namedLikeSheet->id, Lessee::query()->where('appsheet_id', 'bbbb2222')->value('id'));
        $this->assertSame([['l_id' => $onlyHere->appsheet_id, 'l_name' => 'Only in EMS']], $this->sent('Add'));
        $this->assertSame([['l_id' => $renamed->appsheet_id, 'l_name' => 'New Name']], $this->sent('Edit'));
    }

    public function test_sync_all_never_adds_the_same_company_twice(): void
    {
        Queue::fake();
        $acme = Lessee::query()->create(['company_name' => 'Acme Corp']);
        $this->fakeAppSheet([
            ['l_id' => $acme->appsheet_id, 'l_name' => 'Acme Corp'],
            ['l_id' => 'cccc3333', 'l_name' => 'ACME  corp'],
        ]);

        $result = app(AppSheetLesseePusher::class)->syncAll();

        $this->assertSame(0, $result['pulled']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, Lessee::query()->count());
    }
}
