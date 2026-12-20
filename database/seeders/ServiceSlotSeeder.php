<?php

namespace Database\Seeders;

use App\Models\Barber;
use App\Models\Service;
use Illuminate\Database\Seeder;

class ServiceSlotSeeder extends Seeder
{
    /** Angka awal untuk instalasi baru, sama dengan migration create_service_slots. */
    public function run(): void
    {
        Service::whereIn('name', ['Fashion Color', 'Highlight'])->update(['slots' => 2]);
        Service::where('category', 'Chemical')->orWhere('name', 'Scalp Scrub')->update(['haircut_extra_slots' => 1]);

        $sogi = Barber::where('name', 'Sogi')->first();
        $sogiSlots = [
            'Long Trim' => 2, 'Design Perm' => 4, 'Perming' => 4, 'Down Perm' => 4, 'Fashion Color' => 5, 'Highlight' => 5,
        ];
        foreach ($sogi ? $sogiSlots : [] as $name => $slots) {
            Service::where('name', $name)->first()?->barberSlots()->syncWithoutDetaching([$sogi->id => ['slots' => $slots]]);
        }
    }
}
