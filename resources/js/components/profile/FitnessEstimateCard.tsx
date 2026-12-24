import { Card } from '@/components/ui/card';
import { formatPace } from '@/lib/pace';

function Tile({
    label,
    value,
    unit,
}: Readonly<{ label: string; value: string; unit?: string }>) {
    return (
        <li className="rounded-sm bg-secondary pad-card">
            <span className="type-label block text-text-2">{label}</span>
            <span className="type-title mt-1 block whitespace-nowrap tabular-nums">
                {value}
                {unit && <span className="type-label"> {unit}</span>}
            </span>
        </li>
    );
}

/** The two numbers the paces are worked out from. */
export default function FitnessEstimateCard({
    vdot,
    thresholdPaceSec,
}: Readonly<{ vdot: number | null; thresholdPaceSec: number | null }>) {
    if (vdot === null && thresholdPaceSec === null) {
        return null;
    }

    return (
        <Card>
            <h2 className="type-title">fitness estimate</h2>
            <ul className="mt-3 grid grid-cols-2 gap-2">
                {vdot !== null && <Tile label="VDOT" value={vdot.toFixed(1)} />}
                {thresholdPaceSec !== null && (
                    <Tile
                        label="threshold"
                        value={formatPace(thresholdPaceSec)}
                        unit="/km"
                    />
                )}
            </ul>
        </Card>
    );
}
