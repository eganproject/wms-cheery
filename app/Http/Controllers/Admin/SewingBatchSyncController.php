<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\SewingBatchSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Sinkron WIP Jahit: pratinjau lalu jalankan. Lihat SewingBatchSync.
 */
class SewingBatchSyncController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:fabrics.adjust')];
    }

    public function show(SewingBatchSync $sync): View
    {
        return view('admin.sewing-batches.sync', ['plan' => $sync->plan()]);
    }

    public function apply(Request $request, SewingBatchSync $sync): RedirectResponse
    {
        $data = $request->validate([
            'mismatch' => ['nullable', 'array'],
            'mismatch.*' => ['nullable', 'in:close,match'],
        ]);

        $result = $sync->apply(array_filter($data['mismatch'] ?? []));

        $parts = [];
        if ($result['moved'] > 0) {
            $parts[] = "{$result['pcs']} pcs dari {$result['moved']} baris penerimaan ditautkan ke batch yang benar";
        }
        if ($result['matched'] > 0) {
            $parts[] = "varian {$result['matched']} batch disamakan dengan penerimaan";
        }
        if ($result['closed'] > 0) {
            $parts[] = "{$result['closed']} batch ditutup";
        }

        return redirect()->route('admin.sewing-batches.sync')
            ->with('success', $parts ? 'Sinkron selesai: '.implode(', ', $parts).'.' : 'Tidak ada yang perlu disinkronkan.');
    }
}
