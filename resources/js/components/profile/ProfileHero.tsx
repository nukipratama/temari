import type { ReactNode } from 'react';

import type { TimeInZone } from '@/components/profile/TimeInZoneBar';

import EffortHero from '@/components/temari/EffortHero';
import FaceRing from '@/components/temari/FaceRing';
import { HR_ZONES, HR_ZONE_COLORS } from '@/lib/chartTokens';
import { ID_MONTH_SHORT } from '@/lib/pace';

export interface LifetimeStats {
    total_runs: number;
    total_km: number;
    longest_run_km: number;
    has_activity: boolean;
}

function runningSince(iso: string): string {
    const [year, month] = iso.split('-');

    return `running since ${ID_MONTH_SHORT[Number(month) - 1]} ${year}`;
}

export function ProfileHeading({
    name,
    firstRunAt = null,
}: Readonly<{ name: string; firstRunAt?: string | null }>) {
    return (
        <header className="hero-bar-row mb-3 min-h-11 text-center max-[900px]:px-22">
            <h1 className="type-title text-balance break-words">{name}</h1>
            {firstRunAt && (
                <p className="type-label text-balance">
                    {runningSince(firstRunAt)}
                </p>
            )}
        </header>
    );
}

/** The athlete's all-time distance, under Temari ringed by where their training time went. */
export default function ProfileHero({
    name,
    firstRunAt,
    stats,
    timeInZone,
    action,
}: Readonly<{
    name: string;
    firstRunAt: string | null;
    stats: LifetimeStats;
    /** Null without heart rate data, undefined while it loads. */
    timeInZone: TimeInZone | null | undefined;
    action?: ReactNode;
}>) {
    const lifetime = stats.has_activity
        ? {
              figure: Math.round(stats.total_km).toString(),
              unit: 'km',
              facts: [
                  `${stats.total_runs} ${stats.total_runs === 1 ? 'run' : 'runs'}`,
                  'longest',
                  `${stats.longest_run_km.toFixed(1)} km`,
              ],
          }
        : {
              voice: 'no runs yet. sync your first one and your numbers show up here.',
          };

    return (
        <div className="page-hero">
            <EffortHero
                tone="rest"
                heading={<ProfileHeading name={name} firstRunAt={firstRunAt} />}
                gauge={
                    <FaceRing
                        tone="rest"
                        ring={
                            timeInZone
                                ? HR_ZONES.map((zone) => ({
                                      name: zone,
                                      share: timeInZone[zone] ?? 0,
                                      color: HR_ZONE_COLORS[zone],
                                  }))
                                : 'dotted'
                        }
                        pose={stats.has_activity ? 'easy' : 'sleepy'}
                        className="mx-auto"
                    />
                }
                action={action}
                {...lifetime}
            />
        </div>
    );
}
