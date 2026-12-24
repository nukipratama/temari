// Generated from the PHP enums — see generated.ts (`php artisan typescript:enums`).
// Imported for local use below and re-exported so consumers keep importing from here.
import type {
    AnalysisStatus,
    AnalysisType,
    Effort,
    Mood,
    NotificationKind,
    PlannedSessionStatus,
    PlanOverrideKind,
    Rarity,
} from './generated';

export type {
    AnalysisStatus,
    Effort,
    Mood,
    NotificationKind,
    Rarity,
} from './generated';

export interface AuthUser {
    id: number;
    name: string;
    first_name: string;
    avatar_url: string | null;
    /** Demo account: Telegram writes are guarded (show the demo-limit modal). */
    is_demo: boolean;
}

export type StravaSyncState =
    'disconnected' | 'revoked' | 'syncing' | 'failed' | 'ready';

interface StravaSync {
    /**
     * Honest connection/ingest state the UI branches on. `syncing` means
     * connected but no analyzed run has landed yet (backfill in flight);
     * `failed` means the same, except the last sync attempt exhausted its
     * retries. A "connected" boolean is derived from this, not shipped
     * separately.
     */
    state: StravaSyncState;
    last_synced_at: string | null;
}

/**
 * One row of the notification centre, flattened by `InboxController` so the
 * page never reads the raw `payload` blob.
 */
export interface InboxItem {
    id: number;
    kind: NotificationKind;
    title: string;
    body: string | null;
    /** True instant (ISO-8601 with offset), not a naive wall-clock date. */
    created_at: string | null;
    read_at: string | null;
    url: string | null;
    run_card_id: number | null;
    rarity: Rarity | null;
    /** Post-run rows only: the stat chips the prototype's row draws. */
    distance_m: number | null;
    elapsed_time_s: number | null;
}

/**
 * The race the user is currently training for, shared app-wide. "Race" is the
 * user-facing name; the DB layer still says "goal" (RaceGoal, race_goals).
 */
export interface ActiveRace {
    id: number;
    race_date: string;
    distance_m: number;
    goal_time_sec: number;
    name: string | null;
}

/** What the race form fills in from the race that just closed; it asks for a new race day. */
export type ClosedRace = Pick<
    ActiveRace,
    'distance_m' | 'goal_time_sec' | 'name'
>;

export type RaceAmbitionState =
    'on_track' | 'ambitious' | 'unsupported' | 'low_evidence' | 'unknown';

/**
 * The athlete's stated target beside the effort their recent running supports.
 * The plan prescribes `prescribed_time_sec`, never an unsupported target.
 */
export interface RaceAmbition {
    state: RaceAmbitionState;
    target_time_sec: number;
    target_pace_sec_per_km: number;
    supported_time_sec: number | null;
    supported_pace_sec_per_km: number | null;
    prescribed_time_sec: number;
    /** Percent the target pace is faster than the supported pace; negative when slower. */
    gap_pct: number | null;
    evidence_confidence: string | null;
    /** The effort the supported time rests on, named under it. */
    basis: {
        distance_m: number;
        performed_on: string;
        activity_id: number | null;
    } | null;
    /** The edge of on track, 3% faster than supported; set only for an
     *  unsupported goal, where goal-pace work runs at it. */
    stepping_stone_time_sec: number | null;
    stepping_stone_pace_sec_per_km: number | null;
}

/** The Riegel fit over the athlete's PRs, used by the race form's typed-goal warning. */
export interface RaceProjection {
    predicted_sec: number;
    low_sec: number;
    high_sec: number;
    sample_size: number;
    confidence: 'low' | 'medium' | 'high';
    window: 'recent' | 'all';
}

export interface RaceSupport {
    mode: 'road' | 'general_maintenance';
    dedicated_preparation: boolean;
    /** Honest limit wording; null when the race has dedicated preparation. */
    limitation: string | null;
}

type RaceChangeKind =
    'created' | 'revised' | 'postponed' | 'replaced' | 'cancelled' | 'outcome';

