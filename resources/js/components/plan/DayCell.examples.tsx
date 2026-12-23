import { planDay } from '@/components/catalogue/fixtures';
import {
    DAY_CELL_CLASS,
    DayCellBody,
    weekBarScaleKm,
} from '@/components/plan/DayCell';
import { type CatalogueEntry } from '@/lib/catalogue';

const WEEK = [
    planDay({
        date: '2026-09-28',
        status: 'done',
        actual_km: 6.2,
        prescribed_km: 6,
    }),
    planDay({
        date: '2026-09-29',
        session_type: 'interval',
        distance_km: 8,
        status: 'missed',
        prescribed_km: 8,
    }),
    planDay({ date: '2026-09-30', session_type: 'rest' }),
    planDay({
        date: '2026-10-01',
        session_type: 'tempo',
        distance_km: 7,
        status: 'partial',
        actual_km: 4.5,
        prescribed_km: 7,
    }),
    planDay({
        date: '2026-10-02',
        distance_km: 6,
        status: 'partial',
        actual_km: 4,
        prescribed_km: 6,
    }),
    planDay({
        date: '2026-10-04',
        session_type: 'long',
        distance_km: 14,
    }),
];

const TODAY = '2026-10-02';
const SCALE_KM = weekBarScaleKm(WEEK);

export default {
    name: 'DayCellBody',
    description:
        'A day of the week bars, shared by Today and Plan: the km, a bar sized against the longest day of the week in its effort colour, then the weekday. A past day that was not run is a hollow bar with no number. The caller owns the tappable wrapper; DAY_CELL_CLASS is the column it wraps the body in.',
    usage: `<Link href={…} className={DAY_CELL_CLASS}>
    <DayCellBody day={day} today={today} scaleKm={weekBarScaleKm(days)} />
</Link>`,
    states: [
        {
            name: 'a week: done, missed, rest, cut short, today half run, upcoming',
            render: () => (
                <div className="grid max-w-md grid-cols-6">
                    {WEEK.map((day) => (
                        <div key={day.date} className={DAY_CELL_CLASS}>
                            <DayCellBody
                                day={day}
                                today={TODAY}
                                scaleKm={SCALE_KM}
                            />
                        </div>
                    ))}
                </div>
            ),
        },
    ],
} satisfies CatalogueEntry;
