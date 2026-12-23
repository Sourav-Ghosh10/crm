<x-app-layout>
    <div class="py-6 px-4 sm:px-6 lg:px-8 max-w-4xl mx-auto">
        <div class="mb-6 flex items-center justify-between">
            <div>
                <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Add New Office</h1>
                <p class="text-sm text-gray-500 dark:text-slate-400 mt-1">Create a new office branch with separate numbering and an optional Office Admin login.</p>
            </div>
            <a href="{{ route('offices.index') }}" class="text-sm text-gray-600 dark:text-slate-300 hover:underline">Back to Offices</a>
        </div>

        <form method="POST" action="{{ route('offices.store') }}" class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-gray-100 dark:border-slate-700 p-6 space-y-6">
            @csrf

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Office Name *</label>
                    <input type="text" name="name" value="{{ old('name') }}" required placeholder="e.g. Office 2 - Mumbai"
                        class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm">
                    @error('name') <p class="text-xs text-rose-500 mt-1">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Office Code *</label>
                    <input type="text" name="code" value="{{ old('code') }}" required placeholder="e.g. OFF2"
                        class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm uppercase">
                    @error('code') <p class="text-xs text-rose-500 mt-1">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Location / City</label>
                    <input type="text" name="location" value="{{ old('location') }}" placeholder="e.g. Mumbai, MH"
                        class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm">
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Phone</label>
                    <input type="text" name="phone" value="{{ old('phone') }}"
                        class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm">
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Email</label>
                    <input type="email" name="email" value="{{ old('email') }}"
                        class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm">
                </div>

                <div class="flex items-center pt-6">
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-slate-300">
                        <input type="checkbox" name="is_active" value="1" checked class="rounded border-gray-300 text-indigo-600">
                        Active Office
                    </label>
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Full Address</label>
                    <textarea name="address" rows="2" class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm">{{ old('address') }}</textarea>
                </div>
            </div>

            <div class="border-t border-gray-100 dark:border-slate-700 pt-5">
                <h2 class="text-sm font-semibold text-gray-800 dark:text-slate-200 mb-3">Numbering Prefixes</h2>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Client Prefix</label>
                        <input type="text" name="client_prefix" value="{{ old('client_prefix', 'CLT') }}"
                            class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm uppercase">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Project Prefix</label>
                        <input type="text" name="project_prefix" value="{{ old('project_prefix', 'CUST') }}"
                            class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm uppercase">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Invoice Prefix</label>
                        <input type="text" name="invoice_prefix" value="{{ old('invoice_prefix', 'CI') }}"
                            class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm uppercase">
                    </div>
                </div>
            </div>

            <div class="border-t border-gray-100 dark:border-slate-700 pt-5">
                <h2 class="text-sm font-semibold text-gray-800 dark:text-slate-200 mb-1">Optional: Create Office Admin Account</h2>
                <p class="text-xs text-gray-500 dark:text-slate-400 mb-3">Leave blank if you want to create the Office Admin later under Users.</p>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Admin Name</label>
                        <input type="text" name="admin_name" value="{{ old('admin_name') }}"
                            class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Admin Email</label>
                        <input type="email" name="admin_email" value="{{ old('admin_email') }}"
                            class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm">
                        @error('admin_email') <p class="text-xs text-rose-500 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-slate-400 mb-1">Admin Password</label>
                        <input type="password" name="admin_password"
                            class="w-full rounded-xl border-gray-300 dark:border-slate-600 dark:bg-slate-700 dark:text-white text-sm">
                    </div>
                </div>
            </div>

            <div class="flex justify-end gap-3 pt-2">
                <a href="{{ route('offices.index') }}" class="px-4 py-2 rounded-xl border border-gray-200 dark:border-slate-600 text-sm text-gray-700 dark:text-slate-300">Cancel</a>
                <button type="submit" class="px-5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium">Create Office</button>
            </div>
        </form>
    </div>
</x-app-layout>
