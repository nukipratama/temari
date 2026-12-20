import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { trailingWindow, type ZoomWindow } from '@/lib/chartZoom';

export const RANGE_DAYS = { '1M': 30, '3M': 90, '6M': 182, '1Y': 365 } as const;

export type RangeKey = keyof typeof RANGE_DAYS;

const ALL = 'all';

/**
 * Range chips over a day-based zoom window: each range ends today, and only
 * the ranges shorter than the data show. No chip is pressed after a free zoom.
 */
export default function ChartRangeChips({
    ranges,
    full,
    window,
    onChange,
    allLabel = 'all',
}: Readonly<{
    ranges: ReadonlyArray<RangeKey>;
    full: ZoomWindow;
    window: ZoomWindow;
    /** Fires with the range's window, or null for the full range. */
    onChange: (next: ZoomWindow | null) => void;
    allLabel?: string;
}>) {
    const fullSpan = full.end - full.start;
    const shown = ranges.filter((key) => RANGE_DAYS[key] < fullSpan);
    if (shown.length === 0) {
        return null;
    }

    const span = window.end - window.start;
    const pressed =
        span >= fullSpan
            ? ALL
            : window.end < full.end
              ? null
              : (shown.find((key) => Math.abs(RANGE_DAYS[key] - span) < 0.5) ??
                null);

    return (
        <ToggleGroup<RangeKey | typeof ALL>
            value={pressed}
            onValueChange={(key) =>
                onChange(
                    key === ALL ? null : trailingWindow(full, RANGE_DAYS[key]),
                )
            }
            aria-label="chart range"
            className="shrink-0 flex-nowrap"
        >
            {shown.map((key) => (
                <ToggleGroupItem key={key} value={key} className="hit-area">
                    {key}
                </ToggleGroupItem>
            ))}
            <ToggleGroupItem value={ALL} className="hit-area">
                {allLabel}
            </ToggleGroupItem>
        </ToggleGroup>
    );
}
