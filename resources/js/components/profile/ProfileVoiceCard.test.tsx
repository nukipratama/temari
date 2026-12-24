import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { AnalysisPayload } from '@/types/inertia';

import ProfileVoiceCard from './ProfileVoiceCard';

function analysis(overrides: Partial<AnalysisPayload> = {}): AnalysisPayload {
    return {
        id: 3,
        status: 'done',
        content:
            'You keep showing up on the hard days. That adds up more than any single fast one.',
        title: null,
        type: 'profile_voice',
        subject_type: 'profile_voice_user',
        subject_id: 1,
        discriminator: '2026-W24',
        ...overrides,
    };
}

describe('ProfileVoiceCard', () => {
    it('leads with the first sentence and keeps the rest behind read more', () => {
        render(<ProfileVoiceCard analysis={analysis()} />);

        expect(
            screen.getByText('You keep showing up on the hard days.'),
        ).toHaveClass('type-voice');
        const rest = screen.getByText(
            'That adds up more than any single fast one.',
        );
        expect(rest).not.toBeVisible();

        fireEvent.click(screen.getByRole('button', { name: 'read more' }));
        expect(rest).toBeVisible();

        fireEvent.click(screen.getByRole('button', { name: 'show less' }));
        expect(rest).not.toBeVisible();
    });

    it('offers nothing to open when the read is one sentence', () => {
        render(
            <ProfileVoiceCard
                analysis={analysis({ content: 'You keep showing up.' })}
            />,
        );

        expect(screen.getByText('You keep showing up.')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'read more' }),
        ).not.toBeInTheDocument();
    });

    it('draws no empty card while there is nothing to say', () => {
        const { container } = render(
            <ProfileVoiceCard
                analysis={analysis({
                    id: null,
                    status: 'pending',
                    content: null,
                })}
            />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});
