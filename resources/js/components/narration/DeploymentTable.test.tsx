import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import type { DeploymentRow } from '@/pages/Narration/types';

import DeploymentTable from './DeploymentTable';

function row(overrides: Partial<DeploymentRow> = {}): DeploymentRow {
    return {
        deployment: 'nuki-mini',
        prompt: 600,
        completion: 280,
        total: 880,
        calls: 3,
        cost: 0.05,
        ...overrides,
    };
}

describe('DeploymentTable', () => {
    it('renders one row per deployment under its own heading', () => {
        render(<DeploymentTable rows={[row()]} currency="USD" />);

        expect(screen.getByText('by deployment')).toBeInTheDocument();
        expect(screen.getByText('nuki-mini')).toBeInTheDocument();
        expect(screen.getByText('$0.05')).toBeInTheDocument();
    });

    it('keeps a min-width floor so the 6-col table scrolls (not clips) on mobile', () => {
        render(<DeploymentTable rows={[row()]} currency="USD" />);

        expect(screen.getByRole('table').style.minWidth).toBe('640px');
    });

    it('heads the table with the stored cost and no per-1M rate column', () => {
        render(<DeploymentTable rows={[row()]} currency="USD" />);

        expect(
            screen.getAllByRole('columnheader').map((th) => th.textContent),
        ).toEqual([
            'deployment',
            'calls',
            'prompt',
            'completion',
            'total',
            'cost',
        ]);
    });

    it('falls back to the empty state when no deployment billed in the window', () => {
        render(<DeploymentTable rows={[]} currency="USD" />);

        expect(
            screen.getByText('No token usage recorded in this range yet.'),
        ).toBeInTheDocument();
    });
});
