<?php

namespace Tests\Feature;

use App\Http\Requests\StoreInspectionRequest;
use App\Models\ApprovalRequest;
use App\Models\BuildApprovalLetter;
use App\Models\FrequencyAllocation;
use App\Models\FrequencyRenewalReceipt;
use App\Models\Inspection;
use App\Models\License;
use App\Models\MinistrySetting;
use App\Models\Operator;
use App\Models\Region;
use App\Models\Role;
use App\Models\Tower;
use App\Models\User;
use App\Support\InspectorApprovals;
use App\Support\Permissions;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Official records must survive user removal, stale approvals, double clicks and custom roles.
 */
class RecordSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Region $region;

    private Operator $operator;

    private Tower $tower;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->region = Region::query()->create(['name_en' => 'Sahil', 'name_so' => 'Saaxil']);
        $this->operator = Operator::query()->create(['name' => 'Telesom', 'category' => 'telecom', 'color' => '#0F766E']);
        $this->tower = Tower::query()->create([
            'name' => 'BER-SAH-001',
            'latitude' => 10.43,
            'longitude' => 45.01,
            'region_id' => $this->region->id,
            'city' => 'Berbera',
            'operator_id' => $this->operator->id,
            'type' => 'monopole',
            'height_m' => 40,
            'capacity' => '4g',
            'signal_radius_m' => 12000,
            'status' => 'active',
            'health_status' => 'unknown',
        ]);
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_removing_a_user_with_records_deactivates_them_and_keeps_the_records(): void
    {
        $inspector = User::factory()->create(['role' => 'inspector']);
        $this->tower->inspections()->create(['inspector_id' => $inspector->id, 'inspected_at' => now(), 'photos' => []]);
        InspectorApprovals::submitTowerUpdate($inspector, $this->tower, ['height_m' => 50]);
        $unused = User::factory()->create(['role' => 'inspector']);

        $this->actingAs($this->admin)->delete(route('users.destroy', $inspector))
            ->assertSessionHas('status', __('app.users.deactivated_notice'));
        $this->actingAs($this->admin)->delete(route('users.destroy', $unused))
            ->assertSessionHas('status', __('app.users.deleted'));

        $this->assertTrue($inspector->fresh()->isDeactivated());
        $this->assertSame(1, Inspection::query()->count());
        $this->assertSame(1, ApprovalRequest::query()->count());
        $this->assertNull($unused->fresh());
    }

    public function test_only_admins_can_grant_admin_or_touch_admin_accounts(): void
    {
        $manager = $this->userWithTasks(['users.manage']);
        $asAdmin = fn (User $user) => ['name' => $user->name, 'email' => $user->email, 'role' => 'admin'];

        $this->actingAs($manager)->get(route('users.edit', $manager))->assertOk()->assertDontSee('value="admin"', false);
        $this->actingAs($manager)->put(route('users.update', $manager), $asAdmin($manager))->assertSessionHasErrors('role');
        $this->actingAs($manager)
            ->post(route('users.store'), ['name' => 'X', 'email' => 'x@example.com', 'password' => 'password', 'role' => 'admin'])
            ->assertSessionHasErrors('role');
        $this->actingAs($manager)->put(route('users.update', $this->admin), $asAdmin($this->admin))->assertForbidden();
        $this->actingAs($manager)->delete(route('users.destroy', $this->admin))->assertForbidden();

        $this->assertSame(1, User::query()->where('role', 'admin')->count());
    }

    public function test_nobody_can_hand_out_more_access_than_they_have(): void
    {
        $manager = $this->userWithTasks(['users.manage', 'roles.manage', 'towers.view']);
        $dg = User::factory()->create(['role' => 'director_general']);
        $viewer = $this->userWithTasks(['towers.view']);
        $as = fn (User $user, string $role) => ['name' => $user->name, 'email' => $user->email, 'role' => $role];

        $this->actingAs($manager)->put(route('users.update', $manager), $as($manager, 'director_general'))->assertSessionHasErrors('role');
        $this->actingAs($manager)->put(route('users.update', $dg), $as($dg, $viewer->role))->assertForbidden();
        $this->actingAs($manager)->put(route('users.update', $viewer), $as($viewer, $manager->role))->assertSessionHasNoErrors();

        $this->actingAs($manager)->get(route('roles.create'))->assertOk()
            ->assertSee('value="towers.view"', false)->assertDontSee('value="applications.grant"', false);
        $this->actingAs($manager)
            ->post(route('roles.store'), ['name' => 'Big role', 'tasks' => ['applications.grant']])
            ->assertSessionHasErrors('tasks.0');
        $this->actingAs($manager)->get(route('roles.edit', Role::query()->where('key', 'admin')->first()))->assertForbidden();
        $this->actingAs($this->admin)
            ->post(route('roles.store'), ['name' => 'Big role', 'tasks' => ['applications.grant']])
            ->assertSessionHasNoErrors();
    }

    public function test_the_last_active_admin_cannot_be_demoted(): void
    {
        $demote = ['name' => $this->admin->name, 'email' => $this->admin->email, 'role' => 'operations_manager'];
        User::factory()->create(['role' => 'admin', 'deactivated_at' => now()]);

        $this->actingAs($this->admin)->put(route('users.update', $this->admin), $demote)->assertSessionHasErrors('role');

        User::factory()->create(['role' => 'admin']);
        $this->actingAs($this->admin)->put(route('users.update', $this->admin), $demote)->assertSessionHasNoErrors();
        $this->assertSame('operations_manager', $this->admin->fresh()->role);
    }

    public function test_each_write_permission_only_opens_its_own_action(): void
    {
        $license = License::query()->create([
            'tower_id' => $this->tower->id,
            'operator_id' => $this->operator->id,
            'license_type' => 'A',
            'issued_at' => now(),
            'expires_at' => now()->addYear(),
            'documents' => [],
        ]);
        $actions = [
            'towers.create' => fn (User $user) => $user->can('create', Tower::class),
            'towers.update' => fn (User $user) => $user->can('update', $this->tower),
            'inspections.create' => fn (User $user) => $user->can('create', [Inspection::class, $this->tower]),
            'licenses.create' => fn (User $user) => $user->can('create', License::class),
            'licenses.update' => fn (User $user) => $user->can('update', $license),
            'letters.create' => fn (User $user) => $user->can('create', [BuildApprovalLetter::class, $this->tower]),
        ];

        foreach ([...array_keys($actions), 'frequencies.renew'] as $granted) {
            $user = $this->userWithTasks(['towers.view', $granted]);

            foreach ($actions as $task => $allowed) {
                $this->assertSame($task === $granted, $allowed($user), "{$granted} vs {$task}");
            }
        }

        $this->assertFalse($this->userWithTasks(['reports.view'])->can('view', $this->tower));
    }

    public function test_approving_needs_the_permission_for_that_kind_of_submission(): void
    {
        $inspector = User::factory()->create(['role' => 'inspector']);
        $towerEdit = InspectorApprovals::submitTowerUpdate($inspector, $this->tower, ['height_m' => 50]);
        $visit = InspectorApprovals::submitInspection($inspector, $this->tower, ['notes' => 'ok']);

        $reviewer = $this->userWithTasks(['towers.view', 'approvals.review', 'inspections.approve']);

        $this->assertTrue($reviewer->can('review', $visit));
        $this->assertFalse($reviewer->can('review', $towerEdit));
        $this->assertFalse($reviewer->publishesDirectly('towers.approve'));
    }

    public function test_approving_an_older_request_keeps_newer_edits(): void
    {
        $live = $this->tower->only(['city', 'height_m', 'nearest_school_m', 'latitude']);
        // Form input arrives as strings; 0 is a real answer, not "unchanged".
        $request = InspectorApprovals::submitTowerUpdate($this->admin, $this->tower, [
            ...$live, 'latitude' => '10.43', 'height_m' => '55', 'nearest_school_m' => '0',
        ]);
        $this->tower->update(['city' => 'New City', 'latitude' => 10.5]);

        $this->assertCount(2, InspectorApprovals::diffLines($request));
        InspectorApprovals::approve($request, $this->admin);

        $tower = $this->tower->fresh();
        $this->assertSame('New City', $tower->city);
        $this->assertSame(10.5, $tower->latitude);
        $this->assertSame(55.0, $tower->height_m);
        $this->assertSame(0, $tower->nearest_school_m);
    }

    public function test_a_request_can_only_be_decided_once(): void
    {
        $request = InspectorApprovals::submitTowerCreate($this->admin, $this->tower->only([
            'latitude', 'longitude', 'region_id', 'city', 'operator_id', 'type', 'height_m', 'capacity', 'signal_radius_m', 'status', 'health_status',
        ]));
        $stale = ApprovalRequest::query()->findOrFail($request->id);
        InspectorApprovals::approve($request, $this->admin);

        foreach ([
            fn () => InspectorApprovals::approve($stale, $this->admin),
            fn () => InspectorApprovals::reject($stale, $this->admin, 'no'),
        ] as $decideAgain) {
            try {
                $decideAgain();
                $this->fail('A decided request was decided again.');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
        }

        $this->assertSame(2, Tower::query()->count());
        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $request->fresh()->status);
    }

    public function test_renewing_twice_issues_one_receipt(): void
    {
        MinistrySetting::query()->create([
            'approval_director_name' => 'Director',
            'approval_director_title_so' => 'Agaasime',
            'approval_director_title_en' => 'Director',
        ]);
        $allocation = FrequencyAllocation::query()->create([
            'operator_id' => $this->operator->id,
            'band_label' => '1800 MHz',
            'frequency_range' => '1710–1785 MHz',
            'issued_at' => now()->subYear(),
            'expires_at' => now()->addDays(5),
        ]);

        $this->actingAs($this->admin)->post(route('frequencies.renew', $allocation));
        $renewal = $allocation->renewals()->firstOrFail();
        $this->actingAs($this->admin)->post(route('frequencies.renew', $allocation))
            ->assertRedirect(route('frequencies.show', $renewal))
            ->assertSessionHas('status', __('app.frequencies.already_renewed'));

        $this->assertSame(1, FrequencyRenewalReceipt::query()->count());
        $this->actingAs($this->admin)->get(route('frequencies.show', $allocation))
            ->assertDontSee(route('frequencies.renew', $allocation), false);
    }

    public function test_server_upload_limits_cover_the_largest_form(): void
    {
        $ini = parse_ini_file(base_path('docker/php/conf.d/99-towerline.ini'));
        $photos = 0;

        foreach ((new StoreInspectionRequest)->rules() as $field => $rules) {
            if (str_starts_with($field, 'photos.') && ! str_ends_with($field, '.*')) {
                $photos += (int) str_replace('max:', '', end($rules));
            }
        }

        $this->assertSame(32, $photos);
        $this->assertGreaterThanOrEqual($photos, (int) $ini['max_file_uploads']);
        $this->assertGreaterThan($photos * 5, (int) $ini['post_max_size']);
        $this->assertGreaterThanOrEqual(10, (int) $ini['upload_max_filesize']);
    }

    /**
     * @param  list<string>  $tasks
     */
    private function userWithTasks(array $tasks): User
    {
        $key = 'custom-'.uniqid();
        $role = Role::query()->create(['key' => $key, 'name' => $key, 'is_system' => false, 'requires_regions' => false]);
        Permissions::syncRoleTasks($key, $tasks);

        return User::factory()->create(['role' => $key, 'role_id' => $role->id]);
    }
}