interface RaceHistoryEntry {
    kind: RaceChangeKind;
    race_date: string | null;
    goal_time_sec: number | null;
    recorded_at: string;
}

/** The active race on the Race page, with capacity and history. */
export interface RaceDetails extends ActiveRace {
    ambition: RaceAmbition;
    support: RaceSupport;
    history: RaceHistoryEntry[];
    /** The athlete chose to keep this target after the app offered another. */
    target_kept: boolean;
    /** The athlete chose to keep this race day after the app offered another. */
    date_kept: boolean;
    race_week: boolean;
    /** Race day has come and a run on it matches the distance. */
    ran: boolean;
}

/** The longest run before race day, served only when it falls short of the race. */
export interface LongestRunShortfall {
    km: number;
    /** The taper has started, so it can't grow any more. */
    tapering: boolean;
}

/** A race day by which the long run gets to `long_run_km`. */
export interface LaterRace {
    race_date: string;
    long_run_km: number;
}

export type RaceOutcomeState =
    'pending' | 'confirmed' | 'did_not_run' | 'cancelled';

export interface RaceOutcomeCandidate {
    activity_id: number;
    name: string | null;
    distance_m: number;
    elapsed_time_sec: number;
    started_at: string;
}

interface RaceOutcomeSummary {
    state: RaceOutcomeState;
    finish_time_sec: number | null;
    activity_id: number | null;
    recorded_at: string | null;
    /** The owned race-day run to offer; null once a result is confirmed. */
    suggestion: RaceOutcomeCandidate | null;
}

/** A race whose date has passed, with what became of it. */
export interface PastRace {
    id: number;
    race_date: string;
    distance_m: number;
    goal_time_sec: number;
    name: string | null;
    outcome: RaceOutcomeSummary;
}

type PlanRaceCardState =
    'ahead' | 'week' | 'day' | 'result_pending' | 'result_recorded';

/** The race state Plan shows: a card above the season, or the season card's result line. */
export interface PlanRaceCard {
    state: PlanRaceCardState;
    race_id: number;
    race_date: string;
    distance_m: number;
    goal_time_sec: number;
    name: string | null;
    /** Days from today to the race; null once it has passed. */
    days_to_race: number | null;
    /** Set only for a recorded result. */
    finish_time_sec: number | null;
}

export interface PlanRecalibrationState {
    pending: boolean;
    started_at: string | null;
    completed_at: string | null;
}

export interface SharedProps {
    auth: { user: AuthUser | null };
    flash: {
        success: string | null;
        error: string | null;
        info: string | null;
    };
    demoLoginEnabled: boolean;
    /** The server's calendar day (`YYYY-MM-DD`, app timezone); every client day boundary reads this, never the device clock. */
    today: string;
    stravaSync?: StravaSync | null;
    activeRace?: ActiveRace | null;
    /** ISO-8601 timestamp of the auth user's last heart-rate-zone change, or null. */
    hrZonesChangedAt?: string | null;
    /** A zone-triggered plan rebuild keeps the previous coherent plan visible until this settles. */
    planRecalibration?: PlanRecalibrationState;
    /** How many of the auth user's inbox notifications are still unread. */
    unreadNotifications?: number;
    /** The public VAPID key the browser needs to subscribe to web push; '' when unconfigured. */
    webPushPublicKey?: string;
    /** True when the auth user's Strava connection is live but lacks the `profile:read_all` scope needed for HR-zone sync. */
    stravaZoneScopeMissing?: boolean;
    /** True when LLM narration is globally paused, so the UI can show a soft "Temari is resting" banner. */
    aiPaused?: boolean;
    aiPauseRetriesFailed?: boolean;
    /** True when the auth user has an activity still waiting on its per-activity narration, so the UI can show a soft "still catching up" banner. */
    aiCatchingUp?: boolean;
    /** True when the Strava kill-switch is off, so every manual sync affordance hides behind a soft "lagi dijeda" banner. */
    stravaPaused?: boolean;
    /** Inertia's shared validation/error bag, keyed by field (e.g. `strava`). */
    errors?: Record<string, string>;
    [key: string]: unknown;
}

