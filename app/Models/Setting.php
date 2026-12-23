<?php

namespace App\Models;

use App\Traits\BelongsToOffice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class Setting extends Model
{
    use BelongsToOffice;

    protected $table = 'codec_settings';

    protected $fillable = [
        'office_id',
        'company_name',
        'company_address',
        'company_gst',
        'company_mobile',
        'company_email',
        'company_website',
        'upi_id',
        'bank_name',
        'bank_account',
        'bank_ifsc',
        'bank_branch',
        'available_currencies',
        'available_taxes',
        'currency_conversion_rates',
        'default_notes',
        'default_terms',
    ];

    protected $casts = [
        'available_currencies'      => 'array',
        'available_taxes'           => 'array',
        'currency_conversion_rates' => 'array',
    ];

    /**
     * Retrieve settings for the given office (or current effective office), or return defaults.
     */
    public static function forOffice(?int $officeId = null): self
    {
        $targetOfficeId = $officeId
            ?? (Auth::check() ? Auth::user()->effectiveOfficeId() : null)
            ?? Office::defaultId();

        $setting = $targetOfficeId
            ? self::where('office_id', $targetOfficeId)->first()
            : self::first();

        if (!$setting) {
            $office = $targetOfficeId ? Office::find($targetOfficeId) : null;

            $setting = new self([
                'office_id'            => $targetOfficeId,
                'company_name'         => $office->name ?? 'Codec IT',
                'company_address'      => $office->address ?? 'Mani Casadona, Plot No. IIF/04, Newtown, Kolkata, West Bengal 700156',
                'company_gst'          => '',
                'company_mobile'       => $office->phone ?? '022-46635616',
                'company_email'        => $office->email ?? 'info@codecit.com',
                'company_website'      => 'www.codecit.com',
                'upi_id'               => '',
                'bank_name'            => '',
                'bank_account'         => '',
                'bank_ifsc'            => '',
                'bank_branch'          => '',
                'available_currencies' => [
                    ['symbol' => '₹', 'name' => 'INR'],
                    ['symbol' => '$', 'name' => 'USD'],
                    ['symbol' => '€', 'name' => 'EUR'],
                ],
                'available_taxes' => [
                    ['name' => 'GST', 'rate' => 18],
                    ['name' => 'VAT', 'rate' => 5],
                ],
                'currency_conversion_rates' => [
                    ['currency' => 'USD', 'rate' => 83.50],
                    ['currency' => 'EUR', 'rate' => 90.00],
                    ['currency' => 'GBP', 'rate' => 105.00],
                ],
                'default_notes' => 'Thank you for the Business!',
                'default_terms' => "1. All invoices are payable within 15 days from the date of invoice.\n2. Please include invoice number in your payment reference.",
            ]);
        }

        return $setting;
    }

    /**
     * Retrieve the settings row for the active office, or return defaults if none exists.
     */
    public static function getConfig(): self
    {
        return self::forOffice();
    }
}
