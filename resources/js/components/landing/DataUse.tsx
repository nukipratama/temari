import { ArrowRight } from 'lucide-react';

import { Icon } from '@/components/ui/Icon';

export interface DataUseCopy {
    dataUse?: { headline: string; points: string[] };
    trainingDisclaimer?: { headline: string; text: string };
}

/** The server's own wording on data and training advice, never retyped here. */
export default function DataUse({
    dataUse,
    trainingDisclaimer,
}: Readonly<DataUseCopy>) {
    return (
        <div className="type-body flex flex-col gap-4 text-text-2">
            {dataUse && (
                <div>
                    <h3 className="font-bold text-foreground">
                        what temari stores
                    </h3>
                    {dataUse.points.map((point) => (
                        <p key={point} className="mt-1.5">
                            {point}
                        </p>
                    ))}
                </div>
            )}
            {trainingDisclaimer && (
                <div>
                    <h3 className="font-bold text-foreground">
                        before you take its advice
                    </h3>
                    <p className="mt-1.5">{trainingDisclaimer.text}</p>
                    <a
                        href="/training-disclaimer"
                        className="focus-ring pressable mt-1 inline-flex min-h-11 items-center gap-1 rounded-xs text-foreground underline underline-offset-2 hover:text-text-2"
                    >
                        read the whole disclaimer
                        <Icon
                            icon={ArrowRight}
                            width={14}
                            height={14}
                            aria-hidden
                        />
                    </a>
                </div>
            )}
        </div>
    );
}