export interface AnalysisPayload {
    id: number | null;
    status: AnalysisStatus;
    content: string | null;
    title: string | null;
    type: AnalysisType;
    is_zone_dependent?: boolean;
    subject_type: string;
    subject_id: number;
    discriminator: string | null;
    attempts?: number;
    generated_at?: string | null;
    /** The read still renders, but describes plan facts superseded at this timestamp. */
    stale_at?: string | null;
    is_stale?: boolean;
    retry_after_seconds?: number | null;
    /** This athlete has already flagged this narration as wrong. */
    flagged?: boolean;
    /** Filled rule-based because the athlete was away when it would have narrated, not read by Temari yet. */
    unread_while_away?: boolean;
}

/**
 * One anchored, falsifiable observation about a run. `anchor` names the exact
 * split/zone/metric it describes, checked server-side against the run's own
 * data before it reaches the client.
 */
export interface RunClaim {
    anchor: string;
    text: string;
    value?: string | null;
    delta?: string | null;
}

/** The post-run speech, with the claims a merged speech carries beside its headline and body. */
export type SpeechAnalysisPayload = AnalysisPayload & {
    claims?: RunClaim[] | null;
};

/** Home's rest-day fact — see `App\Services\Run\Metrics\RestDayEasePace`. */
export interface RestDayEasePace {
    deltaSecPerKm: number;
    direction: 'quicker' | 'slower';
}

/** Home's rain or heat line before a run, see `App\Services\Weather\PreRunWeatherLine`. */
export interface WeatherLine {
    kind: 'rain' | 'heat';
    line: string;
}

export interface BriefingResult {
    mascotVoice: AnalysisPayload;
    /** No briefing has ever been narrated for this athlete — a pending one says so on the Today card. */
    firstRead: boolean;
    mood: Mood;
}

export interface StreamSummaryPerKm {
    km: number;
    pace: string; // "M:SS" per km
    avg_hr?: number | null;
    avg_cadence_spm?: number | null;
}

/** One km's seconds split by what they cost from the week's hard-minute budget. */
export interface HardSecondsKm {
    km: number;
    easy_sec: number;
    high_hr_easy_pace_sec: number;
    hard_sec: number;
}

/** The hard minutes a run spent, and which minutes counted. */
export interface RunHardMinutes {
    minutes: number;
    hr_only_minutes: number;
    easy_ceiling_sec_per_km: number | null;
    /** Null until the run's splits carry their per-km high-heart-rate histogram. */
    per_km: HardSecondsKm[] | null;
}

/** One lap as the watch recorded it — whatever distance the lap button (or the
 *  auto-split) made it, never bucketed into kilometres. Absent for runs Strava
 *  shipped no usable laps for. */
export interface StreamSummaryLap {
    lap: number;
    distance_m: number;
    elapsed_sec: number;
    pace: string; // "M:SS" normalized per km
    avg_hr?: number | null;
    avg_cadence_spm?: number | null;
}

/** % of moving time spent in each HR zone, keyed Z1..Z5. Absent for no-HR runs. */
export type ZonePct = Partial<Record<'Z1' | 'Z2' | 'Z3' | 'Z4' | 'Z5', number>>;

/** Minutes of moving time spent in each HR zone, keyed Z1..Z5. Absent for no-HR runs. */
type ZoneMinutes = Partial<Record<'Z1' | 'Z2' | 'Z3' | 'Z4' | 'Z5', number>>;

/** The trailing sub-km "sisa" segment. Display/narrative-only — never a full km
 *  and never in per_km (which stays full-km for card stats & AI). Absent for
 *  runs that end on a whole km. */
export interface StreamSummaryPartial {
    distance_m: number;
    pace: string; // "M:SS" normalized per km
    avg_hr?: number | null;
    avg_cadence_spm?: number | null;
}

/** Share of moving time below / within / above the step-rate band. */
type CadenceDistributionPct = Partial<
    Record<'<165' | '165-175' | '>175', number>
>;

