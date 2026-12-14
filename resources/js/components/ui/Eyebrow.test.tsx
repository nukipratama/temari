import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { labelText } from '@/test/labelText';

import Eyebrow from './Eyebrow';

describe('Eyebrow', () => {
    it.each([
        ['micro', 'text-eyebrow-micro'],
        ['small', 'text-eyebrow-small'],
        ['hero', 'text-eyebrow-hero'],
    ] as const)(
        'renders token="%s" as a sans section label',
        (token, expected) => {
            render(<Eyebrow token={token}>Token {token}</Eyebrow>);
            const el = screen.getByText(`Token ${token}`);
            expect(el).toHaveClass(expected);
            expect(el.className).not.toContain('text-label-');
        },
    );

    it.each([
        ['micro', 'text-label-micro'],
        ['small', 'text-label-small'],
        ['hero', 'text-label-hero'],
    ] as const)(
        'renders kind="caption" token="%s" as a mono caps caption',
        (token, expected) => {
            render(
                <Eyebrow kind="caption" token={token}>
                    Caption {token}
                </Eyebrow>,
            );
            const el = screen.getByText(`Caption ${token}`);
            expect(el).toHaveClass(expected);
            expect(el.className).not.toContain('text-eyebrow-');
        },
    );

    it('sets digits in mono inside a section label', () => {
        const { container } = render(
            <Eyebrow token="small">Season · week 4 of 13</Eyebrow>,
        );

        expect(
            Array.from(container.querySelectorAll('.font-mono')).map(
                (el) => el.textContent,
            ),
        ).toEqual(['4', '13']);
    });

    it('leaves a caption as plain text, since the caption face is already mono', () => {
        const { container } = render(
            <Eyebrow kind="caption" token="micro">
                Week 4
            </Eyebrow>,
        );

        expect(container.querySelector('.font-mono')).toBeNull();
        expect(screen.getByText('Week 4')).toBeInTheDocument();
    });

    it.each(['div', 'span', 'h3', 'dt', 'footer'] as const)(
        'renders as="%s"',
        (tag) => {
            render(
                <Eyebrow token="micro" as={tag}>
                    Label {tag}
                </Eyebrow>,
            );
            expect(screen.getByText(labelText(`Label ${tag}`)).tagName).toBe(
                tag.toUpperCase(),
            );
        },
    );

    it('defaults to a div when as is unset', () => {
        render(<Eyebrow token="micro">Label</Eyebrow>);
        expect(screen.getByText('Label').tagName).toBe('DIV');
    });

    it.each([
        ['ink-2', 'text-text-2'],
        ['ink-3', 'text-text-3'],
        ['horizon', 'text-horizon'],
        ['horizon-ink', 'text-horizon-ink'],
    ] as const)('renders tone="%s"', (tone, expected) => {
        render(
            <Eyebrow token="micro" tone={tone}>
                Tone {tone}
            </Eyebrow>,
        );
        expect(screen.getByText(labelText(`Tone ${tone}`))).toHaveClass(
            expected,
        );
    });

    it('omits a color class when tone is unset, so className can supply a one-off color', () => {
        render(
            <Eyebrow token="micro" className="text-cream/60">
                Custom color
            </Eyebrow>,
        );
        const el = screen.getByText('Custom color');
        expect(el.className).toContain('text-cream/60');
        expect(el.className).not.toMatch(/text-foreground|text-horizon(?!\/)/);
    });

    it('lets className override the token size via tailwind-merge', () => {
        render(
            <Eyebrow
                token="micro"
                tone="ink-2"
                className="text-[0.7rem] tracking-[0.14em] font-normal"
            >
                Overridden
            </Eyebrow>,
        );
        const el = screen.getByText('Overridden');
        expect(el.className).toContain('text-[0.7rem]');
        expect(el.className).not.toContain('text-eyebrow-micro');
    });
});
