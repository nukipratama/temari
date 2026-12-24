import type { TimeInZone } from '@/components/profile/TimeInZoneBar';

import { Card } from '@/components/ui/card';
import { HR_ZONES, HR_ZONE_COLORS, HR_ZONE_LABELS } from '@/lib/chartTokens';

function shareLabel(percent: number): string {
    return percent > 0 && percent < 1 ? '<1%' : `${Math.round(percent)}%`;
}

/** Where the last twelve weeks of running went, as the number behind each part of the hero's ring. */
export default function HeartRateZonesCard({
    zones,
}: Readonly<{ zones: TimeInZone | null }>) {
    return (
        <Card>
            <h2 className="type-title">time in each heart rate zone</h2>
            {zones === null ? (
                <p className="type-body mt-1">
                    no heart rate in your last 12 weeks. wear a heart rate
                    monitor on a run and your zones show up here.
                </p>
            ) : (
                <>
                    <p className="type-label text-text-2">last 12 weeks</p>
                    <ul className="mt-3 flex flex-col gap-2">
                        {HR_ZONES.map((zone) => (
                            <li
                                key={zone}
                                className="type-body flex items-center gap-2"
                            >
                                <span
                                    aria-hidden
                                    className="size-2.5 flex-none rounded-full"
                                    style={{ background: HR_ZONE_COLORS[zone] }}
                                />
                                <span className="flex-1">
                                    {HR_ZONE_LABELS[zone]}
                                </span>{' '}
                                <b className="tabular-nums">
                                    {shareLabel(zones[zone] ?? 0)}
                                </b>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </Card>
    );
}
