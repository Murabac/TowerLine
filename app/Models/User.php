<?php

namespace App\Models;

use App\Support\Permissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** Columns that point at users.id. Deleting a user linked here would cascade or blank the record. */
    private const RECORD_LINKS = [
        'audit_logs' => ['user_id'],
        'approval_requests' => ['submitted_by', 'reviewed_by'],
        'build_approval_letters' => ['issued_by'],
        'frequency_allocation_letters' => ['issued_by'],
        'frequency_renewal_receipts' => ['issued_by'],
        'inspections' => ['inspector_id'],
        'site_applications' => ['assigned_to', 'assigned_by', 'site_visited_by', 'officer_reviewed_by', 'director_reviewed_by', 'dg_reviewed_by'],
        'complaints' => ['created_by', 'assigned_to'],
        'complaint_updates' => ['user_id'],
    ];

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'role_id',
        'region_id',
        'operator_id',
        'signature_path',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'deactivated_at' => 'datetime',
        ];
    }

    /**
     * Accounts that may sign in and be picked for work (not deactivated).
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('deactivated_at'));
    }

    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    /**
     * @return array<string, int> table.column => count, only non-zero
     */
    public function linkedRecordCounts(): array
    {
        $counts = [];

        foreach (self::RECORD_LINKS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                $count = DB::table($table)->where($column, $this->id)->count();

                if ($count > 0) {
                    $counts[$table.'.'.$column] = $count;
                }
            }
        }

        return $counts;
    }

    public function deactivate(): void
    {
        $this->forceFill([
            'deactivated_at' => now(),
            'password' => Str::password(40),
            'remember_token' => Str::random(60),
        ])->save();

        $this->forgetSessions();
    }

    public function forgetSessions(): void
    {
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $this->id)->delete();
        }
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function regions(): BelongsToMany
    {
        return $this->belongsToMany(Region::class)->withTimestamps();
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(Operator::class);
    }

    public function roleRecord(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(Inspection::class, 'inspector_id');
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isLastActiveAdmin(): bool
    {
        return $this->isAdmin()
            && ! $this->isDeactivated()
            && self::query()->active()->where('role', 'admin')->count() <= 1;
    }

    public function isOperationsManager(): bool
    {
        return $this->role === 'operations_manager';
    }

    public function isInspector(): bool
    {
        return $this->role === 'inspector';
    }

    public function hasSavedSignature(): bool
    {
        return \App\Support\UserSignature::exists($this->signature_path);
    }

    public function isOperatorViewer(): bool
    {
        return $this->role === Role::KEY_OPERATOR_VIEWER;
    }

    public function managesSiteApplications(): bool
    {
        return $this->canTask('applications.assign')
            || in_array($this->role, [
                Role::KEY_ADMIN,
                Role::KEY_SECTION_HEAD,
                Role::KEY_DEPARTMENT_DIRECTOR,
                Role::KEY_DIRECTOR_GENERAL,
            ], true);
    }

    public function hasFullRegionAccess(): bool
    {
        return ! $this->requiresRegions() && ! $this->isOperatorViewer();
    }

    public function requiresRegions(): bool
    {
        return (bool) ($this->roleRecord?->requires_regions ?? $this->isInspector());
    }

    public function canTask(string $task): bool
    {
        return Permissions::roleCan($this->role, $task);
    }

    /**
     * Admins hand out any role. Anyone else only roles that give no more access than they have.
     */
    public function canGrantRole(string $roleKey): bool
    {
        return $this->isAdmin() || (
            $roleKey !== Role::KEY_ADMIN
            && $this->hasFullRegionAccess()
            && array_diff(Permissions::tasksForRole($roleKey), Permissions::tasksForRole($this->role)) === []
        );
    }

    public function canAnyTask(string ...$tasks): bool
    {
        foreach ($tasks as $task) {
            if ($this->canTask($task)) {
                return true;
            }
        }

        return false;
    }

    public function canAccessGroup(string $group): bool
    {
        $tasks = Permissions::TASK_GROUPS[$group] ?? [];

        return $tasks !== [] && $this->canAnyTask(...$tasks);
    }

    /**
     * @return list<int>
     */
    public function regionIds(): array
    {
        return $this->regions->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function coversRegion(?int $regionId): bool
    {
        if ($this->hasFullRegionAccess()) {
            return true;
        }

        if (! $this->requiresRegions() || $regionId === null) {
            return false;
        }

        return in_array($regionId, $this->regionIds(), true);
    }

    public function syncInspectorRegions(array $regionIds): void
    {
        $ids = collect($regionIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();

        $this->regions()->sync($ids->all());
        $this->forceFill(['region_id' => $ids->first()])->saveQuietly();
        $this->unsetRelation('regions');
    }

    /**
     * Whether this user's own edits skip the approval queue.
     *
     * @param  string  $approveTask  towers.approve or inspections.approve
     */
    public function publishesDirectly(string $approveTask): bool
    {
        return $this->canTask('approvals.review') && $this->canTask($approveTask);
    }

    /**
     * The Director of Telecom completes the details of towers confirmed from an
     * existing-tower registration; those edits are saved straight away.
     */
    public function completesExistingTower(Tower $tower): bool
    {
        return $tower->registered_existing
            && $this->canTask('towers.complete_existing')
            && $this->hasFullRegionAccess();
    }

    public function homeRouteName(): string
    {
        if (in_array($this->role, [
            Role::KEY_SECTION_HEAD,
            Role::KEY_ASSIGNED_OFFICER,
            Role::KEY_REGIONAL_COORDINATOR,
            Role::KEY_DEPARTMENT_DIRECTOR,
            Role::KEY_DIRECTOR_GENERAL,
        ], true)) {
            return 'applications.index';
        }

        if ($this->role === Role::KEY_COMPLAINTS_OFFICER) {
            return 'complaints.index';
        }

        if ($this->isOperatorViewer()) {
            return $this->canTask('complaints.view') ? 'complaints.index' : 'map';
        }

        return $this->hasFullRegionAccess() ? 'dashboard' : 'map';
    }

    public function assignRole(Role|string $role): void
    {
        $record = $role instanceof Role
            ? $role
            : Role::query()->where('key', $role)->firstOrFail();

        $this->forceFill([
            'role' => $record->key,
            'role_id' => $record->id,
        ])->save();

        $this->setRelation('roleRecord', $record);
    }

    public function roleLabel(): string
    {
        $key = 'app.roles.'.$this->role;

        if (trans()->has($key)) {
            return __($key);
        }

        return $this->roleRecord?->name ?? $this->role;
    }
}
