<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Traits\HasPermissions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasPermissions;

    /**
     * Role constants (legacy support)
     */
    public const ROLE_ADMIN = 'Admin';
    public const ROLE_MANAGER = 'Manager';
    public const ROLE_TEAM_LEAD = 'Team Lead';
    public const ROLE_AGENT = 'Agent';
    public const ROLE_BEADER = 'Beader';
    public const ROLE_BUSINESS_ANALYTICS = 'Business Analytics';

    /**
     * Available roles (legacy support)
     */
    public static function getRoles(): array
    {
        return [
            self::ROLE_ADMIN => 'Administrator',
            self::ROLE_MANAGER => 'Manager',
            self::ROLE_TEAM_LEAD => 'Team Lead',
            self::ROLE_AGENT => 'Agent',
            self::ROLE_BEADER => 'Beader',
            self::ROLE_BUSINESS_ANALYTICS => 'Business Analytics',
        ];
    }

    protected $fillable = [
        'office_id',
        'name',
        'email',
        'password',
        'role',
        'is_development_team',
        'fcm_token',
    ];

    public function office()
    {
        return $this->belongsTo(Office::class, 'office_id');
    }

    public function scopeForOffice($query, ?int $officeId = null)
    {
        if ($officeId === null && auth()->check()) {
            $officeId = auth()->user()->effectiveOfficeId();
        }

        if ($officeId !== null) {
            return $query->where($this->getTable() . '.office_id', $officeId);
        }

        return $query;
    }

    /**
     * Check if user is Super Admin (global access across all offices).
     */
    public function isSuperAdmin(): bool
    {
        return $this->roles->contains('name', 'super-admin') || $this->role === 'super-admin';
    }

    /**
     * Check if user is an Office Admin (full admin within their assigned office).
     */
    public function isOfficeAdmin(): bool
    {
        if ($this->isSuperAdmin()) {
            return false;
        }

        return $this->roles->contains('name', 'office-admin')
            || $this->role === 'office-admin'
            || ($this->role === self::ROLE_ADMIN && $this->office_id !== null);
    }

    /**
     * Resolve the active office ID for the user (null = Global / All Offices for Super Admin).
     */
    public function effectiveOfficeId(): ?int
    {
        if ($this->isSuperAdmin()) {
            $sessionOfficeId = session('active_office_id');
            return $sessionOfficeId ? (int) $sessionOfficeId : null;
        }

        return $this->office_id ? (int) $this->office_id : Office::defaultId();
    }

    /**
     * Check if user is allowed to access a record belonging to the given office ID.
     */
    public function canAccessOffice(?int $officeId): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($officeId === null) {
            return false;
        }

        return (int) $this->effectiveOfficeId() === (int) $officeId;
    }

    public function clients()
    {
        return $this->hasMany(Client::class, 'agent_id');
    }

    /**
     * Check if user is Admin / Office Admin / Super Admin
     */
    public function isAdmin(): bool
    {
        return $this->isSuperAdmin() || $this->isOfficeAdmin() || $this->role === self::ROLE_ADMIN;
    }

    /**
     * Check if user is Manager
     */
    public function isManager(): bool
    {
        return $this->hasRole('manager') || $this->role === self::ROLE_MANAGER;
    }

    /**
     * Check if user is Business Analytics
     */
    public function isBusinessAnalytics(): bool
    {
        return $this->hasRole('business-analytics') || $this->role === self::ROLE_BUSINESS_ANALYTICS;
    }

    /**
     * Check if user is in Development Team
     */
    public function isDevelopmentTeam(): bool
    {
        return (bool) $this->is_development_team;
    }

    /**
     * Check if user can access the Clients section (Admins + non-development Sales Team).
     */
    public function canAccessClientsSection(): bool
    {
        return $this->isAdmin() || !$this->isDevelopmentTeam();
    }

    /**
     * Check if user can access the Project Management section (Admins + Development Team).
     */
    public function canAccessProjectManagementSection(): bool
    {
        return $this->isAdmin() || $this->isDevelopmentTeam();
    }

    /**
     * Check if user is Agent
     */
    public function isAgent(): bool
    {
        if ($this->isAdmin() || $this->isManager() || $this->isTeamLead() || $this->hasRole('project-manager') || $this->isBusinessAnalytics() || $this->isDevelopmentTeam()) {
            return false;
        }
        return $this->hasRole('agent') || $this->role === self::ROLE_AGENT || $this->role === self::ROLE_BEADER;
    }

    /**
     * Check if user is Team Lead
     */
    public function isTeamLead(): bool
    {
        return $this->hasRole('team-lead') || $this->role === self::ROLE_TEAM_LEAD;
    }

    /**
     * Check if user is Beader
     */
    public function isBeader(): bool
    {
        return $this->role === self::ROLE_BEADER;
    }

    /**
     * Check if user has a specific role
     */
    public function hasRole(string $role): bool
    {
        $normalized = match ($role) {
            'Admin', 'Administrator' => 'super-admin',
            'Manager' => 'manager',
            'Team Lead' => 'team-lead',
            'Agent' => 'agent',
            'Beader' => 'agent',
            'Business Analytics', 'business-analytics', 'Business Analyst', 'business-analyst' => 'business-analytics',
            default => $role
        };
        return $this->roles->contains('name', $normalized) || ($this->role === $role) || ($this->role === $normalized);
    }

    /**
     * Check if user has any of the given roles
     */
    public function hasAnyRole(array $roles): bool
    {
        foreach ($roles as $r) {
            if ($this->hasRole($r)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if user has at least Admin, Manager, Team Lead or Supervisor role
     */
    public function isManagement(): bool
    {
        return $this->isAdmin() || $this->isManager() || $this->isTeamLead() || $this->hasRole('supervisor');
    }

    /**
     * Check if user can access the Projects section.
     */
    public function canAccessProjects(): bool
    {
        return $this->hasPermissionTo('projects.view') || $this->isAdmin() || $this->isManager() || $this->isBusinessAnalytics();
    }

    /**
     * Check if user can access the Users section.
     */
    public function canManageUsers(): bool
    {
        return $this->hasPermissionTo('users.view') || $this->isAdmin() || $this->isManager() || $this->hasRole('project-manager');
    }

    /**
     * Get role label
     */
    public function getRoleLabelAttribute(): string
    {
        $dbRole = $this->roles()->orderBy('hierarchy_level', 'asc')->first();
        if ($dbRole) {
            return $dbRole->display_name;
        }
        return self::getRoles()[$this->role] ?? $this->role;
    }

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
            'is_development_team' => 'boolean',
        ];
    }

    public function chatRooms()
    {
        return $this->belongsToMany(ChatRoom::class, 'chat_room_members', 'user_id', 'chat_room_id')
            ->withPivot('last_read_at');
    }

    public function fcmTokens()
    {
        return $this->hasMany(FcmToken::class);
    }
}
