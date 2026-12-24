import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';

import { defined } from '@/test/defined';
import { formMock, setMockPage } from '@/test/setup';

import Login from './Login';

const DATA_USE = {
    headline: 'Your data',
    points: ['Temari reads your Strava activities.', 'Delete it and it goes.'],
};

const DISCLAIMER = {
    headline: 'Training guidance, not medical advice',
    text: 'These numbers are training guidance, not medical advice.',
};

const stravaLinks = () =>
    screen.getAllByRole('link', { name: 'connect with Strava' });

describe('Login', () => {
    it('asks for Strava under the opening and again at the end, with the given URL', () => {
        render(<Login authStravaUrl="/auth/strava/redirect" />);

        expect(stravaLinks()).toHaveLength(2);
        stravaLinks().forEach((link) =>
            expect(link).toHaveAttribute('href', '/auth/strava/redirect'),
        );
    });

    it('appends the deep-link ?from to every Strava CTA when present', () => {
        render(
            <Login
                authStravaUrl="/auth/strava/redirect"
                from="/activities/5?tab=splits"
            />,
        );

        stravaLinks().forEach((link) =>
            expect(link).toHaveAttribute(
                'href',
                '/auth/strava/redirect?from=' +
                    encodeURIComponent('/activities/5?tab=splits'),
            ),
        );
    });

    it('titles the page with exactly one h1 and leaves the main landmark to BareShell', () => {
        render(<Login authStravaUrl="/x" />);

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
        expect(
            screen.getByRole('heading', { level: 1, name: 'you vs past you.' }),
        ).toBeInTheDocument();
        expect(screen.queryByRole('main')).not.toBeInTheDocument();
    });

    it('hides the demo button where the demo is turned off', () => {
        render(<Login authStravaUrl="/x" />);

        expect(screen.queryByText('try the demo')).not.toBeInTheDocument();
    });

    it('signs in to the demo from its button', async () => {
        setMockPage({ demoLoginEnabled: true });
        render(<Login authStravaUrl="/x" />);

        await userEvent.click(
            defined(screen.getAllByRole('button', { name: 'try the demo' })[0]),
        );

        expect(formMock.post).toHaveBeenCalledWith('/auth/demo');
    });

    it('lets a stranger read the legal pages before connecting anything', () => {
        render(<Login authStravaUrl="/x" />);

        const nav = within(screen.getByRole('navigation', { name: 'Legal' }));
        expect(
            nav.getAllByRole('link').map((link) => link.getAttribute('href')),
        ).toEqual(['/terms', '/privacy', '/training-disclaimer']);
    });

    it("folds the server's data-use and disclaimer copy behind one row", async () => {
        render(
            <Login
                authStravaUrl="/x"
                dataUse={DATA_USE}
                trainingDisclaimer={DISCLAIMER}
            />,
        );

        await userEvent.click(
            await screen.findByRole('button', { name: /^your data/ }),
        );

        DATA_USE.points.forEach((point) =>
            expect(screen.getByText(point)).toBeVisible(),
        );
        expect(screen.getByText(DISCLAIMER.text)).toBeVisible();
    });

    it('still shows the data-use copy when the late part cannot download', async () => {
        vi.resetModules();
        vi.doMock('@/components/landing/LandingDetails', () => {
            throw new Error('offline');
        });
        const { default: FreshLogin } = await import('./Login');
        render(
            <FreshLogin
                authStravaUrl="/x"
                dataUse={DATA_USE}
                trainingDisclaimer={DISCLAIMER}
            />,
        );

        expect(await screen.findByText(DISCLAIMER.text)).toBeVisible();
        vi.doUnmock('@/components/landing/LandingDetails');
    });
});
