<?php

namespace App\Models;

use App\Traits\BelongsToOffice;
use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    use BelongsToOffice;

    protected $fillable = [
        'office_id',
        'user_id',
        'activity_description',
        'ip_address',
        'user_agent',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
