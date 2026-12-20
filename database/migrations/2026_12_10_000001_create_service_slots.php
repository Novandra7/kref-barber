<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Time rules kombinasi diganti slot per layanan (default) + override per barber.
 * Rumus kombinasinya ada di ServiceSlotService::evaluate.
 * Tabel service_slot_rules lama sengaja tidak dihapus agar datanya masih bisa dicek.
 */
return new class extends Migration
{
    /** Layanan yang tidak disebut di sini memakai default 1 slot. */
    private const DEFAULT_SLOTS = [
        'Fashion Color' => 2,
        'Highlight'     => 2,
    ];

    private const SOGI_SLOTS = [
        'Long Trim'     => 2,
        'Design Perm'   => 4,
        'Perming'       => 4,
        'Down Perm'     => 4,
        'Fashion Color' => 5,
        'Highlight'     => 5,
    ];

    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->unsignedTinyInteger('slots')->default(1)->after('price');
            // Tambahan slot jika layanan ini dipesan bersama haircut
            $table->unsignedTinyInteger('haircut_extra_slots')->default(0)->after('slots');
        });

        Schema::create('barber_service_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('barber_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('slots');
            $table->timestamps();
            $table->unique(['barber_id', 'service_id']);
        });

        foreach (self::DEFAULT_SLOTS as $name => $slots) {
            DB::table('services')->where('name', $name)->update(['slots' => $slots]);
        }

        DB::table('services')
            ->whereRaw('LOWER(TRIM(category)) = ?', ['chemical'])
            ->orWhere('name', 'Scalp Scrub')
            ->update(['haircut_extra_slots' => 1]);

        $sogiId = DB::table('barbers')->where('name', 'like', '%Sogi%')->value('id');
        if ($sogiId) {
            foreach (self::SOGI_SLOTS as $name => $slots) {
                $serviceId = DB::table('services')->where('name', $name)->value('id');
                if ($serviceId) {
                    DB::table('barber_service_slots')->insert([
                        'barber_id' => $sogiId, 'service_id' => $serviceId, 'slots' => $slots,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('barber_service_slots');
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn(['slots', 'haircut_extra_slots']));
    }
};
