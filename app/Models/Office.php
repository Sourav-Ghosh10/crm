<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Office extends Model
{
    protected $fillable = [
        'name',
        'code',
        'location',
        'email',
        'phone',
        'address',
        'client_prefix',
        'project_prefix',
        'invoice_prefix',
        'client_seq',
        'project_seq',
        'invoice_seq',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'client_seq' => 'integer',
        'project_seq' => 'integer',
        'invoice_seq' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function users()
    {
        return $this->hasMany(User::class, 'office_id');
    }

    public function clients()
    {
        return $this->hasMany(Client::class, 'office_id');
    }

    public function projects()
    {
        return $this->hasMany(Project::class, 'office_id');
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'office_id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'office_id');
    }

    public function tasks()
    {
        return $this->hasMany(Task::class, 'office_id');
    }

    public function callLogs()
    {
        return $this->hasMany(CallLog::class, 'office_id');
    }

    public function chatRooms()
    {
        return $this->hasMany(ChatRoom::class, 'office_id');
    }

    public function setting()
    {
        return $this->hasOne(Setting::class, 'office_id');
    }

    /**
     * Return the default/Head Office ID.
     */
    public static function defaultId(): ?int
    {
        return static::where('code', 'HO')->value('id')
            ?? static::orderBy('id')->value('id');
    }

    /**
     * Atomically generate the next client number for this office.
     */
    public function nextClientNumber(): string
    {
        return DB::transaction(function () {
            $office = static::where('id', $this->id)->lockForUpdate()->firstOrFail();
            $office->increment('client_seq');
            $seq = $office->client_seq;
            $this->client_seq = $seq;

            $prefix = strtoupper($office->client_prefix ?: 'CLT');
            $code = strtoupper($office->code);

            return "{$code}-{$prefix}-" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        });
    }

    /**
     * Atomically generate the next project customer ID for this office.
     */
    public function nextProjectCustomerId(): string
    {
        return DB::transaction(function () {
            $office = static::where('id', $this->id)->lockForUpdate()->firstOrFail();
            $office->increment('project_seq');
            $seq = $office->project_seq;
            $this->project_seq = $seq;

            $prefix = strtoupper($office->project_prefix ?: 'CUST');
            $code = strtoupper($office->code);

            return "{$code}-{$prefix}-" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        });
    }

    /**
     * Atomically generate the next invoice sequence and formatted number for this office.
     *
     * @return array{seq: int, number: string}
     */
    public function nextInvoiceSequenceAndNumber(?string $date = null): array
    {
        return DB::transaction(function () use ($date) {
            $office = static::where('id', $this->id)->lockForUpdate()->firstOrFail();
            $office->increment('invoice_seq');
            $seq = $office->invoice_seq;
            $this->invoice_seq = $seq;

            $prefix = strtoupper($office->invoice_prefix ?: 'CI');
            $code = strtoupper($office->code);
            $datePart = $date ? Carbon::parse($date)->format('mdy') : now()->format('mdy');

            return [
                'seq' => $seq,
                'number' => "{$code}-{$prefix}-{$datePart}-" . str_pad((string) $seq, 3, '0', STR_PAD_LEFT),
            ];
        });
    }
}
