<?php

namespace Tests\Feature\Admin;

use App\Models\Barber;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Schedule;
use App\Models\User;
use App\Services\BookingNotificationService;
use App\Services\DokuService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DokuRefundFallbackTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Barber $barber;
    private Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->barber = Barber::create([
            'name'      => 'Sogi',
            'role'      => 'senior',
            'phone'     => '081234567890',
            'is_active' => true,
        ]);

        $date = Carbon::tomorrow()->toDateString();
        $this->schedule = Schedule::create([
            'barber_id'    => $this->barber->id,
            'date'         => $date,
            'slot_time'    => '14:00:00',
            'is_available' => false,
        ]);
    }

    public function test_doku_auto_refund_succeeds_for_any_doku_payment_without_issuer_allowlist(): void
    {
        $payment = Payment::create([
            'amount'               => 80000,
            'method'               => 'qris_doku',
            'provider'             => 'doku',
            'purpose'              => 'full_payment',
            'status'               => 'paid',
            'payment_source'       => 'Bank Baru Yang Belum Ada Di Config',
            'partner_reference_no' => 'KREF-TEST-AUTO-1',
            'doku_reference_no'    => 'KREF-TEST-AUTO-1',
        ]);

        $booking = Booking::create([
            'schedule_id'  => $this->schedule->id,
            'barber_id'    => $this->barber->id,
            'payment_id'   => $payment->id,
            'name'         => 'Auto Refund User',
            'phone'        => '81234567891',
            'source'       => 'online',
            'status'       => 'cancel_requested',
            'payment_type' => 'full',
            'total_amount' => 80000,
            'scheduled_at' => $this->schedule->date->toDateString() . ' 14:00:00',
        ]);

        $dokuMock = $this->mock(DokuService::class);
        $dokuMock->shouldReceive('refundQrisPayment')
            ->once()
            ->andReturn(['responseCode' => '2007800', 'refundNo' => 'R_123']);

        $notifMock = $this->mock(BookingNotificationService::class);
        $notifMock->shouldReceive('bookingRefunded')
            ->once()
            ->withArgs(fn ($b, $amt, $rfdNo, $isPartial, $isManual) => $b->id === $booking->id && $amt === 80000 && $isManual === false);
        $notifMock->shouldReceive('sendDailyRecapToOpsGroup')->zeroOrMoreTimes();

        $response = $this->actingAs($this->admin)->patch(route('admin.bookings.update-status', $booking), [
            'status'      => 'cancelled',
            'with_refund' => true,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('refunds', [
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'type'       => 'auto_doku',
            'status'     => 'completed',
        ]);
    }

    public function test_doku_4057800_falls_back_gracefully_to_manual_refund_end_to_end(): void
    {
        Http::fake([
            '*/authorization/v1/access-token/b2b' => Http::response([
                'accessToken' => 'fake-token',
            ], 200),
            '*/snap-adapter/b2b/v1.0/qr/qr-mpm-refund' => Http::response([
                'responseCode'    => '4057800',
                'responseMessage' => 'Requested Function Is Not Supported',
            ], 405),
        ]);

        $payment = Payment::create([
            'amount'               => 80000,
            'method'               => 'qris_doku',
            'provider'             => 'doku',
            'purpose'              => 'full_payment',
            'status'               => 'paid',
            'payment_source'       => 'Bank Jago',
            'partner_reference_no' => 'KREF-60AKD94RUGYL73',
            'doku_reference_no'    => 'KREF-60AKD94RUGYL73',
        ]);

        $booking = Booking::create([
            'schedule_id'  => $this->schedule->id,
            'barber_id'    => $this->barber->id,
            'payment_id'   => $payment->id,
            'name'         => 'Testing Refund Jago',
            'phone'        => '81234567892',
            'source'       => 'online',
            'status'       => 'cancel_requested',
            'payment_type' => 'full',
            'total_amount' => 80000,
            'scheduled_at' => $this->schedule->date->toDateString() . ' 14:00:00',
        ]);

        $notifMock = $this->mock(BookingNotificationService::class);
        $notifMock->shouldReceive('bookingRefunded')
            ->once()
            ->withArgs(fn ($b, $amt, $rfdNo, $isPartial, $isManual) => $b->id === $booking->id && $amt === 80000 && $isManual === true);
        $notifMock->shouldReceive('sendDailyRecapToOpsGroup')->zeroOrMoreTimes();

        $response = $this->actingAs($this->admin)->patch(route('admin.bookings.update-status', $booking), [
            'status'      => 'cancelled',
            'with_refund' => true,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('refunds', [
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'type'       => 'manual',
            'status'     => 'pending',
            'reason'     => 'DOKU unsupported (Bank Jago): Requested Function Is Not Supported',
        ]);

        $booking->refresh();
        $payment->refresh();
        $this->assertSame('cancelled', $booking->status);
        $this->assertSame('refunded', $payment->status);
    }

    public function test_manual_payment_skips_doku_and_creates_manual_refund(): void
    {
        $payment = Payment::create([
            'amount'   => 40000,
            'method'   => 'cash',
            'provider' => 'manual',
            'purpose'  => 'dp',
            'status'   => 'paid',
        ]);

        $booking = Booking::create([
            'schedule_id'  => $this->schedule->id,
            'barber_id'    => $this->barber->id,
            'payment_id'   => $payment->id,
            'name'         => 'Walkin Manual Refund',
            'phone'        => '81234567893',
            'source'       => 'walk_in',
            'status'       => 'cancel_requested',
            'payment_type' => 'dp',
            'total_amount' => 40000,
            'scheduled_at' => $this->schedule->date->toDateString() . ' 14:00:00',
        ]);

        $dokuMock = $this->mock(DokuService::class);
        $dokuMock->shouldNotReceive('refundQrisPayment');

        $notifMock = $this->mock(BookingNotificationService::class);
        $notifMock->shouldReceive('bookingRefunded')
            ->once()
            ->withArgs(fn ($b, $amt, $rfdNo, $isPartial, $isManual) => $b->id === $booking->id && $amt === 40000 && $isManual === true);
        $notifMock->shouldReceive('sendDailyRecapToOpsGroup')->zeroOrMoreTimes();

        $response = $this->actingAs($this->admin)->patch(route('admin.bookings.update-status', $booking), [
            'status'      => 'cancelled',
            'with_refund' => true,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('refunds', [
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'type'       => 'manual',
            'status'     => 'pending',
            'reason'     => 'Manual Payment Refund (cash)',
        ]);
    }
}
