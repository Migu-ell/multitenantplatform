export default function quotationBuilder({ products = [], initialLines = [], initialDiscountType = 'amount' } = {}) {
    const catalog = Array.isArray(products) ? products.map((product) => ({
        id: Number(product.id),
        name: String(product.name ?? ''),
        sku: String(product.sku ?? ''),
        price: Number(product.price ?? 0),
        stock: Number(product.stock ?? 0),
        tracksStock: product.tracks_stock !== false,
        uom: String(product.uom ?? 'unit'),
    })) : [];
    const byId = new Map(catalog.map((product) => [product.id, product]));
    let nextKey = 0;

    const makeLine = (source = {}) => {
        const product = byId.get(Number(source.id));
        return {
            key: ++nextKey,
            id: product?.id ?? '',
            query: product?.name ?? '',
            quantity: source.quantity ?? 1,
            open: false,
            active: -1,
            error: '',
        };
    };

    return {
        discountType: initialDiscountType === 'percent' ? 'percent' : 'amount',
        lines: (Array.isArray(initialLines) && initialLines.length ? initialLines : [{}]).map(makeLine),

        matches(line) {
            const query = line.query.trim().toLocaleLowerCase();
            const matches = query
                ? catalog.filter((product) => `${product.name} ${product.sku}`.toLocaleLowerCase().includes(query))
                : [...catalog];
            return matches.sort((a, b) => Number(this.unavailable(a)) - Number(this.unavailable(b))).slice(0, 30);
        },

        priceLabel(product) {
            return `₱${product.price.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} / ${product.uom}`;
        },

        stockLabel(product) {
            return product.tracksStock ? (product.stock > 0 ? `${product.stock} in stock` : 'Out of stock') : 'Service · stock not tracked';
        },

        unavailable(product) {
            return product.tracksStock && product.stock <= 0;
        },

        open(line) {
            line.open = true;
            line.active = -1;
        },

        close(line) {
            line.open = false;
            line.active = -1;
        },

        search(line) {
            line.id = '';
            line.error = '';
            line.open = true;
            line.active = -1;
        },

        move(line, step) {
            const options = this.matches(line);
            const count = options.length;
            line.open = true;
            if (!count || options.every((product) => this.unavailable(product))) {
                line.active = -1;
                return;
            }
            let next = line.active;
            do {
                next = next < 0 ? (step > 0 ? 0 : count - 1) : (next + step + count) % count;
            } while (this.unavailable(options[next]));
            line.active = next;
            this.$nextTick(() => document.getElementById(`quotation-option-${line.key}-${line.active}`)?.scrollIntoView({ block: 'nearest' }));
        },

        chooseActive(line) {
            if (!line.open) return;
            const product = this.matches(line)[line.active];
            if (product && !this.unavailable(product)) this.select(line, product);
        },

        select(line, product) {
            if (this.unavailable(product)) return;
            line.id = product.id;
            line.query = product.name;
            line.error = '';
            this.close(line);
            document.getElementById(`quotation-product-${line.key}`)?.focus();
        },

        add() {
            if (this.lines.length >= 100) return;
            const line = makeLine();
            this.lines.push(line);
            this.$nextTick(() => document.getElementById(`quotation-product-${line.key}`)?.focus());
        },

        remove(index) {
            if (this.lines.length > 1) this.lines.splice(index, 1);
        },

        validateSelection(event) {
            const missing = this.lines.find((line) => !line.id);
            const invalid = missing ?? this.lines.find((line) => {
                const product = byId.get(Number(line.id));
                return product?.tracksStock && Number(line.quantity) > product.stock;
            });
            if (!invalid) return;
            event.preventDefault();
            const product = byId.get(Number(invalid.id));
            invalid.error = missing
                ? 'Choose a product or service from the suggestions.'
                : `${product.name} has only ${product.stock} in stock. Reduce the quantity.`;
            invalid.open = Boolean(missing);
            this.$nextTick(() => document.getElementById(`quotation-product-${invalid.key}`)?.focus());
        },
    };
}
