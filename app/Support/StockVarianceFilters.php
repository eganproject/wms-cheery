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
    ) {}

    public static function fromRequest(Request $request): self
    {
        $to = static::date($request, 'to') ?? CarbonImmutable::today();
        $from = static::date($request, 'from') ?? $to->subDays(self::DEFAULT_DAYS - 1);

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        $view = $request->string('view')->value();
        $sort = $request->string('sort')->value();

        return new self(
            from: $from->startOfDay(),
            to: $to->startOfDay(),
            search: $request->string('search')->trim()->value() ?: null,
            location: $request->string('location')->trim()->value() ?: null,
            view: isset(self::VIEWS[$view]) ? $view : 'semua',
            sort: isset(self::SORTS[$sort]) ? $sort : 'kejadian',
        );
    }

    public static function default(): self
    {
        $today = CarbonImmutable::today();

        return new self($today->subDays(self::DEFAULT_DAYS - 1), $today);
    }

    /** Periode yang sama tanpa saringan baris, untuk kartu ringkasan. */
    public function withoutRowFilters(): self
    {
        return new self($this->from, $this->to);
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
