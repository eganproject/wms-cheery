<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Rentang tanggal yang sedang berlaku pada sebuah daftar.
 *
 * Bawaannya hari berjalan: pekerjaan gudang hampir selalu tentang hari ini, dan
 * daftar yang membuka seluruh riwayat memaksa orang menyaring ulang tiap kali.
 *
 * Karena itu "semua tanggal" harus diminta terang-terangan lewat penanda
 * tersendiri, bukan dengan mengosongkan kedua tanggalnya — kosong sudah berarti
 * hari ini, dan tanpa penanda itu daftar tidak akan pernah bisa dibuka penuh.
 *
 * Dipakai bersama oleh controller dan komponen saringannya supaya keduanya
 * tidak mungkin berbeda pendapat tentang rentang mana yang sedang berlaku.
 */
class DateRange
{
    /** Nilai parameter yang berarti "jangan disaring tanggalnya sama sekali". */
    public const ALL = 'semua';

    public function __construct(
        public readonly ?string $from,
        public readonly ?string $to,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        if ($request->input('range') === self::ALL) {
            return new self(null, null);
        }

        $from = static::date($request->input('from'));
        $to = static::date($request->input('to'));

        if ($from === null && $to === null) {
            $today = Carbon::today()->toDateString();

            return new self($today, $today);
        }

        return new self($from, $to);
    }

    /**
     * Sama seperti fromRequest, tetapi tanpa tanggal berarti semua tanggal.
     *
     * Untuk daftar pekerjaan yang masih berjalan (cutting terbuka, batch di
     * penjahit, opname draft): yang lama justru yang paling perlu terlihat,
     * jadi bawaan "hari ini" akan menyembunyikannya.
     */
    public static function fromRequestOrAll(Request $request): self
    {
        return $request->filled('from') || $request->filled('to')
            ? static::fromRequest($request)
            : new self(null, null);
    }

    public function isAll(): bool
    {
        return $this->from === null && $this->to === null;
    }

    public function isToday(): bool
    {
        $today = Carbon::today()->toDateString();

        return $this->from === $today && $this->to === $today;
    }

    /**
     * Rentang dalam kalimat pendek, misalnya untuk kepala berkas export.
     */
    public function label(): string
    {
        $format = fn (string $date) => Carbon::parse($date)->format('d/m/Y');

        return match (true) {
            $this->isAll() => 'semua tanggal',
            $this->from !== null && $this->from === $this->to => $format($this->from),
            $this->from !== null && $this->to !== null => $format($this->from).' – '.$format($this->to),
            $this->from !== null => 'sejak '.$format($this->from),
            default => 'sampai '.$format((string) $this->to),
        };
    }

    /**
     * Bentuk yang bisa ditempelkan ke tautan agar rentangnya ikut terbawa.
     *
     * @return array<string, string|null>
     */
    public function toQuery(): array
    {
        return $this->isAll()
            ? ['range' => self::ALL, 'from' => null, 'to' => null]
            : ['range' => null, 'from' => $this->from, 'to' => $this->to];
    }

    /**
     * Terima hanya bentuk yang dikirim kolom tanggal HTML; sisanya diabaikan.
     *
     * Alamat yang disalin tempel sering rusak sebagian, dan daftar yang tetap
     * tampil lebih berguna daripada halaman galat.
     */
    /**
     * Saring kolom tanggal/waktu dengan batas inklusif di kedua ujung.
     *
     * Ditulis sebagai `kolom >= awal` dan `kolom < hari setelah akhir`,
     * bukan `DATE(kolom)`: membungkus kolom dengan fungsi membuat basis data
     * tidak bisa memakai indeksnya dan harus membaca seluruh tabel — terasa
     * makin lambat setiap hari karena data resi dan kartu stok terus tumbuh.
     * Hasilnya sama untuk kolom bertipe date maupun datetime.
     *
     * @template TQuery of \Illuminate\Contracts\Database\Query\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function constrain($query, string $column, ?string $from, ?string $to)
    {
        $from = static::date($from);
        $to = static::date($to);

        return $query
            ->when($from, fn ($query, string $date) => $query->where($column, '>=', $date))
            ->when($to, fn ($query, string $date) => $query->where(
                $column, '<', Carbon::parse($date)->addDay()->toDateString(),
            ));
    }

    protected static function date(mixed $value): ?string
    {
        $trimmed = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1 ? $trimmed : null;
    }
}
