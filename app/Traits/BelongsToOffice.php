<?php

namespace App\Traits;

use App\Models\Office;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

trait BelongsToOffice
{
    public static function bootBelongsToOffice(): void
    {
        static::creating(function ($model) {
            if (empty($model->office_id)) {
                $user = Auth::user();
                $officeId = $user && method_exists($user, 'effectiveOfficeId')
                    ? $user->effectiveOfficeId()
                    : null;

                $model->office_id = $officeId ?? Office::defaultId();
            }
        });
    }

    public function office()
    {
        return $this->belongsTo(Office::class, 'office_id');
    }

    /**
     * Scope a query to the given office ID, or to the authenticated user's effective office.
     */
    public function scopeForOffice(Builder $query, ?int $officeId = null): Builder
    {
        if ($officeId === null && Auth::check()) {
            $user = Auth::user();
            if (method_exists($user, 'effectiveOfficeId')) {
                $officeId = $user->effectiveOfficeId();
            }
        }

        if ($officeId !== null) {
            return $query->where($this->getTable() . '.office_id', $officeId);
        }

        return $query;
    }
}