/** Mirrors `StreamAnalysis::compute()` — every key is omitted (never null) when
 *  the stream it derives from is missing or too short. */
export interface StreamSummary {
    per_km?: StreamSummaryPerKm[];
    laps?: StreamSummaryLap[];
    partial_split?: StreamSummaryPartial | null;
    negative_split?: boolean;
    pace_variability_sec?: number;
    hr_drift_bpm?: number;
    cadence_drop_spm?: number;
    time_in_zone_pct?: ZonePct;
    time_in_zone_min?: ZoneMinutes;
    /** Legacy cardiac decoupling (avgHR ÷ pace); frozen, no longer displayed. */
    decoupling_pct?: number;
    /** Version 2 steady-effort decoupling (avgHR × flat pace); the one the UI shows. */
    steady_effort_decoupling_pct?: number | null;
    cadence_distribution_pct?: CadenceDistributionPct;
    optimal_cadence_pct?: number;
    max_grade_pct?: number;
    climb_time_pct?: number;
    gap_pace?: string;
    descent_m?: number;
    stopped_time_sec?: number;
    stop_count?: number;
    /** The easy-effort cap (top of Z2) `over_easy_cap_sec` was measured against. */
    easy_cap_bpm?: number;
    /** Moving seconds past the first 5 min whose 30 s average HR sat over the cap + 5 bpm. */
    over_easy_cap_sec?: number;
    best_30s_pace?: string;
    best_1min_pace?: string;
    best_3min_pace?: string;
    best_5min_pace?: string;
    best_10min_pace?: string;
    best_20min_pace?: string;
    best_30min_pace?: string;
    best_60min_pace?: string;
}

export interface ActivityDetail {
    id: number;
    activity_id: number;
    name: string | null;
    start_date_local: string | null;
    distance: number | null;
    elapsed_time: number | null;
    total_elevation_gain?: number | null;
    average_heartrate?: number | null;
    max_heartrate?: number | null;
    /** Strava ships rpm (one leg); doubled for the spm the UI shows. */
    average_cadence?: number | null;
    trimp_edwards?: number | null;
    /** CR-10 effort score (1–10) the athlete entered; feeds no load. */
    perceived_effort?: number | null;
    /** Whether `perceived_effort` is saved, where a list ships that instead of the score. */
    has_perceived_effort?: boolean;
    workout_type?: number | null;
    location_name?: string | null;
    location_country?: string | null;
    weather_temp_c?: number | null;
    weather_temp_max_c?: number | null;
    weather_humidity_pct?: number | null;
    weather_dew_point_c?: number | null;
    weather_apparent_temp_c?: number | null;
    ran_hot?: boolean;
    weather_rain_detected?: boolean | null;
    weather_wind_speed_kmh?: number | null;
    weather_wind_gust_kmh?: number | null;
    weather_wind_direction_deg?: number | null;
    weather_rain_is_forecast?: boolean | null;
    summary_polyline?: string | null;
    stream_summary?: StreamSummary | null;
    /** Attached server-side by whichever controller resolves `RunEffort` for the page batch; absent where it hasn't. */
    effort?: Effort | null;
    activity?: Activity;
}

export interface Activity {
    id: number;
    user_id: number;
    /** Strava's own id for the run — the provenance number in the page footer. */
    strava_external_id?: string;
    name?: string;
    analyzed_at: string | null;
    ingest_state?: 'summary' | 'detailed';
    detail?: ActivityDetail;
    run_card?: RunCard;
}

export interface CardEdition {
    index: number;
    total: number;
}

export interface RunCard {
    id: number;
    activity_id: number;
    rarity: Rarity;
    special_move: string;
    badges: string[] | null;
    edition?: CardEdition | null;
    activity?: Activity;
}

export interface StoryLine {
    id: number;
    user_id: number;
    activity_id: number | null;
    kind: string;
    mood: Mood;
    speech: string | null;
    for_date: string | null;
}

export type FormStatus = 'fresh' | 'optimal' | 'fatigued' | 'overreaching';

