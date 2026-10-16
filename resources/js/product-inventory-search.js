export default function productInventorySearch() {
    return {
        query: '',
        loading: false,
        status: '',
        request: null,
        root: null,

        init() {
            this.root = this.$el;
            this.query = this.root.querySelector('#product-search')?.value ?? '';
        },

        async searchNow() {
            const form = this.root.querySelector('form[role="search"]');
            const submittedQuery = form.elements.q.value;
            const url = new URL(form.action);
            const parameters = new URLSearchParams(new FormData(form));
            for (const [name, value] of parameters) {
                if (value !== '') url.searchParams.set(name, value);
            }
            if (!this.query.trim()) url.searchParams.delete('q');
            url.searchParams.delete('page');

            this.request?.abort();
            const request = new AbortController();
            this.request = request;
            this.loading = true;
            this.status = 'Searching products…';

            try {
                const response = await fetch(url, {
                    headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                    signal: request.signal,
                });
                if (!response.ok) throw new Error('Search failed');

                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const nextResults = page.querySelector('#inventory-results');
                const nextSummary = page.querySelector('#inventory-summary');
                if (!nextResults || !nextSummary) throw new Error('Search response is incomplete');
                if (request.signal.aborted || this.request !== request || form.elements.q.value !== submittedQuery) return;

                this.root.querySelector('#inventory-results').innerHTML = nextResults.innerHTML;
                this.root.querySelector('#inventory-summary').innerHTML = nextSummary.innerHTML;
                history.replaceState(history.state, '', url);
                const count = page.querySelector('#inventory-results .inventory-result-count')?.textContent;
                this.status = count ?? 'Product results updated.';
            } catch (error) {
                if (error.name !== 'AbortError') {
                    this.status = 'Search could not update. Press Search to retry.';
                }
            } finally {
                if (this.request === request) {
                    this.loading = false;
                    this.request = null;
                }
            }
        },

        async clearSearch() {
            this.query = '';
            await this.$nextTick();
            this.searchNow();
            this.root.querySelector('#product-search').focus();
        },
    };
}
