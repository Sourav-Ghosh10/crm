<?php

namespace App\Http\Controllers;

use App\Models\Office;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class OfficeController extends Controller
{
    public function index()
    {
        $offices = Office::withCount(['users', 'clients', 'projects', 'invoices'])
            ->orderBy('id')
            ->get();

        return view('offices.index', compact('offices'));
    }

    public function create()
    {
        return view('offices.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:20', 'alpha_dash', 'unique:offices,code'],
            'location' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
            'client_prefix' => ['nullable', 'string', 'max:20', 'alpha_dash'],
            'project_prefix' => ['nullable', 'string', 'max:20', 'alpha_dash'],
            'invoice_prefix' => ['nullable', 'string', 'max:20', 'alpha_dash'],
            'is_active' => ['nullable', 'boolean'],
            'admin_name' => ['nullable', 'string', 'max:255', 'required_with:admin_email'],
            'admin_email' => ['nullable', 'email', 'max:255', 'unique:users,email'],
            'admin_password' => ['nullable', 'string', 'min:6', 'required_with:admin_email'],
        ]);

        DB::transaction(function () use ($validated, $request) {
            $office = Office::create([
                'name' => $validated['name'],
                'code' => strtoupper($validated['code']),
                'location' => $validated['location'] ?? null,
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'client_prefix' => strtoupper($validated['client_prefix'] ?? 'CLT'),
                'project_prefix' => strtoupper($validated['project_prefix'] ?? 'CUST'),
                'invoice_prefix' => strtoupper($validated['invoice_prefix'] ?? 'CI'),
                'is_active' => $request->boolean('is_active', true),
            ]);

            Setting::create([
                'office_id' => $office->id,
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
            ]);

            if (!empty($validated['admin_email'])) {
                $adminUser = User::create([
                    'office_id' => $office->id,
                    'name' => $validated['admin_name'],
                    'email' => $validated['admin_email'],
                    'password' => Hash::make($validated['admin_password']),
                    'role' => 'office-admin',
                    'is_development_team' => false,
                ]);

                if ($roleId = Role::where('name', 'office-admin')->value('id')) {
                    $adminUser->roles()->syncWithoutDetaching([$roleId]);
                }
            }
        });

        return redirect()->route('offices.index')
            ->with('success', 'Office created successfully.');
    }

    public function edit(Office $office)
    {
        return view('offices.edit', compact('office'));
    }

    public function update(Request $request, Office $office)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:20', 'alpha_dash', Rule::unique('offices', 'code')->ignore($office->id)],
            'location' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
            'client_prefix' => ['nullable', 'string', 'max:20', 'alpha_dash'],
            'project_prefix' => ['nullable', 'string', 'max:20', 'alpha_dash'],
            'invoice_prefix' => ['nullable', 'string', 'max:20', 'alpha_dash'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $office->update([
            'name' => $validated['name'],
            'code' => strtoupper($validated['code']),
            'location' => $validated['location'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'client_prefix' => strtoupper($validated['client_prefix'] ?? $office->client_prefix ?? 'CLT'),
            'project_prefix' => strtoupper($validated['project_prefix'] ?? $office->project_prefix ?? 'CUST'),
            'invoice_prefix' => strtoupper($validated['invoice_prefix'] ?? $office->invoice_prefix ?? 'CI'),
            'is_active' => $request->boolean('is_active'),
        ]);

        return redirect()->route('offices.index')
            ->with('success', 'Office updated successfully.');
    }

    public function destroy(Office $office)
    {
        if (strtoupper($office->code) === 'HO' || $office->id === 1) {
            return redirect()->route('offices.index')
                ->with('error', 'The primary Head Office cannot be deleted.');
        }

        if ($office->users()->exists() || $office->clients()->exists() || $office->projects()->exists() || $office->invoices()->exists()) {
            return redirect()->route('offices.index')
                ->with('error', 'Cannot delete an office that still has linked users, clients, projects, or invoices.');
        }

        if ((int) session('active_office_id') === (int) $office->id) {
            session()->forget('active_office_id');
        }

        $office->delete();

        return redirect()->route('offices.index')
            ->with('success', 'Office deleted successfully.');
    }

    public function switchOffice(Request $request)
    {
        $officeId = $request->input('office_id');

        if (empty($officeId) || $officeId === 'all') {
            session()->forget('active_office_id');
            return back()->with('success', 'Switched to All Offices (Global View).');
        }

        $office = Office::findOrFail((int) $officeId);
        session(['active_office_id' => $office->id]);

        return back()->with('success', "Switched context to {$office->name} ({$office->code}).");
    }
}
