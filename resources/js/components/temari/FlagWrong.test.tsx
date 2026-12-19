import { router } from '@inertiajs/react';
import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { defined } from '@/test/defined';
import { settle } from '@/test/overlayHistory';
import { preloadIslands } from '@/test/preloadIslands';
import { makeUser, setMockPage } from '@/test/setup';

import FlagWrong from './FlagWrong';

preloadIslands(() => import('./FlagSheet'));

function renderFlag({
    isDemo = false,
    flagged = false,
    compact = false,
}: { isDemo?: boolean; flagged?: boolean; compact?: boolean } = {}) {
    setMockPage({ auth: { user: makeUser({ is_demo: isDemo }) } });

    return render(
        <FlagWrong
            subjectType="plan_day"
            subjectId={12}
            label="flag this day"
            flagged={flagged}
            compact={compact}
        />,
    );
}

async function openSheet() {
    fireEvent.click(screen.getByRole('button', { name: 'flag this day' }));

    return screen.findByRole('dialog', { name: 'something off?' });
}

function lastPostOptions() {
    const call = vi.mocked(router.post).mock.calls[0];

    return defined(call)[2] as { onSuccess?: () => void };
}

describe('FlagWrong', () => {
    beforeEach(() => {
        vi.mocked(router.post).mockReset();
    });

    afterEach(async () => {
        cleanup();
        await settle();
    });

    it('keeps a half-written flag through Back and shows it on reopen', async () => {
        window.history.pushState({ page: 'plan' }, '');
        renderFlag();
        await openSheet();
        fireEvent.click(screen.getByRole('button', { name: 'wrong pace' }));
        fireEvent.change(screen.getByLabelText('anything to add?'), {
            target: { value: 'felt way off' },
        });

        window.history.back();
        await waitFor(() =>
            expect(screen.queryByRole('dialog')).not.toBeInTheDocument(),
        );
        await openSheet();

        expect(screen.getByLabelText('anything to add?')).toHaveValue(
            'felt way off',
        );
        expect(
            screen.getByRole('button', { name: 'wrong pace' }),
        ).toHaveAttribute('aria-pressed', 'true');
    });

    it('shows one icon-only control and no sheet', () => {
        renderFlag();

        const control = screen.getByRole('button', { name: 'flag this day' });

        expect(control).toHaveAttribute('title', 'flag this day');
        expect(control).toHaveTextContent('');
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });

    it('renders nothing for the demo account', () => {
        const { container } = renderFlag({ isDemo: true });

        expect(container).toBeEmptyDOMElement();
    });

    it('loads the sheet only once the icon is tapped', async () => {
        renderFlag();

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

        expect(await openSheet()).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'wrong pace' }),
        ).toBeInTheDocument();
    });

    it('posts the chosen reason, then takes the control away', async () => {
        renderFlag();
        await openSheet();

        fireEvent.click(screen.getByRole('button', { name: 'too hard' }));
        fireEvent.click(screen.getByRole('button', { name: 'send' }));

        expect(router.post).toHaveBeenCalledWith(
            '/feedback',
            expect.objectContaining({ subject_id: 12, reason: 'too_hard' }),
            expect.objectContaining({ preserveScroll: true }),
        );

        act(() => lastPostOptions().onSuccess?.());

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'flag this day' }),
        ).toBeNull();
        expect(screen.queryByLabelText('flagged')).toBeNull();
    });

    it('closes the sheet on never mind without posting', async () => {
        renderFlag();
        await openSheet();

        fireEvent.click(screen.getByText('never mind'));

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('draws small on an eyebrow line while keeping its 44px target', () => {
        renderFlag({ compact: true });

        const control = screen.getByRole('button', { name: 'flag this day' });

        expect(control).toHaveClass('size-5');
        expect(control).toHaveClass('before:-inset-3');
        expect(control).not.toHaveClass('size-11');
    });

    it('renders nothing when the server says it is already flagged', () => {
        const { container } = renderFlag({ flagged: true });

        expect(container).toBeEmptyDOMElement();
    });
});
