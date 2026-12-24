import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { FeedbackFlagRow } from './DevtoolsFeedback';

import DevtoolsFeedback from './DevtoolsFeedback';

function row(overrides: Partial<FeedbackFlagRow> = {}): FeedbackFlagRow {
    return {
        id: 1,
        created_at: '2h ago',
        created_at_full: 'Wednesday, September 09, 2026 10:00',
        runner: 'Ada',
        subject_label: 'plan day',
        subject_url: '/plan',
        reason: 'wrong day',
        note: null,
        build: null,
        superseded: false,
        ...overrides,
    };
}

describe('DevtoolsFeedback', () => {
    it('renders the empty state when there are no rows', () => {
        render(<DevtoolsFeedback rows={[]} />);

        expect(screen.getByText('no flags yet')).toBeInTheDocument();
    });

    it('renders a row with a linked subject', () => {
        render(<DevtoolsFeedback rows={[row()]} />);

        expect(screen.getByText('Ada')).toBeInTheDocument();
        expect(screen.getByText('wrong day')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'plan day' })).toHaveAttribute(
            'href',
            '/plan',
        );
    });

    it('names the build a flag was filed on', () => {
        render(<DevtoolsFeedback rows={[row({ build: 'eaca792' })]} />);

        expect(
            screen.getByRole('columnheader', { name: 'build' }),
        ).toBeInTheDocument();
        expect(screen.getByText('eaca792')).toBeInTheDocument();
    });

    it('marks a flag whose narration has since been replaced', () => {
        render(<DevtoolsFeedback rows={[row({ superseded: true })]} />);

        expect(screen.getByText('superseded')).toBeInTheDocument();
    });

    it('draws the subject as plain text when it has no url', () => {
        render(
            <DevtoolsFeedback
                rows={[
                    row({
                        subject_label: 'narration (deleted)',
                        subject_url: null,
                    }),
                ]}
            />,
        );

        expect(screen.getByText('narration (deleted)')).toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'narration (deleted)' }),
        ).not.toBeInTheDocument();
    });

    it('shows the full note, wrapped, with the same text as the title', () => {
        const note = 'x'.repeat(80);
        render(<DevtoolsFeedback rows={[row({ note })]} />);

        const cell = screen.getByTitle(note);
        expect(cell.textContent).toBe(note);
    });

    it('has exactly one main landmark and one h1', () => {
        render(<DevtoolsFeedback rows={[row()]} />);

        expect(screen.getAllByRole('main')).toHaveLength(1);
        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('shows a dash when there is no note', () => {
        render(
            <DevtoolsFeedback rows={[row({ note: null, build: 'eaca792' })]} />,
        );

        expect(screen.getByText('—')).toBeInTheDocument();
    });

    it('shows a dash for a flag filed before builds were saved', () => {
        render(
            <DevtoolsFeedback
                rows={[row({ note: 'reads wrong', build: null })]}
            />,
        );

        expect(screen.getByText('—')).toBeInTheDocument();
    });
});
