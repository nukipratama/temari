import type { CardFactsPayload } from '@/lib/card/types';

/**
 * A run's card facts as the server ships them, matching what `CardFacts::from()`
 * resolves for a mid-table easy run. Overrides push it to any other form.
 */
export function makeCardFacts(
    overrides: Partial<CardFactsPayload> = {},
): CardFactsPayload {
    return {
        form: 'easy',
        effort: 'easy',
        rarity: 'common',
        new_best: false,
        kind: 'easy run',
        km: '5.3',
        time: '32:18',
        pace: '6:07',
        heart_rate: '142',
        elevation: '18',
        place: 'Senayan, Jakarta Pusat, Indonesia',
        weather: '29°C',
        date: 'sun 13 sep',
        clock: '05:41',
        serial: 'TMR-0418',
        polyline: '_p~iF~ps|U_ulLnnqC_mqNvxq`@',
        race_name: null,
        km_paces: ['6:11', '6:05', '6:08', '6:02', '6:06'],
        partial_km: { distance_m: 284, pace: '6:13' },
        flavor: null,
        splits: {
            mode: 'splits',
            segments: [
                { kind: 'km', metres: 1000, seconds: 371 },
                { kind: 'km', metres: 1000, seconds: 365 },
                { kind: 'km', metres: 1000, seconds: 368 },
                { kind: 'km', metres: 1000, seconds: 362 },
                { kind: 'km', metres: 1000, seconds: 366 },
                { kind: 'partial', metres: 284, seconds: 106 },
            ],
        },
        splits_unavailable: null,
        workout: null,
        ...overrides,
    };
}
