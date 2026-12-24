import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import type {
    ActivityDetail,
    AnalysisPayload,
    StoryLine,
} from '@/types/inertia';

import { makeCardFacts } from '@/test/cardFacts';
import { defined } from '@/test/defined';
import { setMockPage } from '@/test/setup';

import RunsShow from './Show';

// RouteMap is lazy()-loaded and wraps real leaflet/react-leaflet/@mapbox/polyline
// (see its own dedicated test file for those stubs). Stub it here too so the
// dynamic import resolving after a test's assertions doesn't try to mount the
// real map against jsdom without those stubs.
vi.mock('@/components/run/RouteMap', () => ({
    default: () => <div data-testid="route-map" />,
}));

// The share popup sits behind a lazy import and fetches its PNG from the
// server; this file only asserts that the button reaches it.
vi.mock('@/components/card/ShareCardModal', () => ({
    default: ({ open, onClose }: { open: boolean; onClose: () => void }) =>
        open ? (
            <div data-testid="share-card-modal">
                <button type="button" onClick={onClose}>
                    Close share
                </button>
            </div>
        ) : null,
}));

beforeEach(() => {
    setMockPage({
        auth: { user: { id: 1, name: 'A', first_name: 'A', avatar_url: null } },
        flash: {},
        demoLoginEnabled: false,
    });
});

const detail: ActivityDetail = {
    id: 11,
    activity_id: 99,
    name: 'Morning Run',
    start_date_local: '2026-05-10T07:00:00',
    distance: 10000,
    total_elevation_gain: 120,
    elapsed_time: 3600,
    average_heartrate: 150,
    trimp_edwards: 70,
    stream_summary: {
        per_km: [
            { km: 1, pace: '6:00', avg_hr: 150, avg_cadence_spm: 170 },
            { km: 2, pace: '5:45', avg_hr: 155, avg_cadence_spm: 173 },
        ],
        steady_effort_decoupling_pct: 4.5,
        stopped_time_sec: 30,
        stop_count: 2,
    },
    max_heartrate: 175,
    average_cadence: 85,
    weather_temp_c: 32,
    weather_humidity_pct: 80,
    weather_rain_detected: true,
    location_name: 'Senayan, Jakarta Pusat',
};

const runCard: NonNullable<Parameters<typeof RunsShow>[0]['card']> = {
    id: 1,
    activity_id: 99,
    rarity: 'epic',
    special_move: 'Iron Lungs',
    badges: ['negative_split'],
    edition: { index: 3, total: 5 },
    facts: makeCardFacts(),
    public_share_url: '/activities/255',
};

const storyLine: StoryLine = {
    id: 1,
    user_id: 1,
    activity_id: 99,
    kind: 'post_run',
    mood: 'blazing',
    speech: null,
    for_date: null,
};

function speechAnalysis(
    overrides: Partial<AnalysisPayload> = {},
): AnalysisPayload {
    return {
        id: 1,
        status: 'done',
        content: 'Solid run',
        title: null,
        type: 'post_run_speech',
        subject_type: String.raw`App\Models\Activity`,
        subject_id: 99,
        discriminator: null,
        ...overrides,
    };
}

function runInsight(
    status: AnalysisPayload['status'] = 'pending',
    content: string | null = null,
): AnalysisPayload {
    return {
        id: status === 'pending' ? null : 1,
        status,
        content,
        title: null,
        type: 'run_insight',
        subject_type: String.raw`App\Models\Activity`,
        subject_id: 99,
        discriminator: null,
    };
}

function renderShow(
    overrides: Partial<Parameters<typeof RunsShow>[0]> = {},
    pageProps: Record<string, unknown> = {},
) {
    setMockPage({
        auth: { user: { id: 1, name: 'A', first_name: 'A', avatar_url: null } },
        flash: {},
        demoLoginEnabled: false,
        ...pageProps,
    });
    return render(
        <RunsShow
            activity={{
                id: 99,
                user_id: 1,
                strava_external_id: '4821',
                analyzed_at: '2026-05-10',
            }}
            detail={detail}
            card={runCard}
            storyLine={storyLine}
            speechAnalysis={speechAnalysis()}
            runInsight={runInsight(
                'done',
                JSON.stringify([
                    {
                        anchor: 'metric:decoupling',
                        text: 'Decoupling stayed tight all the way through.',
                        value: '+3.2%',
                        delta: null,
                    },
                ]),
            )}
            moodFallback="chill"
            isChainHead
            pastYou={null}
            sameRoute={null}
            prBib={null}
            hardMinutes={null}
            pacingReview={null}
            {...overrides}
        />,
    );
}

