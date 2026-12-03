<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Holiday;
use App\Services\HolidayImportCandidates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class HolidayController extends Controller
{
    public function index(Request $request)
    {
        $admin = Employee::find(session('admin_id'));
        $year = $request->year ?? now()->year;

        $holidays = Holiday::where('company_id', $admin->company_id)
            ->whereYear('date', $year)
            ->orderBy('date')
            ->get();

        return view('admin.holidays.index', compact('holidays', 'year'));
    }

    public function store(Request $request)
    {
        $admin = Employee::find(session('admin_id'));

        $request->validate([
            'name' => 'required|string|max:255',
            'date' => 'required|date',
            'is_national' => 'sometimes|boolean',
        ]);

        Holiday::updateOrCreate(
            [
                'company_id' => $admin->company_id,
                'date' => $request->date,
            ],
            [
                'name' => $request->name,
                'is_national' => $request->boolean('is_national', true),
            ]
        );

        return back()->with('success', "Hari libur '{$request->name}' berhasil ditambahkan.");
    }

    /** Langkah 1 import: tampilkan calon tanggal (SKB resmi, atau kalender online) untuk dicentang HR. */
    public function importPreview(Request $request, HolidayImportCandidates $candidates)
    {
        $admin = Employee::find(session('admin_id'));
        $validated = $request->validate(['year' => 'required|integer|min:2000|max:2100']);
        $year = (int) $validated['year'];

        try {
            $preview = $candidates->forYear($admin->company_id, $year);
        } catch (RuntimeException $e) {
            report($e);

            return redirect()->route('admin.holidays.index', ['year' => $year])
                ->with('error', "Data hari libur tahun $year belum bisa diambil: {$e->getMessage()} Tambahkan manual lewat form Tambah Hari Libur.");
        }

        return view('admin.holidays.import-preview', ['year' => $year] + $preview);
    }

    /** Langkah 2 import: simpan hanya baris yang dicentang, dengan nama yang mungkin sudah diubah HR. */
    public function importNational(Request $request)
    {
        $admin = Employee::find(session('admin_id'));
        $validated = $request->validate([
            'year' => 'required|integer|min:2000|max:2100',
            'items' => 'required|array',
            'items.*.date' => 'required|date_format:Y-m-d',
            'items.*.name' => 'nullable|string|max:255',
            'items.*.selected' => 'nullable|boolean',
        ]);
        $year = (int) $validated['year'];

        $selected = collect($validated['items'])->filter(fn ($item) => ! empty($item['selected']))->values();
        if ($selected->isEmpty()) {
            return back()->withInput()->with('error', 'Belum ada tanggal yang dicentang.');
        }

        foreach ($selected as $item) {
            if (! str_starts_with($item['date'], "$year-")) {
                return back()->withInput()->with('error', "Tanggal {$item['date']} di luar tahun $year.");
            }
            if (trim((string) ($item['name'] ?? '')) === '') {
                return back()->withInput()->with('error', "Nama hari libur tanggal {$item['date']} masih kosong.");
            }
        }

        DB::transaction(function () use ($selected, $admin) {
            foreach ($selected as $item) {
                Holiday::updateOrCreate(
                    ['company_id' => $admin->company_id, 'date' => $item['date']],
                    ['name' => trim($item['name']), 'is_national' => true]
                );
            }
        });

        return redirect()->route('admin.holidays.index', ['year' => $year])
            ->with('success', "{$selected->count()} hari libur tahun $year berhasil disimpan.");
    }

    public function destroy($id)
    {
        $holiday = Holiday::findOrFail($id);
        $holiday->delete();
        return back()->with('success', "Hari libur '{$holiday->name}' berhasil dihapus.");
    }
}
