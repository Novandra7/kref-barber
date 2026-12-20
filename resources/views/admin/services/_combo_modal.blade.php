@php
    $comboGroups = $services
        ->reject(fn ($service) => strtolower(trim($service->category)) === 'haircut')
        ->sortBy('name')
        ->groupBy(fn ($service) => ucfirst(strtolower(trim($service->category))))
        ->sortKeys();
@endphp
<div id="combo-slots-modal" tabindex="-1" aria-hidden="true" class="fixed inset-0 z-50 hidden items-center justify-center overflow-y-auto overflow-x-hidden p-4">
    <div class="relative max-h-full w-full max-w-lg p-4">
        <div class="relative w-full rounded-base border border-default bg-neutral-primary-soft p-4 shadow-sm md:p-6">
            <div class="flex items-center justify-between border-b border-default pb-4">
                <h3 class="text-lg font-medium text-heading">Combo Setting</h3>
                <button type="button" class="ms-auto inline-flex h-9 w-9 items-center justify-center rounded-base bg-transparent text-sm text-body hover:bg-neutral-tertiary hover:text-heading" data-modal-hide="combo-slots-modal">
                    <span aria-hidden="true">&times;</span>
                    <span class="sr-only">Close modal</span>
                </button>
            </div>

            <form action="{{ route('admin.services.combo-slots') }}" method="POST">
                @csrf
                @method('PUT')

                <p class="pt-4 pb-2 text-xs text-body">Tambahan slot saat layanan dipesan bersama haircut. Total = slot haircut + slot chemical + tambahan. Jika ada beberapa tambahan, hanya yang terbesar yang dipakai.</p>
                <hr>

                <div class="max-h-[55vh] space-y-5 overflow-y-auto py-4 pr-1">
                    @foreach ($comboGroups as $category => $categoryServices)
                        <fieldset>
                            <legend class="mb-2 text-sm font-semibold text-heading">Haircut + {{ $category }}</legend>
                            <div class="space-y-2">
                                @foreach ($categoryServices as $service)
                                    <div class="flex items-center justify-between gap-3">
                                        <label for="combo-extra-{{ $service->id }}" class="text-sm text-body">{{ $service->name }}</label>
                                        <div class="flex items-center gap-2 text-sm text-body">
                                            <span>+</span>
                                            <input type="number" name="extra_slots[{{ $service->id }}]" id="combo-extra-{{ $service->id }}" min="0" max="10" required value="{{ $service->haircut_extra_slots }}" class="w-16 rounded-base border border-default-medium bg-neutral-secondary-medium px-2 py-1 text-sm text-heading focus:border-brand focus:ring-brand">
                                            <span>slot</span>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </fieldset>
                    @endforeach
                </div>

                <div class="flex items-center space-x-4 border-t border-default pt-4">
                    <button type="submit" class="inline-flex items-center rounded-base border border-transparent bg-brand px-4 py-2.5 text-sm font-medium text-white shadow-xs hover:bg-brand-strong focus:outline-none focus:ring-4 focus:ring-brand-medium">Save Changes</button>
                    <button data-modal-hide="combo-slots-modal" type="reset" class="rounded-base border border-default-medium bg-neutral-secondary-medium px-4 py-2.5 text-sm font-medium text-body shadow-xs hover:bg-neutral-tertiary-medium hover:text-heading focus:outline-none focus:ring-4 focus:ring-neutral-tertiary">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>
