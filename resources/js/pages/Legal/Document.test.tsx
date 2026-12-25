import { render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { makeUser, setMockPage } from '@/test/setup';

import LegalDocument from './Document';

const SECTIONS = [
    {
        heading: 'what is stored',
        paragraphs: ['Your name and your Strava athlete id.'],
    },
    {
        id: 'notes',
        heading: 'how temari writes your notes',
        paragraphs: ['Each note is written once and stored.'],
    },
    {
        heading: 'cutting access from Strava',
        paragraphs: [
            'Revoke at https://www.strava.com/settings/apps at any time.',
        ],
    },
];

function renderDocument(overrides = {}) {
    return render(
        <LegalDocument
            slug="privacy"
            title="privacy policy"
            updated="13 aug 2026"
            intro="What is held, and what leaves the server."
            summary={[
                'Only you see your runs.',
                'No ads, no trackers.',
                'Delete your account from Settings anytime.',
            ]}
            sections={SECTIONS}
            {...overrides}
        />,
    );
}

afterEach(() => {
    window.location.hash = '';
    vi.restoreAllMocks();
});

describe('Legal/Document', () => {
    it('renders the title, the date and every section', () => {
        renderDocument();

        expect(
            screen.getByRole('heading', { level: 1, name: 'privacy policy' }),
        ).toBeInTheDocument();
        expect(screen.getByText('updated 13 aug 2026')).toBeInTheDocument();
        expect(
            screen.getByRole('heading', { level: 2, name: 'what is stored' }),
        ).toBeInTheDocument();
        expect(
            screen.getByText('Your name and your Strava athlete id.'),
        ).toBeInTheDocument();
    });

    it('titles the page with exactly one h1', () => {
        renderDocument();

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    });

    it('opens with the short version before the full sections', () => {
        renderDocument();

        const summary = screen.getByRole('region', {
            name: 'the short version',
        });
        expect(summary).toHaveTextContent('Only you see your runs.');
        expect(summary).toHaveTextContent('No ads, no trackers.');
    });

    it('folds every section until it is tapped', () => {
        renderDocument();

        for (const section of SECTIONS) {
            expect(
                screen.getByText(section.heading).closest('details'),
            ).not.toHaveAttribute('open');
        }
    });

    it('opens the section the address points at, so the old AI-use link lands on it', () => {
        window.location.hash = '#notes';
        const scrolled = vi.spyOn(Element.prototype, 'scrollIntoView');
        renderDocument();

        expect(
            screen.getByText('how temari writes your notes').closest('details'),
        ).toHaveAttribute('open');
        expect(
            screen.getByText('what is stored').closest('details'),
        ).not.toHaveAttribute('open');
        expect(scrolled).toHaveBeenCalledOnce();
    });

    it.each([
        ['terms', '/settings', 'Settings'],
        ['privacy', '/settings', 'Settings'],
        ['training-disclaimer', '/plan', 'Plan'],
    ])('leads a signed-in reader of %s back to %s', (slug, href, label) => {
        setMockPage({ auth: { user: makeUser() } });
        renderDocument({ slug });

        expect(
            screen.getByRole('link', { name: `Back to ${label}` }),
        ).toHaveAttribute('href', href);
    });

    it('leads a signed-out reader back to login', () => {
        setMockPage({ auth: { user: null } });
        renderDocument();

        expect(
            screen.getByRole('link', { name: 'Back to Login' }),
        ).toHaveAttribute('href', '/login');
    });

    it('turns a bare URL in the copy into a link', () => {
        renderDocument();

        const link = screen.getByRole('link', {
            name: 'https://www.strava.com/settings/apps',
        });
        expect(link).toHaveAttribute(
            'href',
            'https://www.strava.com/settings/apps',
        );
        expect(link).toHaveAttribute('rel', 'noreferrer noopener');
    });

    it('leaves the punctuation after a URL out of the link', () => {
        renderDocument({
            sections: [
                {
                    heading: 'ending it',
                    paragraphs: [
                        'Go to https://www.strava.com/settings/apps, then.',
                    ],
                },
            ],
        });

        expect(
            screen.getByRole('link', {
                name: 'https://www.strava.com/settings/apps',
            }),
        ).toHaveAttribute('href', 'https://www.strava.com/settings/apps');
    });

    it('links to the other documents but not to itself', () => {
        renderDocument();

        const nav = screen.getByRole('navigation', {
            name: 'Other documents',
        });
        expect(nav).toHaveTextContent('terms of use');
        expect(nav).not.toHaveTextContent('AI');
        expect(nav).toHaveTextContent('training disclaimer');
        expect(nav).not.toHaveTextContent('privacy policy');
    });

    it('drops the self-link for whichever document is showing', () => {
        renderDocument({ slug: 'terms', title: 'terms of use' });

        const nav = screen.getByRole('navigation', {
            name: 'Other documents',
        });
        expect(nav).toHaveTextContent('privacy policy');
        expect(nav).not.toHaveTextContent('terms of use');
    });
});