/** The three week-window fields are null when the week's runs carried no heart
 *  rate, which is not the same as a zero. ATL/CTL/form are EWMAs over a year of
 *  history and stay numbers through an unscored stretch. */
export interface TrainingLoad {
    form: number;
    /** Null until 42 days of scored history follow the first scored day. */
    form_status: FormStatus | null;
    /** Y-m-d the form status becomes readable. */
    form_known_from: string;
    ctl_42d: number;
    atl_7d: number;
    weekly_trimp: number | null;
    /** The athlete's own "steady week" range for weekly TRIMP/monotony/
     *  strain, the 25th to 75th percentile over the trailing 8 weeks. Null
     *  with too little history to size a range. */
    weekly_trimp_range: { low: number; high: number } | null;
    monotony: number | null;
    monotony_range: { low: number; high: number } | null;
    strain: number | null;
    strain_range: { low: number; high: number } | null;
}

/** `TrendsController::weekComparison()` — calendar volume and trailing load windows for Trends. */
export interface WeekComparison {
    this_week_km: number | null;
    last_week_km: number | null;
    this_week_runs: number | null;
    last_week_runs: number | null;
    date_ranges: {
        this_week: { start: string; end: string };
        last_week: { start: string; end: string };
        load: { start: string; end: string };
    };
}

export type TrendVerdict =
    'improving' | 'plateaued' | 'slipped' | 'mixed' | 'not_enough_history';

export type TrendDirection = 'better' | 'flat' | 'worse';

/** One side of a Past You pair, as `ComparableRun::toArray()` ships it. */
export interface ComparableRun {
    activity_id: number;
    date: string;
    km: number;
    pace_sec_per_km: number;
    average_heartrate: number | null;
    elevation_gain_m: number | null;
    ingest_state: 'summary' | 'detailed';
    effort: Effort | null;
}

/** One matched pair, as `PastYouComparison::toArray()` ships it. */
export type ComparisonMetric = 'ef' | 'pace';

export type PaceRelation = 'faster' | 'slower' | 'same';

export interface PastYouComparison {
    direction: TrendDirection;
    /** The reading that decided `direction`: efficiency when both runs carry heart rate, else pace. */
    metric: ComparisonMetric;
    pace_relation: PaceRelation;
    days_apart: number;
    similarity: number;
    /** Positive when the recent run is faster. */
    pace_delta_sec: number;
    /** Negative when the recent run's average heart rate is lower. */
    hr_delta_bpm: number | null;
    current: ComparableRun;
    past: ComparableRun;
}

/** `PastYouTrend::toArray()`. Supporting detail readings stay null until
 *  hydration reaches the runs used for the verdict. */
export interface PastYouTrend {
    verdict: TrendVerdict;
    window_days: number;
    comparison_count: number;
    comparisons: PastYouComparison[];
    mean_pace_delta_sec: number | null;
    mean_hr_delta_bpm: number | null;
    fitness_delta_ctl: number | null;
    pace_consistency_now: string | null;
    pace_consistency_then: string | null;
    /** Null until there is a verdict; `mixed` when the pairs were decided on different metrics. */
    verdict_metric: ComparisonMetric | 'mixed' | null;
    pace_relation: PaceRelation | null;
    /** Mean heart-rate shift across the window, banded for the headline; null without HR. */
    hr_relation: 'higher' | 'lower' | 'same' | null;
}

/** One ordered slice of a planned session — see `App\Services\Run\Plan\SessionSegment`.
 *  `minutes`/`pace_sec_per_km` are null exactly when the athlete has no VDOT
 *  estimate yet; the segment's shape (key, pace target) still renders. */
export interface PlanSessionSegment {
    key: 'warmup' | 'main' | 'interval' | 'recovery' | 'easy';
    minutes: number | null;
    /** The segment's own distance. A day's warmup and main set are rounded so
     *  they sum to `WeekPlanDay['distance_km']` exactly; interval reps carry
     *  their own per-rep figure. */
    km: number | null;
    zone: string;
    pace_label: 'easy' | 'marathon' | 'threshold' | 'interval';
    pace_sec_per_km: number | null;
    /** The window the step is run in, fast end first; see `PaceRange`. */
    pace_range?: PaceRange | null;
}

