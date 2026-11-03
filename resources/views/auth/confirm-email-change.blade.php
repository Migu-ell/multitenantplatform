<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Confirm email change | Multi Tenant Platform</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; background: #f1f5f9; color: #0f172a; font: 16px/1.6 system-ui, sans-serif; }
        main { width: min(100%, 560px); padding: clamp(24px, 5vw, 40px); border: 1px solid #cbd5e1; border-radius: 18px; background: white; box-shadow: 0 12px 30px #0f172a12; }
        .brand { color: #0f766e; font-size: .8rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
        h1 { font-size: clamp(1.5rem, 5vw, 2rem); line-height: 1.2; margin: 12px 0; }
        p { color: #334155; }
        .address { overflow-wrap: anywhere; color: #0f172a; font-weight: 700; }
        button, a.action { display: inline-block; min-height: 44px; border: 0; border-radius: 10px; padding: 11px 18px; background: #0f766e; color: white; font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
        button:hover, a.action:hover { background: #115e59; }
        button:focus-visible, a:focus-visible { outline: 3px solid #0d9488; outline-offset: 3px; }
    </style>
</head>
<body>
    <main>
        <div class="brand">Multi Tenant Platform</div>
        @if ($state === 'confirm')
            <h1>Confirm your new email</h1>
            @if (! empty($newEmail) && ! empty($shopName))
                <p>Confirm <span class="address">{{ $newEmail }}</span> as the shop administrator login and recovery email for <strong>{{ $shopName }}</strong>.</p>
            @else
                <p>Confirm the requested shop administrator login and recovery email change.</p>
            @endif
            <p>The current email remains active until you confirm. After confirmation, existing sessions will be signed out.</p>
            <form method="POST" action="{{ $confirmAction }}">
                @csrf
                <input type="hidden" name="token" id="confirmation-token" value="">
                <button id="confirm-email-button" type="submit" disabled>Confirm email change</button>
            </form>
            <p id="token-error" role="alert" hidden>This link is incomplete. Open the full link from the confirmation email, or request a new one.</p>
            <noscript><p>JavaScript is required to use this confirmation link. Open the link in a browser with JavaScript enabled.</p></noscript>
            <script>
                (() => {
                    const fragment = new URLSearchParams(location.hash.slice(1));
                    const token = fragment.get('token') || '';
                    const valid = /^[a-f0-9]{64}$/.test(token);
                    document.getElementById('confirmation-token').value = valid ? token : '';
                    document.getElementById('confirm-email-button').disabled = !valid;
                    document.getElementById('token-error').hidden = valid;
                    history.replaceState(null, '', location.pathname + location.search);
                })();
            </script>
        @elseif ($state === 'success')
            <h1>Email change confirmed</h1>
            <p>Your new email{{ ! empty($newEmail) ? ' ('.$newEmail.')' : '' }} is now active. Sign in with the new address and your existing password.</p>
            <a class="action" href="{{ $loginUrl }}">Go to shop sign in</a>
        @else
            <h1>Confirmation link unavailable</h1>
            <p>This link is invalid, expired, or has already been used. Request a new email change from your account or platform administrator.</p>
        @endif
    </main>
</body>
</html>
