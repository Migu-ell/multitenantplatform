@php
    $tenantPollingId = (string) $tenant->getTenantKey();
    $provisioningPolling = [
        'endpoint' => route('admin.tenants.provisioning-snapshot'),
        'initialUpdatedAt' => now()->toISOString(),
        'intervalMs' => 3000,
        'staleAfterMs' => 15000,
        'tenants' => [[
            'id' => $tenantPollingId,
            'name' => (string) $tenant->shop_name,
            'status' => (string) $tenant->status,
            'requested_status' => $tenant->requested_status === null ? null : (string) $tenant->requested_status,
            'attempt_state' => $tenant->status === 'pending' ? 'pending' : null,
            'current_stage' => $tenant->status === 'pending' ? 'pending' : null,
            'error' => $tenant->status === 'failed' ? ['message' => 'The latest provisioning attempt did not complete.'] : null,
            'terminal' => in_array($tenant->status, ['active', 'inactive', 'failed'], true),
        ]],
    ];
@endphp

<x-layouts.super-admin :fixed-viewport="true">
    <div class="mx-auto flex h-full min-h-0 max-w-7xl flex-col gap-4 overflow-y-auto" x-data="provisioningPoller(@js($provisioningPolling))">
        <section class="workspace-hero shrink-0 overflow-hidden rounded-2xl bg-slate-950 px-5 py-5 text-white shadow-sm ring-1 ring-slate-900/10 sm:px-6">
            <div class="workspace-hero-grid grid gap-5 lg:grid-cols-[1.25fr_auto] lg:items-center">
                <div class="workspace-hero-copy">
                    <a href="{{ route('admin.tenants.index') }}" class="inline-flex items-center gap-2 text-sm font-semibold text-cyan-200 transition hover:text-white">
                        <i class="fas fa-arrow-left text-xs"></i>
                        Back to Tenants
                    </a>
                    <p class="workspace-mobile-redundant mt-4 text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Tenant Profile</p>
                    <div class="workspace-mobile-heading-row mt-2 flex flex-wrap items-center gap-3">
                        <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ $tenant->shop_name }}</h1>
                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium"
                            x-bind:class='statusClassMap(tenant(@json($tenantPollingId)).status)'
                            x-text='statusLabel(tenant(@json($tenantPollingId)).status)'>{{ ucfirst($tenant->status) }}</span>
                    </div>
                    <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-300">Tenant ID: {{ $tenant->id }}</p>
                </div>

                <div class="workspace-hero-actions grid gap-3 sm:grid-cols-[auto_auto] sm:items-center">
                    <div class="workspace-hero-stat rounded-2xl bg-white/[0.06] px-5 py-4 shadow-sm ring-1 ring-white/10 backdrop-blur">
                        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-cyan-300">Staff Members</p>
                        <p class="mt-2 text-3xl font-semibold">{{ $tenantDatabaseAvailable ? $staff->count() : '—' }}</p>
                    </div>
                    <x-button href="{{ route('admin.tenants.edit', $tenant->id) }}" variant="secondary" class="border-white/10 bg-white/[0.06] text-white hover:bg-white/[0.1]">
                        <i class="fas fa-edit"></i>
                        Edit Tenant
                    </x-button>
                    @if ($tenant->status === 'failed')
                        <button type="button" @click="$dispatch('open-modal', 'repair-tenant')" class="rounded-xl bg-amber-100 px-4 py-2.5 text-sm font-semibold text-amber-900">Retry account setup</button>
                    @endif
                </div>
            </div>
        </section>

        <div class="shrink-0 rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-600" x-bind:aria-busy="inFlight.toString()">
            <p class="font-semibold text-slate-900" x-text='statusHeading(tenant(@json($tenantPollingId)))'>{{ ucfirst($tenant->status) }}</p>
            <p class="mt-1" x-text='statusSummary(tenant(@json($tenantPollingId)))'></p>
            <p class="mt-1 text-blue-700" x-text='stageText(tenant(@json($tenantPollingId)))'></p>
            <p class="mt-1 text-red-700" x-text='errorText(tenant(@json($tenantPollingId)))'></p>
            <div class="mt-2 flex items-center justify-between gap-3 text-xs text-slate-500">
                <span x-text="freshnessText()">Provisioning status loaded with this page.</span>
                <button type="button" @click="requestNow(true)" :disabled="inFlight || !online" :aria-busy="inFlight.toString()" aria-label="Refresh tenant status" title="Refresh tenant status" class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-teal-700 hover:bg-slate-50 hover:text-teal-900 disabled:opacity-50"><x-lucide name="refresh-cw" class="h-4 w-4" aria-hidden="true" /></button>
            </div>
        </div>

        <x-tenant-storage-summary :tier="$tenant->effectiveSubscriptionTier()" :usage="$storageUsage" :extra-gigabytes="$extraGigabytes" class="shrink-0">
            @if (session('storage_grant_message'))
                <p role="status" class="mt-4 text-sm font-semibold text-emerald-800">{{ session('storage_grant_message') }}</p>
            @endif
            @error('storage_grant')<p role="alert" class="mt-4 text-sm text-red-700">{{ $message }}</p>@enderror
                @php
                    $planGb = $tenant->effectiveSubscriptionTier()->databaseAllowanceBytes() / 1_000_000_000;
                    $currentGb = $planGb + $extraGigabytes;
                    $selectedGb = $errors->has('total_gb') && is_scalar(old('total_gb')) ? old('total_gb') : $currentGb;
                @endphp
                <details class="mt-4 border-t border-slate-200 pt-2" @if ($errors->hasAny(['total_gb', 'request_id', 'storage_allowance', 'expected_extra_gb', 'expected_tier'])) open @endif>
                    <summary class="w-fit cursor-pointer py-3 text-sm font-semibold text-teal-700 underline underline-offset-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700">Adjust storage</summary>
                    <form method="POST" action="{{ route('admin.tenants.storage-allowance.update', $tenant) }}" class="mt-1 max-w-md space-y-3"
                          x-data="{ total: @js((string) $selectedGb), plan: @js($planGb) }">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="request_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="expected_extra_gb" value="{{ $extraGigabytes }}">
                        <input type="hidden" name="expected_tier" value="{{ $tenant->effectiveSubscriptionTier()->value }}">
                        <label class="form-label" for="total-storage-gb">New total storage (GB)</label>
                        <div class="flex items-center gap-2">
                            <button type="button" x-cloak class="btn-secondary inline-flex h-11 w-11 shrink-0 items-center justify-center px-0 disabled:opacity-50"
                                    aria-label="Decrease storage by 1 GB" :disabled="Number(total) <= plan"
                                    @click="$refs.storageTotal.stepDown(); total = $refs.storageTotal.value">
                                <x-lucide name="minus" class="h-4 w-4" aria-hidden="true" />
                            </button>
                            <input class="form-control min-w-0 flex-1" id="total-storage-gb" name="total_gb" type="number" min="{{ $planGb }}" step="1"
                                   max="2147483647"
                                   required value="{{ $selectedGb }}" x-model="total" x-ref="storageTotal" aria-describedby="storage-adjust-help{{ $errors->has('total_gb') ? ' storage-adjust-error' : '' }}"
                                   @if ($errors->has('total_gb')) aria-invalid="true" @endif>
                            <button type="button" x-cloak class="btn-secondary inline-flex h-11 w-11 shrink-0 items-center justify-center px-0 disabled:opacity-50"
                                    aria-label="Increase storage by 1 GB" :disabled="Number(total) >= 2147483647"
                                    @click="$refs.storageTotal.stepUp(); total = $refs.storageTotal.value">
                                <x-lucide name="plus" class="h-4 w-4" aria-hidden="true" />
                            </button>
                        </div>
                        <p id="storage-adjust-help" class="text-sm text-slate-600">Includes the plan allowance. Adjust in 1 GB steps.</p>
                        <p x-cloak x-show="total !== '' && Number(total) >= plan && Number.isInteger(Number(total) - plan)" aria-live="polite"
                           class="text-sm tabular-nums text-slate-700"><span x-text="plan"></span> GB plan + <span x-text="Number(total) - plan"></span> GB extra = <strong><span x-text="Number(total)"></span> GB total</strong></p>
                        @error('total_gb')<p id="storage-adjust-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                        @error('storage_allowance')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                        @if ($errors->hasAny(['request_id', 'expected_extra_gb', 'expected_tier']))<p role="alert" class="text-sm text-red-700">Reload the profile and try again.</p>@endif
                        <button type="submit" class="btn-secondary min-h-11">Save allowance</button>
                    </form>
                </details>
        </x-tenant-storage-summary>

        <div class="grid shrink-0 grid-cols-1 gap-4 lg:grid-cols-2">
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="mb-4 flex items-center gap-3">
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-cyan-50 text-cyan-700 ring-1 ring-cyan-100"><i class="fas fa-building"></i></span>
                    <div>
                        <h2 class="text-base font-semibold text-slate-950">Business Information</h2>
                        <p class="text-sm text-slate-500">Shop and owner details.</p>
                    </div>
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Business Name</p>
                        <p class="mt-1 text-sm font-semibold text-slate-950">{{ $tenant->shop_name }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Owner</p>
                        <p class="mt-1 text-sm font-semibold text-slate-950">{{ $tenant->owner_name }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Contact</p>
                        <p class="mt-1 text-sm text-slate-900">{{ $tenant->phone_number ?? 'N/A' }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Email</p>
                        <p class="mt-1 truncate text-sm text-slate-900">{{ $tenant->email }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3 sm:col-span-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Business Address</p>
                        <p class="mt-1 text-sm text-slate-900">{{ $tenant->business_address ?? 'N/A' }}</p>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="mb-4 flex items-center gap-3">
                    <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100"><i class="fas fa-shield-alt"></i></span>
                    <div>
                        <h2 class="text-base font-semibold text-slate-950">Account Details</h2>
                        <p class="text-sm text-slate-500">Status and domain.</p>
                    </div>
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-xl bg-slate-50 p-3 sm:col-span-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Status</p>
                        <div class="mt-1"><x-badge status="{{ $tenant->status }}">{{ ucfirst($tenant->status) }}</x-badge></div>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3 sm:col-span-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Domain</p>
                        <p class="mt-1 break-all font-mono text-sm text-slate-900">{{ $tenant->domains->first()?->domain ?? 'N/A' }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3 sm:col-span-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Created</p>
                        <p class="mt-1 text-sm text-slate-900">{{ $tenant->created_at->format('M d, Y H:i') }}</p>
                    </div>
                </div>
            </section>
        </div>

        <section id="administrator-email" class="shrink-0 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" tabindex="-1">
            <h2 class="text-base font-semibold text-slate-950">Shop administrator email</h2>
            <p class="mt-1 text-sm text-slate-600">Request a change to a shop administrator's login and recovery email. The current email stays active until the new address is confirmed. Their password and shop records stay the same; sessions will be signed out after confirmation.</p>

            @php
                $emailPending = $administratorEmailPending ?? null;
                $shopAdministrators = $staff->filter(fn ($member) => $member->role === 'shop_admin');
                $emailErrors = $errors->getBag('administratorEmail');
            @endphp
            @if ($emailPending)
                <p class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">A previous email change needs to be finished. Retry the same change below.</p>
            @endif
            @if (! empty($administratorEmailConfirmationPending))
                <div class="mt-4 rounded-xl border border-teal-200 bg-teal-50 p-4 text-sm text-teal-950">
                    <p class="font-semibold">Waiting for confirmation</p>
                    <p class="mt-1">A confirmation link was sent to <strong class="break-all">{{ $administratorEmailConfirmationPending['email'] }}</strong>. The current email remains active until it is confirmed.</p>
                    <p class="mt-1">Link expires {{ \Carbon\CarbonImmutable::createFromTimestamp($administratorEmailConfirmationPending['expires_at'], 'Asia/Manila')->format('M j, Y, g:i A') }} (Manila).</p>
                    <form method="POST" action="{{ route('admin.tenants.administrators.email.cancel', ['tenant' => $tenant, 'administrator' => $administratorEmailConfirmationPending['administrator_id']]) }}" class="mt-3">
                        @csrf
                        <button type="submit" class="min-h-11 font-semibold text-teal-800 underline underline-offset-4 hover:text-teal-950">Cancel pending email change</button>
                    </form>
                </div>
            @endif
            @if (! $tenantDatabaseAvailable || ! in_array($tenant->status, ['active', 'inactive'], true))
                <p class="mt-4 text-sm text-slate-600">Email changes are available when the tenant database is ready and the tenant is active or inactive.</p>
            @elseif ($shopAdministrators->isEmpty())
                <p class="mt-4 text-sm text-slate-600">No shop administrator account is available to update.</p>
            @else
                <div class="mt-4 space-y-3">
                    @foreach ($shopAdministrators as $administrator)
                        @if (! $emailPending || (string) $emailPending['administrator_id'] === (string) $administrator->id)
                            @php
                                $isSelectedEmailForm = (string) session('administrator_id', old('administrator_id')) === (string) $administrator->id;
                                $isEmailErrorForm = $emailErrors->any() && $isSelectedEmailForm;
                                $challenge = $isSelectedEmailForm ? session('administrator_email_challenge', old('challenge_id')) : null;
                                $formEmail = $emailPending['email'] ?? ($isSelectedEmailForm ? old('email') : '');
                                $expectedEmail = $emailPending['expected_email'] ?? ($isSelectedEmailForm ? old('expected_email', $administrator->email) : $administrator->email);
                                $expectedTenantEmail = $emailPending['expected_tenant_email'] ?? ($isSelectedEmailForm ? old('expected_tenant_email', $tenant->email) : $tenant->email);
                            @endphp
                            <details class="rounded-xl border border-slate-200 bg-slate-50 p-4" {{ $isEmailErrorForm || $emailPending || $challenge ? 'open' : '' }}>
                                <summary class="cursor-pointer text-sm font-semibold text-teal-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-teal-700">{{ $emailPending ? 'Finish email change for' : 'Change email for' }} {{ $administrator->name }} <span class="font-normal text-slate-600">({{ $administrator->email }})</span></summary>
                                @if ($isEmailErrorForm)
                                    <div role="alert" class="mt-4 max-w-xl rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                                        <p class="font-semibold">The email change could not be completed.</p>
                                        <ul class="mt-1 list-inside list-disc">@foreach ($emailErrors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
                                    </div>
                                @endif
                                @if ($challenge)
                                    <div class="mt-4 max-w-xl rounded-xl border border-teal-200 bg-teal-50 p-4 text-sm text-teal-950">
                                        <p class="font-semibold">Enter your security code</p>
                                        <p class="mt-1">A code was sent to your registered superadmin email. It expires in 10 minutes and allows five incorrect attempts. The requested shop admin email is <strong class="break-all">{{ $formEmail }}</strong>.</p>
                                    </div>
                                    <form method="POST" action="{{ route('admin.tenants.administrators.email.update', ['tenant' => $tenant, 'administrator' => $administrator->id]) }}" class="mt-4 max-w-xl space-y-4">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="administrator_id" value="{{ $administrator->id }}">
                                        <input type="hidden" name="email" value="{{ $formEmail }}">
                                        <input type="hidden" name="email_confirmation" value="{{ $formEmail }}">
                                        <input type="hidden" name="expected_email" value="{{ $expectedEmail }}">
                                        <input type="hidden" name="expected_tenant_email" value="{{ $expectedTenantEmail }}">
                                        <input type="hidden" name="challenge_id" value="{{ $challenge }}">
                                        <div>
                                            <x-input-label for="administrator-email-code-{{ $administrator->id }}" value="Security code" />
                                            <x-text-input id="administrator-email-code-{{ $administrator->id }}" name="code" type="text" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="one-time-code" class="mt-2 block w-full" required />
                                        </div>
                                        <div>
                                            <x-input-label for="administrator-email-confirm-password-{{ $administrator->id }}" value="Your superadmin password" />
                                            <x-text-input id="administrator-email-confirm-password-{{ $administrator->id }}" name="current_password" type="password" autocomplete="current-password" class="mt-2 block w-full" required />
                                        </div>
                                        <x-button type="submit">Send confirmation to new email</x-button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('admin.tenants.administrators.email.code', ['tenant' => $tenant, 'administrator' => $administrator->id]) }}" class="mt-4 max-w-xl space-y-4 {{ $challenge ? 'border-t border-slate-200 pt-4' : '' }}">
                                    @csrf
                                    <input type="hidden" name="administrator_id" value="{{ $administrator->id }}">
                                    <input type="hidden" name="expected_email" value="{{ $expectedEmail }}">
                                    <input type="hidden" name="expected_tenant_email" value="{{ $expectedTenantEmail }}">
                                    <p class="text-sm text-slate-600">{{ $challenge ? 'Need another code? Codes can be requested again after 60 seconds. Changing the email requires a new code.' : 'A security code will be sent to your registered superadmin email.' }}</p>
                                    <div>
                                        <x-input-label for="administrator-email-{{ $administrator->id }}" value="New email" />
                                        <x-text-input id="administrator-email-{{ $administrator->id }}" name="email" type="email" autocomplete="off" value="{{ $formEmail }}" class="mt-2 block w-full" required :readonly="(bool) $emailPending" />
                                    </div>
                                    <div>
                                        <x-input-label for="administrator-email-confirmation-{{ $administrator->id }}" value="Confirm new email" />
                                        <x-text-input id="administrator-email-confirmation-{{ $administrator->id }}" name="email_confirmation" type="email" autocomplete="off" value="{{ $emailPending['email'] ?? ($isSelectedEmailForm ? old('email_confirmation') : '') }}" class="mt-2 block w-full" required :readonly="(bool) $emailPending" />
                                    </div>
                                    <div>
                                        <x-input-label for="administrator-email-password-{{ $administrator->id }}" value="Your superadmin password" />
                                        <x-text-input id="administrator-email-password-{{ $administrator->id }}" name="current_password" type="password" autocomplete="current-password" class="mt-2 block w-full" required />
                                    </div>
                                    <x-button type="submit">{{ $challenge ? 'Send another code' : 'Send verification code' }}</x-button>
                                </form>
                            </details>
                        @endif
                    @endforeach
                </div>
            @endif
        </section>

        <section class="flex min-h-64 flex-1 flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="shrink-0 border-b border-slate-100 px-5 py-4">
                <h2 class="text-base font-semibold text-slate-950">Tenant Staff</h2>
                <p class="mt-1 text-sm text-slate-500">
                    {{ $tenantDatabaseAvailable ? $staff->count().' assigned account'.($staff->count() === 1 ? '' : 's').'.' : 'Staff details are unavailable until the tenant database is ready.' }}
                </p>
            </div>
            <div class="min-h-0 flex-1 overflow-auto focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-700" role="region" aria-label="Tenant staff" tabindex="0">
                <table class="table-soft w-full min-w-[720px]">
                    <thead class="sticky top-0 z-10 border-b border-slate-200 bg-slate-50 text-slate-600">
                        <tr>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($staff as $member)
                            <tr>
                                <td class="font-medium text-slate-950">{{ $member->name }}</td>
                                <td class="text-slate-600">{{ $member->email }}</td>
                                <td><x-badge status="{{ $member->role }}">{{ ucfirst(str_replace('_', ' ', $member->role)) }}</x-badge></td>
                                <td><x-badge status="{{ $member->is_active ? 'active' : 'inactive' }}">{{ $member->is_active ? 'Active' : 'Inactive' }}</x-badge></td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="py-8 text-center text-slate-500">{{ $tenantDatabaseAvailable ? 'No staff members assigned.' : 'Staff details are unavailable until the tenant database is ready.' }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    @if ($tenant->status === 'failed')
        <x-modal name="repair-tenant" maxWidth="md" labelledby="repair-tenant-title" :show="$errors->has('admin_password')" focusable>
            <form method="POST" action="{{ route('admin.tenants.repair', $tenant) }}" class="p-5 sm:p-6">
                @csrf

                <div class="pr-10">
                    <h2 id="repair-tenant-title" class="text-lg font-semibold text-slate-950">Retry setup for {{ $tenant->shop_name }}</h2>
                    <p class="mt-1 text-sm text-slate-500">Setup will resume from the last completed step.</p>
                </div>

                @if ($tenant->provisioning_error)
                    <div class="mt-5 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                        <p class="font-semibold">Shop setup failed</p>
                        <p class="mt-1">The last setup attempt did not finish.</p>
                    </div>
                @endif

                <p class="mt-5 text-sm text-slate-600">Enter a new temporary password for the shop administrator. Setup will be queued after you submit it.</p>

                <div class="mt-5">
                    <x-input-label for="admin_password" value="Temporary shop admin password" />
                    <x-text-input id="admin_password" name="admin_password" type="password" autocomplete="new-password" minlength="8" maxlength="255" class="mt-2 block w-full" required />
                    <p class="mt-2 text-sm text-slate-500">Use at least 8 characters. Share it with the shop administrator through a secure channel.</p>
                    <x-input-error :messages="$errors->get('admin_password')" class="mt-2" />
                </div>

                <div class="mt-6 flex flex-col-reverse gap-2 border-t border-slate-200 pt-4 sm:flex-row sm:justify-end">
                    <button type="button" class="rounded-xl px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-100" x-on:click="$dispatch('close-modal', 'repair-tenant')">Cancel</button>
                    <x-button type="submit">Retry setup</x-button>
                </div>
            </form>
        </x-modal>
    @endif
</x-layouts.super-admin>
