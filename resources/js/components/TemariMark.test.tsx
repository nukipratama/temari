import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { defined } from '@/test/defined';

import TemariMark, { MARK_ARCS } from './TemariMark';

function arcsOf(container: HTMLElement): SVGPathElement[] {
    return Array.from(container.querySelectorAll('path'));
}

describe('TemariMark', () => {
    it('draws two nested open arcs, the outer one on horizon', () => {
        const { container } = render(<TemariMark />);
        const [outer, inner] = arcsOf(container);

        expect(arcsOf(container)).toHaveLength(2);
        expect(defined(outer).getAttribute('stroke')).toBe(
            'var(--color-horizon)',
        );
        expect(defined(inner).getAttribute('stroke')).toBe(
            'var(--color-foreground)',
        );
        expect(container.querySelector('g')?.getAttribute('fill')).toBe('none');
    });

    it('draws the shared arc geometry the share-card prints also use', () => {
        const { container } = render(<TemariMark />);
        const [outer, inner] = arcsOf(container);

        expect(defined(outer).getAttribute('d')).toBe(MARK_ARCS.outer);
        expect(defined(inner).getAttribute('d')).toBe(MARK_ARCS.inner);
    });

    it('sizes both axes from one prop', () => {
        const { container } = render(<TemariMark size={56} />);
        const svg = container.querySelector('svg');

        expect(svg?.getAttribute('width')).toBe('56');
        expect(svg?.getAttribute('height')).toBe('56');
    });

    it('recolours only the inner arc unless told otherwise', () => {
        const { container } = render(<TemariMark color="var(--color-cream)" />);
        const [outer, inner] = arcsOf(container);

        expect(defined(outer).getAttribute('stroke')).toBe(
            'var(--color-horizon)',
        );
        expect(defined(inner).getAttribute('stroke')).toBe(
            'var(--color-cream)',
        );
    });

    it('draws in one color where lime would not show', () => {
        const { container } = render(
            <TemariMark color="currentColor" outerColor="var(--color-sky)" />,
        );
        const [outer, inner] = arcsOf(container);

        expect(defined(outer).getAttribute('stroke')).toBe('var(--color-sky)');
        expect(defined(inner).getAttribute('stroke')).toBe('currentColor');
    });

    it('is decorative, so it carries no accessible name', () => {
        const { container } = render(<TemariMark />);

        expect(container.querySelector('svg')).toHaveAttribute('aria-hidden');
    });
});
