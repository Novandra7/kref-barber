// Rumus ini harus sama dengan ServiceSlotService::evaluate (lihat penjelasannya di sana).
// slotMap = { defaults: {service_id: slots}, haircutExtras: {service_id: slots}, categories: {service_id: kategori}, barbers: {barber_id: {service_id: slots}} }
export function getServiceSlots(slotMap, barberId, serviceId) {
    return Number(slotMap?.barbers?.[barberId]?.[serviceId] ?? slotMap?.defaults?.[serviceId] ?? 1);
}

export function evaluateServiceSlots(slotMap, barberId, services) {
    const selected = Array.isArray(services) ? services : [];
    let haircut = 0;
    let chemical = 0;
    let treatment = 0;
    let other = 0;
    let extra = 0;

    selected.forEach((service) => {
        const slots = getServiceSlots(slotMap, barberId, service.id);
        const category = slotMap?.categories?.[service.id];

        if (category !== 'haircut') extra = Math.max(extra, Number(slotMap?.haircutExtras?.[service.id] ?? 0));

        if (category === 'haircut') haircut = Math.max(haircut, slots);
        else if (category === 'chemical') chemical += slots;
        else if (category === 'treatment') treatment = Math.max(treatment, slots);
        else other += slots;
    });

    const comboExtra = haircut > 0 ? extra : 0;

    return {
        requiredSlots: Math.max(1, haircut + chemical + comboExtra + other, treatment),
        label: selected.map((service) => service.name).join(' + '),
    };
}
