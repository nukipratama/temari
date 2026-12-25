import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { AnalysisPayload } from '@/types/inertia';

import { makeUser, setMockPage } from '@/test/setup';

import RecapStory from './RecapStory';

const RELOAD = ['weeklySnapshots'];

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

describe('RecapStory', () => {
    it('puts the numbers above the written story, and drops the fallback', () => {
        render(
            <RecapStory
                analysis={analysis()}
                inertiaReloadProps={RELOAD}
                fallback="fallback copy"
                stats={<p>load balance steady</p>}
            />,
        );

        const story = screen.getByText('Consistent week.');
        expect(
            screen
                .getByText('load balance steady')
                .compareDocumentPosition(story),
        ).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
        expect(screen.queryByText('fallback copy')).not.toBeInTheDocument();
    });

    it('shows the fallback while the story is not written', () => {
        render(
            <RecapStory
                analysis={analysis({ status: 'pending', content: null })}
                inertiaReloadProps={RELOAD}
                fallback="You ran 3x this week."
            />,
        );

        expect(screen.getByText('You ran 3x this week.')).toBeInTheDocument();
    });

    it('says a running period waits for its recap', () => {
        render(
            <RecapStory
                analysis={analysis({ status: 'pending', content: null })}
                inertiaReloadProps={RELOAD}
                awaitingSchedule
            />,
        );

        expect(
            screen.getByText("this week's recap isn't available yet."),
        ).toBeInTheDocument();
    });

    it('draws a titled story as a headline over its whole text, paragraphs and bold kept, at prose width', () => {
        const body = 'The long run held.\n\nThe **tempo** got away.';
        const { container } = render(
            <RecapStory
                analysis={analysis({
                    title: 'the long run carried a short week.',
                    content: body,
                })}
                inertiaReloadProps={RELOAD}
            />,
        );

        const headline = screen.getByRole('heading', {
            level: 3,
            name: 'the long run carried a short week.',
        });
        const story = screen.getByText(/The long run held\./);
        expect(story.textContent).toBe('The long run held.The tempo got away.');
        expect(story.querySelectorAll('[data-paragraph-gap]')).toHaveLength(1);
        expect(story.closest('.whitespace-pre-line')).not.toBeNull();
        expect(headline.compareDocumentPosition(story)).toBe(
            Node.DOCUMENT_POSITION_FOLLOWING,
        );
        expect(screen.getByText('tempo').tagName).toBe('STRONG');
        expect(container.firstElementChild).toHaveClass('[&_p]:max-w-prose');
        expect(
            screen.queryByRole('button', { name: 'read more' }),
        ).not.toBeInTheDocument();
    });
});
