<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;

/**
 * Hari libur nasional atau cuti bersama: tidak dihitung hari kerja.
 */
class Holiday extends Model
{
    use LogsActivity;

    protected $fillable = ['date', 'name'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }
}
