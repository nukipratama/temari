import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { reloadDocument } from '@/lib/reloadDocument';

import DownloadNotice from './DownloadNotice';

vi.mock('@/lib/reloadDocument', () => ({ reloadDocument: vi.fn() }));

afterEach(() => {
    vi.mocked(reloadDocument).mockClear();
});

describe('DownloadNotice', () => {
    it('names the missing piece and tries again without a reload', () => {
        const onRetry = vi.fn();
        render(
            <DownloadNotice what="the map" failure="retry" onRetry={onRetry} />,
        );

        expect(screen.getByRole('status')).toHaveTextContent(
            "the map didn't load.",
        );
        fireEvent.click(screen.getByRole('button', { name: 'try again' }));

        expect(onRetry).toHaveBeenCalledOnce();
        expect(reloadDocument).not.toHaveBeenCalled();
    });

    it.each([
        ['updated', 'temari just updated. reload to see the map.'],
        ['reload', "the map didn't load."],
    ] as const)('offers a reload when the failure is %s', (failure, text) => {
        const onRetry = vi.fn();
        render(
            <DownloadNotice
                what="the map"
                failure={failure}
                onRetry={onRetry}
            />,
        );

        expect(screen.getByText(text)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'reload' }));

        expect(reloadDocument).toHaveBeenCalledOnce();
        expect(onRetry).not.toHaveBeenCalled();
    });

    it('drops the panel when it stands in for a control', () => {
        const { container } = render(
            <DownloadNotice
                what="the distances"
                failure="retry"
                onRetry={vi.fn()}
                inline
            />,
        );

        expect(container.firstElementChild).not.toHaveClass('bg-muted');
    });
});
