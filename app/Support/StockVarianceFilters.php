<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Saringan halaman Barang Sering Selisih. Bawaannya 90 hari terakhir:
 * satu bulan terlalu pendek untuk melihat pola yang berulang.
 */
class StockVarianceFilters
{
    public const DEFAULT_DAYS = 90;

    /** Nilai saringan lokasi untuk barang yang belum punya lokasi rak. */
    public const NO_LOCATION = '-';

    public const VIEWS = [
        'semua' => 'Semua yang selisih',
        'rawan' => 'Rawan (sering selisih)',
        'kurang' => 'Ada yang kurang',
        'lebih' => 'Ada yang lebih',
        'hantu' => 'Stok habis di QC',
    ];

    /** Sumber selisih di dalam gudang (kejadian di tab Per SKU/Rak/Petugas). */
    public const EDIT_STOCK = 'edit_stok';

    /**
     * Sumber dari pihak luar: dipilih di saringan yang sama, membuka tab
     * "Kurang dari Pihak Luar" pada bagian yang sesuai.
     */
    public const EXTERNAL_SOURCES = [
        'penerimaan' => ['pemasok', 'Penerimaan dari pemasok'],
        'penjahit' => ['penjahit', 'Hasil jahit dari penjahit'],
        'retur' => ['retur', 'Retur marketplace'],
        'pengganti' => ['pengganti', 'Pengganti pemasok belum datang'],
        'kain' => ['kain', 'Kain reject & hilang'],
    ];

    public const SORTS = [
        'kejadian' => 'Paling sering selisih',
        'kurang' => 'Kurang terbanyak',
        'lebih' => 'Lebih terbanyak',
        'rasio' => 'Rasio kurang tertinggi',
        'terbaru' => 'Selisih terbaru',
        'sku' => 'SKU',
    ];

    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly ?string $search = null,
        public readonly ?string $location = null,
        public readonly string $view = 'semua',
        public readonly string $sort = 'kejadian',
        public readonly ?string $source = null,
    ) {}

    /** @return array<string, string> sumber di dalam gudang */
    public static function internalSources(): array
    {
        $sources = \App\Services\StockVarianceService::SOURCES;

        // "Edit stok" ditaruh setelah "Salah input": keduanya koreksi manual.
        return array_slice($sources, 0, 3, true)
            + [self::EDIT_STOCK => 'Edit stok (Master Barang)']
            + array_slice($sources, 3, null, true);
    }

    /** Bagian tab pihak luar untuk sumber ini, atau null bila sumber di dalam gudang. */
    public static function externalSection(?string $source): ?string
    {
        return self::EXTERNAL_SOURCES[$source][0] ?? null;
    }

    /** Sumber pihak luar yang sesuai dengan bagian tab. */
    public static function sourceForSection(string $section): ?string
    {
        foreach (self::EXTERNAL_SOURCES as $key => [$value]) {
            if ($value === $section) {
                return $key;
            }
        }

        return null;
    }

    public static function fromRequest(Request $request): self
    {
        $to = static::date($request, 'to') ?? CarbonImmutable::today();
        $from = static::date($request, 'from') ?? $to->subDays(self::DEFAULT_DAYS - 1);

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        $view = $request->string('view')->value();
        $sort = $request->string('sort')->value();
        $source = $request->string('sumber')->value();

        return new self(
            from: $from->startOfDay(),
            to: $to->startOfDay(),
            search: $request->string('search')->trim()->value() ?: null,
            location: $request->string('location')->trim()->value() ?: null,
            view: isset(self::VIEWS[$view]) ? $view : 'semua',
            sort: isset(self::SORTS[$sort]) ? $sort : 'kejadian',
            source: isset(self::internalSources()[$source]) || isset(self::EXTERNAL_SOURCES[$source]) ? $source : null,
        );
    }

    public static function default(): self
    {
        $today = CarbonImmutable::today();

        return new self($today->subDays(self::DEFAULT_DAYS - 1), $today);
    }

    /**
     * Periode yang sama tanpa saringan baris, untuk kartu ringkasan.
     * Sumber tetap ikut: kartu menjawab "berapa selisih dari sumber ini".
     */
    public function withoutRowFilters(): self
    {
        return new self($this->from, $this->to, source: $this->internalSource());
    }

    /** Sumber di dalam gudang yang dipilih, atau null (semua / sumber pihak luar). */
    public function internalSource(): ?string
    {
        return $this->source !== null && self::externalSection($this->source) === null ? $this->source : null;
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    public function label(): string
    {
        return $this->from->translatedFormat('d M Y').' — '.$this->to->translatedFormat('d M Y');
    }

    public function range(): DateRange
    {
        return new DateRange($this->from->toDateString(), $this->to->toDateString());
    }

    /** @return array<string, string> */
    public function periodQuery(): array
    {
        return ['from' => $this->from->toDateString(), 'to' => $this->to->toDateString()];
    }

    protected static function date(Request $request, string $key): ?CarbonImmutable
    {
        if (! $request->filled($key)) {
            return null;
        }

        return rescue(fn () => CarbonImmutable::parse($request->string($key)->value()), null, report: false);
    }
}
