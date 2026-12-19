import {
    act,
    fireEvent,
    render,
    renderHook,
    screen,
} from '@testing-library/react';
import { createElement, type ReactNode, useEffect, useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { useToast } from '@/hooks/useToast';
import { diagnoseFailedDownload } from '@/lib/downloadFailure';
import { reloadDocument } from '@/lib/reloadDocument';

import { lazyIsland, tapIsland } from './lazyIsland';

vi.mock('@/lib/reloadDocument', () => ({ reloadDocument: vi.fn() }));
vi.mock('@/lib/downloadFailure', () => ({ diagnoseFailedDownload: vi.fn() }));

const reload = vi.mocked(reloadDocument);
const diagnose = vi.mocked(diagnoseFailedDownload);

const offline = () =>
    new Error('Failed to fetch dynamically imported module: /x.js');

beforeEach(() => {
    reload.mockClear();
    diagnose.mockReset().mockResolvedValue('retry');
});

afterEach(() => {
    vi.restoreAllMocks();
});

const Arrived = ({ label = 'arrived' }: { label?: string }) =>
    createElement('p', null, label);

describe('lazyIsland', () => {
    const missing = ({
        failure,
        onRetry,
    }: {
        failure: string;
        onRetry: () => void;
    }): ReactNode =>
        createElement('button', { onClick: onRetry }, `missing: ${failure}`);
    const holding = createElement('p', null, 'holding');

    it('holds its fallback while the module is cold, then renders it', async () => {
        const Island = lazyIsland(() => Promise.resolve({ default: Arrived }));

        render(createElement(Island, { fallback: holding }));

        expect(screen.getByText('holding')).toBeInTheDocument();
        expect(await screen.findByText('arrived')).toBeInTheDocument();
        expect(screen.queryByText('holding')).not.toBeInTheDocument();
    });

    it('renders straight away once the module is preloaded', async () => {
        const load = vi.fn(() => Promise.resolve({ default: Arrived }));
        const Island = lazyIsland(load);

        Island.preload();
        await act(async () => {});
        render(createElement(Island, { fallback: holding }));

        expect(screen.getByText('arrived')).toBeInTheDocument();
        expect(load).toHaveBeenCalledOnce();
    });

    it('stays mounted when its props change', async () => {
        let mounts = 0;
        function Counted({ label }: { label: string }) {
            useEffect(() => {
                mounts += 1;
            }, []);

            return createElement('p', null, label);
        }
        const Island = lazyIsland(() => Promise.resolve({ default: Counted }));
        const { rerender } = render(createElement(Island, { label: 'first' }));
        await screen.findByText('first');

        rerender(createElement(Island, { label: 'second' }));

        expect(screen.getByText('second')).toBeInTheDocument();
        expect(mounts).toBe(1);
    });

    it('leaves the page up through failed downloads, then retries for real', async () => {
        const load = vi
            .fn()
            .mockRejectedValueOnce(offline())
            .mockRejectedValueOnce(offline())
            .mockResolvedValue({ default: Arrived });
        const Island = lazyIsland(load);
        render(createElement(Island, { fallback: holding, missing }));

        fireEvent.click(await screen.findByText('missing: retry'));
        expect(screen.getByText('holding')).toBeInTheDocument();
        fireEvent.click(await screen.findByText('missing: retry'));

        expect(await screen.findByText('arrived')).toBeInTheDocument();
        expect(load).toHaveBeenCalledTimes(3);
        expect(diagnose.mock.calls).toEqual([[1], [2]]);
        expect(reload).not.toHaveBeenCalled();
    });

    it('passes on that a deploy replaced the files', async () => {
        diagnose.mockResolvedValue('updated');
        const Island = lazyIsland(() => Promise.reject(offline()));

        render(createElement(Island, { missing }));

        expect(await screen.findByText('missing: updated')).toBeInTheDocument();
        expect(reload).not.toHaveBeenCalled();
    });

    it('leaves an extra out when it has nothing to stand in for it', async () => {
        const Island = lazyIsland(() => Promise.reject(offline()));

        const { container } = render(
            createElement(Island, { fallback: holding }),
        );

        await vi.waitFor(() => expect(container).toBeEmptyDOMElement());
    });

    it('still loads on first render after a failed preload', async () => {
        const load = vi
            .fn()
            .mockRejectedValueOnce(offline())
            .mockResolvedValue({ default: Arrived });
        const Island = lazyIsland(load);

        Island.preload();
        await act(async () => {});
        render(createElement(Island));

        expect(await screen.findByText('arrived')).toBeInTheDocument();
        expect(diagnose).not.toHaveBeenCalled();
    });

    it('shares one request between pieces that mount together', async () => {
        const load = vi.fn(() => Promise.resolve({ default: Arrived }));
        const Island = lazyIsland(load);

        render(
            createElement(
                'div',
                null,
                createElement(Island),
                createElement(Island),
            ),
        );

        expect(await screen.findAllByText('arrived')).toHaveLength(2);
        expect(load).toHaveBeenCalledOnce();
    });
});

describe('tapIsland', () => {
    function page(load: () => Promise<{ default: typeof Arrived }>) {
        const Sheet = tapIsland(load);

        return function Page() {
            const [open, setOpen] = useState(false);

            return createElement(
                'main',
                null,
                createElement('input', { 'aria-label': 'note' }),
                createElement(
                    'button',
                    { onClick: () => setOpen(true) },
                    open ? 'opening' : 'open',
                ),
                createElement(Sheet, {
                    asked: open,
                    onDownloadFailed: () => setOpen(false),
                }),
            );
        };
    }

    it('downloads nothing until it is asked for', () => {
        const load = vi.fn(() => Promise.resolve({ default: Arrived }));

        render(createElement(page(load)));

        expect(load).not.toHaveBeenCalled();
    });

    it('survives a first and a second failed download, and opens on the retry that works', async () => {
        const load = vi
            .fn()
            .mockRejectedValueOnce(offline())
            .mockRejectedValueOnce(offline())
            .mockResolvedValue({ default: Arrived });
        const { result: toast } = renderHook(() => useToast());
        render(createElement(page(load)));
        fireEvent.change(screen.getByLabelText('note'), {
            target: { value: 'half typed' },
        });

        for (const tap of [1, 2]) {
            fireEvent.click(screen.getByText('open'));
            expect(await screen.findByText('open')).toBeInTheDocument();
            expect(load).toHaveBeenCalledTimes(tap);
            expect(toast.current).toMatchObject({
                message:
                    "couldn't open that. check your connection, then tap it again.",
                action: undefined,
            });
        }
        fireEvent.click(screen.getByText('open'));

        expect(await screen.findByText('arrived')).toBeInTheDocument();
        expect(toast.current).toBeNull();
        expect(screen.getByLabelText('note')).toHaveValue('half typed');
        expect(reload).not.toHaveBeenCalled();
    });

    it.each([
        ['updated', 'temari just updated. reload to open that.'],
        ['reload', "couldn't open that. try a reload."],
    ] as const)(
        'offers the reload and leaves it to the runner when the failure is %s',
        async (failure, message) => {
            diagnose.mockResolvedValue(failure);
            const { result: toast } = renderHook(() => useToast());
            render(createElement(page(() => Promise.reject(offline()))));

            fireEvent.click(screen.getByText('open'));
            await vi.waitFor(() =>
                expect(toast.current?.message).toBe(message),
            );
            expect(reload).not.toHaveBeenCalled();

            act(() => toast.current?.action?.onPress());
            expect(reload).toHaveBeenCalledOnce();
        },
    );

    it('says nothing when the runner has left before the download fails', async () => {
        let fail: (error: Error) => void = () => undefined;
        const { result: toast } = renderHook(() => useToast());
        const before = toast.current;
        const { unmount } = render(
            createElement(
                page(
                    () =>
                        new Promise((_, reject) => {
                            fail = reject;
                        }),
                ),
            ),
        );
        fireEvent.click(screen.getByText('open'));

        unmount();
        await act(() => {
            fail(offline());

            return Promise.resolve();
        });

        expect(toast.current).toBe(before);
    });
});
