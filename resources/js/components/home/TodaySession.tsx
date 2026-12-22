import { router } from '@inertiajs/react';
import { CloudRain, Thermometer } from 'lucide-react';
import { useRef, useState } from 'react';

import type {
    BriefingResult,
    RestDayEasePace,
    WeatherLine,
    WeekPlanDay,
} from '@/types/inertia';

import {
    intervalsIcuReason,
    IntervalsIcuChip,
    type TodayIntervalsIcu,
} from '@/components/home/IntervalsIcuStatus';
import { AskedRanResult, ChangeRow } from '@/components/plan/DeltaPair';
import AnalysisStatus from '@/components/temari/AnalysisStatus';
import { renderNarration } from '@/components/temari/Citation';
import MascotWatermark from '@/components/temari/MascotWatermark';
import { type MascotPose, writingPose } from '@/components/temari/TemariMascot';
import DownloadNotice from '@/components/ui/DownloadNotice';
import Eyebrow from '@/components/ui/Eyebrow';
import { Icon } from '@/components/ui/Icon';
import PillButton from '@/components/ui/PillButton';
import { useRecommendationView } from '@/hooks/useRecommendationView';
import { showToast } from '@/hooks/useToast';
import { cn } from '@/lib/cn';
import { lazyIsland } from '@/lib/lazyIsland';
import { formatPace } from '@/lib/pace';
import {
    easedFromDelta,
    judgedDayResult,
    paceEaseDelta,
    planEditLanded,
    sessionHint,
    sessionLabel,
    sessionShape,
    targetLabel,
} from '@/lib/plan';
import { stripEdgeQuotes } from '@/lib/richText';

const QualityOverrideAction = lazyIsland(
    () => import('@/components/plan/QualityOverrideAction'),
);

/**
 * Paragraph breaks when the narrator honoured them, otherwise the opening
 * sentence. A decimal never ends a sentence, so requiring whitespace after the
 * stop keeps "25.5 km" intact.
 */
function leadAndBody(text: string): readonly [string, string] {
    const paragraphs = text
        .split(/\n\n+/)
        .map((part) => part.trim())
        .filter(Boolean);

    const [first = '', ...rest] = paragraphs;
    if (rest.length > 0) {
        return [first, rest.join(' ')];
    }

    const sentence = /^(.+?[.!?])\s+(.*)$/s.exec(first);
    const lead = sentence?.[1];
    const body = sentence?.[2];

    return lead !== undefined && body !== undefined
        ? [lead, body]
        : [first, ''];
}

/**
 * Temari's read on today. A headlined briefing arrives with its title already
 * drawn by AnalysisStatus, so the text is the story alone; an older plain-text
 * one is split into the line that leads and the rest.
 */
function SessionVoice({
    text,
    titled,
    drawnAnchors,
}: Readonly<{
    text: string;
    titled: boolean;
    drawnAnchors: ReadonlySet<string>;
}>) {
    if (titled) {
        return (
            <p className="narration">{renderNarration(text, drawnAnchors)}</p>
        );
    }

    const [lead, body] = leadAndBody(text);

    if (lead === '') {
        return null;
    }

    return (
        <>
            <p className="font-serif text-headline-sm text-foreground italic">
                {renderNarration(stripEdgeQuotes(lead), drawnAnchors)}
            </p>
            {body !== '' && (
                <p className="narration-dense mt-2.5">
                    {renderNarration(body, drawnAnchors)}
                </p>
            )}
        </>
    );
}

/**
 * What today asks for, above the voice describing it: the session, its
 * distance and the pace it is run at. A recorded ease is the session itself,
 * with what it replaced and why beneath it; a step-down that was never
 * recorded stays a marked modification beside the prescription. See
 * `docs/decisions/the-eased-session-leads.md`.
 */
