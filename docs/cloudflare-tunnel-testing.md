# Cloudflare Tunnel testing

## Current local services

Start Sail and the tenant-provisioning worker from the production-ready
repository root:

```bash
cd /path/to/saas_capstone-production
./vendor/bin/sail up -d
docker compose exec -d laravel.test php artisan queue:work central_database --queue=provisioning --tries=3 --timeout=900 --sleep=1
```

The queue worker is required for new tenants. Check it with:

```bash
docker compose exec -T laravel.test ps aux | grep 'queue:work'
```

## Quick Tunnel

A Quick Tunnel can expose one fixed Laravel Host header for short-lived testing. It does not provide stable URLs or wildcard tenant subdomains. A second Quick Tunnel can temporarily expose one existing tenant:

```powershell
& 'C:\Program Files (x86)\cloudflared\cloudflared.exe' tunnel --url http://127.0.0.1:80 --http-host-header localhost
```

For a tenant, replace `localhost` with its saved tenant domain. Example:

```powershell
& 'C:\Program Files (x86)\cloudflared\cloudflared.exe' tunnel --url http://127.0.0.1:80 --http-host-header cessnet-twvyi5dgbylb.localhost
```

This creates a separate random URL for that one tenant. It is only suitable for temporary reviewer testing: forms and links generated with the local tenant hostname may not remain inside the Quick Tunnel. Use a named tunnel and wildcard DNS for complete tenant testing. Production uses proxied apex plus wildcard DNS, Full (strict), and an apex/wildcard origin certificate; it never uses a Quick Tunnel.

Keep that process running. It prints a new `trycloudflare.com` URL every time. Stop it with `Stop-Process -Name cloudflared`.

## Static assets for external testers

Do not run `sail npm run dev` while friends use a Quick Tunnel. Vite writes
`public/hot`, which tells their browser to fetch CSS and JavaScript from its own
`localhost:5173`.

Build assets and set `ASSET_URL` to the current Quick Tunnel URL instead:

```bash
./vendor/bin/sail npm run build
./vendor/bin/sail artisan optimize:clear
```

```dotenv
ASSET_URL=https://YOUR-RANDOM-NAME.trycloudflare.com
```

Then remove `public/hot` if it exists, and clear Laravel's caches again:

```bash
rm -f public/hot
./vendor/bin/sail artisan optimize:clear
```

Restarting a Quick Tunnel changes its random URL. Update `ASSET_URL`, clear the
cache, and rebuild only after CSS or JavaScript source changes. Keep Sail and
the provisioning worker running; do not keep `npm run dev` running for public
tests.

## Named Tunnel for tenant testing

For friends to use tenant URLs, first log in and select a Cloudflare zone in the browser:

```powershell
& 'C:\Program Files (x86)\cloudflared\cloudflared.exe' tunnel login
```

Then use a dedicated testing hostname such as `admin.test.example.com` and wildcard `*.test.example.com`. The Cloudflare zone needs DNS access and both records must point to the named tunnel. Update these app settings before use:

```dotenv
APP_URL=https://admin.test.example.com
CENTRAL_DOMAIN=admin.test.example.com
TENANCY_CENTRAL_DOMAINS=admin.test.example.com
APP_CANONICAL_HOST=admin.test.example.com
SESSION_DOMAIN=
```

Keep `SESSION_DOMAIN` empty so central and tenant hosts receive separate host-only cookies. Do not expose MySQL, Redis, Mailpit, or the ML service through the tunnel. The Laravel origin alone should be public.
