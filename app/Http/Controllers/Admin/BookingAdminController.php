<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\DokuRefundUnsupportedException;
use App\Http\Controllers\Controller;
use App\Exports\BookingsExport;
use App\Jobs\SendBookingReminderJob;
use App\Models\Barber;
use App\Models\BlockedSlot;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Schedule;
use App\Models\Service;
use App\Services\BookingNotificationService;
use App\Services\DokuService;
use App\Services\ServiceSlotService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class BookingAdminController extends Controller
{
    public const STATUS_OPTIONS = [
        'pending'          => 'Pending',
        'confirmed'        => 'Confirmed',
        'in_progress'      => 'In Progress',
        'completed'            => 'Completed',
        'cancel_requested'     => 'Cancel Requested',
        'reschedule_requested' => 'Reschedule Requested',
        'cancelled'            => 'Cancelled',
    ];

    public const PAYMENT_STATUS_OPTIONS = [
        'pending'            => 'Pending',
        'paid'               => 'Paid',
        'partially_refunded' => 'Partially Refunded',
        'refunded'           => 'Refunded',
        'failed'             => 'Failed',
        'expired'            => 'Expired',
    ];

    public const SORT_OPTIONS = [
        'scheduled_at_desc' => 'Jadwal Booking (Terbaru)',
        'scheduled_at_asc'  => 'Jadwal Booking (Terlama)',
        'created_at_desc'   => 'Waktu Dibuat (Terbaru)',
        'created_at_asc'    => 'Waktu Dibuat (Terlama)',
    ];

    public function index(Request $request): View
    {
        $this->normalizeDateRange($request);

        $sort = $request->input('sort', 'scheduled_at_desc');
        if (! array_key_exists($sort, self::SORT_OPTIONS)) {
            $sort = 'scheduled_at_desc';
        }

        [$sortBy, $sortDirection] = match ($sort) {
            'scheduled_at_asc'  => ['scheduled_at', 'asc'],
            'created_at_desc'   => ['created_at', 'desc'],
            'created_at_asc'    => ['created_at', 'asc'],
            default             => ['scheduled_at', 'desc'],
        };

        $bookings = $this->buildBookingQuery($request)
            ->orderBy($sortBy, $sortDirection)
            ->paginate(10)
            ->withQueryString();

        return view('admin.bookings.index', [
            'bookings'             => $bookings,
            'bookingRows'          => $bookings, // backward-compatibility view
            'bookingCount'         => $bookings->total(),
            'barberOptions'        => Barber::where('is_active', true)->orderBy('name')->get(['id', 'name', 'role']),
            'currentFilters'       => array_merge(
                $request->only(['search', 'barber_id', 'status', 'payment_status', 'date_from', 'date_to']),
                ['sort' => $sort]
            ),
            'statusOptions'        => self::STATUS_OPTIONS,
            'paymentStatusOptions' => self::PAYMENT_STATUS_OPTIONS,
            'sortOptions'          => self::SORT_OPTIONS,
            'exportUrl'            => route('admin.bookings.export', array_filter($request->query())),
            'filterUrl'            => route('admin.bookings.index'),
            'resetUrl'             => route('admin.bookings.index'),
        ]);
    }

    public function export(Request $request)
    {
        $filters = $request->validate([
            'search'         => ['nullable', 'string', 'max:255'],
            'barber_id'      => ['nullable', 'integer', 'exists:barbers,id'],
            'status'         => ['nullable', 'in:pending,confirmed,in_progress,completed,cancel_requested,cancelled'],
            'payment_status' => ['nullable', 'in:pending,paid,partially_refunded,refunded,failed,expired'],
            'date_from'      => ['nullable', 'date_format:Y-m-d'],
            'date_to'        => ['nullable', 'date_format:Y-m-d'],
            'sort'           => ['nullable', 'string', 'in:' . implode(',', array_keys(self::SORT_OPTIONS))],
        ]);

        if (($filters['date_from'] ?? null) && ($filters['date_to'] ?? null)
            && $filters['date_from'] > $filters['date_to']) {
            [$filters['date_from'], $filters['date_to']] = [$filters['date_to'], $filters['date_from']];
        }

        return Excel::download(
            new BookingsExport($filters),
            'bookings-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    public function create(): View
    {
        return view('admin.bookings.create', $this->bookingFormData());
    }

    public function store(Request $request, BookingNotificationService $notifications): RedirectResponse
    {
        $data = $request->validate([
            'name'           => ['required', 'string', 'max:255'],
            'phone'          => ['required', 'string', 'max:30'],
            'barber_id'      => ['required', 'exists:barbers,id'],
            'date'           => ['required', 'date_format:Y-m-d'],
            'time'           => ['required', 'date_format:H:i'],
            'service_ids'    => ['required', 'array', 'min:1'],
            'service_ids.*'  => ['integer', 'distinct', 'exists:services,id'],
            'payment_type'   => ['required', 'in:dp,full'],
            'dp_amount'      => ['nullable', 'required_if:payment_type,dp', 'numeric', 'min:1000'],
            'payment_method' => ['required', 'in:cash,qris_static'],
            'description'    => ['nullable', 'string'],
        ], [
            'service_ids.required'  => 'Wajib memilih minimal 1 layanan.',
            'service_ids.min'       => 'Wajib memilih minimal 1 layanan.',
            'dp_amount.required_if' => 'Nominal DP wajib diisi jika tipe pembayaran adalah DP.',
            'dp_amount.min'         => 'Nominal DP minimal Rp 1.000.',
        ]);

        if (!empty($data['phone'])) {
            $normalizedPhone = preg_replace('/[^0-9]/', '', (string) $data['phone']);
            if (str_starts_with($normalizedPhone, '62')) {
                $normalizedPhone = substr($normalizedPhone, 2);
            }
            $data['phone'] = ltrim($normalizedPhone, '0') ?: null;
        }

        DB::transaction(function () use ($data): void {
            $barber = Barber::query()
                ->whereKey($data['barber_id'])
                ->where('is_active', true)
                ->first();

            if (! $barber) {
                throw ValidationException::withMessages([
                    'barber_id' => 'The selected barber is not active or could not be found.',
                ]);
            }

            $timeStr = Carbon::parse($data['time'])->format('H:i:00');

            $schedule = Schedule::query()
                ->where('barber_id', $data['barber_id'])
                ->whereDate('date', $data['date'])
                ->whereTime('slot_time', $timeStr)
                ->lockForUpdate()
                ->first();

            if ($schedule) {
                if (! $schedule->is_available) {
                    throw ValidationException::withMessages([
                        'time' => 'Jadwal untuk barber tersebut pada tanggal dan jam ini sudah terisi atau tidak tersedia.',
                    ]);
                }
                $schedule->update(['is_available' => false]);
            } else {
                $schedule = Schedule::create([
                    'barber_id'    => $data['barber_id'],
                    'date'         => $data['date'],
                    'slot_time'    => $timeStr,
                    'is_available' => false,
                ]);
            }

            $services = Service::query()
                ->whereIn('id', $data['service_ids'])
                ->where('is_active', true)
                ->get();

            abort_if($services->count() !== count($data['service_ids']), 422, 'One or more selected services are inactive.');

            $serviceItems = $services->map(function (Service $service) use ($barber): array {
                $isOwnerRegularHaircut = strtolower((string) $barber->role) === 'owner'
                    && str_contains(strtolower($service->name), 'regular haircut');

                return [
                    'service' => $service,
                    'name'    => $isOwnerRegularHaircut
                        ? preg_replace('/^regular\s+/i', '', $service->name) . ' - By ' . $barber->name
                        : $service->name,
                    'price'   => $service->price + ($isOwnerRegularHaircut ? 10000 : 0),
                ];
            });

            $total = (int) $serviceItems->sum('price');
            $dpAmount = (int) ($data['dp_amount'] ?? config('booking.dp_amount', 40000));
            $amount = $data['payment_type'] === 'dp' ? $dpAmount : $total;
            if ($data['payment_type'] === 'dp' && $amount > $total) {
                throw ValidationException::withMessages([
                    'dp_amount' => 'Nominal DP (Rp ' . number_format($amount, 0, ',', '.') . ') tidak boleh melebihi total biaya layanan (Rp ' . number_format($total, 0, ',', '.') . ').',
                ]);
            }

            // Hitung kebutuhan multi-slot dari slot tiap layanan
            $slotEval = app(ServiceSlotService::class)->evaluate($barber, $services, $data['name']);
            $extraSchedules = $this->resolveMultiSlotExtraSchedules($barber, $slotEval, $data['date'], $timeStr);

            // --- PERBAIKAN: Menghapus 'payment_status' dari array create ---
            $booking = Booking::create([
                'schedule_id'        => $schedule->id,
                'name'               => $data['name'],
                'phone'              => $data['phone'],
                'description'        => $data['description'] ?? null,
                'barber_id'          => $data['barber_id'],
                'created_by'         => auth()->id(),
                'source'             => 'walk_in',
                'payment_type'       => $data['payment_type'],
                'status'             => 'confirmed',
                'total_amount'       => $total,
                'outstanding_amount' => $total - $amount,
                'scheduled_at'       => $data['date'] . ' ' . $data['time'],
            ]);

            $booking->items()->createMany($serviceItems->map(fn (array $item): array => [
                'item_type'             => 'service',
                'service_id'            => $item['service']->id,
                'qty'                   => 1,
                'service_name_snapshot' => $item['name'],
                'price_snapshot'        => $item['price'],
            ])->all());

            $payment = Payment::create([
                'amount'      => $amount,
                'method'      => $data['payment_method'],
                'provider'    => 'manual',
                'purpose'     => $data['payment_type'] === 'dp' ? 'dp' : 'walk_in',
                'status'      => 'paid',
                'recorded_by' => auth()->id(),
            ]);

            $booking->update(['payment_id' => $payment->id]);

            $schedule->update(['is_available' => false]);

            if ($slotEval['requires_multi_slot'] && $extraSchedules->isNotEmpty()) {
                foreach ($extraSchedules as $extraSchedule) {
                    $extraSchedule->update(['is_available' => false]);
                    BlockedSlot::create([
                        'schedule_id' => $extraSchedule->id,
                        'booking_id'  => $booking->id,
                        'reason'      => $slotEval['reason'] ?? $slotEval['display_label'],
                        'notes'       => $slotEval['notes'],
                        'created_by'  => auth()->id(),
                    ]);
                }
            }
        });

        $notifications->sendDailyRecapToOpsGroup($data['date']);

        return redirect()->route('admin.bookings.index')->with('success', 'Walk-in booking created successfully.');
    }

    public function show(Booking $booking): RedirectResponse
    {
        return redirect()->route('admin.bookings.index', ['search' => $booking->id]);
    }

    public function edit(Booking $booking): View
    {
        $booking->load(['barber', 'schedule', 'items']);

        return view('admin.bookings.edit', $this->bookingFormData($booking));
    }

    public function update(Request $request, Booking $booking): RedirectResponse
    {
        $data = $request->validate([
            'name'          => ['required', 'string', 'max:255'],
            'phone'         => ['required', 'string', 'max:30'],
            'barber_id'     => ['required', 'exists:barbers,id'],
            'date'          => ['required', 'date_format:Y-m-d'],
            'time'          => ['required', 'date_format:H:i'],
            'service_ids'   => ['required', 'array', 'min:1'],
            'service_ids.*' => ['integer', 'distinct', 'exists:services,id'],
            'payment_type'  => ['required', 'in:dp,full'],
            'dp_amount'     => ['nullable', 'required_if:payment_type,dp', 'numeric', 'min:1000'],
            'status'        => ['required', 'in:pending,confirmed,in_progress,completed,cancel_requested,reschedule_requested,cancelled'],
            'description'   => ['nullable', 'string'],
        ], [
            'service_ids.required'  => 'Wajib memilih minimal 1 layanan.',
            'service_ids.min'       => 'Wajib memilih minimal 1 layanan.',
            'dp_amount.required_if' => 'Nominal DP wajib diisi jika tipe pembayaran adalah DP.',
            'dp_amount.min'         => 'Nominal DP minimal Rp 1.000.',
        ]);

        if (!empty($data['phone'])) {
            $normalizedPhone = preg_replace('/[^0-9]/', '', (string) $data['phone']);
            if (str_starts_with($normalizedPhone, '62')) {
                $normalizedPhone = substr($normalizedPhone, 2);
            }
            $data['phone'] = ltrim($normalizedPhone, '0') ?: null;
        }

        DB::transaction(function () use ($data, $booking): void {
            $booking->load(['items', 'payment']);

            $barber = Barber::query()->whereKey($data['barber_id'])->where('is_active', true)->first();
            if (! $barber) {
                throw ValidationException::withMessages([
                    'barber_id' => 'Barber tidak ditemukan atau tidak aktif.',
                ]);
            }

            $timeStr = Carbon::parse($data['time'])->format('H:i:00');

            $schedule = Schedule::query()
                ->where('barber_id', $data['barber_id'])
                ->whereDate('date', $data['date'])
                ->whereTime('slot_time', $timeStr)
                ->lockForUpdate()
                ->first();

            $isCancelled = $data['status'] === 'cancelled';

            // Jadwal & layanan tidak berubah: pertahankan slot yang sudah terkunci, agar booking lama tetap bisa diedit walau aturan slot berubah
            $keepsSlots = $booking->status !== 'cancelled'
                && $schedule
                && $schedule->id === $booking->schedule_id
                && $booking->items->pluck('service_id')->filter()->map(fn ($id) => (int) $id)->sort()->values()->all()
                    === collect($data['service_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all();

            if ($schedule) {
                if (! in_array($schedule->id, [$booking->schedule_id, $booking->requested_schedule_id], true) && ! $schedule->is_available) {
                    throw ValidationException::withMessages([
                        'time' => 'Jadwal untuk barber tersebut pada tanggal dan jam ini sudah terisi oleh booking lain.',
                    ]);
                }

                if ($booking->schedule_id && $booking->schedule_id !== $schedule->id) {
                    Schedule::whereKey($booking->schedule_id)->update(['is_available' => true]);
                }

                if ($booking->requested_schedule_id && $booking->requested_schedule_id !== $schedule->id) {
                    Schedule::whereKey($booking->requested_schedule_id)->update(['is_available' => true]);
                }

                $schedule->update([
                    'is_available' => $isCancelled,
                ]);
            } else {
                $schedule = Schedule::create([
                    'barber_id'    => $data['barber_id'],
                    'date'         => $data['date'],
                    'slot_time'    => $timeStr,
                    'is_available' => $isCancelled,
                ]);

                if ($booking->schedule_id && $booking->schedule_id !== $schedule->id) {
                    Schedule::whereKey($booking->schedule_id)->update(['is_available' => true]);
                }

                if ($booking->requested_schedule_id && $booking->requested_schedule_id !== $schedule->id) {
                    Schedule::whereKey($booking->requested_schedule_id)->update(['is_available' => true]);
                }
            }

            $services = Service::query()->whereIn('id', $data['service_ids'])->where('is_active', true)->get();
            abort_if($services->count() !== count($data['service_ids']), 422, 'One or more selected services are inactive.');

            $slotEval = app(ServiceSlotService::class)->evaluate($barber, $services, $data['name']);
            $extraSchedules = $isCancelled || $keepsSlots
                ? collect()
                : $this->resolveMultiSlotExtraSchedules($barber, $slotEval, $data['date'], $timeStr, $booking);

            $serviceItems = $this->snapshotServices($services, $barber);
            $total = (int) $serviceItems->sum('price');

            if ($data['payment_type'] === 'dp') {
                $dpAmount = (int) ($data['dp_amount'] ?? $booking->payment?->amount ?? config('booking.dp_amount', 40000));
                if ($dpAmount > $total) {
                    throw ValidationException::withMessages([
                        'dp_amount' => 'Nominal DP (Rp ' . number_format($dpAmount, 0, ',', '.') . ') tidak boleh melebihi total biaya layanan (Rp ' . number_format($total, 0, ',', '.') . ').',
                    ]);
                }
                if ($booking->payment) {
                    $booking->payment->update([
                        'amount'  => $dpAmount,
                        'purpose' => 'dp',
                    ]);
                }
                $paid = $booking->payment && $booking->payment->status === 'paid' ? $dpAmount : 0;
            } else {
                if ($booking->payment) {
                    $booking->payment->update([
                        'amount'  => $total,
                        'purpose' => $booking->payment->purpose === 'dp' ? 'walk_in' : $booking->payment->purpose,
                    ]);
                }
                $paid = $booking->payment && $booking->payment->status === 'paid' ? $total : 0;
            }

            $outstanding = max(0, $total - $paid);

            $booking->update([
                'schedule_id'           => $schedule->id,
                'requested_schedule_id' => null,
                'name'                  => $data['name'],
                'phone'                 => $data['phone'],
                'description'           => $data['description'] ?? null,
                'barber_id'             => $barber->id,
                'payment_type'          => $data['payment_type'],
                'status'                => $data['status'],
                'total_amount'          => $total,
                'outstanding_amount'    => $outstanding,
                'scheduled_at'          => $data['date'] . ' ' . $data['time'],
            ]);

            if ($isCancelled) {
                $booking->releaseSchedules();
            } elseif (! $keepsSlots) {
                // Lepaskan blocked slot lama jika jadwal/layanan berubah
                $keepScheduleIds = $extraSchedules->pluck('id')->all();
                $currentBlockedSlotIds = array_diff($booking->blockedSlots()->pluck('schedule_id')->all(), $keepScheduleIds);

                if (! empty($currentBlockedSlotIds)) {
                    Schedule::whereIn('id', $currentBlockedSlotIds)->update(['is_available' => true]);
                    BlockedSlot::whereIn('schedule_id', $currentBlockedSlotIds)->where('booking_id', $booking->id)->delete();
                }

                if ($slotEval['requires_multi_slot'] && $extraSchedules->isNotEmpty()) {
                    foreach ($extraSchedules as $extraSchedule) {
                        $extraSchedule->update(['is_available' => false]);
                        BlockedSlot::updateOrCreate([
                            'schedule_id' => $extraSchedule->id,
                            'booking_id'  => $booking->id,
                        ], [
                            'reason'      => $slotEval['reason'] ?? $slotEval['display_label'],
                            'notes'       => $slotEval['notes'],
                            'created_by'  => auth()->id(),
                        ]);
                    }
                }
            }

            $booking->items()->delete();
            $booking->items()->createMany($serviceItems->map(fn (array $item): array => [
                'item_type'             => 'service',
                'service_id'            => $item['service']->id,
                'qty'                   => 1,
                'service_name_snapshot' => $item['name'],
                'price_snapshot'        => $item['price'],
            ])->all());
        });

        return redirect()->route('admin.bookings.index')->with('success', 'Booking updated successfully.');
    }

    /**
     * Memperbarui status booking & menangani approval pembatalan oleh Admin.
     */
    public function updateStatus(
        Request $request,
        Booking $booking,
        DokuService $doku,
        BookingNotificationService $notifications,
    ): RedirectResponse {
        $data = $request->validate([
            'status'      => ['required', 'in:pending,confirmed,in_progress,completed,cancel_requested,reschedule_requested,cancelled'],
            'action'      => ['nullable', 'string', 'in:reject_reschedule,cancel_only,cancel_and_refund'],
            'with_refund' => ['nullable', 'boolean'],
        ]);

        if ($booking->status === $data['status'] && empty($data['action'])) {
            return back()->with('info', 'Booking status is already set to the selected value.');
        }

        $shouldRefund = $request->boolean('with_refund', false) || ($request->input('action') === 'cancel_and_refund');
        $isPartialRefund = false;
        $isManualRefund = false;
        $isRescheduleApproved = false;
        $isRescheduleRejected = false;
        $refundNotificationData = null;
        $rescheduleNotificationData = null;
        $rescheduleRejectedBooking = null;

        try {
            DB::transaction(function () use ($booking, $data, $doku, $shouldRefund, &$isPartialRefund, &$refundNotificationData, &$isManualRefund, &$isRescheduleApproved, &$rescheduleNotificationData, &$isRescheduleRejected, &$rescheduleRejectedBooking): void {
                // Selalu load relasi yang diperlukan di awal agar data segar dari DB
                $booking->load(['payment', 'schedule', 'barber', 'requestedSchedule']);

                if ($data['status'] === 'cancelled') {
                    // Jika ada slot baru yang sempat di-hold saat permintaan reschedule, bebaskan kembali
                    if ($booking->requested_schedule_id) {
                        Schedule::whereKey($booking->requested_schedule_id)->update(['is_available' => true]);
                        $booking->requested_schedule_id = null;
                    }

                    $payment = $booking->payment;

                    if ($payment) {
                        // Booking yang masih "aktif" = selain cancelled dan cancel_requested
                        $otherActiveBookings = $payment->bookings()
                            ->where('id', '!=', $booking->id)
                            ->whereNotIn('status', ['cancelled', 'cancel_requested'])
                            ->exists();

                        // Hanya proses refund jika diminta dan pembayaran berstatus paid / partially_refunded
                        if ($shouldRefund && in_array($payment->status, ['paid', 'partially_refunded'], true)) {
                            $newPaymentStatus = $otherActiveBookings ? 'partially_refunded' : 'refunded';
                            $isPartialRefund = $otherActiveBookings;

                            // 1. Cek riwayat dana yang sudah di-refund sebelumnya (dari tabel refunds)
                            $alreadyRefunded = $payment->totalRefunded();
                            $remainingPaymentAmount = max(0, (int) $payment->amount - $alreadyRefunded);

                            // 2. Tentukan nominal refund sesuai tipe pembayaran (DP dibagi rata vs Full Payment sesuai items)
                            $isDp = $payment->purpose === 'dp' || strtolower((string) $booking->payment_type) === 'dp';

                            if ($isDp) {
                                // Down Payment: Dibagi rata sejumlah total booking awal pada transaksi ini
                                $initialBookingCount = max(1, $payment->bookings()->count());
                                $dpPerBooking = (int) round($payment->amount / $initialBookingCount);

                                // Jika ini booking terakhir yang dibatalkan, ambil seluruh sisa dana transaksi
                                $refundAmount = $otherActiveBookings
                                    ? min($remainingPaymentAmount, $dpPerBooking)
                                    : $remainingPaymentAmount;
                            } else {
                                // Full Payment: Refund sesuai dengan total biaya booking items dari tamu yang dibatalkan (+ tip jika ada)
                                $bookingCost = (int) $booking->total_amount + (int) ($booking->tip_amount ?? 0);

                                $refundAmount = $otherActiveBookings
                                    ? min($remainingPaymentAmount, $bookingCost)
                                    : $remainingPaymentAmount;
                            }
                            $refundAmount = max(1, $refundAmount);

                            $refundNo = 'RFD-' . Str::upper(Str::random(12));
                            $canAutoRefund = $payment->canBeRefundedViaDoku();
                            $isManualRefund = ! $canAutoRefund;
                            $refundReason = $otherActiveBookings ? 'Admin Approved Partial Refund' : 'Admin Approved Refund';
                            $manualFallbackReason = null;
                            $manualFallbackResponse = null;

                            if ($canAutoRefund) {
                                $approvalCode = data_get($payment->provider_payload, 'emoney_payment.approval_code');

                                try {
                                    // Panggil DOKU QRIS Refund API
                                    $refundResponse = $doku->refundQrisPayment(
                                        originalPartnerReferenceNo: $payment->partner_reference_no,
                                        originalReferenceNo: $payment->doku_reference_no,
                                        refundPartnerReferenceNo: $refundNo,
                                        refundAmount: $refundAmount,
                                        reason: $refundReason,
                                        approvalCode: $approvalCode ? (string) $approvalCode : null,
                                    );

                                    // Simpan ke tabel refunds (auto-refund langsung completed)
                                    Refund::create([
                                        'payment_id'        => $payment->id,
                                        'booking_id'        => $booking->id,
                                        'refund_no'         => $refundNo,
                                        'amount'            => $refundAmount,
                                        'type'              => 'auto_doku',
                                        'status'            => 'completed',
                                        'reason'            => $refundReason,
                                        'provider_response' => $refundResponse,
                                        'completed_at'      => now(),
                                        'recorded_by'       => auth()->id(),
                                    ]);

                                    $payment->update(['status' => $newPaymentStatus]);
                                } catch (DokuRefundUnsupportedException $e) {
                                    // Fallback ke manual refund jika DOKU menolak fungsi/issuer (misal 4057800)
                                    $isManualRefund = true;
                                    $manualFallbackReason = 'DOKU unsupported (' . ($payment->payment_source ?? 'unknown') . '): ' . $e->getMessage();
                                    $manualFallbackResponse = $e->providerResponse;
                                }
                            }

                            if ($isManualRefund) {
                                // Manual Refund: Pembayaran manual (walk-in) atau ditolak DOKU auto-refund API
                                // Status 'pending' sampai admin konfirmasi transfer manual
                                $manualReason = $manualFallbackReason ?? ($payment->provider === 'manual'
                                    ? 'Manual Payment Refund (' . ($payment->method ?? 'manual') . ')'
                                    : 'Issuer not supported by DOKU API (' . ($payment->payment_source ?? 'unknown') . ')');

                                Refund::create([
                                    'payment_id'        => $payment->id,
                                    'booking_id'        => $booking->id,
                                    'refund_no'         => $refundNo,
                                    'amount'            => $refundAmount,
                                    'type'              => 'manual',
                                    'status'            => 'pending',
                                    'reason'            => $manualReason,
                                    'provider_response' => $manualFallbackResponse,
                                    'recorded_by'       => auth()->id(),
                                ]);

                                $payment->update(['status' => $newPaymentStatus]);
                            }

                            // Siapkan data notifikasi WhatsApp setelah transaksi DB berhasil
                            $refundNotificationData = [
                                'booking'      => $booking,
                                'refundAmount' => $refundAmount,
                                'refundNo'     => $refundNo,
                                'isPartial'    => $otherActiveBookings,
                                'isManual'     => $isManualRefund,
                            ];
                        } elseif ($payment->status === 'pending') {
                            if (! $otherActiveBookings) {
                                $payment->update(['status' => 'expired']);
                            }
                        }
                    }

                    // Bebaskan slot jadwal barber milik booking yang dibatalkan
                    $booking->releaseSchedules();
                } elseif ($booking->status === 'cancelled') {
                    // Booking sebelumnya cancelled, di-restore → kunci kembali slot jadwalnya
                    if ($booking->schedule) {
                        if (! $booking->schedule->is_available) {
                            throw new \RuntimeException('Slot jadwal booking ini sudah terisi booking lain.');
                        }
                        $slotEval = app(ServiceSlotService::class)->evaluateBooking($booking, $booking->barber);
                        $booking->schedule->update(['is_available' => false]);
                        $this->lockExtraSlots($booking, $slotEval, $booking->schedule);
                    }
                } elseif ($booking->status === 'reschedule_requested' && ($data['action'] ?? null) === 'reject_reschedule') {
                    // Admin menolak permintaan reschedule
                    if ($booking->requested_schedule_id) {
                        Schedule::whereKey($booking->requested_schedule_id)->update(['is_available' => true]);
                        $booking->requested_schedule_id = null;
                    }
                    $isRescheduleRejected = true;
                    $rescheduleRejectedBooking = $booking;
                } elseif ($booking->status === 'reschedule_requested' && $data['status'] === 'confirmed') {
                    // Admin menyetujui permintaan reschedule
                    if ($booking->requested_schedule_id) {
                        $newSchedule = Schedule::find($booking->requested_schedule_id);
                        if ($newSchedule) {
                            $booking->requested_schedule_id = null;
                            $slotEval = app(ServiceSlotService::class)->evaluateBooking($booking, $booking->barber);

                            // 1. Bebaskan slot jadwal lama
                            $booking->releaseSchedules();
                            // 2. Kunci slot jadwal baru beserta slot lanjutannya (gagal jika slot lanjutan sudah terisi)
                            Schedule::whereKey($newSchedule->id)->update(['is_available' => false]);
                            $this->lockExtraSlots($booking, $slotEval, $newSchedule);

                            $oldScheduledAt = $booking->scheduled_at;

                            // 3. Pindahkan booking ke slot jadwal baru
                            $booking->schedule_id = $newSchedule->id;
                            $booking->scheduled_at = Carbon::parse($newSchedule->date->format('Y-m-d') . ' ' . $newSchedule->slot_time->format('H:i:s'));

                            $rescheduleNotificationData = [
                                'booking'        => $booking,
                                'oldScheduledAt' => $oldScheduledAt,
                            ];
                            $isRescheduleApproved = true;
                        }
                    }
                }

                $booking->update(['status' => $data['status']]);
            });
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal memproses perubahan status: ' . $e->getMessage());
        }

        // Kirim pesan WhatsApp ke pelanggan jika refund berhasil diproses
        if ($refundNotificationData) {
            $notifications->bookingRefunded(
                booking: $refundNotificationData['booking'],
                refundAmount: $refundNotificationData['refundAmount'],
                refundNo: $refundNotificationData['refundNo'],
                isPartial: $refundNotificationData['isPartial'],
                isManual: $refundNotificationData['isManual'] ?? false,
            );
        }

        // Kirim pesan WhatsApp ke pelanggan jika reschedule berhasil disetujui
        if ($rescheduleNotificationData) {
            $notifications->bookingRescheduled(
                booking: $rescheduleNotificationData['booking'],
                oldScheduledAt: $rescheduleNotificationData['oldScheduledAt'],
            );
        }

        // Kirim pesan WhatsApp ke pelanggan jika reschedule ditolak
        if ($isRescheduleRejected && $rescheduleRejectedBooking) {
            $notifications->bookingRescheduleRejected($rescheduleRejectedBooking);
        }

        // Kirim pesan Rekap Agenda Harian ke Grup Operasional WhatsApp
        if ($data['status'] === 'cancelled' && $booking->scheduled_at) {
            $notifications->sendDailyRecapToOpsGroup($booking->scheduled_at);
        }

        if ($isRescheduleApproved && $booking->scheduled_at) {
            $notifications->sendDailyRecapToOpsGroup($booking->scheduled_at);

            if ($rescheduleNotificationData && !empty($rescheduleNotificationData['oldScheduledAt'])) {
                $oldDate = Carbon::parse($rescheduleNotificationData['oldScheduledAt'])->toDateString();
                $newDate = Carbon::parse($booking->scheduled_at)->toDateString();
                if ($oldDate !== $newDate) {
                    $notifications->sendDailyRecapToOpsGroup($oldDate);
                }
            }
        }

        if ($isRescheduleApproved) {
            $successMessage = 'Perubahan jadwal booking berhasil disetujui dan jadwal baru telah dikonfirmasi.';
        } elseif ($isRescheduleRejected) {
            $successMessage = 'Permintaan reschedule berhasil ditolak. Jadwal asli booking tetap dipertahankan.';
        } elseif ($data['status'] === 'cancelled') {
            if ($shouldRefund && $refundNotificationData) {
                if ($isManualRefund) {
                    $successMessage = 'Status booking berhasil dibatalkan. Sumber pembayaran ini tidak didukung auto-refund DOKU, pastikan pengembalian dana manual telah/akan ditransfer ke rekening pelanggan.';
                } else {
                    $successMessage = $isPartialRefund
                        ? 'Status booking berhasil dibatalkan dan pengembalian dana parsial (partial refund) berhasil diproses.'
                        : 'Status booking dan refund berhasil diproses.';
                }
            } else {
                $successMessage = 'Status booking berhasil dibatalkan tanpa pengembalian dana (refund).';
            }
        } else {
            $successMessage = 'Status booking berhasil diperbarui.';
        }

        return back()->with('success', $successMessage);
    }

    /**
     * Admin konfirmasi bahwa transfer manual refund sudah dilakukan.
     */
    public function confirmManualRefund(Refund $refund): RedirectResponse
    {
        if ($refund->type !== 'manual' || $refund->status !== 'pending') {
            return back()->with('error', 'Refund ini tidak memerlukan konfirmasi manual.');
        }

        $refund->update([
            'status'       => 'completed',
            'completed_at' => now(),
            'recorded_by'  => auth()->id(),
        ]);

        return back()->with('success', 'Refund manual berhasil dikonfirmasi. Pengembalian dana telah ditandai selesai.');
    }

    private function bookingFormData(?Booking $booking = null): array
    {
        $services = Service::query()
            ->where('is_active', true)
            ->orderBy('category')
            ->orderBy('name')
            ->get(['id', 'name', 'price', 'category']);

        $selectedServiceIds = session()->getOldInput(
            'service_ids',
            $booking?->items->pluck('service_id')->filter()->values()->all() ?? []
        );

        $selectedServiceIds = collect($selectedServiceIds)
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->all();

        $serviceCategories = $services
            ->groupBy(fn (Service $service) => $service->category ?: 'Other')
            ->map(fn ($categoryServices, string $category): array => [
                'name'      => $category,
                'isHaircut' => strtolower(trim($category)) === 'haircut',
                'services'  => $categoryServices->map(function (Service $service) use ($selectedServiceIds): Service {
                    $service->setAttribute('is_selected', in_array((int) $service->id, $selectedServiceIds, true));

                    return $service;
                }),
            ])
            ->values();

        $availableSchedules = Schedule::query()
            ->where('is_available', true)
            ->when($booking?->schedule_id, function (Builder $query, $currentScheduleId) {
                $query->orWhere('id', $currentScheduleId);
            })
            ->when($booking?->requested_schedule_id, function (Builder $query, $requestedScheduleId) {
                $query->orWhere('id', $requestedScheduleId);
            })
            ->orderBy('date')
            ->orderBy('slot_time')
            ->get(['id', 'barber_id', 'date', 'slot_time', 'is_available']);

        $schedulesData = $availableSchedules->map(fn (Schedule $s) => [
            'id'           => $s->id,
            'barber_id'    => $s->barber_id,
            'date'         => $s->date->format('Y-m-d'),
            'slot_time'    => $s->slot_time->format('H:i'),
            'is_available' => (bool) $s->is_available,
        ])->values();

        $todayDate = now()->toDateString();
        $bookingDate = $booking?->scheduled_at?->toDateString();
        $minTimelineDate = ($bookingDate && $bookingDate < $todayDate) ? $bookingDate : $todayDate;

        $selfBlockedScheduleIds = $booking
            ? $booking->blockedSlots()->pluck('schedule_id')->all()
            : [];

        $timelineSchedulesData = Schedule::query()
            ->whereDate('date', '>=', $minTimelineDate)
            ->orderBy('date')
            ->orderBy('slot_time')
            ->get(['id', 'barber_id', 'date', 'slot_time', 'is_available'])
            ->map(function (Schedule $s) use ($booking, $selfBlockedScheduleIds): array {
                $isSelfSlot = $booking && (
                    in_array($s->id, [$booking->schedule_id, $booking->requested_schedule_id], true)
                    || in_array($s->id, $selfBlockedScheduleIds, true)
                );

                return [
                    'id'           => $s->id,
                    'barber_id'    => $s->barber_id,
                    'date'         => $s->date->format('Y-m-d'),
                    'slot_time'    => $s->slot_time->format('H:i'),
                    'is_available' => (bool) $s->is_available,
                    'is_self_slot' => $isSelfSlot,
                ];
            })
            ->values();

        return [
            'booking'           => $booking,
            'isEdit'            => $booking !== null,
            'barbers'           => Barber::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'role']),
            'services'          => $services,
            'servicesMeta'      => $services->map(fn (Service $s) => [
                'id'       => $s->id,
                'name'     => $s->name,
                'category' => $s->category,
            ])->values(),
            'serviceCategories' => $serviceCategories,
            'serviceCount'      => $services->count(),
            'categoryCount'     => min($serviceCategories->count(), 4),
            'statusOptions'     => self::STATUS_OPTIONS,
            'schedules'         => $schedulesData,
            'timelineSchedules' => $timelineSchedulesData,
            'slotMap'           => app(ServiceSlotService::class)->slotMapForFrontend(),
            'formUrl'           => $booking ? route('admin.bookings.update', $booking) : route('admin.bookings.store'),
            'formMethod'        => $booking ? 'PUT' : 'POST',
        ];
    }

    /**
     * Validasi dan ambil slot jadwal tambahan berurutan berdasarkan jumlah slot layanan.
     */
    private function resolveMultiSlotExtraSchedules(
        Barber $barber,
        array $slotEval,
        string $date,
        string $timeStr,
        ?Booking $editingBooking = null,
    ): Collection {
        $extraSlots = (int) ($slotEval['extra_slots'] ?? 0);
        if ($extraSlots <= 0) {
            return collect();
        }

        $candidates = Schedule::query()
            ->with('blockedSlot')
            ->where('barber_id', $barber->id)
            ->whereDate('date', $date)
            ->where('slot_time', '>', $timeStr)
            ->orderBy('slot_time')
            ->limit($extraSlots)
            ->lockForUpdate()
            ->get();

        $selectedTimeDisplay = substr($timeStr, 0, 5);
        $requiredSlots = (int) ($slotEval['slots_required'] ?? ($extraSlots + 1));
        $slotLabel = $slotEval['display_label'] ?: 'Multi-Slot';

        if ($candidates->count() < $extraSlots) {
            throw ValidationException::withMessages([
                'time' => "Bentrok Multi-Slot ({$slotLabel}): membutuhkan {$requiredSlots} slot berurutan mulai {$selectedTimeDisplay} WITA (1 slot utama + {$extraSlots} slot lanjutan), tetapi slot jadwal lanjutan pada {$date} tidak mencukupi (hanya tersedia {$candidates->count()} dari {$extraSlots} slot lanjutan).",
            ]);
        }

        $occupiedTimes = [];
        $sequenceTimes = [$selectedTimeDisplay];

        foreach ($candidates as $candidate) {
            $candidateTime = $candidate->slot_time instanceof \DateTimeInterface
                ? $candidate->slot_time->format('H:i')
                : substr((string) $candidate->slot_time, 0, 5);
            $sequenceTimes[] = $candidateTime;

            $isSelfSlot = $editingBooking && (
                in_array($candidate->id, [$editingBooking->schedule_id, $editingBooking->requested_schedule_id], true)
                || ($candidate->blockedSlot && $candidate->blockedSlot->booking_id === $editingBooking->id)
            );

            if (! $candidate->is_available && ! $isSelfSlot) {
                $occupiedTimes[] = $candidateTime;
            }
        }

        if (! empty($occupiedTimes)) {
            $occupiedText = implode(', ', $occupiedTimes);
            $sequenceText = implode(', ', $sequenceTimes);

            throw ValidationException::withMessages([
                'time' => "Bentrok Multi-Slot ({$slotLabel}): kombinasi layanan membutuhkan {$requiredSlots} slot berurutan ({$sequenceText} WITA), namun slot lanjutan ({$occupiedText} WITA) sudah terisi atau tidak tersedia. Silakan pilih jam lain atau ubah layanan.",
            ]);
        }

        return $candidates;
    }
    
    private function lockExtraSlots(Booking $booking, array $slotEval, Schedule $schedule): void
    {
        $extraSchedules = $this->resolveMultiSlotExtraSchedules(
            $booking->barber,
            $slotEval,
            $schedule->date->format('Y-m-d'),
            $schedule->slot_time->format('H:i:s'),
        );

        foreach ($extraSchedules as $extraSchedule) {
            $extraSchedule->update(['is_available' => false]);
            BlockedSlot::create([
                'schedule_id' => $extraSchedule->id,
                'booking_id'  => $booking->id,
                'reason'      => $slotEval['reason'],
                'notes'       => $slotEval['notes'],
                'created_by'  => auth()->id(),
            ]);
        }
    }

    public function destroy(Booking $booking): RedirectResponse
    {
        if ($booking->status !== 'cancelled') {
            return back()->with('error', 'Only cancelled bookings can be deleted.');
        }

        $booking->delete();

        return redirect()->route('admin.bookings.index')->with('success', 'Booking deleted successfully.');
    }
    
    private function snapshotServices($services, Barber $barber)
    {
        return $services->map(function (Service $service) use ($barber): array {
            $isOwnerRegularHaircut = strtolower((string) $barber->role) === 'owner'
                && str_contains(strtolower($service->name), 'regular haircut');

            return [
                'service' => $service,
                'name'    => $isOwnerRegularHaircut
                    ? preg_replace('/^regular\s+/i', '', $service->name) . ' - By ' . $barber->name
                    : $service->name,
                'price'   => $service->price + ($isOwnerRegularHaircut ? 10000 : 0),
            ];
        });
    }

    /**
     * Pastikan urutan rentang tanggal valid (date_from <= date_to).
     */
    private function normalizeDateRange(Request $request): void
    {
        $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to'   => ['nullable', 'date_format:Y-m-d'],
        ]);

        if ($request->filled('date_from') && $request->filled('date_to')
            && $request->input('date_from') > $request->input('date_to')) {
            $request->merge([
                'date_from' => $request->input('date_to'),
                'date_to'   => $request->input('date_from'),
            ]);
        }
    }

    /**
     * Kirim pengingat jadwal booking secara manual via Queue / WAHA.
     */
    public function sendReminder(Booking $booking): RedirectResponse
    {
        if ($booking->status !== 'confirmed') {
            return back()->with('error', 'Pengingat hanya dapat dikirimkan untuk booking dengan status Terkonfirmasi (Confirmed).');
        }

        if (! $booking->phone) {
            return back()->with('error', 'Nomor telepon pelanggan tidak ditemukan.');
        }

        // Dispatch ke Queue untuk diproses oleh queue worker
        SendBookingReminderJob::dispatch($booking->id, $booking->scheduled_at->format('Y-m-d H:i:s'));

        return back()->with('success', "Pengingat jadwal untuk booking #BK-{$booking->id} ({$booking->name}) berhasil dimasukkan ke antrean pengiriman.");
    }

    /**
     * Query builder dengan eager loading dan filter untuk booking.
     */
    private function buildBookingQuery(Request $request): Builder
    {
        return Booking::query()
            ->with([
                'barber:id,name,role',
                'schedule:id,barber_id,date,slot_time,is_available',
                'items:id,booking_id,item_type,service_id,product_id,qty,service_name_snapshot,product_name_snapshot,price_snapshot',
                'items.service:id,name',
                'items.product:id,name',
                'payment',
            ])
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $search = trim((string) $request->input('search'));
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('id', $search);
                });
            })
            ->when($request->filled('barber_id'), fn (Builder $query) => $query->where('barber_id', $request->input('barber_id')))
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->input('status')))
            ->when($request->filled('payment_status'), function (Builder $query) use ($request): void {
                $query->whereHas('payment', fn (Builder $q) => $q->where('status', $request->input('payment_status')));
            })
            ->when($request->filled('date_from'), function (Builder $query) use ($request): void {
                $query->where('scheduled_at', '>=', Carbon::createFromFormat('Y-m-d', $request->input('date_from'))->startOfDay());
            })
            ->when($request->filled('date_to'), function (Builder $query) use ($request): void {
                $query->where('scheduled_at', '<=', Carbon::createFromFormat('Y-m-d', $request->input('date_to'))->endOfDay());
            });
    }
}