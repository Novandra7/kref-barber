@extends('admin.layouts.app')

@section('title', 'Services')
@section('header', 'Services')

@section('content')
    <div class="space-y-6">
        <!-- Header Banner Container Retro -->
        <div class="rounded-2xl border-2 border-gray-900 bg-white p-6 shadow-[4px_4px_0px_0px_rgba(17,24,39,1)]">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <span class="inline-block rounded-full border border-gray-900 bg-brand/10 px-3 py-0.5 text-xs font-bold uppercase tracking-wider text-brand">
                        Catalog
                    </span>
                    <h2 class="mt-1 font-league text-4xl font-black uppercase text-gray-900">Services</h2>
                    <p class="mt-1 text-xs font-semibold text-gray-500">Manage haircut, treatment, and other barber services.</p>
                    <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] font-semibold text-gray-500">
                        <span>Slot booking = slot haircut + slot chemical + tambahan combo.</span>
                        <span class="inline-flex items-center gap-1"><span class="inline-block size-3 rounded-sm border border-gray-900 bg-amber-300"></span> Slot khusus barber</span>
                        <span class="inline-flex items-center gap-1"><span class="inline-block size-3 rounded-sm border border-gray-300 bg-white"></span> Slot default</span>
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    data-modal-target="combo-slots-modal"
                    data-modal-toggle="combo-slots-modal"
                    class="inline-flex items-center gap-2 rounded-xl border-2 border-gray-900 bg-amber-300 px-4 py-2.5 text-xs font-black uppercase tracking-wider text-gray-900 shadow-[3px_3px_0px_0px_rgba(17,24,39,1)] transition-all hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-[5px_5px_0px_0px_rgba(17,24,39,1)] active:translate-x-0 active:translate-y-0 active:shadow-none"
                >
                    Combo Setting
                </button>

                <!-- Button Add Service Neobrutalism -->
                <button
                    type="button"
                    data-modal-target="service-modal"
                    data-modal-toggle="service-modal"
                    onclick="openCreateServiceModal()"
                    class="inline-flex items-center gap-2 rounded-xl border-2 border-gray-900 bg-brand px-4 py-2.5 text-xs font-black uppercase tracking-wider text-white shadow-[3px_3px_0px_0px_rgba(17,24,39,1)] transition-all hover:-translate-x-0.5 hover:-translate-y-0.5 hover:shadow-[5px_5px_0px_0px_rgba(17,24,39,1)] active:translate-x-0 active:translate-y-0 active:shadow-none"
                >
                    <svg class="h-4 w-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 12h14m-7-7v14"/>
                    </svg>
                    Add Service
                </button>
                </div>
            </div>
        </div>

        <!-- Flash Alerts Retro -->
        @if (session('success'))
            <div class="rounded-xl border-2 border-gray-900 bg-green-100 p-4 text-xs font-bold text-green-900 shadow-[3px_3px_0px_0px_rgba(17,24,39,1)]">
                ✅ {{ session('success') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="rounded-xl border-2 border-gray-900 bg-red-100 p-4 text-xs font-bold text-red-900 shadow-[3px_3px_0px_0px_rgba(17,24,39,1)]">
                ⚠️ {{ $errors->first() }}
            </div>
        @endif

        <!-- Table Outer Container Retro -->
        <div class="overflow-hidden rounded-2xl border-2 border-gray-900 bg-white shadow-[6px_6px_0px_0px_rgba(17,24,39,1)]">
            <div class="relative overflow-x-auto">
                <table class="w-full text-left text-sm text-gray-500">
                    <thead class="bg-gray-50 text-xs uppercase text-gray-700">
                        <tr>
                            <th scope="col" class="px-6 py-3">Service</th>
                            <th scope="col" class="px-6 py-3">Category</th>
                            <th scope="col" class="px-6 py-3">Price</th>
                            <th scope="col" class="px-6 py-3">Slot</th>
                            <th scope="col" class="px-6 py-3">Status</th>
                            <th scope="col" class="px-6 py-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($services as $service)
                            <tr class="bg-white hover:bg-gray-50">
                                <td class="px-6 py-4">
                                    <div class="font-semibold text-gray-900">{{ $service->name }}</div>
                                    @if ($service->description)
                                        <div class="mt-1 max-w-sm truncate text-xs text-gray-500">{{ $service->description }}</div>
                                    @endif
                                </td>
                                <td class="px-6 py-4 capitalize">{{ $service->category }}</td>
                                <td class="px-6 py-4">Rp {{ number_format($service->price, 0, ',', '.') }}</td>
                                <td class="px-6 py-4">
                                    @php
                                        // Hanya barber yang slotnya beda dari default yang disebut namanya, supaya tetap ringkas walau barber banyak.
                                        $overrideGroups = $service->barberSlots
                                            ->whereIn('id', $barbers->pluck('id'))
                                            ->groupBy('pivot.slots')
                                            ->sortKeysDesc();
                                        $overrideCount = $overrideGroups->flatten()->count();
                                    @endphp
                                    <div class="flex max-w-xs flex-wrap gap-1.5">
                                        @foreach ($overrideGroups as $slots => $groupBarbers)
                                            <span class="inline-flex items-center gap-1 rounded-md border border-gray-900 bg-amber-300 px-2 py-0.5 text-xs text-gray-900" title="Slot khusus barber">
                                                <span class="font-black">{{ $slots }} slot</span>
                                                <span class="font-semibold">· {{ $groupBarbers->pluck('name')->join(', ') }}</span>
                                            </span>
                                        @endforeach
                                        @if ($overrideCount < $barbers->count())
                                            <span class="inline-flex items-center gap-1 rounded-md border border-gray-300 bg-white px-2 py-0.5 text-xs text-gray-700" title="Slot default">
                                                <span class="font-black text-gray-900">{{ $service->slots }} slot</span>
                                                <span class="font-semibold">· {{ $overrideCount > 0 ? 'barber lain' : 'semua barber' }}</span>
                                            </span>
                                        @endif
                                    </div>
                                    @if ($service->haircut_extra_slots > 0 && strtolower(trim($service->category)) !== 'haircut')
                                        <div class="mt-1 text-xs font-semibold text-gray-500">+{{ $service->haircut_extra_slots }} slot dengan haircut</div>
                                    @endif
                                </td>
                                
                                <!-- Toggle Status -->
                                <td class="px-6 py-4">
                                    @include('admin.partials.status-toggle', [
                                        'action' => route('admin.services.toggle', $service),
                                        'active' => (bool) $service->is_active,
                                        'label' => 'Toggle status ' . $service->name,
                                    ])
                                </td>

                                <td class="px-6 py-4 text-right">
                                    <div class="inline-flex items-center justify-end gap-1">
                                        <button
                                            type="button"
                                            data-modal-target="service-modal"
                                            data-modal-toggle="service-modal"
                                            data-update-url="{{ route('admin.services.update', $service) }}"
                                            onclick="openEditServiceModal(this, @js($service))"
                                            class="rounded-lg p-2 text-gray-500 hover:text-primary focus:outline-none"
                                            title="Edit Service"
                                            aria-label="Edit {{ $service->name }}"
                                        >
                                            <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24">
                                                <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m14.304 4.844 2.852 2.852M7 7H4a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1v-3M14.707 3.293a1 1 0 0 1 1.414 0l1.586 1.586a1 1 0 0 1 0 1.414l-9 9a1 1 0 0 1-.39.242l-3 1a1 1 0 0 1-1.266-1.265l1-3a1 1 0 0 1 .242-.391l9-9z"/>
                                            </svg>
                                        </button>
                                        <form action="{{ route('admin.services.destroy', $service) }}" method="POST" class="inline" onsubmit="return confirm('Delete this service?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="rounded-lg p-2 text-gray-500 hover:text-primary focus:outline-none" title="Delete Service" aria-label="Delete {{ $service->name }}">
                                                <svg aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24">
                                                    <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 7h14m-9 3v8m4-8v8M10 3h4a1 1 0 0 1 1 1v3H9V4a1 1 0 0 1 1-1ZM6 7h12v13a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V7Z"/>
                                                </svg>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-6 py-8 text-center text-gray-500">No services found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    @include('admin.services._modal')
    @include('admin.services._combo_modal')
@endsection