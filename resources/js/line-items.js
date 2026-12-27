/**
 * Editor baris barang untuk dokumen barang masuk, keluar, dan retur.
 *
 * Baris disimpan di state Alpine lalu dirender sebagai input bernama
 * items[i][product_id] dan items[i][quantity], jadi form tetap dikirim
 * sebagai form biasa tanpa endpoint tambahan.
 */
let sequence = 0;

export default function lineItems(initial = [], products = [], bucket = 'good', sources = null) {
    return {
        products,
        // Saldo yang dikoreksi pada penyesuaian stok: good | damaged.
        bucket,
        // Penerimaan barang: daftar pemasok dan batch WIP Jahit per pemasok.
        sources,
        // Mode banyak pemasok / batch: asal dipilih per baris.
        multi: Boolean(sources?.multi),
        rows: initial.length ? initial.map(normalize) : [blankRow()],

        init() {
            // Baris hasil pencarian resi di data import menggantikan isi editor.
            this.onResiItems = (event) => this.replace(event.detail);
            window.addEventListener('resi-items-found', this.onResiItems);
        },

        destroy() {
            window.removeEventListener('resi-items-found', this.onResiItems);
        },

        replace(rows) {
            this.rows = (rows ?? []).length ? rows.map(normalize) : [blankRow()];
            this.syncControls();
        },

        /** Tambahkan baris di bawah yang ada; baris kosong satu-satunya diganti. */
        append(rows) {
            const incoming = (rows ?? []).map(normalize);
            if (! incoming.length) return;

            const blankOnly = this.rows.length === 1 && ! this.rows[0].product_id;
            this.rows = blankOnly ? incoming : this.rows.concat(incoming);
            this.syncControls();
        },

        /**
         * Pindah mode satu/banyak pemasok. Saat masuk mode banyak, baris yang
         * belum punya asal diisi pemasok/batch yang tadi dipilih di atas.
         */
        setMulti(detail) {
            this.multi = Boolean(detail?.on);

            if (this.multi) {
                this.rows.forEach((row) => {
                    if (! row.supplier_id && detail?.supplier) {
                        row.supplier_id = String(detail.supplier);
                        row.sewing_batch_id = detail?.batch ? String(detail.batch) : '';
                    }
                });
            }

            this.syncControls();
        },

        batchesOf(row) {
            return this.sources?.batches?.[row.supplier_id] ?? [];
        },

        batchOf(row) {
            return this.batchesOf(row).find((batch) => String(batch.id) === String(row.sewing_batch_id)) ?? null;
        },

        /** Sisa pcs barang baris ini di batch terpilih, atau null. */
        batchSisa(row) {
            const line = this.batchOf(row)?.items?.find((item) => String(item.product_id) === String(row.product_id));

            return line ? line.quantity : null;
        },

        batchHasProduct(row) {
            const batch = this.batchOf(row);

            return ! batch || ! row.product_id || batch.items.some((item) => String(item.product_id) === String(row.product_id));
        },

        add() {
            this.rows.push(blankRow());

            this.$nextTick(() => {
                this.syncControls();
                this.$refs.rows?.lastElementChild?.querySelector('.ts-control')?.click();
            });
        },

        remove(index) {
            this.rows.splice(index, 1);
            if (! this.rows.length) this.rows.push(blankRow());

            this.syncControls();
        },

        /**
         * Alpine menulis langsung ke select, sedangkan Tom Select menyimpan
         * tampilannya sendiri. Beri tahu agar keduanya kembali sejalan.
         */
        syncControls() {
            this.$nextTick(() => window.dispatchEvent(new CustomEvent('form:sync')));
        },

        product(row) {
            return this.products.find((item) => String(item.id) === String(row.product_id));
        },

        /** Sisa stok setelah baris ini diperhitungkan (dipakai form barang keluar). */
        remaining(row) {
            const product = this.product(row);
            if (! product) return null;

            return product.stock - Number(row.quantity || 0);
        },

        isOverStock(row) {
            const remaining = this.remaining(row);

            return remaining !== null && remaining < 0;
        },

        /**
         * Barang yang sama boleh muncul di beberapa baris — server menjumlahkan
         * keduanya — tetapi operator tetap diberi tahu.
         */
        isDuplicate(row) {
            if (! row.product_id) return false;

            const same = (other) => String(other.product_id) === String(row.product_id)
                && (! this.multi || (String(other.supplier_id) === String(row.supplier_id) && String(other.sewing_batch_id) === String(row.sewing_batch_id)));

            return this.rows.filter(same).length > 1;
        },

        get totalQuantity() {
            return this.sum(() => true);
        },

        get filledRows() {
            return this.rows.filter((row) => row.product_id).length;
        },

        get hasStockProblem() {
            return this.rows.some((row) => this.isOverStock(row));
        },

        /* ---------------------------------------- mode penyesuaian stok */

        /** Saldo tercatat menurut master barang. */
        systemOf(row) {
            const product = this.product(row);

            return (this.bucket === 'damaged' ? product?.damaged : product?.stock) ?? 0;
        },

        /** Selisih hasil hitung fisik terhadap saldo tercatat. */
        differenceOf(row) {
            if (! row.product_id) return 0;

            return Number(row.actual || 0) - this.systemOf(row);
        },

        get increaseQuantity() {
            return this.rows.reduce((total, row) => total + Math.max(0, this.differenceOf(row)), 0);
        },

        get decreaseQuantity() {
            return this.rows.reduce((total, row) => total + Math.max(0, -this.differenceOf(row)), 0);
        },

        get changedRows() {
            return this.rows.filter((row) => row.product_id && this.differenceOf(row) !== 0).length;
        },

        /**
         * Dipakai form retur. Operator mengisi jumlah rusak dan hilang;
         * sisanya terhadap jumlah pada resi berarti layak jual.
         */
        goodOf(row) {
            return Math.max(0, Number(row.quantity || 0) - Number(row.damaged || 0) - Number(row.missing || 0));
        },

        isOverChecked(row) {
            return Number(row.damaged || 0) + Number(row.missing || 0) > Number(row.quantity || 0);
        },

        get goodQuantity() {
            return this.rows.filter((row) => row.product_id).reduce((total, row) => total + this.goodOf(row), 0);
        },

        /** Penerimaan barang: unit di surat jalan yang tidak datang. */
        shortOf(row) {
            if (row.expected === '' || row.expected === null) return 0;

            return Math.max(0, Number(row.expected) - Number(row.quantity || 0));
        },

        surplusOf(row) {
            if (row.expected === '' || row.expected === null) return 0;

            return Math.max(0, Number(row.quantity || 0) - Number(row.expected));
        },

        get shortQuantity() {
            return this.rows.filter((row) => row.product_id).reduce((total, row) => total + this.shortOf(row), 0);
        },

        get damagedQuantity() {
            return this.total((row) => row.damaged);
        },

        get missingQuantity() {
            return this.total((row) => row.missing);
        },

        total(pick) {
            return this.rows
                .filter((row) => row.product_id)
                .reduce((sum, row) => sum + Number(pick(row) || 0), 0);
        },

        sum(predicate) {
            return this.rows
                .filter((row) => row.product_id && predicate(row))
                .reduce((total, row) => total + Number(row.quantity || 0), 0);
        },
    };
}

function blankRow() {
    return normalize({});
}

function normalize(row) {
    return {
        // Kunci stabil supaya Alpine membuang elemen baris yang benar saat
        // dihapus, bukan menggeser isinya ke elemen tetangga.
        key: `row-${++sequence}`,
        product_id: String(row.product_id ?? ''),
        quantity: Number(row.quantity ?? 1),
        damaged: Number(row.damaged ?? 0),
        missing: Number(row.missing ?? 0),
        // Jumlah di surat jalan (penerimaan barang). Kosong = tidak dicatat.
        expected: row.expected === null || row.expected === undefined || row.expected === '' ? '' : Number(row.expected),
        actual: Number(row.actual ?? 0),
        note: row.note ?? '',
        supplier_id: String(row.supplier_id ?? ''),
        sewing_batch_id: String(row.sewing_batch_id ?? ''),
    };
}
