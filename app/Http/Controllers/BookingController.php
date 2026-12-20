<?php

namespace App\Http\Controllers;

use App\Models\Barber;
use App\Models\BlockedSlot;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\Service;
use App\Http\Requests\CheckoutBookingRequest;
use App\Services\DokuService;
use App\Services\BookingNotificationService;
use App\Services\PaymentExpirationService;
use App\Services\ServiceSlotService;
use App\Services\WahaService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Http\RedirectResponse;

class BookingController extends Controller
{
    /**
     * Menampilkan halaman booking beserta data service, barber,
     * dan jadwal yang tersedia.
     */
    public function index(Request $request): View
    {
        $services = Service::where('is_active', true)->get();
        $barbers  = Barber::where('is_active', true)->get();

        $selectedDate = $request->input('date');

        $schedules = Schedule::orderBy('date')
            ->orderBy('slot_time')
            ->get();

        $scheduleData = $schedules->map(fn (Schedule $schedule) => [
            'id'           => $schedule->id,
            'barber_id'    => $schedule->barber_id,
            'date'         => $schedule->date->format('Y-m-d'),
            'slot_time'    => $schedule->slot_time->format('H:i'),
            'is_available' => $schedule->is_available,
        ])->values();

        $availableDates = $scheduleData->pluck('date')
            ->unique()
            ->values();

        // Fallback ke tanggal pertama yang tersedia jika tanggal
        // yang dipilih tidak valid / tidak ada di daftar.
        if (!$selectedDate || !$availableDates->contains($selectedDate)) {
            $selectedDate = $availableDates->first() ?? now()->toDateString();
        }

        $dpAmount = (int) config('booking.dp_amount', 40000);

        return view('booking', compact('services', 'barbers', 'scheduleData', 'availableDates', 'selectedDate', 'dpAmount'));
    }

    /**
     * Mengembalikan data awal booking (services, barbers, schedules, availableDates)
     * untuk dikonsumsi oleh Alpine.js via API.
     */
    public function initData(Request $request): JsonResponse
    {
        $services = Service::where('is_active', true)
            ->select('id', 'name', 'price', 'category', 'code')
            ->get();

        $barbers = Barber::where('is_active', true)
            ->select('id', 'name', 'role', 'photo')
            ->get();

        $today = now()->toDateString();

        $schedules = Schedule::where('date', '>=', $today)
            ->orderBy('date')
            ->orderBy('slot_time')
            ->get();

        $scheduleData = $schedules->map(fn (Schedule $schedule) => [
            'id'           => $schedule->id,
            'barber_id'    => $schedule->barber_id,
            'date'         => $schedule->date->format('Y-m-d'),
            'slot_time'    => $schedule->slot_time->format('H:i'),
            'is_available' => $schedule->is_available,
        ])->values();

        $availableDates = $scheduleData->pluck('date')
            ->unique()
            ->values();

        return response()->json([
            'services'       => $services,
            'barbers'        => $barbers,
            'schedules'      => $scheduleData,
            'availableDates' => $availableDates,
            'slot_map'       => app(ServiceSlotService::class)->slotMapForFrontend(),
        ]);
    }

