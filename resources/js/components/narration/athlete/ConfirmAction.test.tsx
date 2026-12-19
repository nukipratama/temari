import { act, fireEvent, render, screen } from '@testing-library/react';
import { RefreshCw } from 'lucide-react';
import { describe, expect, it } from 'vitest';

import { defined } from '@/test/defined';
import { formMock } from '@/test/setup';

import ConfirmAction from './ConfirmAction';

function renderAction(
    overrides: Partial<Parameters<typeof ConfirmAction>[0]> = {},
) {
    return render(
        <ConfirmAction
            label="retry all failed"
            icon={RefreshCw}
            question="re-arm every failed block."
            action="/devtools/narration/athletes/7/retry-failed"
            {...overrides}
        />,
    );
}

function confirm() {
    fireEvent.click(screen.getByRole('button', { name: /retry all failed/i }));
    fireEvent.click(screen.getByRole('button', { name: 'confirm' }));
}

interface PostOptions {
    onSuccess: () => void;
    onError: (errors: Record<string, string>) => void;
    onHttpException: (response: { status: number }) => boolean;
    onNetworkError: (error: Error) => boolean;
}

function postOptions(): PostOptions {
    return defined(formMock.post.mock.lastCall)[1] as PostOptions;
}

describe('ConfirmAction', () => {
    it('posts nothing until the confirm step is answered', () => {
        renderAction();

        fireEvent.click(
            screen.getByRole('button', { name: /retry all failed/i }),
        );

        expect(
            screen.getByText('re-arm every failed block.'),
        ).toBeInTheDocument();
        expect(formMock.post).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'confirm' }));

        expect(formMock.post).toHaveBeenCalledWith(
            '/devtools/narration/athletes/7/retry-failed',
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('closes the confirm step once the post succeeds', () => {
        renderAction();
        confirm();

        act(() => postOptions().onSuccess());

        expect(
            screen.queryByRole('button', { name: 'confirm' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: /retry all failed/i }),
        ).toBeInTheDocument();
    });

    it('keeps the confirm step open and names the status when the server fails', () => {
        renderAction();
        confirm();

        let handled: boolean | undefined;
        act(() => {
            handled = postOptions().onHttpException({ status: 500 });
        });

        expect(handled).toBe(false);
        expect(screen.getByRole('alert')).toHaveTextContent(
            'that did not go through: the server answered 500. try again.',
        );
        expect(
            screen.getByRole('button', { name: 'confirm' }),
        ).toBeInTheDocument();
    });

    it('shows the first validation message in place', () => {
        renderAction();
        confirm();

        act(() =>
            postOptions().onError({
                analysis_id: 'the selected analysis id is invalid.',
            }),
        );

        expect(screen.getByRole('alert')).toHaveTextContent(
            'that did not go through: the selected analysis id is invalid.',
        );
    });

    it('says the server was unreachable on a network error', () => {
        renderAction();
        confirm();

        let handled: boolean | undefined;
        act(() => {
            handled = postOptions().onNetworkError(new Error('offline'));
        });

        expect(handled).toBe(false);
        expect(screen.getByRole('alert')).toHaveTextContent(
            'that did not go through: the server could not be reached. try again.',
        );
    });

    it('clears the failure when the confirm step is armed again', () => {
        renderAction();
        confirm();
        act(() => {
            postOptions().onHttpException({ status: 500 });
        });

        fireEvent.click(screen.getByRole('button', { name: 'cancel' }));
        fireEvent.click(
            screen.getByRole('button', { name: /retry all failed/i }),
        );

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('disarms on cancel', () => {
        renderAction();

        fireEvent.click(
            screen.getByRole('button', { name: /retry all failed/i }),
        );
        fireEvent.click(screen.getByRole('button', { name: 'cancel' }));

        expect(
            screen.queryByRole('button', { name: 'confirm' }),
        ).not.toBeInTheDocument();
        expect(formMock.post).not.toHaveBeenCalled();
    });

    it('hides the trigger entirely and says why when the action cannot run', () => {
        renderAction({ disabledReason: 'budget spent for today.' });

        expect(screen.queryByRole('button')).not.toBeInTheDocument();
        expect(screen.getByText('budget spent for today.')).toBeInTheDocument();
    });
});