function TodayPrescription({
    day,
    restDayEasePace,
    intervalsIcu,
    budgetNote,
    weatherLine,
}: Readonly<{
    day: WeekPlanDay;
    restDayEasePace: RestDayEasePace | null;
    intervalsIcu: TodayIntervalsIcu | null;
    budgetNote: string | null;
    weatherLine: WeatherLine | null;
}>) {
    const judged = judgedDayResult(day);
    const pace = judged === null ? targetLabel(day) : null;
    const sessionDelta = day.eased_from
        ? easedFromDelta(day.eased_from, day)
        : null;
    const paceDelta = day.pace_eased_from
        ? paceEaseDelta(day.pace_eased_from, day)
        : null;
    const heroKm = day.session_type !== 'rest' && judged === null;
    const ranUnjudged = heroKm && day.actual_km !== null;
    const parts = [sessionLabel(day)];
    if (heroKm && pace !== null) {
        parts.push(pace);
    }
    const shape = judged === null ? sessionShape(day.segments) : null;
    const purpose = judged === null ? day.purpose : null;
    const hint = judged === null ? sessionHint(day) : null;
    const doseWhy = judged === null ? day.prescription_why : null;
    const sync = day.session_type === 'rest' ? null : intervalsIcu;
    const syncReason = sync === null ? null : intervalsIcuReason(sync);

    return (
        <div id="anchor-session-today" className="mt-2">
            {heroKm && (
                <p className="flex flex-wrap items-baseline gap-x-1.5">
                    <span className="text-stat">
                        {ranUnjudged ? day.actual_km : day.distance_km}
                    </span>
                    <span className="text-meta">
                        {ranUnjudged ? `/ ${day.distance_km} km planned` : 'km'}
                    </span>
                </p>
            )}
            <div
                className={cn(
                    'flex flex-wrap items-center gap-x-2 gap-y-1',
                    heroKm && 'mt-1',
                )}
            >
                <p className="text-sm font-semibold text-foreground">
                    {parts.join(' · ')}
                </p>
                {sync !== null && <IntervalsIcuChip status={sync} />}
            </div>
            {weatherLine !== null && (
                <p className="mt-1 flex items-center gap-1.5 text-xs leading-relaxed text-foreground">
                    <Icon
                        icon={
                            weatherLine.kind === 'rain'
                                ? CloudRain
                                : Thermometer
                        }
                        width={14}
                        aria-hidden="true"
                        className="shrink-0 text-icon-accent"
                    />
                    {weatherLine.line}
                </p>
            )}
            {day.session_type === 'rest' && restDayEasePace !== null && (
                <p className="mt-1 text-xs leading-relaxed text-text-2">
                    your easy runs after a rest day go{' '}
                    <span className="font-mono text-foreground">
                        {`${formatPace(restDayEasePace.deltaSecPerKm)}/km`}
                    </span>{' '}
                    {restDayEasePace.direction}
                </p>
            )}
            {shape && (
                <p className="mt-1 text-xs leading-relaxed text-text-2">
                    {shape}
                </p>
            )}
            {purpose && (
                <p className="mt-1.5 text-xs leading-relaxed text-foreground">
                    {purpose}
                    {doseWhy && (
                        <span className="text-text-2 italic"> {doseWhy}</span>
                    )}
                </p>
            )}
            {hint && (
                <p className="mt-1 text-xs leading-relaxed text-text-2">
                    {hint}
                </p>
            )}
            {syncReason && (
                <p className="mt-1 text-xs leading-relaxed text-text-2">
                    {syncReason}
                </p>
            )}
            {judged !== null && (
                <AskedRanResult
                    askedKm={judged.askedKm}
                    asked={judged.asked}
                    ranKm={judged.ranKm}
                    ran={judged.ran}
                />
            )}
            {day.result_note && (
                <p className="mt-1.5 text-xs leading-relaxed text-text-2">
                    {day.result_note}
                </p>
            )}
            {sessionDelta && (
                <div className="mt-2 border-l-2 border-border-strong pl-3">
                    {sessionDelta.typeFrom !== null && (
                        <ChangeRow
                            label="type"
                            from={sessionDelta.typeFrom}
                            to={sessionDelta.typeTo}
                            direction="neutral"
                            tag="eased"
                        />
                    )}
                    {sessionDelta.distanceFrom !== null && (
                        <ChangeRow
                            className={
                                sessionDelta.typeFrom !== null
                                    ? 'mt-1.5'
                                    : undefined
                            }
                            label="km"
                            from={sessionDelta.distanceFrom}
                            to={sessionDelta.distanceTo}
                            direction={sessionDelta.direction}
                            tag="eased"
                        />
                    )}
                    {day.eased_from?.voice !== null && (
                        <p className="mt-1 text-sm leading-relaxed text-text-2">
                            {day.eased_from?.voice}
                        </p>
                    )}
                </div>
            )}
            {paceDelta && (
                <div className="mt-2 border-l-2 border-border-strong pl-3">
                    <ChangeRow
                        label="pace"
                        from={paceDelta.from}
                        to={paceDelta.to}
                        direction="neutral"
                        tag="eased"
                    />
                    {day.pace_eased_from?.voice !== null && (
                        <p className="mt-1 text-sm leading-relaxed text-text-2">
                            {day.pace_eased_from?.voice}
                        </p>
                    )}
                </div>
            )}
            {day.advice_note !== null && (
                <p className="mt-2 border-l-2 border-border-strong pl-3 text-sm leading-relaxed text-text-2">
                    {day.advice_note}
                </p>
            )}
            {budgetNote !== null && (
                <p className="mt-2 border-l-2 border-border-strong pl-3 text-sm leading-relaxed text-text-2">
                    {budgetNote}
                </p>
            )}
        </div>
    );
}