    /**
     * Memproses checkout booking: validasi input, membuat booking + item
     * per tamu, membuat pembayaran QRIS via DOKU, lalu mengirim notifikasi.
     */
    public function checkout(
        CheckoutBookingRequest $request,
        DokuService $doku,
        BookingNotificationService $notifications,
    ): JsonResponse {

        // -----------------------------------------------------------
        // 1. Validasi input via CheckoutBookingRequest
        // -----------------------------------------------------------
        $data = $request->validated();

        // -----------------------------------------------------------
        // 2. Buat booking + booking item untuk setiap tamu, di dalam
        //    satu transaksi DB agar konsisten.
        // -----------------------------------------------------------
        $checkout = DB::transaction(function () use ($data, $doku) {
            $bookingPayments = [];
            $totalAmount = 0;
            $totalTips = 0;
            $primaryPhone = $data['guests'][0]['phone'] ?? null;
            $isDp = strtolower($data['payment_type']) === 'dp';

            foreach ($data['guests'] as $guest) {

                // --- Cari barber (berdasarkan id atau nama) ---
                $barber = Barber::where('is_active', true)
                    ->where(fn ($query) => $query
                        ->whereKey($guest['barber'])
                        ->orWhere('name', $guest['barber']))
                    ->firstOrFail();

                $slotTime = Carbon::parse($guest['time'])->format('H:i:00');

                // --- Kunci jadwal yang dipilih agar tidak double booking ---
                $schedule = Schedule::where('barber_id', $barber->id)
                    ->whereDate('date', $guest['date'])
                    ->whereTime('slot_time', $slotTime)
                    ->where('is_available', true)
                    ->lockForUpdate()
                    ->firstOrFail();

                // --- Kumpulkan semua service yang dipilih tamu ini ---
                // (haircut, chemical, dan treatment tambahan)
                $services = collect([
                    $guest['selectedHaircut'] ?? null,
                    $guest['selectedChemical'] ?? null,
                    ...($guest['selectedTreatments'] ?? []),
                ])->filter()->map(function (string $name) use ($barber) {
                    $service = Service::where('is_active', true)->where('name', $name)->firstOrFail();

                    // Owner mengenakan biaya tambahan khusus untuk "regular haircut"
                    $isOwnerRegular = strtolower((string) $barber->role) === 'owner'
                        && str_contains(strtolower($service->name), 'regular haircut');

                    return [
                        'service' => $service,
                        'price'   => $service->price + ($isOwnerRegular ? 10000 : 0),
                        'name'    => $isOwnerRegular
                            ? preg_replace('/^regular\s+/i', '', $service->name) . ' - By ' . $barber->name
                            : $service->name,
                    ];
                });

                if ($services->isEmpty()) {
                    abort(422, 'At least one service is required for every guest.');
                }

                // --- Hitung kebutuhan multi-slot dari slot tiap layanan ---
                $slotEval = app(ServiceSlotService::class)->evaluate($barber, $services, $guest['name']);
                $extraSchedules = collect();

                if ($slotEval['extra_slots'] > 0) {
                    $candidateSchedules = Schedule::where('barber_id', $barber->id)
                        ->whereDate('date', $guest['date'])
                        ->where('slot_time', '>', $slotTime)
                        ->orderBy('slot_time')
                        ->limit($slotEval['extra_slots'])
                        ->lockForUpdate()
                        ->get();

                    if ($candidateSchedules->count() < $slotEval['extra_slots']) {
                        abort(422, "Kombinasi layanan ({$slotEval['display_label']}) membutuhkan {$slotEval['slots_required']} slot jadwal berurutan, namun slot jadwal berikutnya pada hari tersebut tidak mencukupi.");
                    }

                    foreach ($candidateSchedules as $candidate) {
                        if (!$candidate->is_available) {
                            $nextTimeDisplay = $candidate->slot_time instanceof \DateTimeInterface
                                ? $candidate->slot_time->format('H:i')
                                : substr((string) $candidate->slot_time, 0, 5);
                            abort(422, "Slot jadwal berikutnya ({$nextTimeDisplay}) untuk pengerjaan {$slotEval['display_label']} sudah terisi pelanggan lain. Silakan pilih jam lain.");
                        }
                    }

                    $extraSchedules = $candidateSchedules;
                }

                // --- Tip untuk barber (hanya jika Full Payment) ---
                $guestTip = $isDp ? 0 : max(0, (int) ($guest['tip_amount'] ?? 0));

                // --- Buat record booking untuk tamu ini ---
                $guestTotal = $services->sum('price');
                $booking = Booking::create([
                    'schedule_id'        => $schedule->id,
                    'source'             => 'online',
                    'payment_type'       => $isDp ? 'dp' : 'full',
                    'status'             => 'pending',
                    'name'               => $guest['name'],
                    'phone'              => !empty($guest['phone']) ? $guest['phone'] : $primaryPhone,
                    'description'        => !empty($guest['notes']) ? strip_tags(trim($guest['notes'])) : null,
                    'barber_id'          => $barber->id,
                    'tip_amount'         => $guestTip,
                    'total_amount'       => $guestTotal,
                    'outstanding_amount' => $guestTotal,
                    'scheduled_at'       => $guest['date'] . ' ' . $guest['time'],
                ]);

                // --- Simpan snapshot tiap service sebagai booking item ---
                foreach ($services as $item) {
                    BookingItem::create([
                        'booking_id'             => $booking->id,
                        'item_type'              => 'service',
                        'service_id'             => $item['service']->id,
                        'qty'                    => 1,
                        'service_name_snapshot'  => $item['name'],
                        'price_snapshot'         => $item['price'],
                    ]);
                }

                $totalAmount += $guestTotal;
                $totalTips += $guestTip;
                $bookingPayments[] = [$booking, $guestTotal];

                // Tandai jadwal sebagai sudah tidak tersedia
                $schedule->update(['is_available' => false]);

                // Jika membutuhkan multi-slot, kunci seluruh slot jadwal berurutan dan catat di BlockedSlot
                if ($slotEval['requires_multi_slot'] && $extraSchedules->isNotEmpty()) {
                    foreach ($extraSchedules as $extraSchedule) {
                        $extraSchedule->update(['is_available' => false]);
                        BlockedSlot::create([
                            'schedule_id' => $extraSchedule->id,
                            'booking_id'  => $booking->id,
                            'reason'      => $slotEval['reason'] ?? $slotEval['display_label'],
                            'notes'       => $slotEval['notes'],
                        ]);
                    }
                }
            }

            // --- Hitung jumlah yang harus dibayar (DP per tamu atau Full + Tips) ---
            $guestCount = count($bookingPayments);
            $dpAmount = (int) config('booking.dp_amount', 40000);
            $amount = $isDp ? ($dpAmount * $guestCount) : ($totalAmount + $totalTips);
            if ($isDp && $amount > $totalAmount) {
                abort(422, 'DP amount cannot exceed the booking total.');
            }

            // -------------------------------------------------------
            // 3. Buat pembayaran QRIS DOKU
            // -------------------------------------------------------
            $reference = 'KREF-' . Str::upper(Str::random(14));
            try {
                $response = $doku->createQrisPayment($reference, $amount);
            } catch (\Throwable $e) {
                Log::error('DOKU createQrisPayment failed during checkout', [
                    'reference' => $reference,
                    'amount'    => $amount,
                    'guests'    => $data['guests'],
                    'message'   => $e->getMessage(),
                    'exception' => $e,
                ]);
                report($e);
                throw $e;
            }

            $qrContent       = data_get($response, 'qrContent');
            $providerId      = data_get($response, 'referenceNo') ?? data_get($response, 'partnerReferenceNo');
            $dokuPaymentUrl  = data_get($response, 'paymentUrl') ?? data_get($response, 'redirectUrl');

            if (! $qrContent) {
                $exception = new \RuntimeException('DOKU did not return QRIS content: ' . json_encode($response));
                Log::error($exception->getMessage(), [
                    'reference' => $reference,
                    'amount'    => $amount,
                    'response'  => $response,
                ]);
                report($exception);
                abort(502, 'DOKU did not return QRIS content.');
            }

            // Buat URL default jika DOKU tidak mengembalikan paymentUrl
            $paymentUrl = $dokuPaymentUrl ?: route('booking.payment.detail', ['reference' => $reference]);

            $validityPeriod  = data_get($response, 'additionalInfo.validityPeriod');
            $expiresAt = $validityPeriod
                ? Carbon::parse($validityPeriod)->setTimezone(config('app.timezone'))
                : now()->addMinutes(30);

            // Buat 1 Payment tunggal yang menaungi seluruh booking tamu
            $payment = Payment::create([
                'amount'              => $amount,
                'method'              => 'qris_doku',
                'provider'            => 'doku',
                'purpose'             => $isDp ? 'dp' : 'full_payment',
                'status'              => 'pending',
                'partner_reference_no'=> $reference,
                'doku_reference_no'   => $providerId,
                'payment_url'         => $paymentUrl,
                'expires_at'          => $response['validityPeriod'] ?? $expiresAt,
                'qr_content'          => $qrContent,
                'provider_payload'    => array_merge($response, [
                    'partnerReferenceNo' => $reference,
                ]),
            ]);

            // Hubungkan semua booking ke payment yang baru dibuat
            foreach ($bookingPayments as [$booking, $guestTotal]) {
                $booking->update(['payment_id' => $payment->id]);
            }

            return [
                'reference'  => $reference,
                'amount'     => $amount,
                'qrContent'  => $qrContent,
                'expiresAt'  => $expiresAt->toDateTimeString(),
                'paymentUrl' => $paymentUrl,
                'bookingIds' => collect($bookingPayments)->map(fn (array $item) => $item[0]->id)->values()->all(),
                'response'   => $response,
            ];
        });

        // -----------------------------------------------------------
        // 4. Kirim notifikasi booking dibuat (di luar transaksi DB)
        // -----------------------------------------------------------
        $booking = Booking::with('barber')->find($checkout['bookingIds'][0] ?? null);
        if ($booking) {
            $notifications->bookingCreated($booking, $checkout['reference'], $checkout['paymentUrl']);
        }

        return response()->json($checkout, 201);
    }

