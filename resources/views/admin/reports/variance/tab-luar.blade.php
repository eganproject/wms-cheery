{{--
    Kurang dari Pihak Luar: barang yang sudah kurang sejak datang dari luar
    gudang, dikumpulkan per sumber supaya bisa ditagih. Semua dalam unit.
--}}
@php
    $num = fn ($value) => number_format((int) $value, 0, ',', '.');
    $totals = $external['totals'];
    $sectionUrl = fn (string $key) => route('admin.reports.variance', array_filter(
        ['tab' => 'luar', 'bagian' => $key === 'pemasok' ? null : $key] + $filters->periodQuery() + ['search' => $filters->search],
    ));
    $fabricText = collect($totals['fabric_by_unit'])
        ->map(fn ($qty, $unit) => \App\Models\Fabric::formatQuantity($qty, $unit))
        ->implode(' + ');
    $cards = [
        'pemasok' => ['Kurang dari Pemasok', $num($totals['supplier']).' pcs', 'truck', 'Diterima kurang dari surat jalan',
            'Selisih antara jumlah di surat jalan pemasok dan jumlah yang benar-benar diterima, dari Penerimaan Barang yang sudah disetujui. Hanya baris yang kolom "Surat jalan"-nya diisi.'],
        'penjahit' => ['Kurang dari Penjahit', $num($totals['tailor']).' pcs', 'supplier', $num($totals['tailor_waiting']).' pcs masih ditunggu',
            'Pcs yang dikirim ke penjahit tetapi batchnya sudah ditutup tanpa diterima lengkap. "Masih ditunggu" = batch yang sudah mulai diterima tetapi sisanya belum kembali.'],
        'retur' => ['Retur Tidak Lengkap', $num($totals['return']).' pcs', 'return', $num($totals['return_receipts']).' paket retur',
            'Barang yang tercatat di resi retur tetapi tidak ada di dalam paket. Bahan klaim ke marketplace.'],
        'pengganti' => ['Pengganti Belum Datang', $num($totals['replacement']).' pcs', 'clock', 'Saat ini, semua tanggal',
            'Barang rusak yang sudah dikembalikan ke pemasok dan penggantinya belum diterima. Ini keadaan saat ini, tidak mengikuti periode.'],
        'kain' => ['Kain Reject & Hilang', $num($totals['fabric']).' catatan', 'layers', $fabricText !== '' ? $fabricText : 'Tidak ada',
            'Kain cacat atau hilang yang dicatat di menu Kain Reject & Hilang dan tidak dibatalkan.'],
    ];
@endphp

<div class="mb-3 rounded-xl border border-sky-100 bg-sky-50 px-4 py-3 text-sm text-sky-800">
    Barang yang <strong>sudah kurang sejak datang dari luar gudang</strong>, bukan hilang di dalam gudang. Dipakai untuk menagih pemasok, penjahit, dan marketplace.
    Periode <span class="font-semibold">{{ $filters->label() }}</span>.
</div>

<div class="mb-4 grid grid-cols-2 gap-3 xl:grid-cols-5">
    @foreach ($cards as $key => [$label, $value, $icon, $hint, $info])
        <x-ui.stat-card :label="$label" :value="$value" :icon="$icon" :hint="$hint" :info="$info"
                        :href="$sectionUrl($key)" :accent="$section === $key"
                        :class="$section === $key ? 'ring-2 ring-brand-400' : ''" />
    @endforeach
</div>

