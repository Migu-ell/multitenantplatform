<x-layouts.app>
    <div class="mx-auto max-w-2xl">
        <a href="{{ route('app.staff.edit', $member->id) }}" class="mb-5 inline-flex items-center gap-2 text-sm font-semibold text-emerald-700 hover:text-emerald-800 focus-visible:rounded focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">
            <x-lucide name="arrow-right" class="h-4 w-4 rotate-180" /> Back to staff account
        </a>

        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-950">Reset {{ $member->name }}'s password</h1>
            <p class="mt-2 text-sm leading-6 text-slate-600">A six-digit code is sent only to your shop administrator email{{ $recipientEmail ? ': '.$recipientEmail : '' }}. The staff member does not receive this code.</p>
            <p class="mt-2 text-sm leading-6 text-slate-600">Set a temporary password and give it to the staff member securely. They must choose a personal password when they next sign in.</p>

            <x-auth-session-status class="mt-5" :status="session('status')" />
            <x-input-error :messages="$errors->get('code')" class="mt-2" />

            @if ($challengeId)
                <form method="POST" action="{{ route('app.staff.password.reset', $member->id) }}" class="mt-6 space-y-5">
                    @csrf
                    <input type="hidden" name="challenge_id" value="{{ $challengeId }}">

                    <div>
                        <x-input-label for="code" value="Six-digit email code" />
                        <x-text-input id="code" class="mt-2 block w-full tracking-[0.2em] tabular-nums" type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus aria-describedby="staff-code-help" />
                        <p id="staff-code-help" class="mt-2 text-xs leading-5 text-slate-600">Use the most recent code sent to your administrator email.</p>
                        <x-input-error :messages="$errors->get('challenge_id')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="password" value="Temporary staff password" />
                        <x-text-input id="password" class="mt-2 block w-full" type="password" name="password" minlength="12" required autocomplete="new-password" />
                        <x-input-error :messages="$errors->get('password')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="password_confirmation" value="Confirm new password" />
                        <x-text-input id="password_confirmation" class="mt-2 block w-full" type="password" name="password_confirmation" minlength="12" required autocomplete="new-password" />
                        <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
                    </div>

                    <x-primary-button>Reset staff password</x-primary-button>
                </form>

                <form method="POST" action="{{ route('app.staff.password.code', $member->id) }}" class="mt-6 border-t border-slate-200 pt-5">
                    @csrf
                    <p class="text-sm leading-6 text-slate-600">Didn't receive the code? You can request another after a minute.</p>
                    <button type="submit" class="mt-2 text-sm font-semibold text-emerald-700 underline-offset-4 hover:text-emerald-800 hover:underline focus-visible:rounded focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">Send another code</button>
                </form>
            @else
                <form method="POST" action="{{ route('app.staff.password.code', $member->id) }}" class="mt-6">
                    @csrf
                    <x-primary-button>Send email code</x-primary-button>
                </form>
            @endif
        </div>
    </div>
</x-layouts.app>