    /**
     * Halaman redirect setelah user selesai membayar (dipanggil oleh DOKU
     * atau saat user kembali secara manual). Menampilkan status pembayaran.
     */
    public function paymentDetail(string $reference, PaymentExpirationService $expirationService): View
    {
        $payments = Payment::where('provider', 'doku')
            ->where(function ($query) use ($reference): void {
                $query->where('partner_reference_no', $reference)
                    ->orWhere('doku_reference_no', $reference)
                    ->orWhereJsonContains('provider_payload->partnerReferenceNo', $reference);
            })
            ->get();

        if ($payments->isEmpty()) {
            if (preg_match('/^BK-(\d+)$/i', $reference, $matches)) {
                $walkInBooking = Booking::with([
                    'barber',
                    'schedule',
                    'requestedSchedule',
                    'payment',
                    'items' => fn ($query) => $query
                        ->where('item_type', 'service')
                        ->orderBy('id'),
                ])
                    ->where('source', 'walk_in')
                    ->find((int) $matches[1]);

                abort_if(! $walkInBooking, 404, 'Payment not found.');

                $availableSchedules = Schedule::with('barber')
                    ->where('barber_id', $walkInBooking->barber_id)
                    ->where('is_available', true)
                    ->upcoming()
                    ->orderBy('date')
                    ->orderBy('slot_time')
                    ->get();

                return view('booking.payment-status', [
                    'reference'          => strtoupper($reference),
                    'paymentStatus'      => $walkInBooking->payment?->status ?? 'unpaid',
                    'bookingStatus'      => $walkInBooking->status ?? 'confirmed',
                    'qrContent'          => null,
                    'paymentAmount'      => (int) ($walkInBooking->payment?->amount ?? 0),
                    'bookings'           => collect([$walkInBooking]),
                    'expiresAt'          => null,
                    'availableSchedules' => $availableSchedules,
                ]);
            }

            abort(404, 'Payment not found.');
        }

        // On-demand expiry check: jika ada pembayaran pending yang sudah lewat batas waktu
        foreach ($payments as $payment) {
            $expirationService->expireIfOverdue($payment);
        }

        $payments = $payments->fresh();

        $bookings = Booking::with([
            'barber',
            'schedule',
            'requestedSchedule',
            'items' => fn ($query) => $query
                ->where('item_type', 'service')
                ->orderBy('id'),
        ])
            ->whereIn('payment_id', $payments->pluck('id'))
            ->get();

        // 1. Payment Status (dari transaksi DOKU)
        $paymentStatus = $payments->contains(fn (Payment $payment) => $payment->status === 'paid')
            ? 'paid'
            : ($payments->first()->status ?? 'pending');

        // 2. Booking Status (prioritaskan status pembatalan jika salah satu booking cancel)
        $bookingStatus = $bookings->first()?->status ?? 'pending';

        $qrContent = $payments->pluck('qr_content')->filter()->first();

        // 3. Ambil slot jadwal yang tersedia di masa mendatang untuk barber terkait (untuk modal reschedule)
        $barberIds = $bookings->pluck('barber_id')->unique()->filter();
        $availableSchedules = Schedule::with('barber')
            ->whereIn('barber_id', $barberIds)
            ->where('is_available', true)
            ->upcoming()
            ->orderBy('date')
            ->orderBy('slot_time')
            ->get();

        return view('booking.payment-status', [
            'reference'          => $reference,
            'paymentStatus'      => $paymentStatus,
            'bookingStatus'      => $bookingStatus,
            'qrContent'          => $qrContent,
            'paymentAmount'      => $payments->sum('amount'),
            'bookings'           => $bookings,
            'expiresAt'          => $payments->pluck('expires_at')->filter()->first(),
            'availableSchedules' => $availableSchedules,
        ]);
    }