export interface PlannedSplit {
    km: number;
    distance_m: number;
    time_sec: number;
    pace_sec_per_km: number;
    pace_range: PaceRange;
}

export interface PaceRange {
    fast_sec_per_km: number;
    slow_sec_per_km: number;
}

/** Every pacing position's splits, keyed by position from `-PACING_MAX_POSITION`
 *  to `PACING_MAX_POSITION`, from `PlanRenderer::splitsByPosition()`. */
export type SplitsByPosition = Record<string, PlannedSplit[]>;

/** A race's pacing on the Race page, from `RacePresenter::pacing()`:
 *  editable through race day until the result is recorded. */
export interface RacePacing {
    position: number;
    editable: boolean;
    by_position: SplitsByPosition;
}

/** A race or time-trial day's pacing. A trial also carries every position's
 *  splits and `editable`, true while it is planned today or later; a race
 *  day carries its splits alone. */
export interface PlanDayPacing {
    position: number;
    splits: PlannedSplit[];
    editable?: boolean;
    by_position?: SplitsByPosition;
}

/** One km of a run against its pacing plan, measured from the run's start. */
export interface SplitReview {
    km: number;
    distance_m: number;
    planned_sec: number;
    actual_sec: number;
}

/** A race or time-trial day's run against its plan, from `PacingReview::for()`:
 *  the plan's position and each km the run completed. */
export interface RunPacingReview {
    position: number;
    splits: SplitReview[];
}

/** What a readiness-eased day was eased from, from `PlanRenderer::easedFromPayload()`. */
export interface PlanDayEasedFrom {
    session_type: string;
    /** Null when only the intensity came down and the distance held. */
    distance_km: number | null;
    /** The clamp's reason for the ease, shown beside it rather than as the
     *  day's read; populated until credited, then null. */
    voice: string | null;
}

/** The pace-only lever: an Easy day at an EasyOnly ceiling, or a Long day at
 *  ModerateOk, keeps its type and distance but runs at the easy band's slow
 *  end instead — `segments` above already carry that slower pace, and this
 *  names the pace it replaced. Rule-based only: `voice` never comes from a
 *  narrator, and is null once the day is credited. */
export interface PlanDayPaceEasedFrom {
    pace_sec_per_km: number | null;
    voice: string | null;
}

/** One day within `WeekPlan['days']`, as `PlanRenderer::dayPayload()` ships
 *  it — the same shape Plan's own day rows use. */
