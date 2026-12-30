<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyEvent;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
        $today = Carbon::today();
        $companyId = $this->companyId();
        // Ulangan di hari libur dilewati, jadi "berikutnya" juga harus melewatinya.
        $holidays = CompanyEvent::holidayDates($companyId, $today, $today->copy()->addYears(2));

        // Acara berulang tidak punya satu tanggal untuk diurutkan di database, jadi daftarnya
        // disusun di sini. Jumlah acara satu perusahaan kecil.
        $next = [];
        $events = CompanyEvent::with('creator:id,full_name')
            ->where('company_id', $companyId)
            ->get()
            ->filter(function (CompanyEvent $event) use ($today, $holidays, $showPast, &$next) {
                $over = $event->isOver($today);
                if (! $over) {
                    // Tanpa libur sebagai cadangan: sisa ulangannya semua jatuh di hari libur.
                    $next[$event->id] = ($event->nextOccurrence($today, $holidays) ?? $event->nextOccurrence($today))[0];
                }

                return $showPast === $over;
            });

        $events = $showPast
            ? $events->sortBy([
                fn (CompanyEvent $a, CompanyEvent $b) => $this->lastDate($b) <=> $this->lastDate($a),
                fn (CompanyEvent $a, CompanyEvent $b) => $b->id <=> $a->id,
            ])
            : $events->sortBy([
                fn (CompanyEvent $a, CompanyEvent $b) => $next[$a->id]->toDateString() <=> $next[$b->id]->toDateString(),
                fn (CompanyEvent $a, CompanyEvent $b) => (string) $a->start_time <=> (string) $b->start_time,
                fn (CompanyEvent $a, CompanyEvent $b) => $a->id <=> $b->id,
            ]);

        $page = LengthAwarePaginator::resolveCurrentPage();
        $perPage = 15;

        return view('admin.company-events.index', [
            'showPast' => $showPast,
            'next' => $next,
            'events' => (new LengthAwarePaginator(
                $events->values()->forPage($page, $perPage)->values(),
                $events->count(),
                $perPage,
                $page,
                ['path' => $request->url(), 'pageName' => 'page'],
            ))->withQueryString(),
        ]);
    }

    /** Tanggal terakhir acara yang sudah lewat, untuk mengurutkan tab "Sudah lewat". */
    private function lastDate(CompanyEvent $event): string
    {
        return ($event->isRepeating() && $event->repeat_until ? $event->repeat_until : $event->end_date)->toDateString();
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
            ->route('admin.company.events.index', $event->isOver(Carbon::today()) ? ['tampil' => 'lewat'] : [])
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
            'repeat' => ['nullable', Rule::in(array_keys(CompanyEvent::REPEATS))],
            'repeat_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'location' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
        ], [
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            'start_time.required_with' => 'Isi juga jam mulai bila jam selesai diisi.',
            'end_time.after' => 'Jam selesai harus sesudah jam mulai.',
            'repeat.in' => 'Pilihan pengulangan tidak dikenal.',
            'repeat_until.after_or_equal' => 'Batas pengulangan tidak boleh sebelum tanggal mulai.',
        ], [
            'title' => 'judul',
            'start_date' => 'tanggal mulai',
            'end_date' => 'tanggal selesai',
            'start_time' => 'jam mulai',
            'end_time' => 'jam selesai',
            'repeat' => 'pengulangan',
            'repeat_until' => 'batas pengulangan',
            'location' => 'lokasi',
            'description' => 'keterangan',
        ]);

        $repeat = $data['repeat'] ?? null;
        if ($repeat !== null) {
            // Ulangan tidak boleh tumpang tindih dengan ulangan berikutnya.
            $days = Carbon::parse($data['start_date'])->diffInDays(Carbon::parse($endDate), true) + 1;
            $max = CompanyEvent::MAX_DAYS[$repeat];
            if ($days > $max) {
                throw ValidationException::withMessages([
                    'end_date' => "Acara yang diulang ".strtolower(CompanyEvent::REPEATS[$repeat])." paling lama $max hari.",
                ]);
            }
        }

        return [
            'title' => $data['title'],
            'start_date' => $data['start_date'],
            'end_date' => $endDate,
            'start_time' => $data['start_time'] ?? null,
            'end_time' => $data['end_time'] ?? null,
            'repeat' => $repeat,
            // Batas hanya berarti untuk acara berulang.
            'repeat_until' => $repeat !== null ? ($data['repeat_until'] ?? null) : null,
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
