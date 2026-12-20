<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Barber;
use App\Models\Service;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ServiceController extends Controller
{
    public function index(): View
    {
        $services = Service::with('barberSlots:id,name')->latest()->get();
        $barbers = Barber::where('is_active', true)->orderBy('name')->get(['id', 'name']);

        return view('admin.services.index', compact('services', 'barbers'));
    }

    public function create(): View
    {
        return view('admin.services.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        // Chemical baru mengikuti aturan umum haircut + chemical (+1), bisa diubah lewat Combo Setting
        $service = Service::create($data + [
            'haircut_extra_slots' => strtolower(trim($data['category'])) === 'chemical' ? 1 : 0,
        ]);
        $this->syncBarberSlots($request, $service);

        return redirect()
            ->route('admin.services.index')
            ->with('success', 'Service created successfully.');
    }

    public function edit(Service $service): View
    {
        return view('admin.services.edit', compact('service'));
    }

    public function update(Request $request, Service $service): RedirectResponse
    {
        $service->update($this->validatedData($request, $service->id));
        $this->syncBarberSlots($request, $service);

        return redirect()
            ->route('admin.services.index')
            ->with('success', 'Service updated successfully.');
    }

    /** Combo Setting: tambahan slot tiap layanan saat dipesan bersama haircut. */
    public function updateComboSlots(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'extra_slots'   => ['required', 'array'],
            'extra_slots.*' => ['required', 'integer', 'min:0', 'max:10'],
        ]);

        DB::transaction(function () use ($data): void {
            foreach ($data['extra_slots'] as $serviceId => $slots) {
                Service::whereKey($serviceId)->update(['haircut_extra_slots' => (int) $slots]);
            }
        });

        return redirect()
            ->route('admin.services.index')
            ->with('success', 'Combo setting berhasil disimpan.');
    }

    public function destroy(Service $service): RedirectResponse
    {
        $service->delete();

        return redirect()
            ->route('admin.services.index')
            ->with('success', 'Service deleted successfully.');
    }

    public function toggle(Request $request, Service $service): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $service->update([
            'is_active' => ! $service->is_active,
        ]);

        if ($request->expectsJson()) {
            return response()->json(['is_active' => (bool) $service->is_active]);
        }

        return redirect()->route('admin.services.index');
    }

    private function validatedData(Request $request, ?int $serviceId = null): array
    {
        return \Illuminate\Support\Arr::except($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:50', \Illuminate\Validation\Rule::unique('services', 'code')->ignore($serviceId)],
            'price' => ['required', 'integer', 'min:0'],
            'slots' => ['sometimes', 'required', 'integer', 'min:1', 'max:10'],
            'barber_slots' => ['nullable', 'array'],
            'barber_slots.*' => ['nullable', 'integer', 'min:1', 'max:10'],
            'category' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ]), 'barber_slots') + [
            'is_active' => $request->boolean('is_active'),
        ];
    }

    /** Isian slot barber yang dikosongkan berarti pakai slot default layanan. */
    private function syncBarberSlots(Request $request, Service $service): void
    {
        $barberIds = Barber::pluck('id')->all();

        $service->barberSlots()->sync(
            collect($request->input('barber_slots', []))
                ->filter(fn ($slots, $barberId) => $slots !== null && $slots !== '' && in_array((int) $barberId, $barberIds, true))
                ->mapWithKeys(fn ($slots, $barberId) => [(int) $barberId => ['slots' => (int) $slots]])
                ->all()
        );
    }
}
