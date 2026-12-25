import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { AnalysisPayload } from '@/types/inertia';

import { makeUser, setMockPage } from '@/test/setup';

import RecapCard from './RecapCard';

function analysis(overrides: Partial<AnalysisPayload> = {}): AnalysisPayload {
    return {
        id: 1,
        status: 'done',
        content: 'Consistent week.',
        title: null,
        type: 'weekly_recap',
        subject_type: 'weekly_snapshot',
        subject_id: 7,
        discriminator: null,
        ...overrides,
    };
}

beforeEach(() => {
    setMockPage({
        auth: { user: makeUser({ name: 'Ada', first_name: 'Ada' }) },
        flash: {},
        demoLoginEnabled: false,
        stravaSync: { state: 'ready', last_synced_at: '2026-01-01' },
    });
});

describe('RecapCard', () => {
    it('is one row with its fact until tapped, then the story', () => {
        render(
            <RecapCard
                title="how the week went"
                detail="load balance fresh"
                analysis={analysis()}
                inertiaReloadProps={['weeklySnapshots']}
            />,
        );
        expect(screen.queryByText('Consistent week.')).not.toBeInTheDocument();

        fireEvent.click(
            screen.getByRole('button', {
                name: 'how the week went load balance fresh',
            }),
        );

        expect(screen.getByText('Consistent week.')).toBeVisible();
    });

    it('can arrive open', () => {
        render(
            <RecapCard
                title="how the month went"
                defaultOpen
                analysis={analysis({ type: 'monthly_recap' })}
                inertiaReloadProps={['monthlyRecap']}
            />,
        );

        expect(screen.getByText('Consistent week.')).toBeVisible();
    });
});
