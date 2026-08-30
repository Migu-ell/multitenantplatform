<x-layouts.app title="Edit customer">
    <div class="page-shell max-w-3xl">
        <header>
            <a href="{{ route('app.customers.index') }}" class="btn-ghost -ml-3 w-fit px-3">
                Back to customers
            </a>
            <h1 class="page-heading mt-3">Edit customer</h1>
            <p class="page-subheading">Update {{ $customer->name }}'s customer record.</p>
        </header>

        <section class="surface-panel" aria-labelledby="customer-details-title">
            <div class="border-b border-divider px-4 py-4 sm:px-5">
                <h2 id="customer-details-title" class="section-heading">Customer details</h2>
                <p class="section-description">Name is required. Contact details are optional.</p>
            </div>

            <form action="{{ route('app.customers.update', $customer) }}" method="POST" class="p-4 sm:p-5">
                @csrf
                @method('PUT')

                <x-form-errors />

                <x-input
                    label="Customer name"
                    name="name"
                    value="{{ $customer->name }}"
                    autocomplete="name"
                    maxlength="150"
                    placeholder="Full name"
                    required
                />

                <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <x-input
                        label="Email address"
                        name="email"
                        type="email"
                        value="{{ $customer->email }}"
                        autocomplete="email"
                        maxlength="150"
                        placeholder="customer@example.com"
                        helper="Optional. Enter a valid email address."
                    />

                    <x-input
                        label="Mobile number"
                        name="contact_number"
                        type="tel"
                        value="{{ $customer->contact_number }}"
                        inputmode="tel"
                        minlength="11"
                        maxlength="32"
                        pattern="[0-9+() -]+"
                        placeholder="0917 123 4567 or +63 917 123 4567"
                        helper="Optional. Use 09 or +63. Spaces, hyphens, and parentheses are accepted."
                    />
                </div>

                <div class="mt-6 flex flex-col-reverse gap-2 border-t border-divider pt-4 sm:flex-row sm:justify-end">
                    <x-button href="{{ route('app.customers.index') }}" variant="secondary" class="w-full sm:w-auto">
                        Cancel
                    </x-button>
                    <x-button type="submit" variant="primary" class="w-full sm:w-auto">
                        Save changes
                    </x-button>
                </div>
            </form>
        </section>
    </div>
</x-layouts.app>
