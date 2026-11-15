<div class="grid gap-3 sm:grid-cols-2">
    <x-input name="received_on" label="Actual received date" type="date" :max="now('Asia/Manila')->toDateString()" />
    @if ($product->tracks_expiry)
        <x-input name="expires_on" label="Expiry date on package" type="date" />
    @endif
    <x-input name="lot_code" label="Batch code on package (optional)" maxlength="100" />
</div>
@if ($product->tracks_expiry)
    <p class="text-sm text-slate-600">If the expiry label is unreadable, leave the date blank. The units are held for verification before sale.</p>
@else
    <p class="text-sm text-slate-600">Expiry not tracked for this product.</p>
@endif
