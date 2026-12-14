import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import DataUseList from './DataUseList';

const STRAVA =
    'Temari reads your Strava activities to build your dashboard, your cards, and the notes it writes about your running. Your activity data is only ever shown back to you: no other account can see it.';
const AI =
    'To write those notes, your run stats go to a third-party AI service and come back as text. It reads them only to write the note: neither Temari nor that service trains any AI model on your data.';
const DELETION =
    'Delete your account from Settings and your runs, cards and notes go with it, and your Strava connection is unlinked. The privacy policy spells out the details.';
const INTERVALS_ICU =
    "You connected intervals.icu, so today's planned run goes to your intervals.icu calendar, and from there to your watch app. Disconnect it in Settings and Temari stops sending it.";

describe('DataUseList', () => {
    it('shows a one-line summary for each data-use point, with the server text held back', () => {
        render(<DataUseList points={[STRAVA, AI, DELETION]} />);

        expect(
            screen.getByText(
                /temari reads your Strava runs, and only you can see them\./,
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                /your run stats go to a third-party AI service, and neither it nor temari trains on them\./,
            ),
        ).toBeInTheDocument();
        expect(
            screen.getByText(
                /delete your account and your runs, cards and notes go with it\./,
            ),
        ).toBeInTheDocument();
        expect(screen.getAllByRole('listitem')).toHaveLength(3);
        expect(
            screen.getAllByRole('button', { name: 'learn more' }),
        ).toHaveLength(3);
        for (const point of [STRAVA, AI, DELETION]) {
            expect(screen.queryByText(point)).toBeNull();
        }
    });

    it.each([
        ['Strava', STRAVA],
        ['AI', AI],
        ['deletion', DELETION],
    ])(
        'reveals the exact server text of the %s point on learn more, and hides it again',
        (_name, point) => {
            render(<DataUseList points={[STRAVA, AI, DELETION]} />);
            const index = [STRAVA, AI, DELETION].indexOf(point);
            const toggle = screen.getAllByRole('button', {
                name: 'learn more',
            })[index] as HTMLElement;

            expect(toggle).toHaveAttribute('aria-expanded', 'false');

            fireEvent.click(toggle);

            expect(screen.getByText(point)).toBeInTheDocument();
            expect(toggle).toHaveAccessibleName('less');
            expect(toggle).toHaveAttribute('aria-expanded', 'true');

            fireEvent.click(toggle);

            expect(screen.queryByText(point)).toBeNull();
        },
    );

    it('leaves a point it has no summary for as the server wrote it', () => {
        render(<DataUseList points={[STRAVA, INTERVALS_ICU]} />);

        expect(screen.getByText(INTERVALS_ICU)).toBeInTheDocument();
        expect(
            screen.getAllByRole('button', { name: 'learn more' }),
        ).toHaveLength(1);
    });
});
