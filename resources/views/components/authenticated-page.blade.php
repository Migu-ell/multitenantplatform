<meta name="magjp-authenticated-page" content="{{ \App\Support\Auth\AuthenticatedPageIdentity::current() }}"
      data-verify-url="{{ url('/auth/page-session') }}"
      data-login-url="{{ tenancy()->initialized ? route('login') : route('admin.login') }}"
      data-offline-pos="{{ tenancy()->initialized && request()->is('sales/create') ? 'true' : 'false' }}">
<style>html[data-auth-page-hidden] body { visibility: hidden !important; }</style>
<script>try { if (performance.getEntriesByType('navigation')[0]?.type === 'back_forward') document.documentElement.setAttribute('data-auth-page-hidden', ''); } catch (_) {}</script>
