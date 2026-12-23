<?php

namespace Database\Seeders;

use App\Models\Office;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class MultiOfficeSeeder extends Seeder
{
    public function run(): void
    {
        $superAdminRoleId = Role::where('name', 'super-admin')->value('id');
        $officeAdminRoleId = Role::where('name', 'office-admin')->value('id');

        // 1. Super Admin (Global Access, office_id = NULL)
        $superAdmin = User::updateOrCreate(
            ['email' => 'superadmin@gmail.com'],
            [
                'office_id' => null,
                'name' => 'Super Admin',
                'password' => Hash::make('password'),
                'role' => 'super-admin',
                'is_development_team' => false,
                'email_verified_at' => now(),
            ]
        );
        if ($superAdminRoleId) {
            $superAdmin->roles()->sync([$superAdminRoleId]);
        }

        // 2. Offices (HO + 3 additional dummy offices) & their separate Office Admins
        $officesData = [
            [
                'code' => 'HO',
                'name' => 'Head Office (Codec IT)',
                'location' => 'Kolkata, WB',
                'email' => 'ho@codecit.com',
                'phone' => '022-46635616',
                'address' => 'Mani Casadona, Plot No. IIF/04, Newtown, Kolkata, West Bengal 700156',
                'admin_name' => 'Office 1 Admin',
                'admin_email' => 'office1admin@gmail.com',
                'admin_password' => 'Office1@123',
            ],
            [
                'code' => 'OFF2',
                'name' => 'Office 2 - Mumbai',
                'location' => 'Mumbai, MH',
                'email' => 'mumbai@codecit.com',
                'phone' => '022-40002222',
                'address' => 'Andheri East, Mumbai, Maharashtra 400069',
                'admin_name' => 'Office 2 Admin',
                'admin_email' => 'office2admin@gmail.com',
                'admin_password' => 'Office2@123',
            ],
            [
                'code' => 'OFF3',
                'name' => 'Office 3 - Delhi',
                'location' => 'New Delhi, DL',
                'email' => 'delhi@codecit.com',
                'phone' => '011-40003333',
                'address' => 'Connaught Place, New Delhi 110001',
                'admin_name' => 'Office 3 Admin',
                'admin_email' => 'office3admin@gmail.com',
                'admin_password' => 'Office3@123',
            ],
            [
                'code' => 'OFF4',
                'name' => 'Office 4 - Bengaluru',
                'location' => 'Bengaluru, KA',
                'email' => 'bengaluru@codecit.com',
                'phone' => '080-40004444',
                'address' => 'Koramangala 4th Block, Bengaluru, Karnataka 560034',
                'admin_name' => 'Office 4 Admin',
                'admin_email' => 'office4admin@gmail.com',
                'admin_password' => 'Office4@123',
            ],
        ];

        foreach ($officesData as $data) {
            $office = Office::firstOrCreate(
                ['code' => $data['code']],
                [
                    'name' => $data['name'],
                    'location' => $data['location'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'address' => $data['address'],
                    'client_prefix' => 'CLT',
                    'project_prefix' => 'CUST',
                    'invoice_prefix' => 'CI',
                    'is_active' => true,
                ]
            );

            Setting::firstOrCreate(
                ['office_id' => $office->id],
                [
                    'company_name' => $office->name,
                    'company_address' => $office->address ?? $office->location ?? '',
                    'company_mobile' => $office->phone ?? '',
                    'company_email' => $office->email ?? '',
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
                ]
            );

            $admin = User::updateOrCreate(
                ['email' => $data['admin_email']],
                [
                    'office_id' => $office->id,
                    'name' => $data['admin_name'],
                    'password' => Hash::make($data['admin_password']),
                    'role' => 'office-admin',
                    'is_development_team' => false,
                    'email_verified_at' => now(),
                ]
            );

            if ($officeAdminRoleId) {
                $admin->roles()->sync([$officeAdminRoleId]);
            }
        }
    }
}