/** Today excused before it ran, shown in place of its prescription. */
function SkippedToday({ day }: Readonly<{ day: WeekPlanDay }>) {
    const [processing, setProcessing] = useState(false);

    const restore = () => {
        router.patch(
            `/plan/sessions/${day.id}`,
            { skipped: false, pinned: false },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: (page) => {
                    if (planEditLanded(page)) {
                        showToast('restored');
                    }
                },
            },
        );
    };

    return (
        <div className="mt-2">
            <p className="text-base font-semibold text-foreground">
                skipped today
            </p>
            <p className="mt-1 mb-2.5 text-xs leading-relaxed text-text-2">
                it won&apos;t be scored or count against your week.
            </p>
            <PillButton
                tone="horizon"
                size="sm"
                disabled={processing}
                onClick={restore}
            >
                restore
            </PillButton>
        </div>
    );
}

/**
 * The prototype's today message card, carrying the whole of today: Temari as
 * a watermark posed to today's vibe, the "today" eyebrow, the session the plan
 * asks for with its pace and any readiness step-down, then Temari's read on it.
 */
export default function TodaySession({
    briefing,
    today = null,
    restDayEasePace = null,
    intervalsIcu = null,
    budgetNote = null,
    weatherLine = null,
    drawnAnchors = new Set<string>(),
}: Readonly<{
    briefing: BriefingResult;
    /** Today's row of `weekPlan.days`, null when no plan covers today. */
    today?: WeekPlanDay | null;
    /** Deferred; only ever set alongside a rest-day `today`. */
    restDayEasePace?: RestDayEasePace | null;
    /** Null when intervals.icu is not connected or has not seen today yet. */
    intervalsIcu?: TodayIntervalsIcu | null;
    /** From {@link hardBudgetNote}: the week's hard minutes are nearly gone. */
    budgetNote?: string | null;
    /** Today's rain or heat, only when it should change the run. */
    weatherLine?: WeatherLine | null;
    /** From {@link drawnHomeAnchors} — which citations this page can honour. */
    drawnAnchors?: ReadonlySet<string>;
}>) {
    const voice = briefing.mascotVoice;
    const titled = (voice.title ?? '') !== '';
    const recommendationRef = useRef<HTMLElement>(null);
    useRecommendationView(recommendationRef, today?.recommendation_token);
    const skipped = today?.skipped === true;
    const showsVoice =
        !skipped &&
        (briefing.firstRead ||
            (voice.status !== 'pending' &&
                !(voice.status === 'done' && voice.content === null)));
    const pose: MascotPose =
        today?.session_type === 'rest' ? 'sleepy' : briefing.mood;

    return (
        <section
            ref={recommendationRef}
            className="relative isolate overflow-hidden"
        >
            <MascotWatermark
                pose={writingPose(pose, voice)}
                className="-top-18 -right-14"
            />
            <Eyebrow as="h2" token="micro" className="text-icon-accent">
                Today
            </Eyebrow>
            {today !== null &&
                (skipped ? (
                    <SkippedToday day={today} />
                ) : (
                    <TodayPrescription
                        day={today}
                        restDayEasePace={restDayEasePace}
                        intervalsIcu={intervalsIcu}
                        budgetNote={budgetNote}
                        weatherLine={weatherLine}
                    />
                ))}
            {today?.override?.kind === 'readiness_ease' && (
                <QualityOverrideAction
                    missing={(state) => (
                        <DownloadNotice
                            what="your options for today"
                            {...state}
                            inline
                            className="mt-2"
                        />
                    )}
                    sessionId={today.id}
                    override={today.override}
                />
            )}
            {showsVoice && (
                <div className={cn('mt-3', titled && '[&_p]:max-w-prose')}>
                    <AnalysisStatus
                        analysis={voice}
                        inertiaReloadProps={['briefing']}
                        allowReanalyze={false}
                        foldAfterSentences={titled ? 1 : 2}
                        awaitingSchedule={briefing.firstRead}
                        awaitingScheduleLabel="temari is reading your first week…"
                        renderContent={(text) => (
                            <SessionVoice
                                text={text}
                                titled={titled}
                                drawnAnchors={drawnAnchors}
                            />
                        )}
                    />
                </div>
            )}
        </section>
    );
}
