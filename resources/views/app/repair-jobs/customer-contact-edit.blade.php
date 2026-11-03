<x-layouts.app>
    <div class="mx-auto max-w-4xl">
        <div class="mb-8">
            <a href="{{ route('app.repair-jobs.edit', $repairJob) }}" class="mb-4 inline-flex min-h-11 items-center gap-2 text-sm font-medium text-teal-700 hover:text-teal-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to repair job
            </a>
            <h1 class="text-3xl font-bold text-gray-900">Edit customer contact</h1>
            <p class="mt-2 text-sm text-slate-600">This saved contact may be used by other repair jobs and quotations. Previous quotation and sale names stay as recorded.</p>
        </div>

        <x-card>
            <x-form-errors />
            <form action="{{ route('app.repair-jobs.customer-contact.update', [$repairJob, $customer]) }}" method="POST" class="space-y-6">
                @csrf
                @method('PUT')

                <x-input label="Customer name" name="name" :value="$customer->name" placeholder="Full name" required />

                <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
                    <x-input label="Mobile number" name="contact_number" type="tel" inputmode="tel" :value="$customer->contact_number" placeholder="09171234567" data-mobile-number />
                    <x-input label="Email" name="email" type="email" :value="$customer->email" placeholder="customer@example.com" />
                </div>

                <x-input label="Address or location" name="address" :value="$customer->address" placeholder="Optional address or pickup area" />

                <div class="flex justify-end gap-3 pt-4">
                    <x-button :href="route('app.repair-jobs.edit', $repairJob)" variant="secondary">Cancel</x-button>
                    <x-button type="submit" variant="primary"><i class="fas fa-save" aria-hidden="true"></i> Save customer contact</x-button>
                </div>
            </form>
        </x-card>
    </div>
</x-layouts.app>
