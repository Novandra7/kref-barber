<?php

namespace App\Services;

use App\Models\Barber;
use App\Models\BlockedSlot;
use App\Models\Booking;
use App\Models\Service;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ServiceSlotService
{
    /**
     * Slot tiap layanan = override barber, atau default layanan. Slot booking:
     * - slot haircut + jumlah slot chemical
     * - jika ada haircut: + haircut_extra_slots terbesar dari layanan lain (diatur lewat Combo Setting)
     * - treatment dikerjakan di slot yang sama, jadi slotnya sendiri hanya berpengaruh jika lebih besar dari total
     *
     * Rumus ini harus sama dengan evaluateServiceSlots di resources/js/utils/serviceSlots.js.
     */
    public function evaluate(?Barber $barber, Collection|array $services, string $customerName = ''): array
    {
        $serviceModels = $this->normalizeServices($services);
        $overrides = $barber
            ? DB::table('barber_service_slots')->where('barber_id', $barber->id)->pluck('slots', 'service_id')
            : collect();

        $slotsByCategory = $serviceModels
            ->groupBy(fn (Service $service) => $this->categoryKey($service->category))
            ->map(fn (Collection $group) => $group->map(
                fn (Service $service) => (int) ($overrides[$service->id] ?? $service->slots ?? 1)
            ));

        $haircut = (int) $slotsByCategory->get('haircut', collect())->max();
        $chemical = (int) $slotsByCategory->get('chemical', collect())->sum();
        $treatment = (int) $slotsByCategory->get('treatment', collect())->max();
        $other = (int) $slotsByCategory->except(['haircut', 'chemical', 'treatment'])->flatten()->sum();
        $comboExtra = $haircut > 0
            ? (int) $serviceModels->reject(fn (Service $service) => $this->categoryKey($service->category) === 'haircut')->max('haircut_extra_slots')
            : 0;

        $slotsRequired = max(1, $haircut + $chemical + $comboExtra + $other, $treatment);
        if ($slotsRequired <= 1) {
            return $this->defaultResult();
        }

        $displayLabel = $serviceModels->pluck('name')->implode(' + ');
        $cleanName = trim($customerName);

        return [
            'requires_multi_slot' => true,
            'slots_required'      => $slotsRequired,
            'extra_slots'         => $slotsRequired - 1,
            'reason'              => $chemical > 0 ? BlockedSlot::REASON_CHEMICAL : BlockedSlot::REASON_CUSTOM_RULE,
            'display_label'       => $displayLabel,
            'notes'               => $cleanName !== '' ? "Lanjutan {$displayLabel} untuk {$cleanName}" : "Lanjutan {$displayLabel}",
        ];
    }

    /**
     * Kebutuhan slot booking yang sudah ada saat dipindah ke barber/jam lain.
     * Walk-in yang belum dilengkapi tidak punya item layanan, jadi jumlah slot terkuncinya dipertahankan.
     */
    public function evaluateBooking(Booking $booking, ?Barber $barber): array
    {
        $services = $booking->items->pluck('service')->filter()->values();
        if ($services->isNotEmpty()) {
            return $this->evaluate($barber, $services, (string) $booking->name);
        }

        $blocked = $booking->blockedSlots;
        if ($blocked->isEmpty()) {
            return $this->defaultResult();
        }

        return [
            'requires_multi_slot' => true,
            'slots_required'      => $blocked->count() + 1,
            'extra_slots'         => $blocked->count(),
            'reason'              => $blocked->first()->reason,
            'display_label'       => 'Multi-Slot',
            'notes'               => $blocked->first()->notes,
        ];
    }

    /**
     * Data slot untuk frontend:
     * { defaults: {service_id: slots}, haircutExtras: {service_id: slots}, categories: {service_id: kategori}, barbers: {barber_id: {service_id: slots}} }.
     */
    public function slotMapForFrontend(): array
    {
        $services = Service::query()->get(['id', 'slots', 'haircut_extra_slots', 'category']);

        return [
            'defaults'   => $services->pluck('slots', 'id'),
            'haircutExtras' => $services->pluck('haircut_extra_slots', 'id'),
            'categories' => $services->mapWithKeys(fn (Service $service) => [$service->id => $this->categoryKey($service->category)]),
            'barbers'    => DB::table('barber_service_slots')->get()
                ->groupBy('barber_id')
                ->map(fn (Collection $rows) => $rows->pluck('slots', 'service_id')),
        ];
    }

    private function categoryKey(?string $category): string
    {
        return strtolower(trim((string) $category));
    }

    private function normalizeServices(Collection|array $services): Collection
    {
        return collect($services)
            ->map(function ($item) {
                if ($item instanceof Service) {
                    return $item;
                }
                if (is_array($item) && isset($item['service']) && $item['service'] instanceof Service) {
                    return $item['service'];
                }
                return null;
            })
            ->filter()
            ->unique('id')
            ->values();
    }

    private function defaultResult(): array
    {
        return [
            'requires_multi_slot' => false,
            'slots_required'      => 1,
            'extra_slots'         => 0,
            'reason'              => '',
            'display_label'       => '',
            'notes'               => '',
        ];
    }
}