export interface WeekPlanDay {
    recommendation_token?: string;
    id: number;
    date: string;
    phase: string;
    session_type: string;
    /** Ordered warmup/main (or interval reps) breakdown — see
     *  `App\Services\Run\Plan\SegmentGenerator`. Empty on a rest day. */
    segments: PlanSessionSegment[];
    /** The heart rate an easy or long day is run under, the top of the
     *  athlete's zone 2. Null on other days and while the zones are still
     *  the config default, when pace stays the target. */
    hr_cap_bpm: number | null;
    /** The whole outing, warmup included — the same figure `SessionMatcher`
     *  grades the day's total logged distance against. Plan's current week
     *  can shrink this below `asked_km` as the week's live volume
     *  redistribution reacts to what's already been run. */
    distance_km: number;
    /** The plain, unredistributed ask — what Home's widget shows and what
     *  this day's own narration is sized from. Equal to `distance_km` unless
     *  the current week's redistribution has moved it. */
    asked_km: number;
    pinned: boolean;
    /** Explicitly excused before the day passed — never scored, doesn't
     *  penalize the week's adherence. Toggle with `PATCH .../sessions/{id}`. */
    skipped: boolean;
    status: PlannedSessionStatus;
    /** Continuous km-ratio score (0+, uncapped upward) — null on a rest day,
     *  a not-yet-past day, or a day with no VDOT estimate to size against. */
    compliance_score: number | null;
    /** A rest day (`status: 'done'`) that had real activity logged anyway. */
    ran_anyway: boolean;
    /** What this day actually asked for, recorded when it was judged. Null
     *  until then — `distance_km` above is recomputed against current fitness
     *  and drifts away from it as the athlete's baseline moves. */
    prescribed_km: number | null;
    /** The plan's one line for why the day has the session shown; null on an
     *  eased day, or where `budget_change` says it. */
    prescription_why: string | null;
    /** What the weekly hard-minute budget took off this day, with its reason. */
    budget_change: {
        label: string;
        from: string;
        to: string;
        why: string;
    } | null;
    /** Which way the athlete's own fall-off moved this session, set only
     *  while the session shown is the one the tilt shaped. */
    fall_off_tilt: 'endurance' | 'speed' | null;
    /** The race whose goal pace this session rehearses, set only while the
     *  session shown is that goal-pace work. */
    goal_pace: '5k' | '10k' | 'half' | 'marathon' | null;
    /** True when that goal-pace work runs at an unsupported or ambitious
     *  goal's stepping-stone pace rather than the goal pace itself. */
    stepping_stone: boolean;
    /** True when that stepping-stone work closes at an ambitious goal's
     *  pace. */
    closes_at_goal_pace: boolean;
    /** The race and source of the pace a fast-finish long run's fast block
     *  runs at, set only while the session shown is that long run. */
    fast_finish: {
        pace_kind: '5k' | '10k' | 'half';
        pace_source: 'goal' | 'stepping_stone' | 'supported';
    } | null;
    /** The source of the pace a marathon race long's work runs at, set
     *  only while the session shown is that long run. */
    race_long: {
        pace_kind: 'marathon';
        pace_source: 'goal' | 'stepping_stone' | 'supported';
    } | null;
    /** The time trial this session is, set only while the session shown is
     *  that trial: its distance and the supported time to aim around, null
     *  on a baseline trial with no supported time yet. */
    time_trial: { distance_m: number; aim_time_sec: number | null } | null;
    /** A race or time-trial day's pacing position and the per-km splits it
     *  spreads the goal time or the trial's aim over; null on any other day. */
    pacing: PlanDayPacing | null;
    /** What the session is for and how it should feel, in one line;
     *  null on a tempo or interval day with no work above Z2. */
    purpose: string | null;
    /** Today's safety advice on a pinned or race day, whose prescription
     *  keeps leading. Null on every other day. */
    advice_note: string | null;
    /** Set on an eased day, recorded or advised today: the fields above are
     *  then the eased session, and this is the session it replaced. */
    eased_from: PlanDayEasedFrom | null;
    /** Set on a day the readiness clamp eased only in pace — type and
     *  distance above are unchanged, and `segments`' pace is already the
     *  slower one. */
    pace_eased_from: PlanDayPaceEasedFrom | null;
    /** The quality session a ran-too-hard week dropped from this day, while
     *  the day still shows something easier; kept once the day has passed.
     *  Null on every other day. */
    dropped_from: {
        session_type: string;
        time_trial: boolean;
        baseline?: boolean;
    } | null;
    /** Why the two-hard-day count made this day easy, kept after the day passes. */
    hard_day_why: string | null;
    /** Why a long day that covered its distance still reads `partial` — it
     *  arrived in pieces rather than in one run. Null on every other day. */
    credit_note: string | null;
    /** An overreached day graded on intent rather than distance. */
    ran_hot: boolean;
    /** What a credited run came to against the advice shown, in the grading's words: an eased
     *  session run as written, hard work added to an easy day, or an effort the data cannot read. */
    result_note: string | null;
    /** The credited runs' own pace — moving time over distance, the best
     *  single run for Tempo/Interval, the day's total otherwise — from
     *  `SessionMatcher::ranPaceSecPerKmFromRuns()`. Null until the day is
     *  credited, or when the credited runs carry no moving time. */
    ran_pace_sec_per_km: number | null;
    /** What a credited day ran, in the terms it was asked in: the blocks or
     *  reps of a quality day, heart rate beside the pace on an easy or long
     *  day, from `DayRanLabel::of()`. Null until the day is credited. */
    ran_label: string | null;
    /** Total km actually run that day — null when nothing was logged. */
    actual_km: number | null;
    /** Distance used by the plan's distance score: longest run for Tempo/Interval, total otherwise. */
    credited_km: number | null;
    /** Every run logged that day, oldest first — a day can hold more than one,
     *  and each gets its own line rather than being folded into a single
     *  summary whose distance and duration came from different runs. */
    activities: {
        id: number;
        km: number;
        seconds: number | null;
        started_at: string;
    }[];
    /** This athlete has already flagged this day as wrong. */
    flagged?: boolean;
    /** The week's one "i'm ready" override on this day, from
     *  `QualityOverride::forDay()`: offered, locked by a named rule, or
     *  taken and undoable until a run lands. Null on every other day. */
    override: PlanDayOverride | null;
}

