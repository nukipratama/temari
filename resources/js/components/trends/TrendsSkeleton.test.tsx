import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import Trends from '@/pages/Trends';
import { setMockDeferred, setMockPage } from '@/test/setup';

import TrendsSkeleton from './TrendsSkeleton';

describe('TrendsSkeleton', () => {
    it('lays out exactly what Trends shows while every block is deferred', () => {
        setMockDeferred([
            'narration',
            'weekComparison',
            'load',
            'ctlTrend',
            'chartAnnotations',
            'records',
            'supportedHistory',
        ]);
        const page = render(<Trends />).container;
        const skeleton = render(<TrendsSkeleton />).container;

        page.querySelector('.reveal')!.classList.remove('reveal');

        expect(skeleton.innerHTML).toBe(page.innerHTML);
    });

    it('appears at once rather than through the page entrance', () => {
        const { container } = render(<TrendsSkeleton />);

        expect(container.querySelector('.reveal')).toBeNull();
    });

    it('shows the AI outage banner under the hero while AI is paused', () => {
        setMockPage({
            auth: { user: null },
            flash: {},
            demoLoginEnabled: false,
            aiPaused: true,
        });
        render(<TrendsSkeleton />);

        expect(screen.getByText(/catching our breath/)).toBeInTheDocument();
    });
});
