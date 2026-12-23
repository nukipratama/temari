import { type Ref, useId, useState } from 'react';

import type { EditablePlanDay } from '@/lib/plan';
import type { PlanRaceCard } from '@/types/inertia';

import DayActions from '@/components/plan/DayActions';
import DayDetail, { hasDayDetail } from '@/components/plan/DayDetail';
import EffortHero from '@/components/temari/EffortHero';
import FlagWrong from '@/components/temari/FlagWrong';
import FoldToggle from '@/components/temari/FoldToggle';
import { Card } from '@/components/ui/card';
import PageContainer from '@/components/ui/PageContainer';
import { planHero } from '@/lib/planHero';

/**
 * The day Plan is showing, as the page's color hero and the panel its week
 * bars control: the session, the edits it still takes, and the rest of the day
 * in a card below, behind `full session`.
 */
export default function DayHero({
    ref,
    id,
    labelledBy,
    day,
    weekDays,
    today,
    raceCard,
    nextDate,
    onMove,
    onSkip,
    onUnskip,
}: Readonly<{
    ref?: Ref<HTMLDivElement>;
    id: string;
    labelledBy: string;
    day: EditablePlanDay;
    weekDays: EditablePlanDay[];
    today: string;
    raceCard: PlanRaceCard | null;
    nextDate: string | null;
    onMove: (toDate: string) => void;
    onSkip: () => void;
    onUnskip: () => void;
}>) {
    const [open, setOpen] = useState(false);
    const detailId = useId();
    const { eyebrow, ...hero } = planHero(day, { today, raceCard, nextDate });
    const { move, skip, restore } = day.actions;
    const hasDetail = hasDayDetail(day);
    const hasActions = move || skip || restore || hasDetail;

    return (
        <div
            ref={ref}
            role="tabpanel"
            id={id}
            aria-labelledby={labelledBy}
            className="scroll-mt-20"
        >
            <div className="page-hero">
                <EffortHero
                    {...hero}
                    gauge={false}
                    className="min-h-76 min-[900px]:min-h-64"
                    heading={
                        <div className="type-body flex items-center justify-between gap-3 font-bold">
                            <span>{eyebrow}</span>
                            <FlagWrong
                                key={day.id}
                                compact
                                subjectType="plan_day"
                                subjectId={day.id}
                                label="flag this day"
                                flagged={day.flagged === true}
                                className="focus-ring-on-sky text-current hover:text-current"
                            />
                        </div>
                    }
                    action={
                        hasActions && (
                            <DayActions
                                day={day}
                                weekDays={weekDays}
                                onMove={onMove}
                                onSkip={onSkip}
                                onUnskip={onUnskip}
                            >
                                {hasDetail && (
                                    <FoldToggle
                                        expanded={open}
                                        onClick={() => setOpen((was) => !was)}
                                        more={
                                            day.session_type === 'rest'
                                                ? 'more'
                                                : 'full session'
                                        }
                                        less="less"
                                        controls={detailId}
                                        className="hit-area focus-ring-on-sky text-current"
                                    />
                                )}
                            </DayActions>
                        )
                    }
                />
            </div>
            {hasDetail && open && (
                <PageContainer reveal={false} className="pb-0">
                    <Card id={detailId}>
                        <DayDetail day={day} />
                    </Card>
                </PageContainer>
            )}
        </div>
    );
}
