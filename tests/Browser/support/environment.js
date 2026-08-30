import path from 'node:path';

const browserPassword =
    process.env.BROWSER_FIXTURE_PASSWORD ?? 'Magjp-browser-2026!';

export const centralURL =
    process.env.BROWSER_BASE_URL ?? 'http://localhost:18080';

export const tenantURL =
    process.env.BROWSER_TENANT_URL ??
    'http://browser-e2e.localhost:18080';

export const chromiumLaunchOptions =
    process.env.BROWSER_DOCKER_HOST_RULES === 'true'
        ? {
              args: [
                  '--host-resolver-rules=MAP localhost 172.30.30.10,MAP browser-e2e.localhost 172.30.30.10',
              ],
          }
        : {};

export const credentials = {
    super_admin: {
        email:
            process.env.BROWSER_SUPER_ADMIN_EMAIL ?? 'admin@magjp.test',
        password: browserPassword,
    },
    shop_admin: {
        email:
            process.env.BROWSER_SHOP_ADMIN_EMAIL ??
            'owner@browser-e2e.test',
        password: browserPassword,
    },
    cashier: {
        email:
            process.env.BROWSER_CASHIER_EMAIL ??
            'cashier@browser-e2e.test',
        password: browserPassword,
    },
    technician: {
        email:
            process.env.BROWSER_TECHNICIAN_EMAIL ??
            'technician@browser-e2e.test',
        password: browserPassword,
    },
};

export function centralPath(pathname = '/') {
    return new URL(pathname, centralURL).toString();
}

export function tenantPath(pathname = '/') {
    return new URL(pathname, tenantURL).toString();
}

export function authState(role) {
    return path.resolve(
        'storage/framework/testing/browser-auth',
        `${role}.json`,
    );
}
