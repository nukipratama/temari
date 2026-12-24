import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import ConnectPanel from './ConnectPanel';

function panel(demoLoginEnabled: boolean, demoPending = false) {
    return (
        <ConnectPanel
            title="start with your history"
            text="sign in through Strava."
            authStravaUrl="/auth/strava/redirect"
            demoLoginEnabled={demoLoginEnabled}
            onSubmitDemo={vi.fn()}
            demoPending={demoPending}
        />
    );
}

describe('ConnectPanel', () => {
    it('links to Strava, with the trust line leading to the privacy page', () => {
        render(panel(false));

        expect(
            screen.getByRole('link', { name: 'connect with Strava' }),
        ).toHaveAttribute('href', '/auth/strava/redirect');
        expect(
            screen.getByRole('link', {
                name: 'read-only · no ads · delete anytime',
            }),
        ).toHaveAttribute('href', '/privacy');
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('holds the demo button while a demo sign-in is on its way', () => {
        render(panel(true, true));

        expect(
            screen.getByRole('button', { name: 'try the demo' }),
        ).toBeDisabled();
    });
});
