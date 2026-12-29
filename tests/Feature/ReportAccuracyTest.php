<?php

namespace Tests\Feature;

use App\Models\Complaint;
use App\Models\FrequencyAllocation;
use App\Models\License;
use App\Models\Operator;
use App\Models\Region;
use App\Models\SiteApplication;
use App\Models\User;
use App\Notifications\ComplaintAssigned;
use App\Reports\ReportCatalog;
use App\Reports\ReportQuery;
use App\Support\InspectorApprovals;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ReportAccuracyTest extends TestCase
{
    use RefreshDatabase;

    private Region $region;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->region = Region::query()->create(['name_en' => 'Sahil', 'name_so' => 'Saaxil']);
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_revenue_months_are_right_on_the_31st(): void
    {
        $this->travelTo('2026-12-31 12:00:00');

        $this->actingAs($this->admin)->get(route('frequencies.dashboard'))->assertOk()
            ->assertViewHas('monthlyRevenue', fn ($months) => $months->pluck('label')->all() === ['Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']);
        $this->actingAs($this->admin)->get(route('frequencies.registry', ['receipt_month' => '2026-11']))->assertOk()
            ->assertViewHas('activeReceiptMonth', fn ($month) => $month->format('Y-m') === '2026-11');
    }

    public function test_the_last_valid_day_is_not_expired(): void
    {
        foreach ([License::class, FrequencyAllocation::class] as $model) {
            $this->assertSame('expiring_soon', (new $model(['expires_at' => today()]))->display_status);
            $this->assertSame('expired', (new $model(['expires_at' => today()->subDay()]))->display_status);
        }
    }

    public function test_complaints_sort_by_urgency(): void
    {
        foreach (['medium', 'critical', 'low', 'high'] as $priority) {
            $this->complaint(['priority' => $priority]);
        }

        $this->actingAs($this->admin)->get(route('complaints.index', ['sort' => 'priority', 'dir' => 'desc']))
            ->assertViewHas('complaints', fn ($page) => $page->pluck('priority')->all() === ['critical', 'high', 'medium', 'low']);
    }

    public function test_bulk_assign_alerts_only_about_assigned_complaints(): void
    {
        Notification::fake();
        $inspector = User::factory()->create(['role' => 'inspector']);
        $inspector->syncInspectorRegions([$this->region->id]);
        $closed = $this->complaint(['status' => Complaint::STATUS_CLOSED]);
        $open = [$this->complaint(), $this->complaint()];

        $this->actingAs($this->admin)->post(route('complaints.bulk-assign'), [
            'complaint_ids' => [$closed->id, $open[0]->id, $open[1]->id],
            'assigned_to' => $inspector->id,
        ])->assertSessionHasNoErrors();

        $ids = Notification::sent($inspector, ComplaintAssigned::class)->map(fn ($alert) => $alert->complaint->id)->all();
        $this->assertEqualsCanonicalizing([$open[0]->id, $open[1]->id], $ids);
    }

    public function test_pending_new_towers_show_their_name_and_region(): void
    {
        $operator = Operator::query()->create(['name' => 'Telesom', 'category' => 'telecom', 'color' => '#0F766E']);
        $other = Region::query()->create(['name_en' => 'Togdheer', 'name_so' => 'Togdheer']);

        foreach ([[$this->region, 'Berbera New'], [$other, 'Burco New']] as [$region, $name]) {
            InspectorApprovals::submitTowerCreate($this->admin, ['name' => $name, 'region_id' => (string) $region->id, 'operator_id' => $operator->id]);
        }

        $report = ReportCatalog::find('governance.pending');
        $result = app(ReportQuery::class)->run($report, $this->admin, ['region_id' => $this->region->id]);

        $this->assertSame(['Berbera New'], array_column($result->rows, 'tower'));
        $this->assertSame(['Sahil'], array_column($result->rows, 'region'));
    }

    public function test_bad_dates_in_a_url_do_not_crash_the_page(): void
    {
        foreach (['abc', '2026-02-31', ['x']] as $bad) {
            $this->actingAs($this->admin)->get(route('complaints.index', ['from' => $bad, 'to' => $bad]))->assertOk();
            $this->actingAs($this->admin)->get(route('audit-logs.index', ['from' => $bad, 'to' => $bad]))->assertOk();
            $this->actingAs($this->admin)->get(route('frequencies.registry', ['receipt_month' => $bad]))->assertOk();

            foreach (collect(ReportCatalog::groupedFor($this->admin))->flatten() as $report) {
                $this->actingAs($this->admin)
                    ->get(route('reports.show', ['report' => $report->key, 'from' => $bad, 'to' => $bad, 'month' => $bad]))
                    ->assertOk();
            }
        }
    }

    public function test_officer_decision_survives_reassignment_and_is_backfilled(): void
    {
        $outcome = fn (SiteApplication $file) => $file->approvalSignatories()[0]['outcome'];
        $file = new SiteApplication(['status' => SiteApplication::STATUS_ASSIGNED, 'officer_decision' => 'reject', 'officer_reviewed_at' => now()]);
        $this->assertSame(__('app.applications.reject'), $outcome($file));

        $migration = require database_path('migrations/2026_12_30_090000_add_officer_decision_to_site_applications.php');
        $this->seed(DatabaseSeeder::class);
        $real = DB::table('site_applications')->whereNotNull('officer_reviewed_at')->orderBy('id')->pluck('officer_decision', 'id');
        $this->assertContains('reject', $real);
        $this->assertContains('approve', $real);

        $migration->down();
        $migration->up();
        $this->assertEquals($real, DB::table('site_applications')->whereNotNull('officer_reviewed_at')->orderBy('id')->pluck('officer_decision', 'id'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function complaint(array $attributes = []): Complaint
    {
        return Complaint::query()->create([
            'reference_number' => uniqid('C-'),
            'region_id' => $this->region->id,
            'complaint_type' => Complaint::TYPES[0],
            'description' => 'Test',
            'status' => Complaint::STATUS_SUBMITTED,
            'priority' => Complaint::PRIORITY_MEDIUM,
            ...$attributes,
        ]);
    }
}
