<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\Auditable;
use App\Traits\BelongsToOffice;

class Project extends Model
{
    use HasFactory, SoftDeletes, Auditable, BelongsToOffice;

    protected $table = 'codec_projects';

    protected $fillable = [
        'office_id',
        'customer_id',
        'project_name',
        'client_name',
        'client_email',
        'client_phone',
        'customer_alt_phone',
        'customer_company',
        'client_address',
        'client_gst',
        'base_amount',
        'tax_rate',
        'tax_name',
        'total_amount',
        'project_currency',
        'status',
    ];

    public $timestamps = false; // Using custom created_at with default current_timestamp()

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function payments()
    {
        return $this->hasMany(Payment::class, 'project_id');
    }

    public function projectAmounts()
    {
        return $this->hasMany(ProjectAmount::class, 'project_id');
    }

    public function crmDetails()
    {
        return $this->hasOne(CrmProject::class, 'project_id');
    }

    public function assignees()
    {
        return $this->belongsToMany(User::class, 'project_assignments', 'project_id', 'user_id')->withTimestamps();
    }

    public function dailyUpdates()
    {
        return $this->hasMany(ProjectDailyUpdate::class, 'project_id');
    }

    public function activities()
    {
        return $this->hasMany(ProjectActivity::class, 'project_id');
    }

    public function enhancements()
    {
        return $this->hasMany(ProjectEnhancement::class, 'project_id');
    }

    public function todos()
    {
        return $this->hasMany(ProjectTodo::class, 'project_id')->orderBy('created_at', 'desc');
    }

    public function messages()
    {
        return $this->hasMany(ProjectMessage::class, 'project_id');
    }

    public function attachments()
    {
        return $this->hasMany(ProjectAttachment::class, 'project_id')->orderBy('created_at', 'desc');
    }

    protected static function booted()
    {
        static::creating(function ($project) {
            if (empty($project->customer_id)) {
                $officeId = $project->office_id
                    ?? (auth()->check() ? auth()->user()->effectiveOfficeId() : null)
                    ?? Office::defaultId();

                $office = $officeId ? Office::find($officeId) : null;
                if ($office) {
                    $project->office_id = $office->id;
                    $project->customer_id = $office->nextProjectCustomerId();
                } else {
                    $lastProject = static::orderBy('id', 'desc')->first();
                    $nextId = $lastProject ? $lastProject->id + 1 : 1;
                    $project->customer_id = 'CUST-' . str_pad($nextId, 4, '0', STR_PAD_LEFT);
                }
            }
        });
    }
}
