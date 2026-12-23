<?php

namespace App\Http\Controllers;

use App\Models\Office;
use App\Models\User;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /**
     * Display a listing of users.
     */
    public function index(Request $request)
    {
        $search = $request->get('search', '');

        $users = User::with(['office', 'roles'])
            ->forOffice()
            ->when($search, function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return view('users.index', compact('users', 'search'));
    }

    /**
     * Show the form for creating a new user.
     */
    public function create()
    {
        $currentUser = auth()->user();
        $roles = $currentUser->isSuperAdmin()
            ? Role::all()
            : Role::where('name', '!=', 'super-admin')->get();

        $offices = $currentUser->isSuperAdmin()
            ? Office::active()->orderBy('id')->get()
            : collect();

        return view('users.create', compact('roles', 'offices'));
    }

    /**
     * Store a newly created user.
     */
    public function store(Request $request)
    {
        $currentUser = auth()->user();

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'role' => ['required', Rule::exists('roles', 'name')],
            'office_id' => ['nullable', 'exists:offices,id'],
            'is_development_team' => ['nullable', 'boolean'],
        ]);

        if (!$currentUser->isSuperAdmin() && $request->role === 'super-admin') {
            abort(403, 'Only Super Admin can assign the super-admin role.');
        }

        $officeId = $currentUser->isSuperAdmin()
            ? ($request->role === 'super-admin' ? null : ($request->input('office_id') ?: $currentUser->effectiveOfficeId() ?: Office::defaultId()))
            : $currentUser->effectiveOfficeId();

        $user = User::create([
            'office_id' => $officeId,
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'is_development_team' => $request->boolean('is_development_team'),
        ]);
        
        // Also attach the role relation
        $dbRole = Role::where('name', $request->role)->first();
        if ($dbRole) {
            $user->roles()->attach($dbRole->id);
        }

        return redirect()->route('users.index')->with('success', 'User created successfully.');
    }

    /**
     * Display the specified user.
     */
    public function show(User $user)
    {
        if (!auth()->user()->canAccessOffice($user->office_id)) {
            abort(403, 'Unauthorized access to user from another office.');
        }

        return view('users.show', compact('user'));
    }

    /**
     * Show the form for editing the specified user.
     */
    public function edit(User $user)
    {
        $currentUser = auth()->user();
        if (!$currentUser->canAccessOffice($user->office_id)) {
            abort(403, 'Unauthorized access to user from another office.');
        }

        $roles = $currentUser->isSuperAdmin()
            ? Role::all()
            : Role::where('name', '!=', 'super-admin')->get();

        $offices = $currentUser->isSuperAdmin()
            ? Office::active()->orderBy('id')->get()
            : collect();

        return view('users.edit', compact('user', 'roles', 'offices'));
    }

    /**
     * Update the specified user.
     */
    public function update(Request $request, User $user)
    {
        $currentUser = auth()->user();
        if (!$currentUser->canAccessOffice($user->office_id)) {
            abort(403, 'Unauthorized access to user from another office.');
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'role' => ['required', Rule::exists('roles', 'name')],
            'office_id' => ['nullable', 'exists:offices,id'],
            'is_development_team' => ['nullable', 'boolean'],
        ]);

        if (!$currentUser->isSuperAdmin() && $request->role === 'super-admin') {
            abort(403, 'Only Super Admin can assign the super-admin role.');
        }

        $officeId = $currentUser->isSuperAdmin()
            ? ($request->role === 'super-admin' ? null : ($request->input('office_id') ?: $user->office_id ?: Office::defaultId()))
            : $user->office_id;

        $user->update([
            'office_id' => $officeId,
            'name' => $request->name,
            'email' => $request->email,
            'role' => $request->role,
            'is_development_team' => $request->boolean('is_development_team'),
        ]);
        
        // Sync the role relation
        $dbRole = Role::where('name', $request->role)->first();
        if ($dbRole) {
            $user->roles()->sync([$dbRole->id]);
        }

        if ($request->filled('password')) {
            $request->validate([
                'password' => ['string', 'min:8', 'confirmed'],
            ]);
            $user->update([
                'password' => Hash::make($request->password),
            ]);
        }

        return redirect()->route('users.index')->with('success', 'User updated successfully.');
    }

    /**
     * Remove the specified user.
     */
    public function destroy(User $user)
    {
        if (!auth()->user()->canAccessOffice($user->office_id)) {
            abort(403, 'Unauthorized access to user from another office.');
        }

        if ($user->id === auth()->id()) {
            return redirect()->route('users.index')->with('error', 'You cannot delete your own account.');
        }

        $user->delete();

        return redirect()->route('users.index')->with('success', 'User deleted successfully.');
    }
}
