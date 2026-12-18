import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

import type { WeekSize } from '@/types/inertia';

import { showToast } from '@/hooks/useToast';

import WeekSizeLine from './WeekSizeLine';

const download = vi.hoisted(() => ({ failures: 0 }));

vi.mock('@/hooks/useToast', () => ({ showToast: vi.fn(() => () => {}) }));
vi.mock('./WeekSizeSheet', async (original) => {
    const module = await original<typeof import('./WeekSizeSheet')>();

    return {
        get default() {
            if (download.failures > 0) {
                download.failures -= 1;
                throw new Error('Importing a module script failed.');
            }

            return module.default;
        },
    };
});

// The first import loads the real sheet and the dialog library, which must not count against a tap's wait.
beforeAll(async () => {
    await import('./WeekSizeSheet');
});

afterEach(() => {
    vi.mocked(showToast).mockClear();
});

const weekSize: WeekSize = {
    line: "a steady week, your level hasn't moved.",
    facts: [
        {
            label: 'built on',
            value: '26 km a week',
            note: 'your current level. single weeks land above or below it.',
        },
        {
            label: 'to grow',
            value: '3 steady weeks',
            note: 'run a little more than planned each week.',
        },
    ],
};

describe('WeekSizeLine', () => {
    it('keeps the line usable when the sheet fails to download, until a tap opens it', async () => {
        download.failures = 2;
        render(<WeekSizeLine weekSize={weekSize} />);
        const line = screen.getByRole('button', { name: weekSize.line });

        for (const tap of [1, 2]) {
            fireEvent.click(line);
            await waitFor(() => expect(showToast).toHaveBeenCalledTimes(tap));
            expect(line).toBeInTheDocument();
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        }
        fireEvent.click(line);

        const sheet = await screen.findByRole('dialog', {
            name: 'why this size',
        });
        expect(showToast).toHaveBeenCalledTimes(2);
        fireEvent.keyDown(sheet, { key: 'Escape' });
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
    });

    it('shows only the line until it is tapped', () => {
        render(<WeekSizeLine weekSize={weekSize} />);

        expect(
            screen.getByRole('button', { name: weekSize.line }),
        ).toHaveAttribute('aria-haspopup', 'dialog');
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(screen.queryByText('26 km a week')).not.toBeInTheDocument();
    });

    it('opens the sheet on a tap and closes it on Escape', async () => {
        render(<WeekSizeLine weekSize={weekSize} />);
        fireEvent.click(screen.getByRole('button', { name: weekSize.line }));

        const sheet = await screen.findByRole('dialog', {
            name: 'why this size',
        });
        fireEvent.keyDown(sheet, { key: 'Escape' });
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
    });
});
