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
        // Kiriman (pemasok + batch) di mode banyak pemasok.
        sections: [],
        // Mode satu pemasok: batch WIP Jahit yang dipilih di atas (atau null).
        singleBatch: null,
        rows: initial.length ? initial.map(normalize) : [blankRow()],

        init() {
            if (this.multi) this.buildSections();

            // Baris hasil pencarian resi di data import menggantikan isi editor.
            this.onResiItems = (event) => this.replace(event.detail);
            window.addEventListener('resi-items-found', this.onResiItems);

            this.onSingleBatch = (event) => { this.singleBatch = event.detail?.batch ?? null; };
            window.addEventListener('inbound-single-batch', this.onSingleBatch);
        },

        destroy() {
            window.removeEventListener('resi-items-found', this.onResiItems);
            window.removeEventListener('inbound-single-batch', this.onSingleBatch);
        },

        replace(rows) {
            this.rows = (rows ?? []).length ? rows.map(normalize) : [blankRow()];
            this.syncControls();
        },

        /**
         * Tambahkan baris di bawah yang ada; baris kosong satu-satunya diganti.
         * Di mode banyak pemasok, baris masuk ke kiriman dengan asal yang sama
         * (dibuat bila belum ada).
         */
        append(rows) {
            const incoming = (rows ?? []).map(normalize);
            if (! incoming.length) return;

            if (this.multi) {
                this.rows = this.rows.filter((row) => row.product_id);
                incoming.forEach((row) => {
                    row.section = this.findOrCreateSection(row.supplier_id, row.sewing_batch_id).key;
                });
                this.rows = this.rows.concat(incoming);
                this.sections = this.sections.filter((section) => section.supplier_id || section.sewing_batch_id || this.rowsOf(section).length);
            } else {
                const blankOnly = this.rows.length === 1 && ! this.rows[0].product_id;
                this.rows = blankOnly ? incoming : this.rows.concat(incoming);
            }

            this.syncControls();
        },

        /* ------------------------------ mode banyak pemasok / batch WIP */

        /**
         * Pindah mode satu/banyak pemasok. Saat masuk mode banyak, baris yang
         * belum punya asal diisi pemasok/batch yang tadi dipilih di atas, lalu
         * baris dikelompokkan per kiriman (pemasok + batch).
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
                this.buildSections();
            }

            this.syncControls();
        },

        buildSections() {
            this.sections = [];
            this.rows.forEach((row) => {
                row.section = this.findOrCreateSection(row.supplier_id, row.sewing_batch_id).key;
            });
        },

        findOrCreateSection(supplierId, batchId) {
            const found = this.sections.find((section) => String(section.supplier_id) === String(supplierId ?? '')
                && String(section.sewing_batch_id) === String(batchId ?? ''));

            return found ?? this.addSection(supplierId, batchId, false);
        },

        /** Kiriman baru; withRow menambahkan satu baris kosong di dalamnya. */
        addSection(supplierId = '', batchId = '', withRow = true) {
            const section = { key: `section-${++sequence}`, supplier_id: String(supplierId ?? ''), sewing_batch_id: String(batchId ?? '') };
            this.sections.push(section);

            if (withRow) {
                this.rows.push(normalize({ supplier_id: section.supplier_id, sewing_batch_id: section.sewing_batch_id, section: section.key }));
                this.syncControls();
            }

            return section;
        },

        removeSection(section) {
            this.rows = this.rows.filter((row) => row.section !== section.key);
            this.sections = this.sections.filter((item) => item.key !== section.key);

            if (! this.sections.length) this.addSection();
            this.syncControls();
        },

        rowsOf(section) {
            return this.rows.filter((row) => row.section === section.key);
        },

        sectionOf(row) {
            return this.sections.find((section) => section.key === row.section) ?? null;
        },

        /** Asal kiriman berubah: semua barisnya ikut. */
        updateSection(section, resetBatch = false) {
            if (resetBatch) section.sewing_batch_id = '';
            this.rowsOf(section).forEach((row) => {
                row.supplier_id = section.supplier_id;
                row.sewing_batch_id = section.sewing_batch_id;
            });
        },

        addRowTo(section) {
            this.rows.push(normalize({ supplier_id: section.supplier_id, sewing_batch_id: section.sewing_batch_id, section: section.key }));
            this.syncControls();
        },

        /** Isi kiriman ini dengan sisa per varian dari batchnya. */
        fillFromBatch(section) {
            const batch = this.batchOf(section);
            if (! batch) return;

            const keep = this.rowsOf(section).filter((row) => row.product_id);
            const known = new Set(keep.map((row) => String(row.product_id)));
            const extra = batch.items
                .filter((item) => ! known.has(String(item.product_id)))
                .map((item) => normalize({ product_id: item.product_id, quantity: item.quantity, supplier_id: section.supplier_id, sewing_batch_id: section.sewing_batch_id, section: section.key }));

            this.rows = this.rows.filter((row) => row.section !== section.key || row.product_id).concat(extra);
            this.syncControls();
        },

        supplierName(id) {
            return this.sources?.suppliers?.find((supplier) => String(supplier.id) === String(id))?.name ?? null;
        },

        sectionQuantity(section) {
            return this.rowsOf(section).filter((row) => row.product_id).reduce((total, row) => total + Number(row.quantity || 0), 0);
        },

        batchesOf(row) {
            return this.sources?.batches?.[row.supplier_id] ?? [];
        },

        /** Batch terpilih untuk baris atau kiriman (keduanya punya supplier_id + sewing_batch_id). */
        batchOf(row) {
            if (! this.multi) return this.singleBatch;

            return this.batchesOf(row).find((batch) => String(batch.id) === String(row.sewing_batch_id)) ?? null;
        },

        /** Sisa pcs barang baris ini di batch terpilih, atau null. */
        batchSisa(row) {
            const line = this.batchOf(row)?.items?.find((item) => String(item.product_id) === String(row.product_id));

            return line ? line.quantity : null;
        },

        batchHasProduct(row) {
            const batch = this.batchOf(row);

            if (! batch || ! row.product_id) return true;

            // Semua varian batch (termasuk yang sudah lengkap), bukan hanya yang bersisa.
            const ids = batch.product_ids ?? batch.items.map((item) => item.product_id);

            return ids.some((id) => String(id) === String(row.product_id));
        },

        /** Posisi baris di daftar utama, untuk nama input items[i][...]. */
        indexOf(row) {
            return this.rows.indexOf(row);
        },

        add() {
            // Mode banyak pemasok: baris baru masuk ke kiriman terakhir.
            if (this.multi && this.sections.length) {
                this.addRowTo(this.sections[this.sections.length - 1]);

                return;
            }

            this.rows.push(blankRow());

            this.$nextTick(() => {
                this.syncControls();
                [...(this.$refs.rows?.querySelectorAll('.ts-control') ?? [])].pop()?.click();
            });
        },

        remove(index) {
            const [removed] = this.rows.splice(index, 1);

            // Di mode banyak pemasok, kiriman tidak dibiarkan kosong tanpa baris.
            if (this.multi && removed && ! this.rows.some((row) => row.section === removed.section)) {
                const section = this.sectionOf(removed) ?? this.sections.find((item) => item.key === removed.section);
                if (section) this.rows.push(normalize({ supplier_id: section.supplier_id, sewing_batch_id: section.sewing_batch_id, section: section.key }));
            }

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
        section: row.section ?? null,
    };
}
