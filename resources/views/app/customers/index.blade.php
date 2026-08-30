<x-layouts.app title="Customers">
    <div class="page-shell">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="page-heading">Customers</h1>
                <p class="page-subheading">
                    Keep customer contact details ready for sales and repair records.
                </p>
            </div>

            <x-button href="{{ route('app.customers.create') }}" variant="primary" class="w-full sm:w-auto">
                <x-lucide name="user-round" class="h-5 w-5" />
                Add customer
            </x-button>
        </header>

        @if ($customers->isEmpty())
            <section class="empty-state" aria-labelledby="customers-empty-title">
                <x-lucide name="users" class="mx-auto h-8 w-8 text-ink-muted" />
                <h2 id="customers-empty-title" class="empty-state-title mt-3">No customers yet</h2>
                <p class="empty-state-copy">
                    Add the first customer to keep their contact details available for shop workflows.
                </p>
                <x-button href="{{ route('app.customers.create') }}" variant="primary" class="mt-5">
                    Add customer
                </x-button>
            </section>
        @else
            <section class="lg:hidden" aria-labelledby="customer-list-mobile-title">
                <div class="mb-3 flex items-baseline justify-between gap-4">
                    <h2 id="customer-list-mobile-title" class="section-heading">Customer list</h2>
                    <p class="text-app-body-sm text-ink-muted">
                        {{ $customers->total() }} {{ \Illuminate\Support\Str::plural('customer', $customers->total()) }}
                    </p>
                </div>

                <ul class="space-y-3">
                    @foreach ($customers as $customer)
                        <li>
                            <article class="rounded-surface border border-divider bg-surface p-4">
                                <h3 class="text-app-title text-ink">{{ $customer->name }}</h3>

                                <dl class="mt-3 divide-y divide-divider">
                                    <div class="grid grid-cols-[5.5rem_minmax(0,1fr)] items-center gap-3 py-2">
                                        <dt class="text-app-label text-ink-muted">Email</dt>
                                        <dd class="min-w-0 text-app-body-sm text-ink">
                                            @if ($customer->email)
                                                <a
                                                    href="mailto:{{ $customer->email }}"
                                                    class="inline-flex min-h-control max-w-full items-center break-all rounded-control py-2 text-primary underline decoration-primary/30 underline-offset-2 hover:decoration-current"
                                                >
                                                    {{ $customer->email }}
                                                </a>
                                            @else
                                                <span class="text-ink-muted">Not provided</span>
                                            @endif
                                        </dd>
                                    </div>
                                    <div class="grid grid-cols-[5.5rem_minmax(0,1fr)] items-center gap-3 py-2">
                                        <dt class="text-app-label text-ink-muted">Mobile</dt>
                                        <dd class="min-w-0 text-app-body-sm text-ink">
                                            @if ($customer->contact_number)
                                                <a
                                                    href="tel:{{ $customer->contact_number }}"
                                                    class="inline-flex min-h-control items-center rounded-control py-2 text-primary underline decoration-primary/30 underline-offset-2 hover:decoration-current"
                                                >
                                                    {{ $customer->contact_number }}
                                                </a>
                                            @else
                                                <span class="text-ink-muted">Not provided</span>
                                            @endif
                                        </dd>
                                    </div>
                                </dl>

                                <div class="mt-3 flex gap-2 border-t border-divider pt-3">
                                    <a
                                        href="{{ route('app.customers.edit', $customer) }}"
                                        class="action-link flex-1"
                                    >
                                        Edit
                                        <span class="sr-only">{{ $customer->name }}</span>
                                    </a>
                                    <button
                                        type="button"
                                        class="action-link-danger flex-1"
                                        x-data
                                        x-on:click="$dispatch('open-modal', 'delete-customer-{{ $customer->getKey() }}')"
                                    >
                                        Delete
                                        <span class="sr-only">{{ $customer->name }}</span>
                                    </button>
                                </div>
                            </article>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="table-region hidden lg:block" aria-labelledby="customer-list-desktop-title">
                <h2 id="customer-list-desktop-title" class="sr-only">Customer list</h2>
                <table class="table-soft">
                    <caption class="sr-only">
                        {{ $customers->total() }} {{ \Illuminate\Support\Str::plural('customer', $customers->total()) }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Email</th>
                            <th scope="col">Mobile number</th>
                            <th scope="col" class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($customers as $customer)
                            <tr>
                                <td class="font-semibold">{{ $customer->name }}</td>
                                <td>
                                    @if ($customer->email)
                                        <a
                                            href="mailto:{{ $customer->email }}"
                                            class="inline-flex min-h-control max-w-xs items-center break-all rounded-control py-2 text-primary underline decoration-primary/30 underline-offset-2 hover:decoration-current"
                                        >
                                            {{ $customer->email }}
                                        </a>
                                    @else
                                        <span class="text-ink-muted">Not provided</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap tabular-data">
                                    @if ($customer->contact_number)
                                        <a
                                            href="tel:{{ $customer->contact_number }}"
                                            class="inline-flex min-h-control items-center rounded-control py-2 text-primary underline decoration-primary/30 underline-offset-2 hover:decoration-current"
                                        >
                                            {{ $customer->contact_number }}
                                        </a>
                                    @else
                                        <span class="text-ink-muted">Not provided</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="flex justify-end gap-2">
                                        <a href="{{ route('app.customers.edit', $customer) }}" class="action-link">
                                            Edit
                                            <span class="sr-only">{{ $customer->name }}</span>
                                        </a>
                                        <button
                                            type="button"
                                            class="action-link-danger"
                                            x-data
                                            x-on:click="$dispatch('open-modal', 'delete-customer-{{ $customer->getKey() }}')"
                                        >
                                            Delete
                                            <span class="sr-only">{{ $customer->name }}</span>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif

        @if ($customers->hasPages())
            <nav aria-label="Customer list pages">
                {{ $customers->links() }}
            </nav>
        @endif
    </div>

    @foreach ($customers as $customer)
        <x-modal
            name="delete-customer-{{ $customer->getKey() }}"
            maxWidth="md"
            labelledby="delete-customer-title-{{ $loop->iteration }}"
            :close-on-backdrop="false"
        >
            <div class="p-5 sm:p-6">
                <div class="pr-10">
                    <h2 id="delete-customer-title-{{ $loop->iteration }}" class="section-heading">
                        Delete {{ $customer->name }}?
                    </h2>
                    <p class="section-description">
                        Confirm permanent deletion before continuing.
                    </p>
                </div>

                <div class="alert alert-danger mt-5">
                    This permanently deletes <strong>{{ $customer->name }}</strong> from the customer list. This action cannot be undone.
                </div>

                <div class="mt-6 flex flex-col-reverse gap-2 border-t border-divider pt-4 sm:flex-row sm:justify-end">
                    <button
                        type="button"
                        class="btn-secondary"
                        x-on:click="$dispatch('close-modal', 'delete-customer-{{ $customer->getKey() }}')"
                    >
                        Cancel
                    </button>
                    <form action="{{ route('app.customers.destroy', $customer) }}" method="POST">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn-danger w-full sm:w-auto">
                            Delete customer
                        </button>
                    </form>
                </div>
            </div>
        </x-modal>
    @endforeach
</x-layouts.app>