export type PlanDayOverride =
    | {
          kind: PlanOverrideKind;
          state: 'offered';
          label: string;
          /** The plan's own reason: the clamp note or the adaptation detail. */
          reason: string;
      }
    | {
          kind: PlanOverrideKind;
          state: 'locked';
          /** The rule that refuses it, short: "race week". */
          blocker: string;
          /** Why the day changed, then the rule in full. */
          reason: string;
      }
    | {
          kind: PlanOverrideKind;
          state: 'taken';
          note: string;
          undoable: boolean;
      };

export interface HardBudget {
    cap_minutes: number;
    spent_minutes: number;
    booked_minutes: number;
    /** Negative when the week is over its cap. */
    left_minutes: number;
}

/** Hard minutes still booked on a day from today on. */
export interface HardBooking {
    date: string;
    minutes: number;
}

/** `CurrentWeekPlanBuilder::forUser()` — Home's compact pull of the current
 *  week's plan, null once a user has no plan yet. */
export interface WeekPlan {
    /** Training (non-rest) days this week actually holds, not the baseline's
     *  weekly target — a plan that began mid-week has fewer. */
    sessions_this_week: number;
    phase: string;
    planned_km_this_week: number;
    /** The week's total before a recorded ease took km off it, null when none did. */
    planned_km_eased_from: number | null;
    credited_this_week: number;
    /** Rest days this week that have a logged run. */
    extra_this_week: number;
    /** Null before the week's cap is locked. */
    hard_budget: HardBudget | null;
    hard_bookings: HardBooking[];
    /** Yesterday's date while its missed session can still move within the week. */
    missed_yesterday: string | null;
    /** The race run today; null on every other day. */
    race_today: {
        name: string | null;
        distance_km: number;
        goal_time_sec: number | null;
    } | null;
    days: WeekPlanDay[];
}

/** `WeekSizeExplainer::explain()`: why the current week is the size it is, in fixed wording. */
export interface WeekSize {
    line: string;
    facts: { label: string; value: string; note: string }[];
}

/** One `weekly_snapshots` row, shipped whole (`WeeklySnapshot::toArray()`). */
export interface WeeklySnapshot {
    id: number;
    user_id: number;
    week_ending: string;
    runs: number | null;
    distance_km: number | null;
    elapsed_time_sec?: number | null;
    weekly_trimp: number | null;
    ctl_42d: number | null;
    atl_7d: number | null;
    form: number | null;
    form_status: FormStatus | null;
    /** Legacy weekly average decoupling; frozen, no longer displayed. */
    avg_decoupling: number | null;
    /** Version 2 weekly average steady-effort decoupling; the one the UI shows. */
    avg_decoupling_v2: number | null;
    monotony: number | null;
    strain: number | null;
}

/** A snapshot decorated by RunController::decorateSnapshot with its recap
 *  narration and the flags the feed week list renders it with. */
export interface WeeklySnapshotWithRecap extends WeeklySnapshot {
    /** True for the in-progress week, whose recap waits for the weekly scheduler. */
    is_current_week: boolean;
    /** True for the latest completed week, the only chain link that may regenerate. */
    is_chain_head: boolean;
    recap_analysis: AnalysisPayload;
}
