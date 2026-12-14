import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

import { cn } from './cn';

describe('cn', () => {
    it('joins truthy class names with spaces', () => {
        expect(cn('a', 'b', 'c')).toBe('a b c');
    });

    it('filters out falsy values', () => {
        expect(cn('a', false, 'b', null, undefined, 'c')).toBe('a b c');
    });

    it('returns empty string when all inputs are falsy', () => {
        expect(cn(false, null, undefined)).toBe('');
    });

    it('handles a single class', () => {
        expect(cn('only')).toBe('only');
    });

    it('merges conflicting tailwind utilities so the last one wins', () => {
        expect(cn('px-2', 'px-4')).toBe('px-4');
        expect(cn('text-sm', false, 'text-lg')).toBe('text-lg');
    });

    it('keeps a label-tier utility alongside a text color', () => {
        // text-label-* bundle no color, so they must coexist with text-ink-*.
        expect(cn('text-label-small', 'text-text-2')).toBe(
            'text-label-small text-text-2',
        );
        expect(cn('text-label-micro', 'text-ink-on-sky')).toBe(
            'text-label-micro text-ink-on-sky',
        );
    });

    it('treats the label tiers as font sizes that override each other', () => {
        expect(cn('text-label-small', 'text-label-micro')).toBe(
            'text-label-micro',
        );
        expect(cn('text-label-small', 'text-lg')).toBe('text-lg');
    });

    it('keeps an eyebrow tier alongside a text color and overrides it by size', () => {
        expect(cn('text-eyebrow-small', 'text-text-2')).toBe(
            'text-eyebrow-small text-text-2',
        );
        expect(cn('text-eyebrow-small', 'text-eyebrow-micro')).toBe(
            'text-eyebrow-micro',
        );
        expect(cn('text-eyebrow-micro', 'text-lg')).toBe('text-lg');
    });

    it('keeps display/headline/quote/stat scale tokens alongside a text color', () => {
        // These also bundle no color (see StatTile's `lg` size, which combines
        // text-stat with a color).
        expect(cn('text-display-2xl', 'text-foreground')).toBe(
            'text-display-2xl text-foreground',
        );
        expect(cn('text-headline-sm', 'text-cream')).toBe(
            'text-headline-sm text-cream',
        );
        expect(cn('text-quote-lg', 'text-text-2')).toBe(
            'text-quote-lg text-text-2',
        );
        expect(cn('text-stat', 'text-cream')).toBe('text-stat text-cream');
    });

    it.each([
        ['text-stat-sm', 'text-foreground'],
        ['text-meta', 'text-text-3'],
        ['text-prose', 'text-text-2'],
    ])('keeps %s alongside %s', (size, color) => {
        expect(cn(size, color)).toBe(`${size} ${color}`);
    });

    it('registers every custom text utility and theme font-size token', () => {
        const css = readFileSync('resources/css/app.css', 'utf8').replace(
            /\/\*[\s\S]*?\*\//g,
            '',
        );
        const utilities = [...css.matchAll(/\.(text-[\w-]+)\s*\{/g)].map(
            ([, name]) => name,
        );
        const theme = [...css.matchAll(/@theme[^{]*\{([^}]+)\}/g)]
            .map(([, block]) => block)
            .join('\n');
        const tokens = [...theme.matchAll(/--(text-[\w-]+)\s*:/g)]
            .flatMap(([, name]) => name ?? [])
            .filter(
                (name) =>
                    !name.endsWith('--line-height') &&
                    !name.endsWith('--letter-spacing'),
            );

        expect(utilities.length).toBeGreaterThan(0);
        expect(tokens.length).toBeGreaterThan(0);
        for (const name of new Set([...utilities, ...tokens])) {
            expect(cn(name, 'text-foreground'), name).toBe(
                `${name} text-foreground`,
            );
            expect(cn(name, 'text-lg'), name).toBe('text-lg');
        }
    });
});

describe('container width utilities', () => {
    // These lost to CSS source order before being registered, so a caller's
    // narrower cap silently did nothing.
    it('lets a caller override the PageContainer column width', () => {
        expect(
            cn('min-[900px]:max-w-column', 'min-[900px]:max-w-[520px]'),
        ).toBe('min-[900px]:max-w-[520px]');
        expect(
            cn('min-[1280px]:max-w-column-wide', 'min-[1280px]:max-w-[520px]'),
        ).toBe('min-[1280px]:max-w-[520px]');
    });

    it('still resolves the named container widths against each other', () => {
        expect(cn('max-w-page', 'max-w-page-2xl')).toBe('max-w-page-2xl');
    });

    it('keeps a width at a different breakpoint', () => {
        expect(cn('max-w-column', 'min-[1280px]:max-w-column-wide')).toBe(
            'max-w-column min-[1280px]:max-w-column-wide',
        );
    });
});
