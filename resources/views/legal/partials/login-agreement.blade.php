<div class="login-policy">
    <input type="hidden" name="terms_version" value="{{ $terms['version'] }}">
    <input type="hidden" name="terms_accepted" :disabled="!termsAgreed" value="1" disabled>
    <div x-cloak x-show="termsPromptVisible" class="rounded-lg border border-slate-200 px-3 py-1">
        <label class="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-medium text-slate-700">
            <input type="checkbox" class="rounded border-slate-300 text-emerald-600" :checked="termsAgreed"
                   @change="if ($event.target.checked) { $event.target.checked = false; $refs.policy.showModal() } else { termsAgreed = false }"
                   aria-label="I agree to the Terms and Conditions">
            I agree to the Terms and Conditions.
        </label>
        <button type="button" class="mb-1 inline-flex min-h-11 items-center text-sm font-semibold text-emerald-700 underline underline-offset-4"
                @click="$refs.policy.showModal()" aria-haspopup="dialog" aria-controls="login-policy-dialog" :aria-expanded="reviewing">Review Terms and Conditions</button>
    </div>
    <div x-show="!submitted">
        <x-input-error :messages="$errors->get('terms_accepted')" class="mt-2" />
        <x-input-error :messages="$errors->get('terms_version')" class="mt-2" />
    </div>
    @if ($renewal || $errors->has('terms_accepted') || $errors->has('terms_version'))
    <noscript>
        <details class="mt-4">
            <summary>Read Terms and Conditions and Privacy Notice</summary>
            @include('legal.partials.agreement-documents', ['prefix' => 'inline'])
        </details>
        <label class="mt-4 flex min-h-11 items-center gap-3 text-sm"><input type="checkbox" name="terms_accepted" value="1" @required($renewal)> I agree to the Terms and Conditions.</label>
    </noscript>
    @endif

    <dialog id="login-policy-dialog" x-ref="policy" class="login-policy-dialog" aria-labelledby="login-policy-title" aria-describedby="login-policy-help"
            @toggle="reviewing = $el.open" @cancel="termsAgreed = false" @close="reviewing = false">
        <div class="login-policy-heading">
            <h2 id="login-policy-title" class="text-xl font-semibold text-slate-950">Terms and Conditions</h2>
            <p id="login-policy-help" class="mt-2 text-sm leading-6 text-slate-600">Agree to the Terms to continue. The Privacy Notice is provided for your information.</p>
        </div>
        <div x-ref="reader" class="login-policy-reader" tabindex="0" autofocus role="region" aria-label="Full Terms and Conditions and Privacy Notice"
             @keydown.shift.tab.self.prevent="$refs.agreeButton.focus()">
            @include('legal.partials.agreement-documents', ['prefix' => 'login'])
        </div>
        <div class="login-policy-actions">
            <button type="button" class="login-policy-cancel" @click="termsAgreed = false; $refs.policy.close()">Cancel</button>
            <x-primary-button x-ref="agreeButton" type="button" @click="termsAgreed = true; $refs.policy.close()"
                              @keydown.tab="if (!$event.shiftKey) { $event.preventDefault(); $refs.reader.focus() }">Agree</x-primary-button>
        </div>
    </dialog>
</div>
