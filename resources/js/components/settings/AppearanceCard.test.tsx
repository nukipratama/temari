import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import AppearanceCard, { themeSummary } from './AppearanceCard';

describe('themeSummary', () => {
    it.each([
        ['light', 'light'],
        ['dark', 'dark'],
        ['system', 'follows your device'],
    ] as const)('says %s as %s', (theme, summary) => {
        expect(themeSummary(theme)).toBe(summary);
    });
});

describe('AppearanceCard', () => {
    it('marks the current choice among the three', () => {
        render(<AppearanceCard value="light" onChange={vi.fn()} />);

        expect(screen.getByRole('button', { name: 'light' })).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        for (const name of ['dark', 'system']) {
            expect(screen.getByRole('button', { name })).toHaveAttribute(
                'aria-pressed',
                'false',
            );
        }
        expect(
            screen
                .getByRole('button', { name: 'light' })
                .querySelector('[data-icon="Sun"]'),
        ).toBeInTheDocument();
    });

    it('hands over a pick without switching the page itself', () => {
        localStorage.clear();
        delete document.documentElement.dataset.theme;
        const onChange = vi.fn();
        render(<AppearanceCard value="light" onChange={onChange} />);

        fireEvent.click(screen.getByRole('button', { name: 'dark' }));

        expect(onChange).toHaveBeenCalledExactlyOnceWith('dark');
        expect(document.documentElement.dataset.theme).toBeUndefined();
        expect(localStorage.getItem('temari-theme')).toBeNull();
    });
});
