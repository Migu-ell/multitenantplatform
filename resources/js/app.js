import './bootstrap';

import focus from '@alpinejs/focus';
import Alpine from 'alpinejs';
import './analytics-forecast';
import inventoryImportStatus from './inventory-import-status';
import posSystem from './pos-system';
import provisioningPoller from './provisioning-poller';
import shopDashboardPoller from './shop-dashboard-poller';
import {
    installOfflineLogoutGuard,
    registerTenantPwa,
} from './tenant-pwa';

window.Alpine = Alpine;

Alpine.plugin(focus);
Alpine.data('posSystem', posSystem);
Alpine.data('provisioningPoller', provisioningPoller);
Alpine.data('shopDashboardPoller', shopDashboardPoller);
Alpine.data('inventoryImportStatus', inventoryImportStatus);

installOfflineLogoutGuard();
registerTenantPwa();

window.MAGJP = window.MAGJP || {};

let chartModulePromise;

window.MAGJP.loadChart = () => {
    if (!chartModulePromise) {
        chartModulePromise = import('chart.js/auto')
            .then(({ default: Chart }) => Chart)
            .catch((error) => {
                chartModulePromise = undefined;
                throw error;
            });
    }

    return chartModulePromise;
};

Alpine.start();
