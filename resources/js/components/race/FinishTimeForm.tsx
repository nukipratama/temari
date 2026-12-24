import { type FormEvent, useState } from 'react';

import DurationFields, { durationSec } from '@/components/ui/DurationFields';
import PillButton from '@/components/ui/PillButton';

const SHORTEST_FINISH_SEC = 300;

/** The finish time typed by hand, for a race no run stands for. */
export default function FinishTimeForm({
    processing,
    onSave,
}: Readonly<{ processing: boolean; onSave: (finishTimeSec: number) => void }>) {
    const [time, setTime] = useState({ hours: 0, minutes: 0, seconds: 0 });
    const timeSec = durationSec(time);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        onSave(timeSec);
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-1.5">
            <span className="type-label text-text-2">your finish time</span>
            <DurationFields
                value={time}
                onChange={setTime}
                withSeconds
                labelPrefix="finish "
                className="flex-wrap"
            >
                <PillButton
                    type="submit"
                    tone="outline"
                    size="sm"
                    disabled={processing || timeSec < SHORTEST_FINISH_SEC}
                >
                    save time
                </PillButton>
            </DurationFields>
        </form>
    );
}
