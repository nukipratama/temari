import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import Calendar from '@/pages/Activities/Calendar';
import Feed from '@/pages/Activities/Feed';
import { setMockDeferred, setMockPage } from '@/test/setup';

import HistorySkeleton, {
    CalendarGridSkeleton,
    FeedRunsSkeleton,
    MonthRecapSkeleton,
} from './HistorySkeleton';

const reveal = (html: string) => html.replaceAll('reveal ', '');

describe('HistorySkeleton', () => {
    it('lays out exactly what the feed shows while its runs are deferred', () => {
        setMockDeferred(['runs', 'weeklySnapshots']);
        const page = render(<Feed rangeFilter="8w" />).container;
        const skeleton = render(<HistorySkeleton href="/history" />).container;

        expect(skeleton.innerHTML).toBe(reveal(page.innerHTML));
        expect(skeleton.innerHTML).toContain(
            render(<FeedRunsSkeleton />).container.innerHTML,
        );
    });

    it('draws the calendar half when the tab remembers the calendar', () => {
        const { container } = render(
            <HistorySkeleton href="/history?view=calendar&month=2026-10" />,
        );

        expect(screen.getByText('calendar').closest('a')).toHaveClass(
            'bg-card',
        );
        for (const part of [
            <MonthRecapSkeleton key="recap" />,
            <CalendarGridSkeleton key="grid" />,
        ]) {
            expect(container.innerHTML).toContain(
                render(part).container.innerHTML,
            );
        }
    });

    it('waits in the same dark block as both halves, with one h1', () => {
        setMockDeferred(['cells', 'weeklySnapshots', 'monthlyRecap']);
        const calendar = render(
            <Calendar
                month="2026-05"
                monthLabel="May 2026"
                prevMonth="2026-04"
                nextMonth="2026-06"
                todayMonth="2026-05"
            />,
        ).container;
        const skeleton = render(<HistorySkeleton href="/history" />).container;

        for (const page of [calendar, skeleton]) {
            expect(
                page.querySelector('.page-hero > [data-tone="unknown"]'),
            ).not.toBeNull();
            expect(page.querySelectorAll('h1')).toHaveLength(1);
        }
    });

    it('appears at once rather than through the page entrance', () => {
        const { container } = render(<HistorySkeleton href="/history" />);

        expect(container.querySelector('.reveal')).toBeNull();
    });

    it('shows the AI outage banner while AI is paused', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
            aiPaused: true,
        });
        render(<HistorySkeleton href="/history" />);

        expect(screen.getByText(/catching our breath/)).toBeInTheDocument();
    });
});
