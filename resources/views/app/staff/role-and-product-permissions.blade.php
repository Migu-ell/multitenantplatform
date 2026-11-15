<div x-data="{ role: @js(old('role', $member->role ?? '')) }">
    <x-select
        label="Role"
        name="role"
        :options="['cashier' => 'Cashier', 'technician' => 'Technician', 'inventory_clerk' => 'Inventory Clerk']"
        :value="$member->role ?? ''"
        placeholder="Select staff role"
        x-model="role"
        required
    />

    <fieldset x-cloak x-show="role === 'inventory_clerk'" :disabled="role !== 'inventory_clerk'"
        @disabled(old('role', $member->role ?? '') !== 'inventory_clerk')
        class="min-w-0 space-y-1 border-t border-slate-200 pt-3">
        <legend class="pr-2 text-sm font-semibold text-slate-900">Product permissions</legend>

        @foreach ([
            'can_create_products' => ['Add products', 'Create product drafts. With Manage pricing enabled, the clerk can add products ready for sale.'],
            'can_manage_pricing' => ['Manage pricing', 'Set costs and selling prices. Existing drafts still need the shop administrator to activate them.'],
        ] as $permission => [$label, $description])
            <input type="hidden" name="{{ $permission }}" value="0">
            <label for="{{ $permission }}" class="flex min-h-11 cursor-pointer items-start gap-3 py-2 text-sm">
                <input id="{{ $permission }}" type="checkbox" name="{{ $permission }}" value="1"
                    @checked(in_array(old($permission, $member?->{$permission} ?? false), [true, 1, '1'], true))
                    aria-labelledby="{{ $permission }}-label"
                    aria-describedby="{{ $permission }}-help{{ $errors->has($permission) ? ' '.$permission.'-error' : '' }}"
                    @if ($errors->has($permission)) aria-invalid="true" @endif
                    class="mt-0.5 size-4 shrink-0 rounded border-slate-400 text-teal-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">
                <span>
                    <span id="{{ $permission }}-label" class="block font-medium text-slate-900">{{ $label }}</span>
                    <span id="{{ $permission }}-help" class="block leading-5 text-slate-600">{{ $description }}</span>
                </span>
            </label>
            @error($permission)
                <p id="{{ $permission }}-error" class="form-error">{{ $message }}</p>
            @enderror
        @endforeach
    </fieldset>
</div>
