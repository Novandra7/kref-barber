export function getRuleItemSignature(rule) {
    const items = Array.isArray(rule?.items) ? rule.items : [];

    return items
        .map((item) => {
            if (item?.service_id !== null && item?.service_id !== undefined) {
                return 'service:' + String(item.service_id);
            }

            if (item?.category && String(item.category).trim() !== '') {
                return 'category:' + String(item.category).trim().toLowerCase();
            }

            return null;
        })
        .filter(Boolean)
        .sort()
        .join('|');
}

export function getEffectiveRulesForBarber(slotRules, barberId) {
    if (!Array.isArray(slotRules) || slotRules.length === 0) {
        return [];
    }

    const hasBarber =
        barberId !== null &&
        barberId !== undefined &&
        String(barberId).trim() !== '';

    const applicable = slotRules.filter((rule) => {
        if (rule.barber_id === null || rule.barber_id === undefined) {
            return true;
        }
        return hasBarber && String(rule.barber_id) === String(barberId);
    });

    const barberSpecificSignatures = new Set(
        applicable
            .filter((rule) => rule.barber_id !== null && rule.barber_id !== undefined)
            .map((rule) => getRuleItemSignature(rule))
            .filter(Boolean)
    );

    if (barberSpecificSignatures.size === 0) {
        return applicable;
    }

    return applicable.filter((rule) => {
        if (rule.barber_id !== null && rule.barber_id !== undefined) {
            return true;
        }

        const signature = getRuleItemSignature(rule);
        return signature === '' || !barberSpecificSignatures.has(signature);
    });
}

export function ruleMatchesServices(rule, selectedServices) {
    const items = Array.isArray(rule?.items) ? rule.items : [];
    if (items.length === 0) {
        return false;
    }

    const sortedItems = [...items].sort((a, b) => (b.service_id ? 1 : 0) - (a.service_id ? 1 : 0));
    const remaining = [...selectedServices];

    for (const item of sortedItems) {
        const matchIdx = remaining.findIndex((svc) => {
            if (item.service_id !== null && item.service_id !== undefined) {
                return String(svc.id) === String(item.service_id);
            }
            if (item.category) {
                return String(svc.category || '').toLowerCase() === String(item.category).toLowerCase();
            }
            return false;
        });

        if (matchIdx === -1) {
            return false;
        }
        remaining.splice(matchIdx, 1);
    }

    return true;
}