    /**
     * Mengajukan pembatalan booking (Menunggu Approval Admin).
     */
    public function cancel(Request $request, string $reference): RedirectResponse
    {
        $booking = Booking::with(['payment', 'schedule'])->find($request->input('booking_id'));
        $payment = $booking?->payment;

        $validReference = $booking && $this->isValidBookingReference($booking, $reference);

        if (! $booking || ! $validReference) {
            return $this->cancelFailed($reference, $booking ? 'Booking tidak terkait dengan transaksi ini.': 'Booking tidak ditemukan.');
        }

        if (in_array($booking->status, ['cancelled', 'cancel_requested'], true)) {
            return $this->cancelFailed($reference, 'Booking ini sudah dibatalkan atau sedang dalam proses pembatalan.');
        }

        $isPendingPayment = strtolower((string) ($payment?->status ?? 'pending')) === 'pending';

        if (! $isPendingPayment) {
            if ($booking->scheduled_at && ($booking->scheduled_at->isPast() || now()->diffInMinutes($booking->scheduled_at, false) < 180)) {
                return $this->cancelFailed($reference, 'Pembatalan ditolak. Sudah memasuki batas H-3 jam sebelum jadwal layanan!');
            }
        }

        // Jika pembayaran masih pending (belum bayar), langsung batalkan tanpa persetujuan admin & tanpa refund WA
        if ($isPendingPayment) {
            DB::transaction(function () use ($booking, $payment): void {
                $booking->update([
                    'status' => 'cancelled',
                ]);

                // Lepas kembali slot jadwal utama dan slot yang diblokir
                $booking->releaseSchedules();

                // Jika seluruh booking dalam transaksi tersebut sudah cancelled, tandai payment failed
                $hasActiveBookings = $payment?->bookings()->where('status', '!=', 'cancelled')->exists();
                if (! $hasActiveBookings && $payment) {
                    $payment->update(['status' => 'failed']);
                }
            });

            return redirect()
                ->route('booking.payment.detail', ['reference' => $reference])
                ->with('success', 'Booking berhasil dibatalkan.');
        }

        // Jika sudah bayar, ajukan pembatalan (menunggu persetujuan admin & refund)
        DB::transaction(function () use ($booking): void {
            $booking->update([
                'status' => 'cancel_requested',
            ]);
        });

        $adminPhone = config('services.kref.admin_phone', '6283862681541');
        $adminPhoneFormatted = preg_replace('/[^0-9]/', '', (string) $adminPhone);
        if (str_starts_with($adminPhoneFormatted, '0')) {
            $adminPhoneFormatted = '62' . substr($adminPhoneFormatted, 1);
        }

        $isManualRefund = ! ($payment?->canBeRefundedViaDoku() ?? false);

        if ($isManualRefund && $adminPhone) {
            $paymentTypeLabel = strtolower((string) $booking->payment_type) === 'dp' ? 'Down Payment (DP)' : 'Full Payment';
            $paidAmount = (int) ($payment?->amount ?? $booking->total_amount);

            $waText = implode("\n", [
                'Halo Admin KREF Barber, saya mengajukan pembatalan booking (Refund Manual):',
                '',
                '• Kode Ref: ' . $reference,
                '• Nama: ' . $booking->name,
                '• Jadwal: ' . ($booking->scheduled_at?->format('d M Y, H:i') ?? '-') . ' WITA',
                '• Barber: ' . ($booking->barber?->name ?? '-'),
                '• Sumber Pembayaran: ' . ($payment?->payment_source ?: 'QRIS'),
                '• Jenis Pembayaran: ' . $paymentTypeLabel,
                '• Nominal Dibayar: Rp ' . number_format($paidAmount, 0, ',', '.'),
                '',
                'Berikut rekening/e-wallet saya untuk pengembalian dana:',
                '• Bank/E-Wallet: ',
                '• No. Rekening: ',
                '• Atas Nama: ',
                '',
                'Terima kasih!',
            ]);

            $waUrl = 'https://wa.me/' . $adminPhoneFormatted . '?text=' . urlencode($waText);

            return redirect()
                ->route('booking.payment.detail', ['reference' => $reference])
                ->with('success', 'Permintaan pembatalan diajukan. Silakan kirim rincian rekening pengembalian dana ke WhatsApp Admin.')
                ->with('wa_refund_url', $waUrl);
        }

        if ($adminPhone) {
            $waText = 'Halo kak, saya mau refund';
            $waUrl = 'https://wa.me/' . $adminPhoneFormatted . '?text=' . urlencode($waText);

            return redirect()
                ->route('booking.payment.detail', ['reference' => $reference])
                ->with('success', 'Permintaan pembatalan berhasil diajukan. Silakan konfirmasi ke WhatsApp Admin.')
                ->with('wa_refund_url', $waUrl);
        }

        return redirect()
            ->route('booking.payment.detail', ['reference' => $reference])
            ->with('success', 'Permintaan pembatalan berhasil dikirim. Menunggu persetujuan admin.');
    }

