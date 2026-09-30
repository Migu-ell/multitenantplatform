import '../css/app.css';
import Alpine from 'alpinejs';
import posSystem from './pos-system';
import { readOfflineWorkstation } from './offline-pos-db';
import { registerTenantPwa } from './tenant-pwa';

window.Alpine = Alpine;
Alpine.data('posSystem', posSystem);

const root = document.getElementById('offline-pos-root');
const unavailable = document.getElementById('offline-pos-unavailable');

try {
    const workstation = await readOfflineWorkstation();
    if (workstation) {
        root.setAttribute('x-data', `posSystem(${JSON.stringify({ ...workstation, offlineShell: true })})`);
        root.hidden = false;
        unavailable.hidden = true;
    }
} catch {
    document.getElementById('offline-pos-unavailable-message').textContent =
        'This device cannot verify the account for offline sales. Pending sales have been kept. Reconnect and sign in with the original account.';
}

Alpine.start();
registerTenantPwa();
