import {
    CalendarCheck,
    ChartLine,
    RotateCcwClock,
    Sunrise,
} from 'lucide-react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import {
    backTargetFor,
    contextualOriginFor,
    defaultTabHrefFor,
    ITEMS,
    navTabFor,
} from './nav';

describe('nav', () => {
    it('has 4 top-level items', () => {
        expect(ITEMS.map((item) => item.id)).toEqual([
            'today',
            'plan',
            'trends',
            'history',
        ]);
    });

    it('carries the icon component itself, so a tab ships only its own glyph', () => {
        expect(ITEMS.map((item) => item.icon)).toEqual([
            Sunrise,
            CalendarCheck,
            ChartLine,
            RotateCcwClock,
        ]);
    });

    describe('navTabFor', () => {
        it('lights a tab for each of the five bottom-nav screens', () => {
            expect(navTabFor('Home')).toBe('today');
            expect(navTabFor('Plan')).toBe('plan');
            expect(navTabFor('Trends')).toBe('trends');
            expect(navTabFor('History')).toBe('history');
        });

        it('lights the plan tab on Race, which is a sub-page of Plan', () => {
            expect(navTabFor('Race')).toBe('plan');
        });

        it('lights no tab on a pushed screen', () => {
            expect(navTabFor('Runs/Show')).toBeNull();
            expect(navTabFor('Inbox')).toBeNull();
            expect(navTabFor('Profile')).toBeNull();
            expect(navTabFor('Settings/Index')).toBeNull();
        });
    });

    describe('defaultTabHrefFor', () => {
        afterEach(() => {
            vi.useRealTimers();
        });

        it("resets the calendar to the server date's month", () => {
            expect(
                defaultTabHrefFor(
                    'history',
                    '/history?view=calendar&month=2026-06',
                    '2026-09-28',
                ),
            ).toBe('/history?view=calendar&month=2026-09');
        });

        it('follows the server month when the device clock is already in the next one', () => {
            vi.useFakeTimers();
            vi.setSystemTime(new Date(2026, 9, 1, 0, 30));

            expect(
                defaultTabHrefFor(
                    'history',
                    '/history?view=calendar&month=2026-06',
                    '2026-09-30',
                ),
            ).toBe('/history?view=calendar&month=2026-09');
        });

        it('returns the tab home route for other tab states', () => {
            expect(
                defaultTabHrefFor('plan', '/plan?day=2026-06-16', '2026-06-16'),
            ).toBe('/plan');
        });
    });

    describe('backTargetFor', () => {
        it("gives no back target to a tab's own screen", () => {
            expect(backTargetFor('Home')).toBeNull();
            expect(backTargetFor('Plan')).toBeNull();
        });

        it('sends Race back to Plan, though it keeps the bottom nav', () => {
            expect(backTargetFor('Race')).toEqual({
                href: '/plan',
                label: 'Plan',
            });
        });

        it('sends each pushed screen to its fixed parent', () => {
            expect(backTargetFor('Runs/Show')).toEqual({
                href: '/history',
                label: 'History',
            });
            expect(backTargetFor('Inbox')).toEqual({
                href: '/',
                label: 'Today',
            });
            expect(backTargetFor('Profile')).toEqual({
                href: '/',
                label: 'Today',
            });
            expect(backTargetFor('Settings/Index')).toEqual({
                href: '/profile',
                label: 'Profile',
            });
            expect(backTargetFor('Records/Index')).toEqual({
                href: '/trends',
                label: 'Trends',
            });
            expect(backTargetFor('Records/Show')).toEqual({
                href: '/records',
                label: 'Records',
            });
        });

        it('uses an in-app origin for run details when one is available', () => {
            expect(
                backTargetFor('Runs/Show', {
                    href: '/plan?day=2026-06-16',
                    scrollY: 312,
                    tab: 'plan',
                }),
            ).toEqual({
                href: '/plan?day=2026-06-16',
                label: 'Plan',
            });
        });

        it('sends a run back to the record page it was opened from', () => {
            expect(
                backTargetFor('Runs/Show', {
                    href: '/records/half_marathon',
                    scrollY: 420,
                    tab: null,
                    screen: 'Records/Show',
                }),
            ).toEqual({
                href: '/records/half_marathon',
                label: 'Records',
            });
        });

        it('keeps the fixed parent for a pushed screen other than a run', () => {
            expect(
                backTargetFor('Records/Show', {
                    href: '/records/half_marathon',
                    scrollY: 420,
                    tab: null,
                    screen: 'Records/Show',
                }),
            ).toEqual({ href: '/records', label: 'Records' });
        });

        it('defaults an unlisted routed screen to pushed chrome back to Today', () => {
            expect(backTargetFor('Collection/Accessories')).toEqual({
                href: '/',
                label: 'Today',
            });
        });
    });

    describe('contextualOriginFor', () => {
        it('remembers a tab screen by its tab', () => {
            expect(contextualOriginFor('Race', '/race', 90)).toEqual({
                href: '/race',
                scrollY: 90,
                tab: 'plan',
            });
        });

        it('remembers a record page as a pushed origin', () => {
            expect(
                contextualOriginFor('Records/Show', '/records/5k', 240),
            ).toEqual({
                href: '/records/5k',
                scrollY: 240,
                tab: null,
                screen: 'Records/Show',
            });
        });

        it('remembers no other pushed screen', () => {
            expect(contextualOriginFor('Inbox', '/inbox', 0)).toBeNull();
            expect(
                contextualOriginFor('Runs/Show', '/activities/4', 0),
            ).toBeNull();
        });
    });
});
