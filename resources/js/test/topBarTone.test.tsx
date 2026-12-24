import { cleanup, render, screen } from '@testing-library/react';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';

import EffortHero from '@/components/temari/EffortHero';
import AppShell from '@/layouts/AppShell';
import { EFFORT_BLOCK_CLASS, type HeroTone } from '@/lib/effort';
import { makeUser, setMockPage } from '@/test/setup';

const css = readFileSync(
    path.resolve(__dirname, '../../css/app.css'),
    'utf8',
).replaceAll(/\/\*[\s\S]*?\*\//g, '');

type Colors = Partial<Record<string, string>>;

const rules = [...css.matchAll(/(\.top-bar[^{}]*)\{([^{}]*)\}/g)].map(
    ([, selector = '', body = '']) => ({
        selector: selector.trim(),
        values: Object.fromEntries(
            [...body.matchAll(/(--bar-[\w-]+):\s*var\(([^)]+)\)/g)].map(
                ([, name, value]) => [name, value],
            ),
        ) as Colors,
    }),
);

/** The bar's colors as the stylesheet's own selectors resolve them below 900px. */
function barColors(): Colors {
    const bar = screen.getByTestId('mobile-top-bar');
    return rules
        .filter(({ selector }) => bar.matches(selector))
        .reduce<Colors>((colors, { values }) => ({ ...colors, ...values }), {});
}

const PLAIN = {
    '--bar-ink': '--color-foreground',
    '--bar-mark': '--color-horizon',
    '--bar-focus': '--color-ring',
    '--bar-badge': '--color-ember-deep',
    '--bar-badge-ink': '--color-cream',
    '--bar-avatar': '--color-horizon',
    '--bar-avatar-ink': '--color-sky',
};

function renderShell(tone: HeroTone | null, hidden = false) {
    setMockPage({ auth: { user: makeUser() }, flash: {} }, '/', 'Home');
    render(
        <AppShell>
            <div hidden={hidden}>
                {tone && (
                    <div className="page-hero">
                        <EffortHero tone={tone} />
                    </div>
                )}
            </div>
        </AppShell>,
    );
}

describe('the top bar on a colored block', () => {
    afterEach(cleanup);

    it.each(Object.keys(EFFORT_BLOCK_CLASS) as HeroTone[])(
        "takes the %s block's own text color, focus ring included",
        (tone) => {
            renderShell(tone);
            const ink = /text-(\w+)/.exec(EFFORT_BLOCK_CLASS[tone])?.[1];

            expect(barColors()).toMatchObject({
                '--bar-ink': `--color-${ink}`,
                '--bar-focus': `--color-${ink}`,
                '--bar-mark': ink === 'sky' ? '--color-sky' : '--color-horizon',
            });
        },
    );

    it('turns the unread badge light on the red block', () => {
        renderShell('hard');

        expect(barColors()).toMatchObject({
            '--bar-badge': '--color-cream',
            '--bar-badge-ink': '--color-ember-deep',
        });
    });

    it('turns the avatar dark on the lime block', () => {
        renderShell('race');

        expect(barColors()).toMatchObject({
            '--bar-avatar': '--color-sky',
            '--bar-avatar-ink': '--color-horizon',
        });
    });

    it('keeps the page color on a page without a block', () => {
        renderShell(null);

        expect(barColors()).toEqual(PLAIN);
    });

    it('ignores the block of a page its loading skeleton stands in for', () => {
        renderShell('easy', true);

        expect(barColors()).toEqual(PLAIN);
    });

    it('keeps the page color when a banner sits between the bar and the block', () => {
        renderShell('easy');
        screen.getByRole('main').before(document.createElement('div'));

        expect(barColors()).toEqual(PLAIN);
    });
});
