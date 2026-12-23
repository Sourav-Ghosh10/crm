<x-app-layout>
    <div class="py-6 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
            <div>
                <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Offices & Companies</h1>
                <p class="text-sm text-gray-500 dark:text-slate-400 mt-1">
                    Manage office locations, per-office numbering prefixes, and view record counts per branch.
                </p>
            </div>
            <a href="{{ route('offices.create') }}"
                class="inline-flex items-center gap-2 px-4 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-xl shadow-sm transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                </svg>
                Add Office
            </a>
        </div>

        @if(session('success'))
            <div class="mb-4 p-4 rounded-xl bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800 text-emerald-700 dark:text-emerald-300 text-sm">
                {{ session('success') }}
            </div>
        @endif

        @if(session('error'))
            <div class="mb-4 p-4 rounded-xl bg-rose-50 dark:bg-rose-900/30 border border-rose-200 dark:border-rose-800 text-rose-700 dark:text-rose-300 text-sm">
                {{ session('error') }}
            </div>
        @endif

        <div class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-gray-100 dark:border-slate-700 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 dark:divide-slate-700">
                    <thead class="bg-gray-50 dark:bg-slate-900/50">
                        <tr>
                            <th class="px-5 py-3.5 text-left text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wider">Office</th>
                            <th class="px-5 py-3.5 text-left text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wider">Location & Contact</th>
                            <th class="px-5 py-3.5 text-left text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wider">Numbering Prefixes</th>
                            <th class="px-5 py-3.5 text-left text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wider">Records</th>
                            <th class="px-5 py-3.5 text-left text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wider">Status</th>
                            <th class="px-5 py-3.5 text-right text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase tracking-wider">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-slate-700">
                        @forelse($offices as $office)
                            <tr class="hover:bg-gray-50/70 dark:hover:bg-slate-700/30 transition">
                                <td class="px-5 py-4">
                                    <div class="flex items-center gap-3">
                                        <span class="inline-flex items-center justify-center px-2.5 py-1 rounded-lg text-xs font-bold bg-indigo-50 dark:bg-indigo-900/40 text-indigo-600 dark:text-indigo-300 border border-indigo-100 dark:border-indigo-800">
                                            {{ $office->code }}
                                        </span>
                                        <div>
                                            <div class="font-semibold text-gray-900 dark:text-white">{{ $office->name }}</div>
                                            <div class="text-xs text-gray-400">ID #{{ $office->id }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-5 py-4 text-sm text-gray-600 dark:text-slate-300">
                                    <div>{{ $office->location ?: '—' }}</div>
                                    <div class="text-xs text-gray-400 mt-0.5">
                                        {{ $office->email ?: 'No email' }} · {{ $office->phone ?: 'No phone' }}
                                    </div>
                                </td>
                                <td class="px-5 py-4 text-xs text-gray-600 dark:text-slate-300 space-y-1">
                                    <div>Client: <span class="font-mono font-semibold">{{ $office->code }}-{{ $office->client_prefix }}-{{ str_pad((string) ($office->client_seq + 1), 4, '0', STR_PAD_LEFT) }}</span></div>
                                    <div>Project: <span class="font-mono font-semibold">{{ $office->code }}-{{ $office->project_prefix }}-{{ str_pad((string) ($office->project_seq + 1), 4, '0', STR_PAD_LEFT) }}</span></div>
                                    <div>Invoice: <span class="font-mono font-semibold">{{ $office->code }}-{{ $office->invoice_prefix }}-MMDDYY-{{ str_pad((string) ($office->invoice_seq + 1), 3, '0', STR_PAD_LEFT) }}</span></div>
                                </td>
                                <td class="px-5 py-4 text-xs text-gray-600 dark:text-slate-300">
                                    <div class="grid grid-cols-2 gap-x-4 gap-y-1">
                                        <span>Staff: <strong>{{ $office->users_count }}</strong></span>
                                        <span>Clients: <strong>{{ $office->clients_count }}</strong></span>
                                        <span>Projects: <strong>{{ $office->projects_count }}</strong></span>
                                        <span>Invoices: <strong>{{ $office->invoices_count }}</strong></span>
                                    </div>
                                </td>
                                <td class="px-5 py-4">
                                    @if($office->is_active)
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-400">Active</span>
                                    @else
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300">Inactive</span>
                                    @endif
                                </td>
                                <td class="px-5 py-4 text-right text-sm">
                                    <div class="inline-flex items-center gap-2">
                                        <form method="POST" action="{{ route('offices.switch') }}">
                                            @csrf
                                            <input type="hidden" name="office_id" value="{{ $office->id }}">
                                            <button type="submit"
                                                class="px-2.5 py-1.5 text-xs font-medium rounded-lg bg-slate-100 hover:bg-slate-200 dark:bg-slate-700 dark:hover:bg-slate-600 text-gray-700 dark:text-slate-200 transition">
                                                Switch To
                                            </button>
                                        </form>
                                        <a href="{{ route('offices.edit', $office) }}"
                                            class="px-2.5 py-1.5 text-xs font-medium rounded-lg bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-900/30 dark:hover:bg-indigo-900/50 text-indigo-600 dark:text-indigo-300 transition">
                                            Edit
                                        </a>
                                        @if(strtoupper($office->code) !== 'HO' && $office->id !== 1)
                                            <form method="POST" action="{{ route('offices.destroy', $office) }}"
                                                onsubmit="return confirm('Delete this office?');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit"
                                                    class="px-2.5 py-1.5 text-xs font-medium rounded-lg bg-rose-50 hover:bg-rose-100 dark:bg-rose-900/30 dark:hover:bg-rose-900/50 text-rose-600 dark:text-rose-300 transition">
                                                    Delete
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-8 text-center text-sm text-gray-500 dark:text-slate-400">
                                    No offices configured yet.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
