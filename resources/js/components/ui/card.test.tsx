import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { Card, type CardPadding } from './card';

describe('Card', () => {
    it('renders the default tone on the panel corner with no edge or shadow', () => {
        render(<Card>Body</Card>);
        const card = screen.getByText('Body');
        expect(card).toHaveAttribute('data-slot', 'card');
        expect(card).toHaveAttribute('data-tone', 'default');
        expect(card).toHaveClass('rounded-panel', 'bg-card', 'pad-card');
        expect(card.className).not.toMatch(/\b(border|shadow)/);
    });

    it('dashes the edge of an empty card', () => {
        render(<Card tone="empty">x</Card>);
        expect(screen.getByText('x')).toHaveClass(
            'border-dashed',
            'border-border-strong',
        );
    });

    it.each([
        ['panel', 'pad-panel'],
        ['card', 'pad-card'],
        ['hero', 'pad-hero'],
    ] satisfies [CardPadding, string][])(
        'maps padding %s onto the %s role',
        (padding, expected) => {
            render(<Card padding={padding}>x</Card>);
            expect(screen.getByText('x')).toHaveClass(expected);
        },
    );

    it('drops the padding role under padding="none"', () => {
        render(<Card padding="none">x</Card>);
        expect(screen.getByText('x').className).not.toMatch(/pad-/);
    });

    it('renders through the element passed as render', () => {
        render(
            <ul>
                <Card render={<li />}>x</Card>
            </ul>,
        );
        expect(screen.getByText('x').tagName).toBe('LI');
    });

    it('renders as a link when given an anchor', () => {
        render(
            <Card
                render={(props) => (
                    <a href="/race" {...props}>
                        {props.children}
                    </a>
                )}
            >
                go
            </Card>,
        );
        const link = screen.getByRole('link', { name: 'go' });
        expect(link).toHaveAttribute('href', '/race');
        expect(link).toHaveClass('bg-card');
    });

    it('lets a caller className win over the base classes', () => {
        render(<Card className="bg-popover custom-extra">x</Card>);
        const card = screen.getByText('x');
        expect(card).toHaveClass('bg-popover', 'custom-extra');
        expect(card).not.toHaveClass('bg-card');
    });
});