/** Document order of two section headings on the rendered page. */
function precedes(first: string, second: string): boolean {
    const a = screen.getByText(first);
    const b = screen.getByText(second);
    return Boolean(
        a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING,
    );
}

const WON_MATCH = {
    days_ago: 30,
    pace: { seconds_per_km: 10, relation: 'faster' },
    time: { seconds: 24, relation: 'faster' },
    hr: { bpm: 3, relation: 'lower' },
    direction: 'better',
    past_km: 10,
    past_activity_id: 99,
    past_name: null,
    effort: 'easy',
    duel: null,
} as const;

function openRow(name: RegExp): void {
    fireEvent.click(screen.getByRole('button', { name }));
}

function withLaps(...laps: Array<[distance_m: number, pace: string]>) {
    return {
        ...detail,
        stream_summary: {
            ...detail.stream_summary,
            laps: laps.map(([distance_m, pace], i) => ({
                lap: i + 1,
                distance_m,
                elapsed_sec: 360,
                pace,
            })),
        },
    };
}

describe('Runs/Show', () => {
    it('shows the AI pause banner while generation is paused', () => {
        renderShow({}, { aiPaused: true });

        expect(screen.getByText(/catching our breath/)).toBeInTheDocument();
    });

    it('titles the page with exactly one h1', () => {
        renderShow();

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('never skips a heading level down the page', () => {
        renderShow();

        const levels = screen
            .getAllByRole('heading')
            .map((heading) => Number(heading.tagName.slice(1)));

        expect(levels[0]).toBe(1);
        levels.slice(1).forEach((level, index) => {
            expect(level - defined(levels[index])).toBeLessThanOrEqual(1);
        });
    });

    it('leads with the run, then past you, the splits and the rating, then the rows', () => {
        renderShow({ pastYou: WON_MATCH });

        const order = [
            'Morning Run',
            '10 sec/km faster',
            'splits',
            'Gut check',
            'what temari says',
            'vitals',
            'weather',
            'ask about this run',
        ];
        order.slice(1).forEach((label, i) => {
            expect(precedes(defined(order[i]), label)).toBe(true);
        });
    });

    it('keeps every row closed on arrival', () => {
        renderShow({ pastYou: WON_MATCH });

        const rows = screen.getAllByRole('button', { expanded: false });
        expect(rows.map((row) => row.textContent)).toEqual([
            '10 sec/km faster than the same 10.0 km, 30 days ago',
            'read more',
            'what temari says the story of this run',
            'vitals average 150, max 175 bpm',
            'weather 32°C · Senayan',
            'ask about this run temari answers from its numbers',
        ]);
        expect(
            screen.queryByRole('button', { expanded: true }),
        ).not.toBeInTheDocument();
    });

    it('opens the row a claim points into', () => {
        const scrollIntoView = vi.fn();
        vi.spyOn(Element.prototype, 'scrollIntoView').mockImplementation(
            scrollIntoView,
        );
        renderShow();
        expect(screen.getByText('Decoupling')).not.toBeVisible();

        openRow(/^what temari says/);
        fireEvent.click(
            screen.getByRole('button', {
                name: 'Show decoupling on this page',
            }),
        );

        expect(screen.getByText('Decoupling')).toBeVisible();
        expect(scrollIntoView).toHaveBeenCalled();
    });

    it('renders the run in the hero, with its as-recorded date and time', () => {
        renderShow();
        expect(
            screen.getByRole('heading', { name: 'Morning Run' }),
        ).toBeInTheDocument();
        expect(screen.getByText(/^10 may 2026 · 07:00/)).toBeInTheDocument();
    });

    it('uses the backend moodFallback when there is no post-run story line', () => {
        renderShow({ storyLine: null, moodFallback: 'wobbly' });
        expect(screen.getByText(/· wobbly$/)).toBeInTheDocument();
    });

    it('says nothing about hydration when the run is already detailed', () => {
        renderShow();
        expect(screen.queryByText(/still filling this run in/i)).toBeNull();
    });

    it('explains the thin page while the deeper fetch is queued', () => {
        renderShow({ awaitingDetail: true });
        expect(
            screen.getByText(/still filling this run in/i),
        ).toBeInTheDocument();
    });

    it('shows the hero, the notice and the rating alone until the deeper fetch lands', () => {
        const { container } = renderShow({
            awaitingDetail: true,
            pastYou: WON_MATCH,
        });

        expect(
            screen.getByRole('heading', { name: 'Morning Run' }),
        ).toBeInTheDocument();
        expect(container.querySelector('[data-ring="waiting"]')).not.toBeNull();
        expect(screen.getByRole('slider')).toBeInTheDocument();
        expect(screen.queryByRole('heading', { level: 2 })).toBeNull();
    });

    it('passes the same-route line to the map slab', () => {
        renderShow({
            detail: { ...detail, weather_temp_c: 27 },
            sameRoute: {
                visit: 2,
                fastest: null,
                latest: { activity_id: 7, pace_sec_per_km: 400 },
            },
        });

        openRow(/^weather/);
        expect(
            screen.getByRole('link', { name: 'last similar run 6:40/km' }),
        ).toBeInTheDocument();
    });

    it('omits the past-you row entirely when there is no match', () => {
        renderShow({ pastYou: null });
        expect(screen.queryByText(/than the same/)).not.toBeInTheDocument();
    });

    it('feeds the narration card both analysis rows', () => {
        renderShow();
        expect(screen.getByText(/Solid run/)).toBeInTheDocument();
        expect(
            screen.getByText('Decoupling stayed tight all the way through.'),
        ).toBeInTheDocument();
        expect(screen.getByText('+3.2%')).toBeInTheDocument();
    });

    it('asks how hard an unscored run felt in the open, below the hero', () => {
        renderShow({ detail: { ...detail, perceived_effort: null } });

        expect(
            screen.getByRole('slider', {
                name: "forget the watch. how'd that one feel?",
            }),
        ).toBeVisible();
        expect(screen.queryByText(/\/10$/)).not.toBeInTheDocument();
        expect(precedes('Morning Run', 'Gut check')).toBe(true);
    });

    it('collapses a saved score to one row that reopens the picker', () => {
        renderShow({ detail: { ...detail, perceived_effort: 7 } });

        const row = screen.getByRole('button', {
            name: /change effort score/,
        });
        expect(row).toHaveTextContent('how it felt7/10 · very hard');
        expect(screen.queryByRole('slider')).not.toBeInTheDocument();

        fireEvent.click(row);

        expect(
            screen.getByRole('slider', {
                name: "forget the watch. how'd that one feel?",
            }),
        ).toHaveAttribute('aria-valuetext', '7 of 10, very hard');
        expect(screen.queryByText('7/10')).not.toBeInTheDocument();
    });

    it('offers the per-run ask panel', () => {
        renderShow();
        openRow(/^ask about this run/);
        expect(
            screen.getByPlaceholderText('ask about this run'),
        ).toBeInTheDocument();
    });

    it('tells the ask panel the toolbox is thin on a summary-only run', () => {
        renderShow({
            activity: {
                id: 99,
                user_id: 1,
                analyzed_at: '2026-05-10',
                ingest_state: 'summary',
            },
        });
        openRow(/^ask about this run/);
        expect(
            screen.getByText(/no splits,\s+zones or terrain yet/),
        ).toBeInTheDocument();
    });

    it('keeps interval laps, under the splits', () => {
        renderShow({ detail: withLaps([800, '5:00'], [400, '7:10']) });

        expect(precedes('splits', 'laps')).toBe(true);
    });

    it('drops laps that only repeat the km splits', () => {
        renderShow({
            detail: withLaps([1000, '6:00'], [1000, '5:45'], [647, '5:50']),
        });

        expect(screen.getByText('splits')).toBeInTheDocument();
        expect(screen.queryByText('laps')).not.toBeInTheDocument();
    });

    it('puts the pacing review on a row under the splits', () => {
        renderShow({
            pacingReview: {
                position: -1,
                splits: [
                    {
                        km: 1,
                        distance_m: 1000,
                        planned_sec: 368,
                        actual_sec: 361,
                    },
                ],
            },
        });

        openRow(/^pacing plan vs run/);
        expect(
            screen.getByRole('listitem', {
                name: 'km 1: planned 6:08, ran 6:01, −7 s ahead',
            }),
        ).toBeInTheDocument();
        expect(precedes('splits', 'pacing plan vs run')).toBe(true);
    });

    it('draws no pacing review for a run with no plan', () => {
        renderShow();
        expect(
            screen.queryByText('pacing plan vs run'),
        ).not.toBeInTheDocument();
    });

    it('omits the laps section when the run carries no laps', () => {
        renderShow();
        expect(screen.getByText('splits')).toBeInTheDocument();
        expect(screen.queryByText('laps')).not.toBeInTheDocument();
    });

    it('omits the splits section when the run has neither full kms nor a partial', () => {
        const noSplits = {
            ...detail,
            stream_summary: { steady_effort_decoupling_pct: 4.5 },
        };
        renderShow({
            activity: {
                id: 99,
                user_id: 1,
                analyzed_at: '2026-05-10',
            },
            detail: noSplits,
        });
        expect(screen.queryByText('splits')).not.toBeInTheDocument();
    });

    it('still renders the splits chart for a sub-1km run that has only a partial', () => {
        renderShow({
            detail: {
                ...detail,
                stream_summary: {
                    partial_split: { distance_m: 800, pace: '5:00' },
                },
            },
        });
        expect(screen.getByText('splits')).toBeInTheDocument();
    });

    it('says so on the vitals row when the run recorded nothing', () => {
        const bare = {
            ...detail,
            stream_summary: null,
            average_heartrate: null,
            max_heartrate: null,
            average_cadence: null,
            trimp_edwards: null,
            weather_temp_c: null,
        };
        renderShow({
            activity: {
                id: 99,
                user_id: 1,
                analyzed_at: '2026-05-10',
            },
            detail: bare,
        });
        expect(
            screen.getByText(/technical detail hasn't been read yet/),
        ).toBeInTheDocument();
        expect(screen.getByText('climb and distance')).toBeInTheDocument();
    });

    it('mounts the map + conditions slab with the run detail', () => {
        renderShow();
        openRow(/^weather/);
        expect(screen.getByTitle('Senayan, Jakarta Pusat')).toBeInTheDocument();
    });

    it('opens the share popup from the hero when the run has a card', async () => {
        renderShow();
        fireEvent.click(screen.getByRole('button', { name: /Share/ }));
        // The popup carries the canvas engine behind a lazy import.
        expect(
            await screen.findByTestId('share-card-modal'),
        ).toBeInTheDocument();
    });

    it('closes the share popup again from inside it', async () => {
        renderShow();
        fireEvent.click(screen.getByRole('button', { name: /^Share$/ }));
        fireEvent.click(
            await screen.findByRole('button', { name: 'Close share' }),
        );
        expect(
            screen.queryByTestId('share-card-modal'),
        ).not.toBeInTheDocument();
    });

    it('hides the share button when the run has no card to share', () => {
        renderShow({ card: null });
        expect(
            screen.queryByRole('button', { name: /Share/ }),
        ).not.toBeInTheDocument();
    });

    it('draws no collectible card block — only the share button survives it', () => {
        renderShow();
        expect(screen.queryByText('Iron Lungs')).not.toBeInTheDocument();
        expect(screen.queryByText(/Epic/)).not.toBeInTheDocument();
    });

    it('closes with a Strava provenance footer carrying the run’s own id', () => {
        const { container } = renderShow();
        expect(container.querySelector('footer')).toHaveTextContent(
            'Synced from Strava · may 10 · 07:00 · #4821',
        );
    });

    it('drops the id from the footer when the run has no Strava id', () => {
        const { container } = renderShow({
            activity: {
                id: 99,
                user_id: 1,
                analyzed_at: '2026-05-10',
            },
        });
        const footer = container.querySelector('footer');
        expect(footer).toHaveTextContent('Synced from Strava');
        expect(footer?.textContent).not.toContain('#');
    });

    it('falls back to "run" when detail.name is null', () => {
        const noName = { ...detail, name: null };
        renderShow({
            activity: {
                id: 99,
                user_id: 1,
                analyzed_at: '2026-05-10',
            },
            detail: noName,
        });
        expect(
            screen.getByRole('heading', { name: 'run' }),
        ).toBeInTheDocument();
    });

    it('heads the splits with what the run spent and the heat behind its high heart rate', async () => {
        renderShow({
            detail: {
                ...detail,
                weather_apparent_temp_c: 33,
                weather_dew_point_c: 24,
            },
            hardMinutes: {
                minutes: 0,
                hr_only_minutes: 31.5,
                easy_ceiling_sec_per_km: 405,
                per_km: [
                    {
                        km: 1,
                        easy_sec: 360,
                        high_hr_easy_pace_sec: 0,
                        hard_sec: 0,
                    },
                    {
                        km: 2,
                        easy_sec: 45,
                        high_hr_easy_pace_sec: 300,
                        hard_sec: 0,
                    },
                ],
            },
        });

        expect(screen.getByText('0 hard min')).toBeInTheDocument();
        openRow(/^read more$/);
        expect(
            await screen.findByText(
                'by HR alone 31.5 · 33° feels-like · dew point 24° · counted as easy',
            ),
        ).toBeInTheDocument();
    });
});
