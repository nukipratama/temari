import { act, fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import FoldCard from './FoldCard';

describe('FoldCard', () => {
    it('names the row by its title and detail, closed until tapped', () => {
        render(
            <FoldCard title="Map and weather" detail="27°C">
                <p>the map</p>
            </FoldCard>,
        );

        const toggle = screen.getByRole('button', {
            name: 'Map and weather 27°C',
        });
        expect(
            screen.getByRole('heading', { level: 2, name: /Map and weather/ }),
        ).toContainElement(toggle);
        expect(toggle).toHaveAttribute('aria-expanded', 'false');
        expect(screen.queryByText('the map')).not.toBeInTheDocument();

        fireEvent.click(toggle);

        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByText('the map')).toBeVisible();
    });

    it('keeps what was typed in the body when the row is closed and opened again', () => {
        render(
            <FoldCard title="ask">
                <input aria-label="question" />
            </FoldCard>,
        );
        const toggle = screen.getByRole('button');

        fireEvent.click(toggle);
        fireEvent.change(screen.getByLabelText('question'), {
            target: { value: 'why so slow' },
        });
        fireEvent.click(toggle);
        expect(screen.getByLabelText('question')).not.toBeVisible();
        fireEvent.click(toggle);

        expect(screen.getByLabelText('question')).toHaveValue('why so slow');
    });

    it('keeps a findable body on the page while closed, and opens when the browser finds it', () => {
        render(
            <FoldCard title="Vitals" findable>
                <p>decoupling</p>
            </FoldCard>,
        );

        const body = screen.getByText('decoupling');
        expect(body).not.toBeVisible();

        act(() => {
            body.closest('[hidden]')?.dispatchEvent(new Event('beforematch'));
        });

        expect(screen.getByRole('button')).toHaveAttribute(
            'aria-expanded',
            'true',
        );
        expect(body).toBeVisible();
    });

    it('opens on arrival when asked to, and still closes', () => {
        render(
            <FoldCard title="recap" defaultOpen>
                <p>the story</p>
            </FoldCard>,
        );
        expect(screen.getByText('the story')).toBeVisible();

        fireEvent.click(screen.getByRole('button'));

        expect(screen.getByText('the story')).not.toBeVisible();
    });

    it('sets a voice title in the voice style and a lime row in dark text', () => {
        const { rerender } = render(
            <FoldCard title="it stayed easy" voice>
                body
            </FoldCard>,
        );
        expect(screen.getByText('it stayed easy')).toHaveClass('type-voice');

        rerender(
            <FoldCard title="33 sec/km faster" tone="horizon">
                body
            </FoldCard>,
        );
        expect(screen.getByText('33 sec/km faster')).toHaveClass('type-title');
        expect(screen.getByRole('button')).toHaveClass(
            'bg-horizon',
            'text-sky',
        );
    });
});
