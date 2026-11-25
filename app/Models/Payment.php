<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'amount',
        'method',
        'provider',
        'purpose',
        'status',
        'payment_source',
        'partner_reference_no',
        'doku_reference_no',
        'payment_url',
        'qr_content',
        'expires_at',
        'provider_payload',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'expires_at' => 'datetime',
            'provider_payload' => 'array',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relasi Models
    |--------------------------------------------------------------------------
    */

    /**
     * Satu Payment bisa memiliki banyak Booking
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * Booking utama (pertama) terkait Payment ini (helper backward-compatibility)
     */
    public function booking(): HasOne
    {
        return $this->hasOne(Booking::class)->oldestOfMany();
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * Total amount yang sudah di-refund (completed) dari tabel refunds
     */
    public function totalRefunded(): int
    {
        return (int) $this->refunds()->where('status', 'completed')->sum('amount');
    }

    /**
     * Sisa amount yang masih bisa di-refund
     */
    public function remainingRefundable(): int
    {
        return max(0, (int) $this->amount - $this->totalRefunded());
    }

    /**
     * Mengecek apakah transaksi layak dicoba auto-refund melalui API SNAP DOKU QRIS MPM Refund.
     */
    public function canBeRefundedViaDoku(): bool
    {
        return $this->provider === 'doku'
            && (! empty($this->doku_reference_no) || ! empty($this->partner_reference_no));
    }
}