@if ($section === 'pemasok')
    @if ($external['suppliers']->isNotEmpty())
        <div class="mb-4 overflow-hidden rounded-2xl border border-ink-100 bg-white">
            <div class="border-b border-ink-100 px-4 py-2.5 text-sm font-semibold text-ink-950">Rekap per pemasok</div>
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Pemasok</th>
                            <th class="text-right">Penerimaan</th>
                            <th class="text-right">Baris</th>
                            <th class="text-right">Surat Jalan</th>
                            <th class="text-right">Diterima</th>
                            <th class="text-right">Kurang</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($external['suppliers'] as $row)
                            <tr>
                                <td class="text-sm font-medium">
                                    @if ($row->supplier_id)
                                        <a class="hover:underline" href="{{ route('admin.suppliers.show', $row->supplier_id) }}">{{ $row->name }}</a>
                                    @else
                                        {{ $row->name }}
                                    @endif
                                </td>
                                <td class="text-right text-sm">{{ $num($row->documents) }}×</td>
                                <td class="text-right text-sm">{{ $num($row->lines) }}</td>
                                <td class="text-right text-sm">{{ $num($row->expected) }}</td>
                                <td class="text-right text-sm">{{ $num($row->received) }}</td>
                                <td class="text-right text-sm"><span class="font-semibold text-rose-600">−{{ $num($row->short) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($sectionRows->isEmpty())
            <x-ui.empty-state icon="check-circle" title="Tidak ada kiriman pemasok yang kurang"
                              description="Belum ada Penerimaan Barang yang diterima kurang dari surat jalan pada periode ini. Isi kolom &quot;Surat jalan&quot; saat menerima barang supaya kekurangannya tercatat di sini." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Penerimaan</th>
                            <th>Pemasok</th>
                            <th>Barang</th>
                            <th class="text-right">Surat Jalan</th>
                            <th class="text-right">Diterima</th>
                            <th class="text-right">Kurang</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sectionRows as $line)
                            <tr>
                                <td class="text-sm">
                                    <a class="font-medium hover:underline" href="{{ route('admin.inbounds.show', $line->inbound) }}">{{ $line->inbound->code }}</a>
                                    <p class="text-xs text-ink-500">{{ $line->inbound->date->translatedFormat('d M Y') }}@if ($line->inbound->reference) · SJ {{ $line->inbound->reference }}@endif</p>
                                </td>
                                <td class="text-sm">{{ $line->supplier }}</td>
                                <td class="text-sm">
                                    <div class="flex items-center gap-2">
                                        <x-ui.product-image :product="$line->product" size="xs" />
                                        <div class="min-w-0">
                                            <p class="font-medium">{{ $line->product?->sku }}</p>
                                            <p class="truncate text-xs text-ink-500">{{ $line->product?->name }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-right text-sm">{{ $num($line->expected) }}</td>
                                <td class="text-right text-sm">{{ $num($line->received) }}</td>
                                <td class="text-right text-sm"><span class="font-semibold text-rose-600">−{{ $num($line->short) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui.pagination :paginator="$sectionRows" unit="baris" />
        @endif
    </div>
@elseif ($section === 'penjahit')
    @if ($external['tailors']->isNotEmpty())
        <div class="mb-4 overflow-hidden rounded-2xl border border-ink-100 bg-white">
            <div class="border-b border-ink-100 px-4 py-2.5 text-sm font-semibold text-ink-950">Rekap per penjahit</div>
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Penjahit</th>
                            <th class="text-right">Batch</th>
                            <th class="text-right">Dikirim</th>
                            <th class="text-right">Diterima</th>
                            <th class="text-right">Kurang (ditutup)</th>
                            <th class="text-right">Masih Ditunggu</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($external['tailors'] as $row)
                            <tr>
                                <td class="text-sm font-medium">
                                    @if ($row->supplier_id)
                                        <a class="hover:underline" href="{{ route('admin.suppliers.show', $row->supplier_id) }}">{{ $row->name }}</a>
                                    @else
                                        {{ $row->name }}
                                    @endif
                                </td>
                                <td class="text-right text-sm">{{ $num($row->batches) }}</td>
                                <td class="text-right text-sm">{{ $num($row->cut) }}</td>
                                <td class="text-right text-sm">{{ $num($row->received) }}</td>
                                <td class="text-right text-sm"><span class="{{ $row->closed_short > 0 ? 'font-semibold text-rose-600' : 'text-ink-300' }}">{{ $row->closed_short > 0 ? '−'.$num($row->closed_short) : '0' }}</span></td>
                                <td class="text-right text-sm"><span class="{{ $row->waiting > 0 ? 'font-semibold text-amber-600' : 'text-ink-300' }}">{{ $num($row->waiting) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($sectionRows->isEmpty())
            <x-ui.empty-state icon="check-circle" title="Tidak ada hasil jahit yang kurang"
                              description="Semua batch jahit pada periode ini sudah diterima lengkap atau belum mulai diterima." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Batch</th>
                            <th>Penjahit</th>
                            <th>Barang kurang</th>
                            <th class="text-right">Dikirim</th>
                            <th class="text-right">Diterima</th>
                            <th class="text-right">Kurang (ditutup)</th>
                            <th class="text-right">Masih Ditunggu</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sectionRows as $row)
                            <tr>
                                <td class="text-sm">
                                    <a class="font-medium hover:underline" href="{{ $row['batch']->url() }}">{{ $row['batch']->code }}</a>
                                    <p class="text-xs text-ink-500">{{ $row['batch']->date?->translatedFormat('d M Y') }} · {{ $row['status'] }}</p>
                                </td>
                                <td class="text-sm">{{ $row['batch']->supplier?->name }}</td>
                                <td class="text-sm">
                                    <div class="flex flex-wrap gap-1">
                                        @foreach ($row['lines']->filter(fn ($line) => $line['closed_short'] + $line['tailor'] > 0) as $line)
                                            <x-ui.badge :variant="$line['closed_short'] > 0 ? 'danger' : 'warning'">
                                                {{ $line['product']?->sku ?? '-' }} {{ $line['closed_short'] > 0 ? '−'.$num($line['closed_short']) : $num($line['tailor']).' ditunggu' }}
                                            </x-ui.badge>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="text-right text-sm">{{ $num($row['cut']) }}</td>
                                <td class="text-right text-sm">{{ $num($row['received']) }}</td>
                                <td class="text-right text-sm"><span class="{{ $row['closed_short'] > 0 ? 'font-semibold text-rose-600' : 'text-ink-300' }}">{{ $row['closed_short'] > 0 ? '−'.$num($row['closed_short']) : '0' }}</span></td>
                                <td class="text-right text-sm"><span class="{{ $row['tailor'] > 0 ? 'font-semibold text-amber-600' : 'text-ink-300' }}">{{ $num($row['tailor']) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui.pagination :paginator="$sectionRows" unit="batch" />
        @endif
    </div>
@elseif ($section === 'retur')
    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($sectionRows->isEmpty())
            <x-ui.empty-state icon="check-circle" title="Tidak ada retur yang tidak lengkap"
                              description="Semua paket retur yang diterima pada periode ini isinya lengkap sesuai resi." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Retur</th>
                            <th>Marketplace / Resi</th>
                            <th>Barang</th>
                            <th class="text-right">Di Resi</th>
                            <th class="text-right">Ada di Paket</th>
                            <th class="text-right">Tidak Ada</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sectionRows as $line)
                            <tr>
                                <td class="text-sm">
                                    <a class="font-medium hover:underline" href="{{ route('admin.returns.show', $line->receipt) }}">{{ $line->receipt->code }}</a>
                                    <p class="text-xs text-ink-500">{{ $line->receipt->date->translatedFormat('d M Y') }}</p>
                                </td>
                                <td class="text-sm">
                                    <p>{{ $line->receipt->marketplace ?: ($line->receipt->sender ?: '-') }}</p>
                                    @if ($line->receipt->tracking_number)
                                        <p class="font-mono text-xs text-ink-500">{{ $line->receipt->tracking_number }}</p>
                                    @endif
                                </td>
                                <td class="text-sm">
                                    <div class="flex items-center gap-2">
                                        <x-ui.product-image :product="$line->product" size="xs" />
                                        <div class="min-w-0">
                                            <p class="font-medium">{{ $line->product?->sku }}</p>
                                            <p class="truncate text-xs text-ink-500">{{ $line->product?->name }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-right text-sm">{{ $num($line->expected) }}</td>
                                <td class="text-right text-sm">{{ $num($line->received) }}</td>
                                <td class="text-right text-sm"><span class="font-semibold text-rose-600">−{{ $num($line->missing) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui.pagination :paginator="$sectionRows" unit="baris" />
        @endif
    </div>
@elseif ($section === 'pengganti')
    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($sectionRows->isEmpty())
            <x-ui.empty-state icon="check-circle" title="Tidak ada pengganti yang ditunggu"
                              description="Semua barang rusak yang dikembalikan ke pemasok sudah diganti atau ditutup." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Dokumen</th>
                            <th>Pemasok</th>
                            <th>Barang</th>
                            <th class="text-right">Dikembalikan</th>
                            <th class="text-right">Sudah Diganti</th>
                            <th class="text-right">Belum Datang</th>
                            <th class="text-right">Menunggu</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sectionRows as $line)
                            <tr>
                                <td class="text-sm">
                                    <a class="font-medium hover:underline" href="{{ route('admin.disposals.show', $line->disposal) }}">{{ $line->disposal->code }}</a>
                                    <p class="text-xs text-ink-500">{{ $line->disposal->returnStatusLabel() }}</p>
                                </td>
                                <td class="text-sm">{{ $line->supplier }}</td>
                                <td class="text-sm">
                                    <div class="flex items-center gap-2">
                                        <x-ui.product-image :product="$line->product" size="xs" />
                                        <div class="min-w-0">
                                            <p class="font-medium">{{ $line->product?->sku }}</p>
                                            <p class="truncate text-xs text-ink-500">{{ $line->product?->name }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-right text-sm">{{ $num($line->quantity) }}</td>
                                <td class="text-right text-sm">{{ $num($line->replaced) }}</td>
                                <td class="text-right text-sm"><span class="font-semibold text-amber-600">{{ $num($line->outstanding) }}</span></td>
                                <td class="text-right text-sm">{{ $num($line->days) }} hari</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui.pagination :paginator="$sectionRows" unit="baris" />
        @endif
    </div>
@else
    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($sectionRows->isEmpty())
            <x-ui.empty-state icon="check-circle" title="Tidak ada kain reject atau hilang"
                              description="Tidak ada catatan kain reject atau hilang pada periode ini." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Catatan</th>
                            <th>Kain</th>
                            <th>Jenis</th>
                            <th>Pemasok</th>
                            <th class="text-right">Jumlah</th>
                            <th>Klaim</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sectionRows as $loss)
                            <tr>
                                <td class="text-sm">
                                    <a class="font-medium hover:underline" href="{{ route('admin.fabric-losses.show', $loss) }}">{{ $loss->code }}</a>
                                    <p class="text-xs text-ink-500">{{ $loss->date->translatedFormat('d M Y') }} · {{ $loss->stageLabel() }}</p>
                                </td>
                                <td class="text-sm">
                                    <p class="font-medium">{{ $loss->fabric?->displayName() }}</p>
                                    @if ($loss->roll)
                                        <p class="font-mono text-xs text-ink-500">{{ $loss->roll->code }}</p>
                                    @endif
                                </td>
                                <td class="text-sm">
                                    <x-ui.badge :variant="$loss->type === \App\Models\FabricLoss::TYPE_LOST ? 'danger' : 'warning'">{{ $loss->typeLabel() }}</x-ui.badge>
                                    @if ($loss->reasonLabel())
                                        <p class="mt-0.5 text-xs text-ink-500">{{ $loss->reasonLabel() }}</p>
                                    @endif
                                </td>
                                <td class="text-sm">{{ $loss->supplier?->name ?? '-' }}</td>
                                <td class="text-right text-sm font-semibold">{{ \App\Models\Fabric::formatQuantity($loss->quantity, $loss->fabric?->unitShort() ?? '') }}</td>
                                <td class="text-sm">{{ $loss->claimLabel() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui.pagination :paginator="$sectionRows" unit="catatan" />
        @endif
    </div>
@endif
