import { Monitor, Moon, Sun } from 'lucide-react';

import { Icon, IconComponent } from '@/components/ui/Icon';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { type ThemePreference } from '@/hooks/useTheme';

const OPTIONS: ReadonlyArray<{
    value: ThemePreference;
    label: string;
    summary: string;
    icon: IconComponent;
}> = [
    { value: 'light', label: 'light', summary: 'light', icon: Sun },
    { value: 'dark', label: 'dark', summary: 'dark', icon: Moon },
    {
        value: 'system',
        label: 'system',
        summary: 'follows your device',
        icon: Monitor,
    },
];

export function themeSummary(theme: ThemePreference): string {
    return OPTIONS.find((option) => option.value === theme)?.summary ?? theme;
}

export default function AppearanceCard({
    value,
    onChange,
}: Readonly<{
    value: ThemePreference;
    onChange: (value: ThemePreference) => void;
}>) {
    return (
        <ToggleGroup
            value={value}
            onValueChange={onChange}
            size="md"
            aria-label="theme"
            className="flex-nowrap *:flex-1"
        >
            {OPTIONS.map((option) => (
                <ToggleGroupItem
                    key={option.value}
                    value={option.value}
                    aria-label={option.label}
                >
                    <Icon
                        icon={option.icon}
                        width={14}
                        height={14}
                        aria-hidden
                    />
                    {option.label}
                </ToggleGroupItem>
            ))}
        </ToggleGroup>
    );
}
