@extends('admin.layouts.app')

@section('title', 'Bookings')
@section('header', 'Bookings')

@section('content')
    <div class="space-y-6">
        <!-- Banner Header Container Retro -->
        <div class="rounded-2xl border-2 border-gray-900 bg-white p-6 shadow-[4px_4px_0px_0px_rgba(17,24,39,1)]">
            <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
                <div>
                    <span class="inline-block rounded-full border border-gray-900 bg-brand/10 px-3 py-0.5 text-xs font-bold uppercase tracking-wider text-brand">
                        Management
                    </span>
                    <div class="mt-1 flex items-center gap-3">
                        <h2 class="font-league text-4xl font-black uppercase text-gray-900">Bookings</h2>
                        <span class="rounded-xl border-2 border-gray-900 bg-amber-300 px-3 py-1 text-xs font-black text-gray-900 shadow-[2px_2px_0px_0px_rgba(17,24,39,1)]">
                            {{ number_format($bookingCount) }} transactions
                        </span>
                    </div>
                    <p class="mt-1 text-xs font-semibold text-gray-500">Manage customer appointments and payments.</p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('admin.bookings.create') }}"
                       class="inline-flex items-center gap-2 rounded-xl border-2 border-gray-900 bg-brand px-4 py-2.5 text-xs font-black uppercase text-white shadow-[3px_3px_0px_0px_rgba(17,24,39,1)] transition-all hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-[5px_5px_0px_0px_rgba(17,24,39,1)] active:translate-x-0 active:translate-y-0 active:shadow-none">
                        <svg class="h-4 w-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 5v14m-7-7h14"/>
                        </svg>
                        Create Walk-in Booking
                    </a>
                    <a href="{{ $exportUrl ?? '#' }}"
                       class="inline-flex items-center gap-2 rounded-xl border-2 border-gray-900 bg-white px-4 py-2.5 text-xs font-black uppercase text-brand shadow-[3px_3px_0px_0px_rgba(17,24,39,1)] transition-all hover:-translate-x-0.5 hover:-translate-y-0.5 hover:bg-brand/5 hover:shadow-[5px_5px_0px_0px_rgba(17,24,39,1)] active:translate-x-0 active:translate-y-0 active:shadow-none">
                        <svg class="h-4 w-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 3v12m0 0 4-4m-4 4-4-4M5 21h14a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2"/>
                        </svg>
                        Export Data
                    </a>
                </div>
            </div>
        </div>

        <!-- Filter Form Container Retro -->
        <form method="GET" action="{{ route('admin.bookings.index') }}" class="rounded-2xl border-2 border-gray-900 bg-white p-5 shadow-[4px_4px_0px_0px_rgba(17,24,39,1)]">
            <input type="hidden" name="sort" value="{{ $currentFilters['sort'] ?? 'scheduled_at_desc' }}">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                <div class="relative lg:col-span-2">
                    <label for="booking-search" class="sr-only">Search bookings</label>
                    <div class="pointer-events-none absolute inset-y-0 inset-s-0 flex items-center ps-3 text-gray-400">
                        <svg class="h-5 w-5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <path stroke="currentColor" stroke-linecap="round" stroke-width="2.5" d="m21 21-4.35-4.35m2.35-5.65a8 8 0 1 1-16 0 8 8 0 0 1 16 0Z"/>
                        </svg>
                    </div>
                    <input type="search" name="search" id="booking-search" value="{{ $currentFilters['search'] ?? '' }}"
                           placeholder="Search name, phone, or booking ID"
                           class="block w-full rounded-xl border-2 border-gray-900 py-2.5 ps-10 text-xs font-bold text-gray-900 placeholder:text-gray-400 focus:border-brand focus:ring-0">
                </div>

                <select name="barber_id" class="rounded-xl border-2 border-gray-900 text-xs font-bold text-gray-900 focus:border-brand focus:ring-0">
                    <option value="">All Barbers</option>
                    @foreach ($barberOptions as $barber)
                        <option value="{{ $barber->id }}" @selected((string) ($currentFilters['barber_id'] ?? '') === (string) $barber->id)>
                            {{ $barber->name }}
                        </option>
                    @endforeach
                </select>

                <select name="status" class="rounded-xl border-2 border-gray-900 text-xs font-bold text-gray-900 focus:border-brand focus:ring-0">
                    <option value="">All Status</option>
                    @foreach ($statusOptions as $value => $label)
                        <option value="{{ $value }}" @selected(($currentFilters['status'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>

                <select name="payment_status" class="rounded-xl border-2 border-gray-900 text-xs font-bold text-gray-900 focus:border-brand focus:ring-0">
                    <option value="">All Payment Status</option>
                    @foreach ($paymentStatusOptions as $value => $label)
                        <option value="{{ $value }}" @selected(($currentFilters['payment_status'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>

                <div id="booking-date-range" date-rangepicker datepicker-format="yyyy-mm-dd" datepicker-autohide data-range-picker class="flex items-center gap-2 lg:col-span-2">
                    <div class="relative w-full">
                        <div class="pointer-events-none absolute inset-y-0 inset-s-0 flex items-center ps-3">
                            <svg class="h-4 w-4 text-gray-500" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                                <path d="M20 4a2 2 0 0 0-2-2h-2V1a1 1 0 0 0-2 0v1H8V1a1 1 0 0 0-2 0v1H4a2 2 0 0 0-2 2v2h18V4ZM0 18a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8H0v10Zm5-8h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-2a1 1 0 0 1 1-1Z"/>
                            </svg>
                        </div>
                        <input name="date_from" type="text" data-date-format="yyyy-mm-dd" value="{{ $currentFilters['date_from'] ?? '' }}" placeholder="Start date" autocomplete="off"
                                class="block w-full rounded-xl border-2 border-gray-900 bg-white p-2.5 ps-10 text-xs font-bold text-gray-900 focus:border-brand focus:ring-0">
                    </div>
                    <span class="text-xs font-black text-gray-500">to</span>
                    <div class="relative w-full">
                        <div class="pointer-events-none absolute inset-y-0 inset-s-0 flex items-center ps-3">
                            <svg class="h-4 w-4 text-gray-500" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                                <path d="M20 4a2 2 0 0 0-2-2h-2V1a1 1 0 0 0-2 0v1H8V1a1 1 0 0 0-2 0v1H4a2 2 0 0 0-2 2v2h18V4ZM0 18a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8H0v10Zm5-8h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1v-2a1 1 0 0 1 1-1Z"/>
                            </svg>
                        </div>
                        <input name="date_to" type="text" data-date-format="yyyy-mm-dd" value="{{ $currentFilters['date_to'] ?? '' }}" placeholder="End date" autocomplete="off"
                                class="block w-full rounded-xl border-2 border-gray-900 bg-white p-2.5 ps-10 text-xs font-bold text-gray-900 focus:border-brand focus:ring-0">
                    </div>
                </div>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t-2 border-dashed border-gray-200 pt-3">
                <p class="text-[11px] font-semibold text-gray-500">Search by customer name, phone number, or booking ID.</p>
                <div class="flex gap-2">
                    <a href="{{ route('admin.bookings.index') }}" 
                       class="inline-flex items-center rounded-xl border-2 border-gray-900 bg-white px-4 py-2 text-xs font-black uppercase text-gray-700 shadow-[3px_3px_0px_0px_rgba(17,24,39,1)] transition-all hover:-translate-x-0.5 hover:-translate-y-0.5 hover:bg-gray-100 hover:shadow-[5px_5px_0px_0px_rgba(17,24,39,1)] active:translate-x-0 active:translate-y-0 active:shadow-none">
                        Reset
                    </a>
                    <button type="submit" 
                            class="inline-flex items-center rounded-xl border-2 border-gray-900 bg-brand px-4 py-2 text-xs font-black uppercase text-white shadow-[3px_3px_0px_0px_rgba(17,24,39,1)] transition-all hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-[5px_5px_0px_0px_rgba(17,24,39,1)] active:translate-x-0 active:translate-y-0 active:shadow-none">
                        Apply Filter
                    </button>
                </div>
            </div>
        </form>

        <!-- Flash Alerts Retro -->
        @if (session('success'))
            <div class="rounded-xl border-2 border-gray-900 bg-green-100 p-4 text-xs font-bold text-green-900 shadow-[3px_3px_0px_0px_rgba(17,24,39,1)]">
                ✅ {{ session('success') }}
            </div>
        @endif
        @if (session('error'))
            <div class="rounded-xl border-2 border-gray-900 bg-red-100 p-4 text-xs font-bold text-red-900 shadow-[3px_3px_0px_0px_rgba(17,24,39,1)]">
                ⚠️ {{ session('error') }}
            </div>
        @endif
        @if (session('info'))
            <div class="rounded-xl border-2 border-gray-900 bg-blue-100 p-4 text-xs font-bold text-blue-900 shadow-[3px_3px_0px_0px_rgba(17,24,39,1)]">
                ℹ️ {{ session('info') }}
            </div>
        @endif

        <!-- Table Outer Container Retro -->
        <div class="overflow-hidden rounded-2xl border-2 border-gray-900 bg-white shadow-[6px_6px_0px_0px_rgba(17,24,39,1)]">
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-275 text-left text-sm text-gray-500">
                    <thead class="bg-gray-50 text-xs uppercase text-gray-700">
                        @php
                            $currentSort = $currentFilters['sort'] ?? 'scheduled_at_desc';
                            $isJadwalActive = in_array($currentSort, ['scheduled_at_desc', 'scheduled_at_asc']);
                            $isDibuatActive = in_array($currentSort, ['created_at_desc', 'created_at_asc']);
                            $nextJadwalSort = ($currentSort === 'scheduled_at_desc') ? 'scheduled_at_asc' : 'scheduled_at_desc';
                            $nextDibuatSort = ($currentSort === 'created_at_desc') ? 'created_at_asc' : 'created_at_desc';
                        @endphp
                        <tr>
                            <th scope="col" class="px-5 py-3">
                                <div class="flex flex-col gap-1.5">
                                    <span class="font-black text-gray-900 tracking-wider">Booking</span>
                                    <div class="flex items-center gap-1.5 normal-case tracking-normal font-bold text-[11px]">
                                        {{-- Jadwal Sort Button --}}
                                        <a href="{{ request()->fullUrlWithQuery(['sort' => $nextJadwalSort]) }}"
                                           title="Urutkan berdasarkan Jadwal Booking ({{ $currentSort === 'scheduled_at_desc' ? 'Klik untuk Terlama' : 'Klik untuk Terbaru' }})"
                                           class="inline-flex items-center gap-1 rounded-lg border px-2 py-0.5 transition-all {{ $isJadwalActive ? 'border-brand bg-brand text-white shadow-xs' : 'border-gray-300 bg-white text-gray-700 hover:border-gray-900 hover:bg-gray-100 hover:text-gray-900' }}">
                                            <span>Jadwal</span>
                                            @if ($isJadwalActive)
                                                @if ($currentSort === 'scheduled_at_desc')
                                                    <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7" /></svg>
                                                @else
                                                    <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 15l7-7 7 7" /></svg>
                                                @endif
                                            @else
                                                <svg class="h-3 w-3 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4" /></svg>
                                            @endif
                                        </a>

                                        {{-- Dibuat Sort Button --}}
                                        <a href="{{ request()->fullUrlWithQuery(['sort' => $nextDibuatSort]) }}"
                                           title="Urutkan berdasarkan Waktu Dibuat ({{ $currentSort === 'created_at_desc' ? 'Klik untuk Terlama' : 'Klik untuk Terbaru' }})"
                                           class="inline-flex items-center gap-1 rounded-lg border px-2 py-0.5 transition-all {{ $isDibuatActive ? 'border-brand bg-brand text-white shadow-xs' : 'border-gray-300 bg-white text-gray-700 hover:border-gray-900 hover:bg-gray-100 hover:text-gray-900' }}">
                                            <span>Dibuat</span>
                                            @if ($isDibuatActive)
                                                @if ($currentSort === 'created_at_desc')
                                                    <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7" /></svg>
                                                @else
                                                    <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 15l7-7 7 7" /></svg>
                                                @endif
                                            @else
                                                <svg class="h-3 w-3 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4" /></svg>
                                            @endif
                                        </a>
                                    </div>
                                </div>
                            </th>
                            <th scope="col" class="px-5 py-4">Customer</th>
                            <th scope="col" class="px-5 py-4">Barber & Service</th>
                            <th scope="col" class="px-5 py-4">Financial</th>
                            <th scope="col" class="px-5 py-4">Payment</th>
                            <th scope="col" class="px-5 py-4">Status</th>
                            <th scope="col" class="px-5 py-4 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($bookings as $booking)
                            @php
                                $payment = $booking->payment;
                                $paymentStatus = $payment?->status ?? 'pending';
                                $statusLabel = $statusOptions[$booking->status] ?? ucfirst(str_replace('_', ' ', $booking->status));
                            @endphp
                            <tr class="bg-white hover:bg-gray-50">
                                <td class="px-5 py-4 align-top">
                                    <div class="font-mono font-bold text-gray-900">#BK-{{ $booking->id }}</div>
                                    <div class="mt-1 whitespace-nowrap text-xs">
                                        <span class="inline-flex items-center gap-1 rounded-md py-0.5">
                                            <span class="{{ $isJadwalActive ? 'font-semibold text-brand' : 'font-normal text-gray-400' }}">Jadwal: {{ $booking->scheduled_at?->format('d M Y, H:i') ?? '-' }}</span>
                                        </span>
                                    </div>
                                    <div class="mt-0.5 whitespace-nowrap text-xs">
                                        <span class="inline-flex items-center gap-1 rounded-md py-0.5">
                                            <span class="{{ $isDibuatActive ? 'font-semibold text-brand' : 'text-gray-400' }}">Dibuat: {{ $booking->created_at?->format('d M Y, H:i') ?? '-' }}</span>
                                        </span>
                                    </div>
                                    <span class="mt-2 inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $booking->source === 'walk_in' ? 'bg-orange-100 text-orange-700' : 'bg-blue-100 text-blue-700' }}">
                                        {{ $booking->source === 'walk_in' ? 'Walk-in' : 'Online' }}
                                    </span>
                                </td>
                                <td class="px-5 py-4 align-top">
                                    <div class="font-semibold text-gray-900">{{ $booking->name }}</div>
                                    @if ($booking->phone)
                                        <a href="https://wa.me/{{ preg_replace('/\D+/', '', $booking->formattedPhone) }}" target="_blank" rel="noopener" class="mt-1 inline-flex items-center gap-1 text-xs text-gray-500 hover:text-brand">
                                            <svg class="h-4 w-4 text-green-600" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 24 24">
                                                <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.372-.025-.521-.075-.149-.669-1.611-.916-2.206-.242-.579-.487-.5-.669-.51l-.57-.01c-.198 0-.52.074-.792.372-.273.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.876 1.213 3.074.149.198 2.095 3.2 5.077 4.487.709.306 1.262.489 1.694.626.712.226 1.36.194 1.872.118.571-.085 1.758-.719 2.006-1.413.248-.695.248-1.29.173-1.414-.074-.124-.272-.198-.57-.347Z"/>
                                                <path d="M20.52 3.449A11.82 11.82 0 0 0 12.08 0C5.495 0 .135 5.36.135 11.945c0 2.105.55 4.16 1.594 5.974L.025 24l6.225-1.634a11.89 11.89 0 0 0 5.83 1.525h.005c6.584 0 11.944-5.36 11.944-11.946a11.86 11.86 0 0 0-3.509-8.496ZM12.085 21.85h-.004a9.87 9.87 0 0 1-5.032-1.378l-.361-.214-3.694.97.986-3.603-.235-.37a9.86 9.86 0 0 1-1.51-5.31c0-5.47 4.452-9.921 9.926-9.921a9.86 9.86 0 0 1 7.044 2.923 9.86 9.86 0 0 1 2.913 7.047c-.001 5.47-4.453 9.916-9.933 9.916Z"/>
                                            </svg>
                                            {{ $booking->formattedPhone }}
                                        </a>
                                    @endif
                                </td>
                                <td class="px-5 py-4 align-top">
                                    <div class="font-semibold text-gray-900">{{ $booking->barber?->name ?? '-' }}</div>
                                    <div class="text-xs text-gray-500">{{ $booking->barber?->role ?? '-' }}</div>
                                    <div class="mt-2 max-w-xs space-y-1 text-xs text-gray-600">
                                        @forelse ($booking->items as $item)
                                            <div>{{ $item->service_name_snapshot ?? $item->service?->name ?? 'Service' }}</div>
                                        @empty
                                            <span class="text-gray-400">No service items</span>
                                        @endforelse
                                    </div>
                                </td>
                                <td class="px-5 py-4 align-top">
                                    <div class="font-semibold text-gray-900">Rp {{ number_format($booking->total_amount, 0, ',', '.') }}</div>
                                    @if ($booking->tip_amount > 0)
                                        <div class="mt-0.5 inline-flex items-center text-2xs font-semibold text-emerald-700 bg-emerald-50 px-1.5 py-0.5 rounded">
                                            + Tip Rp {{ number_format($booking->tip_amount, 0, ',', '.') }}
                                        </div>
                                    @endif
                                    @if ($booking->outstanding_amount > 0)
                                        <div class="mt-1 text-xs font-semibold text-amber-600">Sisa: Rp {{ number_format($booking->outstanding_amount, 0, ',', '.') }}</div>
                                    @endif
                                </td>
                                <td class="px-5 py-4 align-top">
                                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold
                                        {{ $paymentStatus === 'paid' ? 'bg-green-100 text-green-700' : '' }}
                                        {{ $paymentStatus === 'pending' ? 'bg-amber-100 text-amber-700' : '' }}
                                        {{ $paymentStatus === 'partially_refunded' ? 'bg-indigo-100 text-indigo-700' : '' }}
                                        {{ in_array($paymentStatus, ['failed', 'expired']) ? 'bg-red-100 text-red-700' : '' }}
                                        {{ $paymentStatus === 'refunded' ? 'bg-purple-100 text-purple-700' : '' }}">
                                        {{ $paymentStatusOptions[$paymentStatus] ?? ucfirst(str_replace('_', ' ', $paymentStatus)) }}
                                    </span>
                                </td>
                                <td class="px-5 py-4 align-top">
                                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold
                                        {{ $booking->status === 'pending' ? 'bg-amber-100 text-amber-700' : '' }}
                                        {{ $booking->status === 'confirmed' ? 'bg-blue-100 text-blue-700' : '' }}
                                        {{ $booking->status === 'in_progress' ? 'bg-purple-100 text-purple-700' : '' }}
                                        {{ $booking->status === 'completed' ? 'bg-green-100 text-green-700' : '' }}
                                        {{ in_array($booking->status, ['cancelled', 'cancel_requested']) ? 'bg-red-100 text-red-700' : '' }}">
                                        {{ $statusLabel }}
                                    </span>
                                    @if ($booking->reminder_sent_at)
                                        <div class="mt-1 flex items-center gap-1 text-[11px] font-medium text-emerald-600" title="Pengingat terkirim: {{ $booking->reminder_sent_at->format('d M Y, H:i') }}">
                                            <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                            </svg>
                                            <span>Reminder sent</span>
                                        </div>
                                    @endif
                                </td>
                                <td class="px-5 py-4 text-right align-top">
                                    <button type="button" data-dropdown-toggle="booking-actions-{{ $booking->id }}" data-dropdown-placement="bottom-end" class="inline-flex rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-brand" aria-label="Booking actions">
                                        <svg class="h-5 w-5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 24 24">
                                            <path d="M12 7a2 2 0 1 0 0-4 2 2 0 0 0 0 4Zm0 7a2 2 0 1 0 0-4 2 2 0 0 0 0 4Zm0 7a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z"/>
                                        </svg>
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-6 py-12 text-center text-gray-500">No bookings found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Pagination Container -->
        <div class="flex flex-col justify-between gap-3 text-xs font-bold text-gray-600 sm:flex-row sm:items-center">
            <p>
                Showing {{ $bookings->firstItem() ?? 0 }} to {{ $bookings->lastItem() ?? 0 }} of {{ $bookingCount }} results
            </p>
            @if (method_exists($bookings, 'links'))
                <div class="w-full sm:w-auto [&>nav]:flex [&>nav]:w-full [&>nav]:items-center [&>nav]:justify-between">
                    {{ $bookings->withQueryString()->links() }}
                </div>
            @endif
        </div>
    </div>

    <!-- Modals & Action Menus -->
    @foreach ($bookings as $booking)
        <!-- Dropdown Menu -->
        <div id="booking-actions-{{ $booking->id }}" class="z-30 hidden divide-y divide-gray-100 rounded-lg border border-gray-200 bg-white shadow-lg">
            <ul class="p-2 text-sm text-gray-700">
                <li>
                    <button type="button" 
                            data-modal-target="detailBookingModal-{{ $booking->id }}" 
                            data-modal-toggle="detailBookingModal-{{ $booking->id }}" 
                            data-dropdown-hide="booking-actions-{{ $booking->id }}"
                            class="block w-full rounded px-3 py-2 text-left hover:bg-gray-100">
                        View Detail
                    </button>
                </li>
                <li>
                    <a href="{{ route('admin.bookings.edit', $booking) }}" class="block w-full rounded px-3 py-2 text-left hover:bg-gray-100">
                        Edit Booking
                    </a>
                </li>
                <li>
                    <button type="button" 
                            data-modal-target="statusModal-{{ $booking->id }}" 
                            data-modal-toggle="statusModal-{{ $booking->id }}" 
                            data-dropdown-hide="booking-actions-{{ $booking->id }}"
                            class="w-full rounded px-3 py-2 text-left hover:bg-gray-100">
                        Update Status
                    </button>
                </li>
                @if ($booking->status === 'confirmed')
                    <li>
                        <form method="POST" action="{{ route('admin.bookings.send-reminder', $booking) }}" onsubmit="return confirm('Kirim pengingat WhatsApp ke customer sekarang?');">
                            @csrf
                            <button type="submit" 
                                    data-dropdown-hide="booking-actions-{{ $booking->id }}"
                                    class="flex w-full items-center justify-between rounded px-3 py-2 text-left hover:bg-gray-100 text-emerald-700">
                                <span class="flex items-center gap-1.5 font-medium">
                                    <svg class="h-4 w-4 shrink-0 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    Kirim Pengingat WA
                                </span>
                                @if ($booking->reminder_sent_at)
                                    <span class="rounded bg-emerald-50 px-1.5 py-0.5 text-2xs font-semibold text-emerald-600">Sudah</span>
                                @endif
                            </button>
                        </form>
                    </li>
                @endif
                @if ($booking->status !== 'cancelled')
                    <li>
                        <button type="button" 
                                data-modal-target="cancelModal-{{ $booking->id }}" 
                                data-modal-toggle="cancelModal-{{ $booking->id }}" 
                                data-dropdown-hide="booking-actions-{{ $booking->id }}"
                                class="w-full rounded px-3 py-2 text-left text-red-600 hover:bg-red-50">
                            Cancel Booking
                        </button>
                    </li>
                    @if ($booking->payment && in_array($booking->payment->status, ['paid', 'partially_refunded']))
                        <li>
                            <button type="button" 
                                    data-modal-target="cancelRefundModal-{{ $booking->id }}" 
                                    data-modal-toggle="cancelRefundModal-{{ $booking->id }}" 
                                    data-dropdown-hide="booking-actions-{{ $booking->id }}"
                                    class="w-full rounded px-3 py-2 text-left font-medium text-red-600 hover:bg-red-50">
                                Cancel & Refund
                            </button>
                        </li>
                    @endif
                @endif
            </ul>
        </div>

        <!-- Detail Modal -->
        <div id="detailBookingModal-{{ $booking->id }}" tabindex="-1" aria-hidden="true" class="fixed inset-0 z-50 hidden h-full w-full items-center justify-center overflow-y-auto overflow-x-hidden bg-gray-900/50 p-4 backdrop-blur-xs">
            <div class="relative max-h-full w-full max-w-2xl">
                <div class="relative rounded-xl bg-white shadow">
                    <div class="flex items-center justify-between border-b border-gray-200 p-4 md:p-5">
                        <h3 class="font-montserrat text-xl font-semibold text-gray-900">Booking #BK-{{ $booking->id }}</h3>
                        <button type="button" data-modal-hide="detailBookingModal-{{ $booking->id }}" class="rounded-lg p-2 text-gray-400 hover:bg-gray-100">&times;</button>
                    </div>
                    <div class="grid gap-5 p-4 text-sm md:grid-cols-2 md:p-5">
                        <div>
                            <h4 class="mb-2 font-semibold text-gray-900">Customer</h4>
                            <p class="font-medium text-gray-800">{{ $booking->name }}</p>
                            <p class="text-gray-500">{{ $booking->phone }}</p>
                        </div>
                        <div>
                            <h4 class="mb-2 font-semibold text-gray-900">Appointment</h4>
                            <p class="font-medium text-gray-800">{{ $booking->scheduled_at?->format('d M Y, H:i') ?? '-' }}</p>
                            <p class="text-gray-500">{{ $booking->barber?->name ?? '-' }} ({{ $booking->barber?->role ?? '-' }})</p>
                            @if ($booking->reminder_sent_at)
                                <p class="mt-2 flex items-center gap-1.5 text-xs font-semibold text-emerald-600">
                                    <svg class="h-4 w-4 shrink-0 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                    </svg>
                                    Pengingat WA terkirim: {{ $booking->reminder_sent_at->format('d M Y, H:i') }}
                                </p>
                            @elseif ($booking->status === 'confirmed')
                                <p class="mt-2 text-xs text-gray-400">
                                    Pengingat WA otomatis: 30 menit sebelum jadwal
                                </p>
                            @endif
                        </div>
                        <div class="md:col-span-2">
                            <h4 class="mb-2 font-semibold text-gray-900">Services / Products</h4>
                            <div class="divide-y divide-gray-100 rounded-lg border border-gray-200">
                                @forelse ($booking->items as $item)
                                    <div class="flex justify-between gap-3 p-3">
                                        <span>{{ $item->service_name_snapshot ?? $item->product_name_snapshot ?? $item->service?->name ?? $item->product?->name ?? 'Item' }} x{{ $item->qty }}</span>
                                        <span class="font-semibold text-gray-900">Rp {{ number_format($item->price_snapshot * $item->qty, 0, ',', '.') }}</span>
                                    </div>
                                @empty
                                    <div class="p-3 text-gray-500">No items recorded.</div>
                                @endforelse
                            </div>
                        </div>
                        <div>
                            <h4 class="mb-2 font-semibold text-gray-900">Note</h4>
                            <p class="text-gray-600">{{ $booking->description ?: 'No special notes.' }}</p>
                        </div>
                        <div>
                            <h4 class="mb-2 font-semibold text-gray-900">Payment Summary</h4>
                            <p>Total Layanan: <strong>Rp {{ number_format($booking->total_amount, 0, ',', '.') }}</strong></p>
                            @if ($booking->tip_amount > 0)
                                <p class="text-emerald-700 font-medium">Tip Barber: <strong>+ Rp {{ number_format($booking->tip_amount, 0, ',', '.') }}</strong></p>
                            @endif
                            <p>Outstanding: <strong>Rp {{ number_format($booking->outstanding_amount, 0, ',', '.') }}</strong></p>
                            <p class="capitalize text-gray-500">Type: {{ strtoupper($booking->payment_type) }}</p>
                        </div>
                        <div class="md:col-span-2">
                            <h4 class="mb-2 font-semibold text-gray-900">Payment Info</h4>
                            @if ($booking->payment)
                                <div class="flex items-center justify-between rounded-lg border border-gray-100 bg-gray-50 p-3">
                                    <div>
                                        <p class="font-medium capitalize text-gray-800">
                                            {{ str_replace('_', ' ', $booking->payment->purpose ?? 'payment') }} &bull; {{ strtoupper(str_replace('_', ' ', $booking->payment->method ?? '-')) }}
                                        </p>
                                        <p class="text-xs text-gray-500">
                                            Status: <span class="font-semibold text-gray-700">{{ ucfirst($booking->payment->status) }}</span>
                                        </p>
                                    </div>
                                    <span class="text-sm font-bold text-gray-900">Rp {{ number_format($booking->payment->amount, 0, ',', '.') }}</span>
                                </div>
                            @else
                                <p class="text-gray-500">No payment record.</p>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Status Update Modal -->
        <div id="statusModal-{{ $booking->id }}" tabindex="-1" aria-hidden="true" class="fixed inset-0 z-50 hidden h-full w-full items-center justify-center overflow-y-auto overflow-x-hidden bg-gray-900/50 p-4 backdrop-blur-xs">
            <div class="relative w-full max-w-md">
                <div class="relative rounded-xl bg-white shadow-lg">
                    <div class="flex items-center justify-between border-b border-gray-100 px-5 py-4">
                        <h3 class="font-bold text-gray-900">Update Booking Status #BK-{{ $booking->id }}</h3>
                        <button type="button" data-modal-hide="statusModal-{{ $booking->id }}" class="rounded-lg p-1 text-gray-400 hover:text-gray-600 transition">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>

                    <form method="POST" action="{{ route('admin.bookings.update-status', $booking) }}" class="space-y-4 p-5">
                        @csrf
                        @method('PATCH')

                        <div>
                            <label for="status-{{ $booking->id }}" class="mb-1.5 block text-sm font-medium text-gray-700">
                                Select Status <span class="text-red-500">*</span>
                            </label>
                            <select id="status-{{ $booking->id }}"
                                    name="status" 
                                    required 
                                    class="block w-full rounded-lg border border-gray-300 bg-gray-50 p-2.5 text-sm text-gray-900 focus:border-brand focus:ring-brand">
                                @foreach ($statusOptions as $value => $label)
                                    <option value="{{ $value }}" @selected($booking->status === $value)>
                                        {{ $label }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="flex items-center justify-end gap-2 pt-2">
                            <button type="button" data-modal-hide="statusModal-{{ $booking->id }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 transition">
                                Cancel
                            </button>
                            <button type="submit" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:opacity-90 transition shadow-xs">
                                Save Status
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Cancel Modal (Cancel Only without Refund) -->
        <div id="cancelModal-{{ $booking->id }}" tabindex="-1" aria-hidden="true" class="fixed inset-0 z-50 hidden h-full w-full items-center justify-center overflow-y-auto overflow-x-hidden bg-gray-900/50 p-4 backdrop-blur-xs">
            <div class="relative w-full max-w-md">
                <div class="relative rounded-2xl border-2 border-gray-900 bg-white p-6 shadow-[6px_6px_0px_0px_rgba(17,24,39,1)]">
                    <div class="flex items-center justify-between border-b-2 border-dashed border-gray-200 pb-3">
                        <div class="flex items-center gap-2">
                            <span class="inline-block rounded-full border border-gray-900 bg-red-100 px-2.5 py-0.5 text-2xs font-black uppercase tracking-wider text-red-700">
                                Pembatalan Saja
                            </span>
                            <h3 class="font-montserrat text-lg font-black uppercase text-gray-900">#BK-{{ $booking->id }}</h3>
                        </div>
                        <button type="button" data-modal-hide="cancelModal-{{ $booking->id }}" class="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-900 transition">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>

                    <div class="mt-4 space-y-3">
                        <p class="text-sm font-bold text-gray-900">
                            Batalkan booking ini tanpa pengembalian dana?
                        </p>
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                            <p class="font-semibold">⚠️ Catatan Pembatalan:</p>
                            <ul class="mt-1 list-disc list-inside space-y-1 text-amber-800">
                                <li>Status booking akan diubah menjadi <strong class="text-red-600">Cancelled</strong>.</li>
                                <li>Slot jadwal barber akan dilepas dan tersedia kembali.</li>
                                <li><strong>TIDAK ADA pengembalian dana (refund)</strong> yang akan diproses ke pelanggan.</li>
                            </ul>
                        </div>
                    </div>

                    <form method="POST" action="{{ route('admin.bookings.update-status', $booking) }}" class="mt-6 flex items-center justify-end gap-2">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="status" value="cancelled">
                        <input type="hidden" name="with_refund" value="0">

                        <button type="button" data-modal-hide="cancelModal-{{ $booking->id }}" class="rounded-xl border-2 border-gray-900 bg-white px-4 py-2 text-xs font-black uppercase text-gray-700 shadow-[2px_2px_0px_0px_rgba(17,24,39,1)] transition-all hover:bg-gray-100">
                            Kembali
                        </button>
                        <button type="submit" class="rounded-xl border-2 border-gray-900 bg-red-600 px-4 py-2 text-xs font-black uppercase text-white shadow-[2px_2px_0px_0px_rgba(17,24,39,1)] transition-all hover:bg-red-700">
                            Ya, Batalkan Saja
                        </button>
                    </form>
                </div>
            </div>
        </div>

        @if ($booking->payment && in_array($booking->payment->status, ['paid', 'partially_refunded']))
            <!-- Cancel & Refund Modal -->
            <div id="cancelRefundModal-{{ $booking->id }}" tabindex="-1" aria-hidden="true" class="fixed inset-0 z-50 hidden h-full w-full items-center justify-center overflow-y-auto overflow-x-hidden bg-gray-900/50 p-4 backdrop-blur-xs">
                <div class="relative w-full max-w-md">
                    <div class="relative rounded-2xl border-2 border-gray-900 bg-white p-6 shadow-[6px_6px_0px_0px_rgba(17,24,39,1)]">
                        <div class="flex items-center justify-between border-b-2 border-dashed border-gray-200 pb-3">
                            <div class="flex items-center gap-2">
                                <span class="inline-block rounded-full border border-gray-900 bg-amber-200 px-2.5 py-0.5 text-2xs font-black uppercase tracking-wider text-amber-900">
                                    Cancel & Refund
                                </span>
                                <h3 class="font-montserrat text-lg font-black uppercase text-gray-900">#BK-{{ $booking->id }}</h3>
                            </div>
                            <button type="button" data-modal-hide="cancelRefundModal-{{ $booking->id }}" class="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-900 transition">
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                </svg>
                            </button>
                        </div>

                        <div class="mt-4 space-y-3">
                            <p class="text-sm font-bold text-gray-900">
                                Batalkan booking dan proses pengembalian dana?
                            </p>

                            <div class="rounded-xl border-2 border-gray-900 bg-gray-50 p-3 text-xs shadow-[2px_2px_0px_0px_rgba(17,24,39,1)] space-y-1.5">
                                <div class="flex justify-between">
                                    <span class="text-gray-500">Customer:</span>
                                    <span class="font-bold text-gray-900">{{ $booking->name }}</span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-500">Total Booking:</span>
                                    <span class="font-bold text-gray-900">
                                        Rp {{ number_format($booking->grand_total, 0, ',', '.') }}
                                        @if ($booking->tip_amount > 0)
                                            <span class="text-2xs font-normal text-emerald-600">(Termasuk Tip Rp {{ number_format($booking->tip_amount, 0, ',', '.') }})</span>
                                        @endif
                                    </span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-gray-500">Tipe Pembayaran:</span>
                                    <span class="font-bold uppercase text-gray-900">{{ $booking->payment_type }}</span>
                                </div>
                                <div class="flex justify-between border-t border-dashed border-gray-200 pt-1.5">
                                    <span class="text-gray-500">Sumber Pembayaran:</span>
                                    <span class="font-bold text-gray-900">
                                        {{ $booking->payment->payment_source ?? ($booking->payment->provider === 'manual' ? 'Walk-in (Manual)' : 'QRIS') }}
                                    </span>
                                </div>
                                <div class="flex items-center justify-between">
                                    <span class="text-gray-500">Metode Refund:</span>
                                    @if ($booking->payment->canBeRefundedViaDoku())
                                        <span class="inline-flex items-center gap-1 rounded bg-emerald-100 px-2 py-0.5 text-xs font-bold text-emerald-800">
                                            ⚡ Auto-Refund via DOKU QRIS
                                        </span>
                                    @else
                                        <span class="inline-flex items-center gap-1 rounded bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-800">
                                            ✍️ Transfer Manual oleh Admin
                                        </span>
                                    @endif
                                </div>
                                @if ($booking->payment->canBeRefundedViaDoku())
                                    <p class="text-[11px] text-gray-500 italic">
                                        * Sistem akan mencoba auto-refund via API DOKU terlebih dahulu. Jika ditolak oleh DOKU/issuer, otomatis dialihkan ke antrean Transfer Manual.
                                    </p>
                                @else
                                    <p class="text-[11px] text-amber-700 italic">
                                        * Sumber pembayaran manual — sistem akan mencatat antrean manual refund agar admin mentransfer ke rekening pelanggan.
                                    </p>
                                @endif
                            </div>

                            <div class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-900">
                                <p class="font-semibold">Konfirmasi Aksi:</p>
                                <ul class="mt-1 list-disc list-inside space-y-0.5 text-red-800">
                                    <li>Status booking akan menjadi <strong class="text-red-700">Cancelled</strong>.</li>
                                    <li>Slot jadwal barber akan dilepas & tersedia kembali.</li>
                                    <li>Dana akan dikembalikan & notifikasi WA otomatis dikirim ke pelanggan.</li>
                                </ul>
                            </div>
                        </div>

                        <form method="POST" action="{{ route('admin.bookings.update-status', $booking) }}" class="mt-6 flex items-center justify-end gap-2">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="status" value="cancelled">
                            <input type="hidden" name="with_refund" value="1">

                            <button type="button" data-modal-hide="cancelRefundModal-{{ $booking->id }}" class="rounded-xl border-2 border-gray-900 bg-white px-4 py-2 text-xs font-black uppercase text-gray-700 shadow-[2px_2px_0px_0px_rgba(17,24,39,1)] transition-all hover:bg-gray-100">
                                Kembali
                            </button>
                            <button type="submit" class="rounded-xl border-2 border-gray-900 bg-amber-400 px-4 py-2 text-xs font-black uppercase text-gray-900 shadow-[2px_2px_0px_0px_rgba(17,24,39,1)] transition-all hover:bg-amber-500">
                                Ya, Cancel & Refund
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        @endif
    @endforeach
@endsection