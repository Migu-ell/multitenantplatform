import './bootstrap';
import { installAuthenticatedPageGuard } from './authenticated-page';

import focus from '@alpinejs/focus';
import Alpine from 'alpinejs';
import tenantLogin from './tenant-login';
import './analytics-forecast';
import { installDecisionConfirmations } from './decision-confirmation';
import { installFormRefinements } from './form-refinements';
import { installPasswordRecovery } from './password-recovery';
import { installWorkspaceUx } from './workspace-ux';
import inventoryImportStatus from './inventory-import-status';
import productInventorySearch from './product-inventory-search';
import posSystem from './pos-system';
import quotationBuilder from './quotation-builder';
import provisioningPoller from './provisioning-poller';
import shopDashboardPoller from './shop-dashboard-poller';
import {
    installOfflineLogoutGuard,
    registerTenantPwa,
} from './tenant-pwa';

window.Alpine = Alpine;

Alpine.plugin(focus);
Alpine.data('tenantLogin', tenantLogin);
Alpine.data('posSystem', posSystem);
Alpine.data('quotationBuilder', quotationBuilder);
Alpine.data('provisioningPoller', provisioningPoller);
Alpine.data('shopDashboardPoller', shopDashboardPoller);
Alpine.data('inventoryImportStatus', inventoryImportStatus);
Alpine.data('productInventorySearch', productInventorySearch);

installAuthenticatedPageGuard();
installOfflineLogoutGuard();
installDecisionConfirmations();
installFormRefinements();
installWorkspaceUx();
installPasswordRecovery();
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