    private function cancelFailed(string $reference, string $message): RedirectResponse
    {
        return redirect()
            ->route('booking.payment.detail', ['reference' => $reference])
            ->with('error', $message);
    }

    /**
     * Mengajukan reschedule booking (Menunggu Approval Admin).
     */
    public function requestReschedule(Request $request, string $reference): RedirectResponse
    {
        $data = $request->validate([
            'booking_id'  => ['required', 'integer', 'exists:bookings,id'],
            'schedule_id' => ['required', 'integer', 'exists:schedules,id'],
        ]);

        $booking = Booking::with('payment')->find($data['booking_id']);
        $payment = $booking?->payment;

        $validReference = $booking && $this->isValidBookingReference($booking, $reference);

        if (! $booking || ! $validReference) {
            return $this->rescheduleFailed($reference, $booking ? 'Booking tidak terkait dengan transaksi ini.' : 'Booking tidak ditemukan.');
        }

        if (($payment && $payment->status !== 'paid') || in_array($booking->status, ['pending', 'cancelled', 'cancel_requested', 'completed'], true)) {
            return $this->rescheduleFailed($reference, 'Booking ini sudah tidak dapat dijadwalkan ulang.');
        }

        if ($booking->scheduled_at && ($booking->scheduled_at->isPast() || now()->diffInMinutes($booking->scheduled_at, false) < 180)) {
            return $this->rescheduleFailed($reference, 'Jadwal ulang ditolak. Sudah memasuki batas H-3 jam sebelum jadwal layanan!');
        }

        $newSchedule = Schedule::whereKey($data['schedule_id'])
            ->where('barber_id', $booking->barber_id)
            ->where('is_available', true)
            ->upcoming()
            ->first();

        if (! $newSchedule) {
            return $this->rescheduleFailed($reference, 'Slot jadwal yang dipilih sudah tidak tersedia. Silakan pilih slot waktu lain.');
        }

        // Slot lanjutan dicek di sini dan baru dikunci saat admin menyetujui. Slot milik booking ini sendiri dianggap kosong.
        $slotEval = app(ServiceSlotService::class)->evaluateBooking($booking, $booking->barber);
        if ($slotEval['extra_slots'] > 0) {
            $ownScheduleIds = [$booking->schedule_id, $booking->requested_schedule_id, ...$booking->blockedSlots->pluck('schedule_id')];
            $freeSlots = Schedule::where('barber_id', $newSchedule->barber_id)
                ->whereDate('date', $newSchedule->date->format('Y-m-d'))
                ->where('slot_time', '>', $newSchedule->slot_time->format('H:i:s'))
                ->orderBy('slot_time')
                ->limit($slotEval['extra_slots'])
                ->get()
                ->filter(fn (Schedule $slot) => $slot->is_available || in_array($slot->id, $ownScheduleIds, true));

            if ($freeSlots->count() < $slotEval['extra_slots']) {
                return $this->rescheduleFailed($reference, "Layanan Anda membutuhkan {$slotEval['slots_required']} slot berurutan, namun slot setelah jam tersebut tidak mencukupi. Silakan pilih jam lain.");
            }
        }

        DB::transaction(function () use ($booking, $newSchedule): void {
            // Jika ada slot yang sebelumnya sempat di-hold, bebaskan kembali
            if ($booking->requested_schedule_id && $booking->requested_schedule_id !== $newSchedule->id) {
                Schedule::whereKey($booking->requested_schedule_id)->update(['is_available' => true]);
            }

            // Kunci slot baru sementara agar tidak dipesan pelanggan lain
            $newSchedule->update(['is_available' => false]);

            $booking->update([
                'status'                => 'reschedule_requested',
                'requested_schedule_id' => $newSchedule->id,
            ]);
        });

        $adminPhone = config('services.kref.admin_phone', '6283862681541');
        if ($adminPhone) {
            $adminPhoneFormatted = preg_replace('/[^0-9]/', '', (string) $adminPhone);
            if (str_starts_with($adminPhoneFormatted, '0')) {
                $adminPhoneFormatted = '62' . substr($adminPhoneFormatted, 1);
            }

            $waText = 'Halo kak, saya mau reschedule';
            $waUrl = 'https://wa.me/' . $adminPhoneFormatted . '?text=' . urlencode($waText);

            return redirect()
                ->route('booking.payment.detail', ['reference' => $reference])
                ->with('success', 'Permintaan jadwal ulang berhasil diajukan untuk tanggal ' . $newSchedule->date->format('d M Y') . ' pukul ' . $newSchedule->slot_time->format('H:i') . ' WITA. Silakan konfirmasi ke WhatsApp Admin.')
                ->with('wa_reschedule_url', $waUrl);
        }

        return redirect()
            ->route('booking.payment.detail', ['reference' => $reference])
            ->with('success', 'Permintaan jadwal ulang berhasil diajukan untuk tanggal ' . $newSchedule->date->format('d M Y') . ' pukul ' . $newSchedule->slot_time->format('H:i') . ' WITA. Menunggu persetujuan admin.');
    }

