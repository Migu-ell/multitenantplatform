<div x-data="{
        tenantAccess: { name: '', url: '', action: 'deactivate' },
        opener: null,
        openConfirmation(detail) {
            this.tenantAccess = detail;
            this.opener = document.activeElement;
            this.$refs.confirmation.showModal();
            this.$refs.cancel.focus();
        },
    }"
     @tenant-access.window="openConfirmation($event.detail)">
    <dialog id="tenant-access-confirm" x-ref="confirmation"
            class="decision-confirmation backdrop:bg-sidebar/60"
            aria-labelledby="tenant-access-title" aria-describedby="tenant-access-message"
            @close="if (opener?.isConnected) opener.focus({ preventScroll: true })">
        <form method="POST" :action="tenantAccess.url" class="p-6">
            @csrf
            <input type="hidden" name="_method" :value="tenantAccess.action === 'activate' ? 'POST' : 'DELETE'">
            <h2 id="tenant-access-title" class="pr-8 text-xl font-semibold text-slate-950"
                x-text="tenantAccess.action === 'activate' ? 'Activate tenant?' : 'Deactivate tenant?'"></h2>
            <p class="mt-4 break-words text-sm text-slate-700">
                <span x-text="tenantAccess.action === 'activate' ? 'Restore staff access to' : 'Deactivate'"></span>
                <strong x-text="tenantAccess.name"></strong>?
            </p>
            <p id="tenant-access-message" class="mt-2 text-sm leading-6 text-slate-600"
               x-text="tenantAccess.action === 'activate'
                   ? 'Staff can sign in again once the tenant passes its readiness checks. Its saved records will stay unchanged.'
                   : 'Staff will lose access until you activate the tenant again. Its database and activity history will be retained, and it will stay in the tenant list as Inactive.'"></p>
            <div class="mt-6 flex flex-wrap justify-end gap-3">
                <button type="button" x-ref="cancel" class="btn-secondary" @click="$refs.confirmation.close()" autofocus>Cancel</button>
                <button type="submit" :class="tenantAccess.action === 'activate' ? 'btn-primary' : 'btn-danger'"
                        x-text="tenantAccess.action === 'activate' ? 'Activate tenant' : 'Deactivate tenant'"></button>
            </div>
        </form>
    </dialog>
</div>
