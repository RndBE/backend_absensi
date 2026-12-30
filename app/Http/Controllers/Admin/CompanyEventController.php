<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyEvent;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Acara kantor yang tampil di Kalender karyawan (app dan portal).
 *
 * Rutenya bernama `admin.company.events.*` supaya memakai izin `company.manage` yang sudah
 * ada, sama seperti Pengumuman.
 */
class CompanyEventController extends Controller
{
    public function index(Request $request)
    {
        $showPast = $request->query('tampil') === 'lewat';
        $today = Carbon::today()->toDateString();
        $events = CompanyEvent::with('creator:id,full_name')->where('company_id', $this->companyId());

        return view('admin.company-events.index', [
            'showPast' => $showPast,
            'events' => ($showPast
                ? $events->whereDate('end_date', '<', $today)->orderByDesc('start_date')->orderByDesc('id')
                : $events->whereDate('end_date', '>=', $today)->orderBy('start_date')->orderBy('start_time')->orderBy('id')
            )->paginate(15)->withQueryString(),
        ]);
    }

    public function store(Request $request)
    {
        $event = CompanyEvent::create($this->validated($request) + [
            'company_id' => $this->companyId(),
            'created_by' => session('admin_id'),
        ]);

        return $this->backToList($event, "Acara \"{$event->title}\" ditambahkan ke kalender karyawan.");
    }

    public function update(Request $request, CompanyEvent $event)
    {
        $this->ensureOwnCompany($event);
        $event->update($this->validated($request));

        return $this->backToList($event, "Acara \"{$event->title}\" diperbarui.");
    }

    public function destroy(CompanyEvent $event)
    {
        $this->ensureOwnCompany($event);
        $event->delete();

        return $this->backToList($event, "Acara \"{$event->title}\" dihapus.");
    }

    /** Kembali ke tab tempat acara itu berada, supaya hasilnya langsung terlihat. */
    private function backToList(CompanyEvent $event, string $message)
    {
        return redirect()
            ->route('admin.company.events.index', $event->end_date->lt(Carbon::today()) ? ['tampil' => 'lewat'] : [])
            ->with('success', $message);
    }

    /** @return array<string, ?string> */
    private function validated(Request $request): array
    {
        $endDate = $request->input('end_date') ?: $request->input('start_date');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'start_time' => ['nullable', 'date_format:H:i', 'required_with:end_time'],
            // Pada acara beberapa hari, jam selesai berlaku di hari terakhir dan boleh lebih
            // pagi daripada jam mulai di hari pertama.
            'end_time' => [
                'nullable',
                'date_format:H:i',
                ...($endDate === $request->input('start_date') ? ['after:start_time'] : []),
            ],
            'location' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
        ], [
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            'start_time.required_with' => 'Isi juga jam mulai bila jam selesai diisi.',
            'end_time.after' => 'Jam selesai harus sesudah jam mulai.',
        ], [
            'title' => 'judul',
            'start_date' => 'tanggal mulai',
            'end_date' => 'tanggal selesai',
            'start_time' => 'jam mulai',
            'end_time' => 'jam selesai',
            'location' => 'lokasi',
            'description' => 'keterangan',
        ]);

        return [
            'title' => $data['title'],
            'start_date' => $data['start_date'],
            'end_date' => $endDate,
            'start_time' => $data['start_time'] ?? null,
            'end_time' => $data['end_time'] ?? null,
            'location' => $data['location'] ?? null,
            'description' => $data['description'] ?? null,
        ];
    }

    private function ensureOwnCompany(CompanyEvent $event): void
    {
        abort_if($event->company_id !== $this->companyId(), 403, 'Acara ini bukan milik perusahaan Anda.');
    }

    private function companyId(): int
    {
        $admin = Employee::find(session('admin_id'));

        return (int) ($admin?->company_id ?: Company::query()->value('id') ?: 1);
    }
}
