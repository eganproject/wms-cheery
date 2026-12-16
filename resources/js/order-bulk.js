/**
 * Pilih banyak pesanan di halaman Pesanan untuk aksi massal.
 *
 * Pilihan disimpan di sessionStorage (per saringan yang sama persis) supaya
 * tetap ada saat pindah halaman. Setiap pesanan yang dicentang membawa
 * ringkasannya sendiri (unit, SKU, tahap), sehingga jumlah unit dan SKU
 * pilihan dari beberapa halaman tetap benar tanpa bertanya ke server.
 *
 * "Pilih seluruh hasil saringan" tidak mengirim daftar id: server menyaring
 * ulang dengan saringan yang sama. Ringkasannya diminta sekali ke server.
 */
const STORAGE_KEY = 'wms.orders.bulk-selection';

const number = (value) => new Intl.NumberFormat('id-ID').format(value ?? 0);

export default function orderBulk(config) {
    return {
        ids: config.ids ?? [],
        rows: config.rows ?? {},
        total: config.total ?? 0,
        key: config.key ?? '',

        selected: [],
        meta: {},
        allFiltered: false,
        summary: null,
        loading: false,
        panel: null,

        init() {
            this.restore();

            this.$watch('selected', (value) => {
                // Ringkasan baris yang baru dicentang diambil dari halaman ini;
                // yang dilepas dibuang dari ringkasan.
                const meta = {};
                value.forEach((id) => {
                    meta[id] = this.rows[id] ?? this.meta[id] ?? { u: 0, s: [], g: '' };
                });
                this.meta = meta;
                this.remember();
            });
            this.$watch('allFiltered', () => this.remember());
        },

        /* ------------------------------------------------------ tampilan */

        get pageChosen() {
            return this.ids.length > 0 && this.ids.every((id) => this.selected.includes(id));
        },

        get pageSome() {
            return ! this.pageChosen && this.ids.some((id) => this.selected.includes(id));
        },

        get offPage() {
            return this.selected.filter((id) => ! this.ids.includes(id)).length;
        },

        get count() {
            return this.allFiltered ? this.total : this.selected.length;
        },

        /** Unit, SKU berbeda, dan sebaran tahap dari pilihan. */
        get totals() {
            if (this.allFiltered) {
                return this.summary ?? { orders: this.total, units: null, skus: null, stages: {} };
            }

            const skus = new Set();
            const stages = {};
            let units = 0;

            this.selected.forEach((id) => {
                const row = this.meta[id] ?? this.rows[id];
                if (! row) return;
                units += row.u;
                row.s.forEach((sku) => skus.add(sku));
                if (row.g) stages[row.g] = (stages[row.g] ?? 0) + 1;
            });

            return { orders: this.selected.length, units, skus: skus.size, stages };
        },

        get headline() {
            return this.allFiltered
                ? `Seluruh ${number(this.total)} pesanan sesuai saringan dipilih`
                : `${number(this.selected.length)} pesanan dipilih`;
        },

        get detail() {
            const totals = this.totals;
            const parts = [];

            if (totals.units === null) {
                return this.loading ? 'Menghitung unit dan SKU…' : '';
            }

            parts.push(`${number(totals.units)} unit`);
            parts.push(`${number(totals.skus)} SKU berbeda`);

            const stages = Object.entries(totals.stages ?? {});
            if (stages.length > 1) {
                parts.push(stages.map(([label, count]) => `${label} ${number(count)}`).join(' · '));
            }

            return parts.join(' · ');
        },

        isSelected(id) {
            return this.selected.includes(id);
        },

        /* ------------------------------------------------------- pilihan */

        toggle(id) {
            this.allFiltered = false;
            this.selected = this.isSelected(id)
                ? this.selected.filter((value) => value !== id)
                : [...this.selected, id];
        },

        togglePage() {
            this.allFiltered = false;
            this.selected = this.pageChosen
                ? this.selected.filter((id) => ! this.ids.includes(id))
                : [...new Set([...this.selected, ...this.ids])];
        },

        async chooseEverything() {
            this.selected = [...new Set([...this.selected, ...this.ids])];
            this.allFiltered = true;
            this.summary = null;
            this.loading = true;

            try {
                const response = await fetch(config.summaryUrl, { headers: { Accept: 'application/json' } });
                if (response.ok) {
                    this.summary = await response.json();
                    this.total = this.summary.orders;
                }
            } catch {
                // Ringkasan hanya keterangan; aksinya tetap jalan tanpa itu.
            } finally {
                this.loading = false;
            }
        },

        clearAll() {
            this.selected = [];
            this.allFiltered = false;
            this.summary = null;
            this.panel = null;
        },

        open(panel) {
            this.panel = this.panel === panel ? null : panel;
        },

        /* --------------------------------------------------- penyimpanan */

        restore() {
            const stored = this.read();

            if (! stored || stored.key !== this.key) {
                this.forget();

                return;
            }

            this.meta = stored.meta ?? {};
            this.selected = stored.selected ?? [];
            this.allFiltered = stored.allFiltered ?? false;

            if (this.allFiltered) {
                this.chooseEverything();
            }
        },

        remember() {
            this.write({ key: this.key, selected: this.selected, meta: this.meta, allFiltered: this.allFiltered });
        },

        forget() {
            try {
                sessionStorage.removeItem(STORAGE_KEY);
            } catch {
                // Penyimpanan diblokir peramban; pilihan cukup berlaku sehalaman.
            }
        },

        read() {
            try {
                return JSON.parse(sessionStorage.getItem(STORAGE_KEY));
            } catch {
                return null;
            }
        },

        write(value) {
            try {
                sessionStorage.setItem(STORAGE_KEY, JSON.stringify(value));
            } catch {
                // Mode privat atau kuota penuh: pilihan tetap jalan di halaman ini.
            }
        },
    };
}
