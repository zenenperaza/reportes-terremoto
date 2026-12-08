<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Traits\HasRoles;
use Spatie\Permission\Models\Role as SpatieRole;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, HasRoles, Notifiable, SoftDeletes;

    protected static function booted(): void
    {
        static::saved(function (User $user): void {
            $rolesTable = config('permission.table_names.roles', 'roles');

            if ($user->role && Schema::hasTable($rolesTable)) {
                $user->syncRoles([$user->role]);
            }

            if ($user->user_group_id && Schema::hasTable('user_group_user')) {
                $user->userGroups()->syncWithoutDetaching([$user->user_group_id]);
            }
        });
    }

    public const ROLE_LABELS = [
        'reporter' => 'Registrador',
        'coordinator' => 'Coordinador',
        'admin' => 'Administrador',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'user_group_id',
        'email',
        'profile_photo_path',
        'password',
        'role',
        'countrywide_access',
        'is_active',
        'can_mark_reported',
        'requires_two_factor',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'can_mark_reported' => 'boolean',
            'countrywide_access' => 'boolean',
            'requires_two_factor' => 'boolean',
        ];
    }

    public function reports()
    {
        return $this->hasMany(Report::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function userGroup()
    {
        return $this->belongsTo(UserGroup::class);
    }

    public function userGroups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, 'user_group_user')->withTimestamps();
    }

    public function getProfilePhotoUrlAttribute(): string
    {
        if ($this->profile_photo_path && is_file(public_path($this->profile_photo_path))) {
            return asset($this->profile_photo_path).'?v='.(@filemtime(public_path($this->profile_photo_path)) ?: 1);
        }

        return asset('assets/images/users/user-dummy-img.jpg');
    }

    public function beneficiaries()
    {
        return $this->hasManyThrough(Beneficiary::class, Report::class);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function assignedStates()
    {
        return $this->belongsToMany(State::class, 'state_user');
    }

    public function assignedMunicipalities()
    {
        return $this->belongsToMany(Municipality::class, 'municipality_user');
    }

    public function projects()
    {
        return $this->belongsToMany(Proyecto::class, 'proyecto_user')->withTimestamps();
    }

    public function constrainVisibleReports(Builder $query): Builder
    {
        if ($this->isAdministrator()) {
            return $query;
        }

        if (in_array($this->role, ['reporter', 'coordinator'], true)) {
            return $query->whereIn('user_id', $this->visibleGroupUserIds());
        }

        if ($this->countrywide_access) {
            return $query;
        }

        $stateIds = $this->assignedStates()->pluck('states.id');
        $municipalityIds = $this->assignedMunicipalities()->pluck('municipalities.id');

        if ($stateIds->isEmpty() && $municipalityIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $locations) use ($stateIds, $municipalityIds): void {
            $locations->whereIn('state_id', $stateIds)
                ->orWhereIn('municipality_id', $municipalityIds);
        });
    }

    public function canViewReport(Report $report): bool
    {
        if ($this->isAdministrator()) {
            return true;
        }

        if (in_array($this->role, ['reporter', 'coordinator'], true)) {
            return $this->visibleGroupUserIds()->contains($report->user_id);
        }

        if ($this->countrywide_access) {
            return true;
        }

        $hasAssignments = $this->assignedStates()->exists() || $this->assignedMunicipalities()->exists();
        if (! $hasAssignments) {
            return false;
        }

        return (
            $this->assignedStates()->whereKey($report->state_id)->exists()
            || $this->assignedMunicipalities()->whereKey($report->municipality_id)->exists()
        );
    }

    public function canManageGroupReport(Report $report): bool
    {
        if ($this->isAdministrator()) {
            return true;
        }

        if ($report->user_id === $this->id) {
            return true;
        }

        if ($this->role !== 'coordinator') {
            return false;
        }

        return $this->editableGroupUserIds()->contains($report->user_id);
    }

    public function canAccessLocation(int $stateId, int $municipalityId): bool
    {
        if ($this->isAdministrator() || $this->countrywide_access) {
            return true;
        }

        $this->loadMissing(['assignedStates:id', 'assignedMunicipalities:id']);

        return $this->assignedStates->contains('id', $stateId)
            || $this->assignedMunicipalities->contains('id', $municipalityId);
    }

    public function isCoordinator(): bool
    {
        return $this->hasSystemPermission('coordinar registros')
            || in_array($this->role, ['coordinator', 'admin'], true);
    }

    public function isAdministrator(): bool
    {
        return $this->hasSystemPermission('administrar sistema') || $this->role === 'admin';
    }

    /** Full Excel columns do not grant administrator status or a wider record scope. */
    public function canExportBeneficiaryPersonalData(): bool
    {
        return $this->isAdministrator() || ($this->isCoordinator() && $this->can('exportar registros excel'));
    }

    public function canMarkAsReported(): bool
    {
        return (bool) $this->can_mark_reported;
    }

    public function activeNotificationGroupIds(): array
    {
        if (! Schema::hasTable('user_group_user')) {
            return $this->user_group_id && $this->userGroup?->is_active ? [(int) $this->user_group_id] : [];
        }

        return $this->userGroups()->where('user_groups.is_active', true)->pluck('user_groups.id')
            ->map(fn ($id) => (int) $id)->all();
    }

    /** Authors shared by the current user's active groups, including self. */
    public function visibleGroupUserIds()
    {
        if (! Schema::hasTable('user_group_user')) {
            if (! $this->user_group_id || ! $this->userGroup?->is_active) {
                return collect([$this->id]);
            }

            return User::query()
                ->where('user_group_id', $this->user_group_id)
                ->pluck('id')
                ->push($this->id)
                ->unique();
        }

        $activeGroupIds = $this->userGroups()
            ->where('user_groups.is_active', true)
            ->pluck('user_groups.id');

        if ($activeGroupIds->isEmpty()) {
            return collect([$this->id]);
        }

        return User::query()
            ->whereHas('userGroups', fn (Builder $groups) => $groups
                ->whereIn('user_groups.id', $activeGroupIds)
                ->where('user_groups.is_active', true))
            ->pluck('id')
            ->push($this->id)
            ->unique();
    }

    /** Authors shared through an active group with cross-editing enabled, including self. */
    public function editableGroupUserIds()
    {
        if (! Schema::hasTable('user_group_user')) {
            if (! $this->user_group_id || ! $this->userGroup?->is_active || ! $this->userGroup?->allow_member_editing) {
                return collect([$this->id]);
            }

            return User::query()
                ->where('user_group_id', $this->user_group_id)
                ->pluck('id')
                ->push($this->id)
                ->unique();
        }

        $editableGroupIds = $this->userGroups()
            ->where('user_groups.is_active', true)
            ->where('user_groups.allow_member_editing', true)
            ->pluck('user_groups.id');

        if ($editableGroupIds->isEmpty()) {
            return collect([$this->id]);
        }

        return User::query()
            ->whereHas('userGroups', fn (Builder $groups) => $groups
                ->whereIn('user_groups.id', $editableGroupIds)
                ->where('user_groups.is_active', true)
                ->where('user_groups.allow_member_editing', true))
            ->pluck('id')
            ->push($this->id)
            ->unique();
    }

    /** @return array<string, string> */
    public static function roleLabels(): array
    {
        if (! Schema::hasTable(config('permission.table_names.roles', 'roles'))) {
            return self::ROLE_LABELS;
        }

        return SpatieRole::query()
            ->where('guard_name', 'web')
            ->orderBy('name')
            ->pluck('name')
            ->mapWithKeys(fn (string $role): array => [
                $role => self::ROLE_LABELS[$role] ?? str($role)->headline()->toString(),
            ])->all();
    }

    private function hasSystemPermission(string $permission): bool
    {
        $permissionsTable = config('permission.table_names.permissions', 'permissions');

        return Schema::hasTable($permissionsTable) && $this->hasPermissionTo($permission);
    }
}
