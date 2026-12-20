<?php

namespace Tests\Feature;

use App\Models\Barber;
use App\Models\BlockedSlot;
use App\Models\Booking;
use App\Models\Schedule;
use App\Models\Service;
use App\Models\User;
use App\Services\BookingNotificationService;
use App\Services\DokuService;
use App\Services\ServiceSlotService;
use Carbon\Carbon;
use Database\Seeders\BarberSeeder;
use Database\Seeders\ServiceSeeder;
use Database\Seeders\ServiceSlotSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MultiSlotTest extends TestCase
{
    use RefreshDatabase;

    private Barber $sogi;
    private Barber $rizal;
    private Service $longTrim;
    private Service $regularHaircut;
    private Service $chemical;
    private Service $treatment;
    private string $futureDate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(BookingNotificationService::class, function ($mock) {
            $mock->shouldReceive('bookingCreated')->zeroOrMoreTimes();
            $mock->shouldReceive('bookingConfirmationCustomer')->zeroOrMoreTimes();
            $mock->shouldReceive('sendCustomerPaymentDetailsNotification')->zeroOrMoreTimes();
            $mock->shouldReceive('bookingReminder')->zeroOrMoreTimes();
            $mock->shouldReceive('bookingRescheduled')->zeroOrMoreTimes();
            $mock->shouldReceive('paymentSucceeded')->zeroOrMoreTimes();
            $mock->shouldReceive('sendDailyRecapToOpsGroup')->zeroOrMoreTimes();
        });

        $this->mock(DokuService::class, function ($mock) {
            $mock->shouldReceive('createQrisPayment')->andReturn([
                'qrContent'   => 'dummy-qris-content',
                'referenceNo' => 'DOKU-RULE-12345',
                'paymentUrl'  => 'https://example.com/pay',
            ]);
        });

        $this->sogi = Barber::create([
            'name'      => 'Sogi',
            'role'      => 'Senior Barber',
            'phone'     => '081234567891',
            'is_active' => true,
        ]);

        $this->rizal = Barber::create([
            'name'      => 'Rizal',
            'role'      => 'Owner',
            'phone'     => '081234567892',
            'is_active' => true,
        ]);

        $this->longTrim = Service::create([
            'name'      => 'Long Trim',
            'code'      => 'LT',
            'price'     => 80000,
            'category'  => 'Haircut',
            'is_active' => true,
        ]);

        $this->regularHaircut = Service::create([
            'name'      => 'Regular Haircut',
            'code'      => 'RH',
            'price'     => 60000,
            'category'  => 'Haircut',
            'is_active' => true,
        ]);

        $this->chemical = Service::create([
            'name'      => 'Coloring',
            'code'      => 'CL',
            'price'     => 150000,
            'category'  => 'Chemical',
            'haircut_extra_slots' => 1,
            'is_active' => true,
        ]);

        $this->treatment = Service::create([
            'name'      => 'Hair Spa',
            'code'      => 'HS',
            'price'     => 50000,
            'category'  => 'Treatment',
            'is_active' => true,
        ]);

        // Slot khusus Sogi: Long Trim 2. Long Trim + Coloring = 2 + 1 + 1 = 4 slot
        $this->longTrim->barberSlots()->attach($this->sogi->id, ['slots' => 2]);

        $this->futureDate = Carbon::tomorrow()->toDateString();
    }

    /** Data & angka dari migration/seeder harus menghasilkan tabel slot yang disepakati. */
    public function test_seeded_slots_match_agreed_rules(): void
    {
        Service::query()->delete();
        Barber::query()->delete();
        $this->seed([ServiceSeeder::class, BarberSeeder::class, ServiceSlotSeeder::class]);

        $rizal = Barber::where('name', 'Rizal')->firstOrFail();
        $sogi = Barber::where('name', 'Sogi')->firstOrFail();

        foreach (self::agreedRules() as [$names, $rizalSlots, $sogiSlots]) {
            $services = Service::whereIn('name', $names)->get();
            $this->assertCount(count($names), $services);
            $label = implode(' + ', $names);
            $evaluator = app(ServiceSlotService::class);
            $this->assertSame($rizalSlots, $evaluator->evaluate($rizal, $services)['slots_required'], "Rizal: {$label}");
            $this->assertSame($sogiSlots, $evaluator->evaluate($sogi, $services)['slots_required'], "Sogi: {$label}");
        }
    }

    public function test_migration_sets_same_slots_as_seeder_on_existing_data(): void
    {
        Service::query()->delete();
        Barber::query()->delete();
        $this->seed([ServiceSeeder::class, BarberSeeder::class, ServiceSlotSeeder::class]);
        $snapshot = fn (): array => [
            Service::orderBy('id')->pluck('slots', 'name')->all(),
            Service::orderBy('id')->pluck('haircut_extra_slots', 'name')->all(),
            DB::table('barber_service_slots')->orderBy('service_id')->get(['barber_id', 'service_id', 'slots'])->map(fn ($r) => (array) $r)->all(),
        ];
        $seeded = $snapshot();

        $migration = require database_path('migrations/2026_12_10_000001_create_service_slots.php');
        $migration->down();
        $migration->up();

        $this->assertSame($seeded, $snapshot());
    }

    public function test_combo_setting_changes_extra_slots_with_haircut(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $slots = fn (Service ...$services): int => app(ServiceSlotService::class)
            ->evaluate($this->rizal, collect($services)->map->fresh())['slots_required'];
        $save = fn (array $extras) => $this->actingAs($admin)->put('http://admin.kref.test/services/combo-slots', ['extra_slots' => $extras]);

        $this->actingAs($admin)->get('http://admin.kref.test/services')
            ->assertOk()
            ->assertSee('Combo Setting')
            ->assertSee('name="extra_slots[' . $this->chemical->id . ']"', false)
            ->assertDontSee('name="extra_slots[' . $this->regularHaircut->id . ']"', false);

        // Haircut 1 + Coloring 1 + tambahan 2 = 4. Haircut 1 + treatment tambahan 1 = 2
        $save([$this->chemical->id => 2, $this->treatment->id => 1])->assertSessionHas('success');
        $this->assertSame(4, $slots($this->regularHaircut, $this->chemical));
        $this->assertSame(2, $slots($this->regularHaircut, $this->treatment));
        $this->assertSame(4, $slots($this->regularHaircut, $this->chemical, $this->treatment));
        $this->assertSame(1, $slots($this->chemical));
        $this->assertSame(1, $slots($this->treatment));

        $save([$this->chemical->id => 0, $this->treatment->id => 0])->assertSessionHas('success');
        $this->assertSame(2, $slots($this->regularHaircut, $this->chemical));

        $save([$this->chemical->id => 11])->assertSessionHasErrors();
        $this->assertSame(0, $this->chemical->fresh()->haircut_extra_slots);
        auth()->logout();
        $this->put('http://admin.kref.test/services/combo-slots', ['extra_slots' => [$this->chemical->id => 5]])->assertRedirect();
        $this->assertSame(0, $this->chemical->fresh()->haircut_extra_slots);
    }

    private static function agreedRules(): array
    {
        return [
            [['Regular Haircut'], 1, 1],
            [['Long Trim'], 1, 2],
            [['Design Perm'], 1, 4],
            [['Perming'], 1, 4],
            [['Down Perm'], 1, 4],
            [['Root Lift'], 1, 1],
            [['Toning'], 1, 1],
            [['Fashion Color'], 2, 5],
            [['Highlight'], 2, 5],
            [['Creambath'], 1, 1],
            [['Scalp Scrub'], 1, 1],
            [['Scalp Scrub', 'Creambath'], 1, 1],
            [['Regular Haircut', 'Creambath', 'Face Mask'], 1, 1],
            [['Regular Haircut', 'Scalp Scrub'], 2, 2],
            [['Long Trim', 'Scalp Scrub'], 2, 3],
            [['Regular Haircut', 'Toning'], 3, 3],
            [['Regular Haircut', 'Perming'], 3, 6],
            [['Regular Haircut', 'Perming', 'Creambath'], 3, 6],
            [['Regular Haircut', 'Highlight'], 4, 7],
            [['Long Trim', 'Highlight'], 4, 8],
            [['Regular Haircut', 'Highlight', 'Toning'], 5, 8],
            [['Perming', 'Scalp Scrub'], 1, 4],
            [['Regular Haircut', 'Perming', 'Scalp Scrub'], 3, 6],
        ];
    }

    private function createSlots(array $times): \Illuminate\Support\Collection
    {
        return collect($times)->mapWithKeys(fn (string $time) => [$time => Schedule::create([
            'barber_id' => $this->sogi->id, 'date' => $this->futureDate, 'slot_time' => $time . ':00', 'is_available' => true,
        ])]);
    }

    /** Booking Sogi 4 slot (Long Trim + Coloring) jam 10:00 yang sudah dibayar. */
    private function createPaidFourSlotBooking(): Booking
    {
        $this->postJson('http://kref.test/booking/checkout', [
            'payment_type' => 'DP',
            'guests' => [[
                'name' => 'Budi', 'phone' => '81234567890', 'barber' => (string) $this->sogi->id,
                'date' => $this->futureDate, 'time' => '10:00',
                'selectedHaircut' => 'Long Trim', 'selectedChemical' => 'Coloring', 'selectedTreatments' => [],
            ]],
        ])->assertCreated();

        $booking = Booking::where('name', 'Budi')->firstOrFail();
        $booking->payment->update(['status' => 'paid']);
        $booking->update(['status' => 'confirmed', 'scheduled_at' => $this->futureDate . ' 10:00']);

        return $booking;
    }

    public function test_customer_reschedule_approval_locks_all_slots_at_new_time(): void
    {
        $this->travelTo(Carbon::today()->setTime(8, 0));
        $slots = $this->createSlots(['10:00', '10:40', '11:20', '12:00', '14:00', '14:40', '15:20', '16:00']);
        $booking = $this->createPaidFourSlotBooking();
        $url = 'http://kref.test' . route('booking.reschedule', ['reference' => $booking->payment->partner_reference_no], false);

        // Jam 14:40 hanya punya 2 slot lanjutan, jadi ditolak
        $this->post($url, ['booking_id' => $booking->id, 'schedule_id' => $slots['14:40']->id])->assertSessionHas('error');
        $this->assertSame('confirmed', $booking->fresh()->status);
        $this->assertTrue($slots['14:40']->fresh()->is_available);

        $this->post($url, ['booking_id' => $booking->id, 'schedule_id' => $slots['14:00']->id])->assertSessionHas('success');

        $admin = User::factory()->create(['role' => 'admin']);
        $approve = fn () => $this->actingAs($admin)
            ->patch('http://admin.kref.test' . route('admin.bookings.update-status', $booking, false), ['status' => 'confirmed']);

        // Slot lanjutan keburu terisi: persetujuan gagal dan jadwal lama tetap utuh
        $slots['15:20']->update(['is_available' => false]);
        $approve()->assertSessionHas('error');
        $this->assertSame($slots['10:00']->id, $booking->fresh()->schedule_id);
        $this->assertFalse($slots['10:40']->fresh()->is_available);

        $slots['15:20']->update(['is_available' => true]);
        $approve()->assertSessionHas('success');
        $this->assertSame($slots['14:00']->id, $booking->fresh()->schedule_id);
        foreach (['10:00', '10:40', '11:20', '12:00'] as $time) {
            $this->assertTrue($slots[$time]->fresh()->is_available, "{$time} harus bebas");
        }
        foreach (['14:00', '14:40', '15:20', '16:00'] as $time) {
            $this->assertFalse($slots[$time]->fresh()->is_available, "{$time} harus terkunci");
        }
        $this->assertCount(3, $booking->fresh()->blockedSlots);
    }

    public function test_restoring_cancelled_booking_locks_extra_slots_again(): void
    {
        $slots = $this->createSlots(['10:00', '10:40', '11:20', '12:00']);
        $booking = $this->createPaidFourSlotBooking();
        $admin = User::factory()->create(['role' => 'admin']);
        $setStatus = fn (string $status) => $this->actingAs($admin)
            ->patch('http://admin.kref.test' . route('admin.bookings.update-status', $booking, false), ['status' => $status]);

        $setStatus('cancelled')->assertSessionHas('success');
        $this->assertSame(4, Schedule::where('is_available', true)->count());

        // Slot lanjutan sudah dipakai orang lain: pemulihan ditolak
        $slots['11:20']->update(['is_available' => false]);
        $setStatus('confirmed')->assertSessionHas('error');
        $this->assertSame('cancelled', $booking->fresh()->status);

        $slots['11:20']->update(['is_available' => true]);
        $setStatus('confirmed')->assertSessionHas('success');
        $this->assertSame(0, Schedule::where('is_available', true)->count());
    }

    public function test_editing_old_booking_keeps_its_slots_until_schedule_or_services_change(): void
    {
        $slots = $this->createSlots(['10:00', '10:40', '11:20', '12:00']);
        $booking = $this->createPaidFourSlotBooking();

        // Simulasi booking aturan lama: hanya mengunci 1 slot lanjutan, dan 11:20 sudah dipakai booking lain
        $booking->blockedSlots()->whereIn('schedule_id', [$slots['11:20']->id, $slots['12:00']->id])->delete();

        $admin = User::factory()->create(['role' => 'admin']);
        $payload = [
            'name' => 'Budi Baru', 'phone' => '81234567890', 'barber_id' => $this->sogi->id,
            'date' => $this->futureDate, 'time' => '10:00',
            'service_ids' => [$this->chemical->id, $this->longTrim->id],
            'payment_type' => 'dp', 'dp_amount' => 40000, 'status' => 'confirmed',
        ];
        $update = fn (array $data) => $this->actingAs($admin)->put("http://admin.kref.test/bookings/{$booking->id}", $data);

        $update($payload)->assertSessionHasNoErrors();
        $this->assertSame('Budi Baru', $booking->fresh()->name);
        $this->assertSame([$slots['10:40']->id], $booking->fresh()->blockedSlots->pluck('schedule_id')->all());

        // Begitu layanan berubah, aturan baru berlaku (Haircut 1 + Coloring 1 + 1 = 3 slot, 11:20 terisi)
        $update(['service_ids' => [$this->chemical->id, $this->regularHaircut->id]] + $payload)->assertSessionHasErrors('time');
    }

    public function test_online_checkout_locks_4_consecutive_slots_for_case_study(): void
    {
        foreach (['10:00:00', '10:40:00', '11:20:00', '12:00:00'] as $time) {
            Schedule::create([
                'barber_id'    => $this->sogi->id,
                'date'         => $this->futureDate,
                'slot_time'    => $time,
                'is_available' => true,
            ]);
        }

        $response = $this->postJson('http://kref.test/booking/checkout', [
            'payment_type' => 'DP',
            'guests' => [[
                'name'               => 'Budi Studi Kasus',
                'phone'              => '81234567890',
                'barber'             => (string) $this->sogi->id,
                'date'               => $this->futureDate,
                'time'               => '10:00',
                'selectedHaircut'    => 'Long Trim',
                'selectedChemical'   => 'Coloring',
                'selectedTreatments' => [],
            ]],
        ]);

        $response->assertCreated();

        $booking = Booking::where('name', 'Budi Studi Kasus')->firstOrFail();
        $this->assertCount(3, $booking->blockedSlots);
        $this->assertSame(0, Schedule::where('barber_id', $this->sogi->id)->where('is_available', true)->count());
    }

    public function test_online_checkout_fails_when_4_consecutive_slots_are_not_available(): void
    {
        // Hanya tersedia 3 slot (kurang 1 untuk kebutuhan 4 slot)
        foreach (['10:00:00', '10:40:00', '11:20:00'] as $time) {
            Schedule::create([
                'barber_id'    => $this->sogi->id,
                'date'         => $this->futureDate,
                'slot_time'    => $time,
                'is_available' => true,
            ]);
        }

        $response = $this->postJson('http://kref.test/booking/checkout', [
            'payment_type' => 'DP',
            'guests' => [[
                'name'               => 'Budi Bentrok',
                'phone'              => '81234567890',
                'barber'             => (string) $this->sogi->id,
                'date'               => $this->futureDate,
                'time'               => '10:00',
                'selectedHaircut'    => 'Long Trim',
                'selectedChemical'   => 'Coloring',
                'selectedTreatments' => [],
            ]],
        ]);

        $response->assertStatus(422);
    }

    public function test_admin_sets_default_and_barber_slots_on_service(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get('http://admin.kref.test/services')
            ->assertOk()
            ->assertSee('name="slots"', false)
            ->assertSee('name="barber_slots[' . $this->sogi->id . ']"', false);

        $payload = [
            'name'         => 'Perming',
            'price'        => 200000,
            'category'     => 'Chemical',
            'slots'        => 1,
            'barber_slots' => [$this->sogi->id => 4, $this->rizal->id => ''],
            'is_active'    => 1,
        ];
        $this->actingAs($admin)->post('http://admin.kref.test/services', $payload)->assertRedirect();

        $perming = Service::where('name', 'Perming')->firstOrFail();
        $this->assertSame(1, $perming->slots);
        $this->assertSame(1, $perming->haircut_extra_slots);
        $this->assertSame([$this->sogi->id => 4], $perming->barberSlots->pluck('pivot.slots', 'id')->all());

        // Mengosongkan isian barber menghapus override
        $payload['barber_slots'] = [$this->sogi->id => ''];
        $payload['slots'] = 3;
        $this->actingAs($admin)->put('http://admin.kref.test/services/' . $perming->id, $payload)->assertRedirect();

        $perming->refresh();
        $this->assertSame(3, $perming->slots);
        $this->assertCount(0, $perming->barberSlots);
    }

    public function test_walkin_locks_slots_from_selected_services(): void
    {
        $today = Carbon::today()->toDateString();
        $base = Carbon::now()->addHours(1)->startOfHour();

        foreach ([0, 40, 80, 120] as $minutes) {
            Schedule::create([
                'barber_id'    => $this->sogi->id,
                'date'         => $today,
                'slot_time'    => $base->copy()->addMinutes($minutes)->format('H:i:00'),
                'is_available' => true,
            ]);
        }

        $response = $this->post('http://kref.test/vv4lk-1n', [
            'barber_id'           => $this->sogi->id,
            'name'                => 'Walkin 4 Slot',
            'booking_type'        => 'scheduled',
            'scheduled_time'      => $base->format('H:i'),
            'phone'               => '81234567899',
            'payment_type'        => 'dp',
            'dp_amount'           => 40000,
            'dp_payment_method'   => 'cash',
            'slot_service_ids'    => [$this->longTrim->id, $this->chemical->id],
        ]);

        $response->assertRedirect(route('walkin.index'));

        $booking = Booking::where('name', 'Walkin 4 Slot')->firstOrFail();
        $this->assertCount(3, $booking->blockedSlots);
        $this->assertSame(0, Schedule::where('barber_id', $this->sogi->id)->whereDate('date', $today)->where('is_available', true)->count());
    }

    public function test_booking_page_uses_api_init_data_and_returns_slot_map(): void
    {
        $this->get('http://kref.test/booking')
            ->assertOk()
            ->assertSee('x-data="bookingForm()"', false)
            ->assertSee('disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:opacity-50', false)
            ->assertSee(':disabled="requiresMultiSlot() && isRequiredSlotsBlockedOrTaken()"', false);

        $this->getJson('http://kref.test/api/booking/data')
            ->assertOk()
            ->assertJsonPath('slot_map.defaults.' . $this->treatment->id, 1)
            ->assertJsonPath('slot_map.categories.' . $this->treatment->id, 'treatment')
            ->assertJsonPath('slot_map.barbers.' . $this->sogi->id . '.' . $this->longTrim->id, 2);
    }

    public function test_admin_reschedule_moves_all_4_consecutive_slots(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $slots = collect(['10:00:00', '10:40:00', '11:20:00', '12:00:00', '14:00:00', '14:40:00', '15:20:00', '16:00:00'])
            ->mapWithKeys(fn (string $time) => [
                $time => Schedule::create([
                    'barber_id'    => $this->sogi->id,
                    'date'         => $this->futureDate,
                    'slot_time'    => $time,
                    'is_available' => true,
                ]),
            ]);

        // Buat booking 4 slot pada jam 10:00
        $this->postJson('http://kref.test/booking/checkout', [
            'payment_type' => 'DP',
            'guests' => [[
                'name'               => 'Budi Reschedule',
                'phone'              => '81234567890',
                'barber'             => (string) $this->sogi->id,
                'date'               => $this->futureDate,
                'time'               => '10:00',
                'selectedHaircut'    => 'Long Trim',
                'selectedChemical'   => 'Coloring',
                'selectedTreatments' => [],
            ]],
        ])->assertCreated();

        $booking = Booking::where('name', 'Budi Reschedule')->firstOrFail();
        $this->assertCount(3, $booking->blockedSlots);

        // Pindahkan ke jam 14:00 (butuh 14:00, 14:40, 15:20, 16:00)
        $this->actingAs($admin)
            ->post('http://admin.kref.test/schedules/reschedule-booking', [
                'booking_id'         => $booking->id,
                'target_schedule_id' => $slots['14:00:00']->id,
                'release_old_slot'   => 1,
            ])
            ->assertRedirect();

        // 4 slot lama harus kembali tersedia
        foreach (['10:00:00', '10:40:00', '11:20:00', '12:00:00'] as $oldTime) {
            $this->assertTrue($slots[$oldTime]->fresh()->is_available, "Old slot {$oldTime} should be released");
        }

        // 4 slot baru harus terkunci
        foreach (['14:00:00', '14:40:00', '15:20:00', '16:00:00'] as $newTime) {
            $this->assertFalse($slots[$newTime]->fresh()->is_available, "New slot {$newTime} should be locked");
        }

        $this->assertCount(3, $booking->fresh()->blockedSlots);
    }

    public function test_admin_walkin_create_locks_next_slot_and_rejects_if_next_slot_already_occupied(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $slot1320 = Schedule::create([
            'barber_id'    => $this->sogi->id,
            'date'         => $this->futureDate,
            'slot_time'    => '13:20:00',
            'is_available' => true,
        ]);
        $slot1400 = Schedule::create([
            'barber_id'    => $this->sogi->id,
            'date'         => $this->futureDate,
            'slot_time'    => '14:00:00',
            'is_available' => true,
        ]);
        $slot1440 = Schedule::create([
            'barber_id'    => $this->sogi->id,
            'date'         => $this->futureDate,
            'slot_time'    => '14:40:00',
            'is_available' => true,
        ]);

        // 1. Buat booking Admin Walk-in untuk Sogi + Long Trim di 14:00 -> mengunci 14:00 & 14:40
        $this->actingAs($admin)
            ->post('http://admin.kref.test/bookings', [
                'name'           => 'Test Admin Rule',
                'phone'          => '81234567890',
                'barber_id'      => $this->sogi->id,
                'date'           => $this->futureDate,
                'time'           => '14:00',
                'service_ids'    => [$this->longTrim->id],
                'payment_type'   => 'full',
                'payment_method' => 'cash',
            ])
            ->assertRedirect('http://admin.kref.test/bookings');

        $this->assertFalse($slot1400->fresh()->is_available);
        $this->assertFalse($slot1440->fresh()->is_available);

        $booking = Booking::where('name', 'Test Admin Rule')->firstOrFail();
        $blocked = BlockedSlot::where('booking_id', $booking->id)->first();
        $this->assertNotNull($blocked);
        $this->assertSame($slot1440->id, $blocked->schedule_id);

        // 2. Coba buat booking Sogi + Long Trim di 13:20 (padahal slot berikutnya 14:00 sudah terisi) -> harus ditolak dengan pesan multi-slot yang jelas
        $response = $this->actingAs($admin)
            ->from('http://admin.kref.test/bookings/create')
            ->post('http://admin.kref.test/bookings', [
                'name'           => 'Test Bentrok',
                'phone'          => '81234567891',
                'barber_id'      => $this->sogi->id,
                'date'           => $this->futureDate,
                'time'           => '13:20',
                'service_ids'    => [$this->longTrim->id],
                'payment_type'   => 'full',
                'payment_method' => 'cash',
            ]);

        $response->assertRedirect('http://admin.kref.test/bookings/create')
            ->assertSessionHasErrors('time');

        $timeError = session('errors')->first('time');
        $this->assertStringContainsString('Bentrok Multi-Slot', $timeError);
        $this->assertStringContainsString('(Long Trim)', $timeError);
        $this->assertStringContainsString('13:20, 14:00 WITA', $timeError);
        $this->assertStringContainsString('14:00 WITA', $timeError);

        $this->actingAs($admin)
            ->get('http://admin.kref.test/bookings/create')
            ->assertOk()
            ->assertSee('Bentrok Multi-Slot');

        $this->assertTrue($slot1320->fresh()->is_available);
        $this->assertDatabaseMissing('bookings', ['name' => 'Test Bentrok']);

        // 3. Coba buat booking Sogi + Long Trim di slot baru 15:20 tanpa slot lanjutan -> ditolak dengan pesan slot tidak mencukupi
        $slot1520 = Schedule::create([
            'barber_id'    => $this->sogi->id,
            'date'         => $this->futureDate,
            'slot_time'    => '15:20:00',
            'is_available' => true,
        ]);

        $insufficientResponse = $this->actingAs($admin)
            ->from('http://admin.kref.test/bookings/create')
            ->post('http://admin.kref.test/bookings', [
                'name'           => 'Test Slot Kurang',
                'phone'          => '81234567892',
                'barber_id'      => $this->sogi->id,
                'date'           => $this->futureDate,
                'time'           => '15:20',
                'service_ids'    => [$this->longTrim->id],
                'payment_type'   => 'full',
                'payment_method' => 'cash',
            ]);

        $insufficientResponse->assertSessionHasErrors('time');
        $insufficientError = session('errors')->first('time');
        $this->assertStringContainsString('Bentrok Multi-Slot', $insufficientError);
        $this->assertStringContainsString('tidak mencukupi', $insufficientError);
        $this->assertTrue($slot1520->fresh()->is_available);
    }
}