    private function rescheduleFailed(string $reference, string $message): RedirectResponse
    {
        return redirect()
            ->route('booking.payment.detail', ['reference' => $reference])
            ->with('error', $message);
    }

    /**
     * Endpoint API untuk polling status pembayaran dari frontend.
     */
    public function paymentStatus(string $reference, PaymentExpirationService $expirationService): JsonResponse
    {
        $payments = Payment::where('provider', 'doku')
            ->where(function ($query) use ($reference): void {
                $query->where('partner_reference_no', $reference)
                    ->orWhereJsonContains('provider_payload->partnerReferenceNo', $reference);
            })
            ->get();

        abort_if($payments->isEmpty(), 404, 'Payment not found.');

        // On-demand expiry check: jika ada pembayaran pending yang sudah lewat batas waktu
        foreach ($payments as $payment) {
            $expirationService->expireIfOverdue($payment);
        }

        $payments = $payments->fresh();

        return response()->json([
            'reference' => $reference,
            'status'    => $payments->contains(fn (Payment $payment) => $payment->status === 'paid')
                ? 'paid'
                : $payments->first()->status,
            'payments'  => $payments->map(fn (Payment $payment) => [
                'payment_id' => $payment->id,
                'status'     => $payment->status,
            ]),
        ]);
    }

    private function isValidBookingReference(Booking $booking, string $reference): bool
    {
        $payment = $booking->payment;

        if ($payment && (
            $payment->partner_reference_no === $reference ||
            data_get($payment->provider_payload, 'partnerReferenceNo') === $reference
        )) {
            return true;
        }

        return $booking->source === 'walk_in' && strtoupper($reference) === 'BK-' . $booking->id;
    }

}