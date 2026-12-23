<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Office;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ClientController extends Controller
{
    /**
     * Display a listing of clients.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $isManagement = $user->isManagement();
        $search = $request->input('search', '');
        $status = $request->input('status', '');
        $filter = $request->input('filter', '');
        $assignedTo = $request->input('assigned_to', '');
        $dateFrom = $request->input('date_from', '');
        $dateTo = $request->input('date_to', '');

        $clients = $this->buildFilteredClientsQuery($request, $user, $isManagement)
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $statuses = Client::getStatuses();
        $agents = $isManagement ? $this->getAssignableFilterUsers() : collect();

        return view('clients.index', compact(
            'clients',
            'search',
            'status',
            'statuses',
            'filter',
            'assignedTo',
            'dateFrom',
            'dateTo',
            'agents',
            'isManagement'
        ));
    }

    /**
     * Show the form for creating a new client.
     */
    public function create()
    {
        $user = Auth::user();
        $statuses = Client::getStatuses();
        
        // Get agents list based on user role
        if ($user->isAgent()) {
            // Agents can only assign to themselves
            $agents = collect([$user]);
        } else {
            // Admin, Manager and Team Lead can assign to any agent in the active office
            $agents = User::forOffice()
                ->whereIn('role', [
                    User::ROLE_ADMIN,
                    'office-admin',
                    User::ROLE_MANAGER,
                    User::ROLE_TEAM_LEAD,
                    User::ROLE_AGENT,
                    User::ROLE_BEADER
                ])->get();
        }
        
        return view('clients.create', compact('statuses', 'agents', 'user'));
    }

    /**
     * Store a newly created client.
     */
    public function store(Request $request)
    {
        $user = Auth::user();
        
        $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'status' => ['required', 'in:' . implode(',', array_keys(Client::getStatuses()))],
        ]);

        $targetOfficeId = $user->effectiveOfficeId() ?? Office::defaultId();

        // Check for duplicate phone or email within the same office
        $existingClient = Client::where('office_id', $targetOfficeId)
            ->where(function ($q) use ($request) {
                $q->where('phone', $request->phone)
                    ->when($request->filled('email'), function ($sub) use ($request) {
                        $sub->orWhere('email', $request->email);
                    });
            })
            ->first();

        if ($existingClient) {
            return back()->with('error', 'A client with this phone or email already exists in this office.')->withInput();
        }

        // Generate atomic per-office customer number
        $office = Office::findOrFail($targetOfficeId);
        $customerNumber = $office->nextClientNumber();

        // Determine agent_id - always default to logged in user
        $agentId = $request->agent_id;
        if (!$agentId || empty($agentId)) {
            // Default to current logged in user
            $agentId = $user->id;
        }

        Client::create([
            'office_id' => $targetOfficeId,
            'customer_number' => $customerNumber,
            'full_name' => $request->full_name,
            'phone' => $request->phone,
            'alternate_phone' => $request->alternate_phone,
            'email' => $request->email,
            'company_name' => $request->company_name,
            'tags' => $request->tags,
            'status' => $request->status,
            'agent_id' => $agentId,
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
        ]);

        return redirect()->route('clients.index')->with('success', 'Client created successfully.');
    }

    /**
     * Display the specified client.
     */
    public function show(Client $client)
    {
        if (!Auth::user()->canAccessOffice($client->office_id)) {
            abort(403, 'Unauthorized access to client.');
        }

        if (Auth::user()->isAgent() && $client->agent_id !== Auth::id()) {
            abort(403, 'Unauthorized access to client.');
        }

        $client->load(['agent', 'creator', 'updater']);
        
        return view('clients.show', compact('client'));
    }

    /**
     * Show the form for editing the specified client.
     */
    public function edit(Client $client)
    {
        if (!Auth::user()->canAccessOffice($client->office_id)) {
            abort(403, 'Unauthorized access to client.');
        }

        if (Auth::user()->isAgent() && $client->agent_id !== Auth::id()) {
            abort(403, 'Unauthorized access to client.');
        }

        $user = Auth::user();
        $statuses = Client::getStatuses();
        
        // Get agents list based on user role
        if ($user->isAgent()) {
            // Agents can only assign to themselves
            $agents = collect([$user]);
        } else {
            // Admin, Manager and Team Lead can assign to any agent in the client's office
            $agents = User::forOffice($client->office_id)
                ->whereIn('role', [
                    User::ROLE_ADMIN,
                    'office-admin',
                    User::ROLE_MANAGER,
                    User::ROLE_TEAM_LEAD,
                    User::ROLE_AGENT,
                    User::ROLE_BEADER
                ])->get();
        }
        
        return view('clients.edit', compact('client', 'statuses', 'agents'));
    }

    /**
     * Update the specified client.
     */
    public function update(Request $request, Client $client)
    {
        if (!Auth::user()->canAccessOffice($client->office_id)) {
            abort(403, 'Unauthorized access to client.');
        }

        if (Auth::user()->isAgent() && $client->agent_id !== Auth::id()) {
            abort(403, 'Unauthorized access to client.');
        }

        $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'status' => ['required', 'in:' . implode(',', array_keys(Client::getStatuses()))],
        ]);

        // Check for duplicate phone within the same office (excluding current client)
        $existingClient = Client::where('office_id', $client->office_id)
            ->where('phone', $request->phone)
            ->where('id', '!=', $client->id)
            ->first();

        if ($existingClient) {
            return back()->with('error', 'A client with this phone already exists in this office.')->withInput();
        }

        // Determine agent_id - always default to current user if not provided
        $agentId = $request->agent_id;
        if (!$agentId || empty($agentId)) {
            $agentId = Auth::id();
        }

        $client->update([
            'full_name' => $request->full_name,
            'phone' => $request->phone,
            'alternate_phone' => $request->alternate_phone,
            'email' => $request->email,
            'company_name' => $request->company_name,
            'tags' => $request->tags,
            'status' => $request->status,
            'agent_id' => $agentId,
            'updated_by' => Auth::id(),
        ]);

        return redirect()->route('clients.index')->with('success', 'Client updated successfully.');
    }

    /**
     * Remove the specified client.
     */
    public function destroy(Client $client)
    {
        if (!Auth::user()->canAccessOffice($client->office_id)) {
            abort(403, 'Unauthorized access to client.');
        }

        if (Auth::user()->isAgent() && $client->agent_id !== Auth::id()) {
            abort(403, 'Unauthorized access to client.');
        }

        $client->delete();

        return redirect()->route('clients.index')->with('success', 'Client deleted successfully.');
    }

    /**
     * AJAX Search for clients
     */
    public function search(Request $request)
    {
        $user = Auth::user();
        $isManagement = $user->isManagement();

        $clients = $this->buildFilteredClientsQuery($request, $user, $isManagement)
            ->latest()
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'clients' => $clients,
            'count' => $clients->count()
        ]);
    }

    /**
     * Build the shared filtered query for clients index and AJAX search.
     */
    protected function buildFilteredClientsQuery(Request $request, User $user, bool $isManagement)
    {
        $search = trim((string) $request->input('search', ''));
        $status = (string) $request->input('status', '');
        $filter = (string) $request->input('filter', '');
        $assignedTo = (string) $request->input('assigned_to', '');
        $dateFrom = (string) $request->input('date_from', '');
        $dateTo = (string) $request->input('date_to', '');

        $validDateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ? $dateFrom : null;
        $validDateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : null;

        return Client::with(['agent', 'creator'])
            ->forOffice()
            ->when($filter === 'deleted' && $isManagement, function ($query) {
                return $query->onlyTrashed();
            })
            ->when($filter === 'active', function ($query) {
                return $query->whereIn('status', ['New', 'Follow-up', 'In Progress']);
            })
            ->when(!$isManagement, function ($query) use ($user) {
                return $query->where('agent_id', $user->id);
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('full_name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('phone', 'like', "%{$search}%")
                      ->orWhere('customer_number', 'like', "%{$search}%")
                      ->orWhere('company_name', 'like', "%{$search}%");
                });
            })
            ->when($status !== '', function ($query) use ($status) {
                $query->where('status', $status);
            })
            ->when($isManagement && $assignedTo !== '', function ($query) use ($assignedTo) {
                if ($assignedTo === 'unassigned') {
                    return $query->whereNull('agent_id');
                }
                return $query->where('agent_id', (int) $assignedTo);
            })
            ->when($validDateFrom, function ($query) use ($validDateFrom) {
                return $query->whereDate('created_at', '>=', $validDateFrom);
            })
            ->when($validDateTo, function ($query) use ($validDateTo) {
                return $query->whereDate('created_at', '<=', $validDateTo);
            });
    }

    /**
     * Get users available for the Assigned To filter dropdown.
     */
    protected function getAssignableFilterUsers()
    {
        $assignedIds = Client::withTrashed()
            ->forOffice()
            ->whereNotNull('agent_id')
            ->distinct()
            ->pluck('agent_id');

        return User::forOffice()
            ->where(function ($query) use ($assignedIds) {
                $query->where('is_development_team', false);
                if ($assignedIds->isNotEmpty()) {
                    $query->orWhereIn('id', $assignedIds);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Restore the specified soft-deleted client.
     */
    public function restore(Request $request, $id)
    {
        $user = Auth::user();
        if (!$user->isManagement()) {
            abort(403, 'Unauthorized access.');
        }

        $client = Client::onlyTrashed()->findOrFail($id);
        if (!$user->canAccessOffice($client->office_id)) {
            abort(403, 'Unauthorized access to client.');
        }
        $client->restore();

        return redirect()->route('clients.index')->with('success', 'Client restored successfully.');
    }

    /**
     * Permanently delete the specified soft-deleted client.
     */
    public function forceDelete(Request $request, $id)
    {
        $user = Auth::user();
        if (!$user->isManagement()) {
            abort(403, 'Unauthorized access.');
        }

        $client = Client::onlyTrashed()->findOrFail($id);
        if (!$user->canAccessOffice($client->office_id)) {
            abort(403, 'Unauthorized access to client.');
        }
        $client->forceDelete();

        return redirect()->route('clients.index')->with('success', 'Client permanently deleted successfully.');
    }
}
