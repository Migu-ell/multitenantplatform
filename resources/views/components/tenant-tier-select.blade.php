@props(['value' => 'starter'])

<div>
    <x-select label="Subscription tier" name="subscription_tier" :value="$value ?? 'starter'" :show-placeholder="false" required
              :options="collect(\App\Enums\SubscriptionTier::cases())->mapWithKeys(fn ($tier) => [$tier->value => $tier->label().' — '.$tier->databaseAllowanceLabel().' storage'])->all()"
              aria-describedby="subscription-tier-help" />
    <p id="subscription-tier-help" class="mt-1 text-sm text-slate-600">Sets the included storage allowance.</p>
</div>
