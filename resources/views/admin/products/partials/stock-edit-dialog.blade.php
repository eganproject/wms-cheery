{{--
    Dialog Edit Stok (khusus Super Admin). Cukup dipasang sekali per halaman;
    tombol pemicunya mengirim event `edit-stock` berisi data barangnya.

    Yang diketik adalah angka stok akhir. Server membukukan selisihnya sebagai
    dokumen Penyesuaian Stok yang langsung disetujui, dan menolak bila stoknya
    sudah bergerak sejak dialog dibuka (angka "expected_*").
--}}
@if (auth()->user()?->isSuperAdmin())
    <div x-data="{
            show: false,
            busy: false,
            p: { id: null, name: '', sku: '', unit: '', stock: 0, damaged: 0, held: 0, url: '' },
            stock: '',
            damaged: '',
            reason: 'Koreksi salah input',
            note: '',
            open(detail) {
                this.p = Object.assign({ held: 0, damaged: 0 }, detail);
                this.stock = String(this.p.stock);
                this.damaged = String(this.p.damaged);
                this.reason = 'Koreksi salah input';
                this.note = '';
                this.busy = false;
                this.show = true;
                this.$nextTick(() => { this.$refs.stockInput?.focus(); this.$refs.stockInput?.select(); });
            },
            num(value) {
                const text = String(value ?? '').trim();
                return /^\d{1,7}$/.test(text) ? parseInt(text, 10) : null;
            },
            fmt(value) { return Number(value).toLocaleString('id-ID'); },
            signed(value) { return value > 0 ? '+' + this.fmt(value) : (value < 0 ? '−' + this.fmt(-value) : '0'); },
            get goodValue() { return this.num(this.stock); },
            get damagedValue() { return this.num(this.damaged); },
            get goodDiff() { return this.goodValue === null ? 0 : this.goodValue - this.p.stock; },
            get damagedDiff() { return this.damagedValue === null ? 0 : this.damagedValue - this.p.damaged; },
            get goodError() {
                if (this.goodValue === null) return 'Isi bilangan bulat 0 atau lebih.';
                if (this.goodValue < this.p.stock && this.goodValue < this.p.held) {
                    return `Minimal ${this.fmt(this.p.held)} ${this.p.unit}: sudah dikemas di QC Kemas dan menunggu serah terima.`;
                }
                return null;
            },
            get damagedError() { return this.damagedValue === null ? 'Isi bilangan bulat 0 atau lebih.' : null; },
            get changed() { return this.goodDiff !== 0 || this.damagedDiff !== 0; },
            get canSave() { return ! this.busy && ! this.goodError && ! this.damagedError && this.changed && this.reason !== ''; },
            submit(event) {
                if (! this.canSave) { event.preventDefault(); return; }
                this.busy = true;
                // Bila permintaan gagal di jaringan, tombolnya bisa dipakai lagi.
                setTimeout(() => { this.busy = false; }, 10000);
            },
         }"
         x-on:edit-stock.window="open($event.detail)">
        <template x-teleport="body">
            <div x-show="show" x-cloak class="fixed inset-0 z-[70] flex items-end justify-center p-3 sm:items-start sm:p-4 sm:pt-[10vh]"
                 role="dialog" aria-modal="true" aria-labelledby="stock-edit-title">
                <div x-show="show"
                     x-transition:enter="ease-out duration-150" x-transition:enter-start="opacity-0"
                     x-transition:leave="ease-in duration-100" x-transition:leave-end="opacity-0"
                     x-on:click="show = false" class="fixed inset-0 bg-ink-950/30"></div>

                <form method="POST" :action="p.url" x-on:submit="submit($event)"
                      x-show="show"
                      x-transition:enter="ease-out duration-150" x-transition:enter-start="opacity-0 translate-y-2"
                      x-transition:leave="ease-in duration-100" x-transition:leave-end="opacity-0 translate-y-2"
                      x-on:keydown.escape.window="show = false"
                      class="relative w-full max-w-lg overflow-hidden rounded-xl bg-white shadow-lift">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="expected_stock" :value="p.stock">
                    <input type="hidden" name="expected_damaged_stock" :value="p.damaged">

                    <div class="flex items-start justify-between gap-3 px-5 pt-4">
                        <div class="min-w-0">
                            <h3 id="stock-edit-title" class="text-lg font-semibold text-ink-950">Edit Stok</h3>
                            <p class="mt-0.5 text-sm text-ink-600">
                                <span class="font-mono text-xs text-ink-500" x-text="p.sku"></span>
                                <span class="break-words" x-text="p.name"></span>
                            </p>
                        </div>
                        <button type="button" x-on:click="show = false" class="btn btn-ghost btn-icon -mr-2 text-ink-500">
                            <x-icon name="close" class="h-4 w-4" />
                            <span class="sr-only">Tutup</span>
                        </button>
                    </div>

                    <div class="space-y-4 px-5 pb-5 pt-4">
                        {{-- Stok layak jual --}}
                        <div>
                            <label for="stock-edit-good" class="text-sm font-medium text-ink-950">Stok layak jual</label>
                            <div class="mt-1.5 flex items-center gap-3">
                                <div class="w-24 shrink-0 text-sm text-ink-500">
                                    Sekarang
                                    <p class="text-base font-semibold text-ink-950" x-text="fmt(p.stock)"></p>
                                </div>
                                <x-icon name="arrow-right" class="h-4 w-4 shrink-0 text-ink-300" />
                                <input id="stock-edit-good" x-ref="stockInput" name="stock" type="number" min="0" max="9999999" step="1"
                                       inputmode="numeric" required x-model="stock"
                                       class="form-control w-32 text-right text-base font-semibold">
                                <span class="text-sm text-ink-500" x-text="p.unit"></span>
                                <span class="ml-auto whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                      :class="goodDiff > 0 ? 'bg-green-100 text-green-700' : (goodDiff < 0 ? 'bg-red-100 text-red-700' : 'bg-ink-100 text-ink-500')"
                                      x-text="goodDiff === 0 ? 'tetap' : signed(goodDiff)"></span>
                            </div>
                            <p x-show="goodError" x-text="goodError" class="mt-1.5 text-xs text-red-600"></p>
                            <p x-show="p.held > 0" class="mt-1.5 text-xs text-amber-700"
                               x-text="`${fmt(p.held)} ${p.unit} sudah di paket QC Kemas (belum diserahkan) dan masih termasuk stok ini.`"></p>
                        </div>

                        {{-- Stok rusak --}}
                        <div>
                            <label for="stock-edit-damaged" class="text-sm font-medium text-ink-950">Stok rusak</label>
                            <div class="mt-1.5 flex items-center gap-3">
                                <div class="w-24 shrink-0 text-sm text-ink-500">
                                    Sekarang
                                    <p class="text-base font-semibold text-ink-950" x-text="fmt(p.damaged)"></p>
                                </div>
                                <x-icon name="arrow-right" class="h-4 w-4 shrink-0 text-ink-300" />
                                <input id="stock-edit-damaged" name="damaged_stock" type="number" min="0" max="9999999" step="1"
                                       inputmode="numeric" required x-model="damaged"
                                       class="form-control w-32 text-right text-base font-semibold">
                                <span class="text-sm text-ink-500" x-text="p.unit"></span>
                                <span class="ml-auto whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                      :class="damagedDiff > 0 ? 'bg-green-100 text-green-700' : (damagedDiff < 0 ? 'bg-red-100 text-red-700' : 'bg-ink-100 text-ink-500')"
                                      x-text="damagedDiff === 0 ? 'tetap' : signed(damagedDiff)"></span>
                            </div>
                            <p x-show="damagedError" x-text="damagedError" class="mt-1.5 text-xs text-red-600"></p>
                        </div>

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label for="stock-edit-reason" class="text-sm font-medium text-ink-950">Alasan</label>
                                <select id="stock-edit-reason" name="reason" x-model="reason" required class="form-control mt-1.5">
                                    @foreach (\App\Models\StockAdjustment::reasons() as $reason)
                                        <option value="{{ $reason }}">{{ $reason }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="stock-edit-note" class="text-sm font-medium text-ink-950">Catatan <span class="font-normal text-ink-400">(opsional)</span></label>
                                <input id="stock-edit-note" name="note" type="text" maxlength="500" x-model="note"
                                       placeholder="Misal: hitung ulang rak A3" class="form-control mt-1.5">
                            </div>
                        </div>

                        <p class="flex items-start gap-1.5 rounded-lg bg-ink-50 px-3 py-2 text-xs text-ink-600">
                            <x-icon name="info" class="mt-px h-3.5 w-3.5 shrink-0 text-ink-400" />
                            <span>Perubahan dicatat sebagai <strong>Penyesuaian Stok</strong> yang langsung disetujui, jadi tetap tercatat di Mutasi Stok dan kartu stok barang ini.</span>
                        </p>
                    </div>

                    <div class="flex flex-col-reverse gap-2 border-t border-ink-100 bg-white px-5 py-3 sm:flex-row sm:items-center sm:justify-end">
                        <x-ui.button type="button" variant="secondary" x-on:click="show = false">Batal</x-ui.button>
                        <button type="submit" class="btn btn-primary w-full sm:w-auto" :disabled="! canSave"
                                :class="! canSave && 'cursor-not-allowed opacity-50'">
                            <x-icon name="check" class="h-4 w-4" />
                            <span x-text="busy ? 'Menyimpan…' : (changed ? 'Simpan Penyesuaian' : 'Belum ada perubahan')"></span>
                        </button>
                    </div>
                </form>
            </div>
        </template>
    </div>
@endif
