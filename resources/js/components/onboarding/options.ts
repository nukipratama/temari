import { RotateCcw, Sprout, Trophy } from 'lucide-react';

import type { IconComponent } from '@/components/ui/Icon';
import type { ExperienceLevel } from '@/types/generated';

export const EXPERIENCE_OPTIONS: ReadonlyArray<{
    value: ExperienceLevel;
    label: string;
    description: string;
    icon: IconComponent;
}> = [
    {
        value: 'new_to_running',
        label: 'new to running',
        description: 'first few months, learning the ropes.',
        icon: Sprout,
    },
    {
        value: 'returning',
        label: 'getting back into it',
        description: 'coming back after time off.',
        icon: RotateCcw,
    },
    {
        value: 'experienced',
        label: 'experienced',
        description: 'know your paces, chasing more.',
        icon: Trophy,
    },
];

/** The answered preferences, joined the way the prototype's recap line
 *  joins them. Empty when every question was skipped. */
export function preferencesSummary(
    experienceLevel: ExperienceLevel | null,
    sessionsPerWeek: number | null,
): string {
    const parts: string[] = [];
    const experience = EXPERIENCE_OPTIONS.find(
        (option) => option.value === experienceLevel,
    );
    if (experience) {
        parts.push(experience.label);
    }
    if (sessionsPerWeek !== null) {
        parts.push(`${sessionsPerWeek}x a week`);
    }

    return parts.join(' · ');
}
