import '@testing-library/jest-dom/vitest';
import { router } from '@inertiajs/react';
import { cleanup, configure } from '@testing-library/react';
import { createElement, useState, type ReactNode } from 'react';
import { afterEach, beforeEach, onTestFinished, vi } from 'vitest';

import { installOverlayHistory } from '@/hooks/useOverlayHistory';

configure({ asyncUtilTimeout: 3000 });

// Replace jsdom's matchMedia so every query defaults to "no match" — a plain
// desktop browser tab. Reduced motion is the exception: under it the count-up
// tween snaps to its target, which keeps time-based assertions deterministic and
// stops a frame firing after a test file's jsdom env is torn down. Tests that
// care override it per-file.
if (typeof window !== 'undefined') {
    window.matchMedia = (query: string) => ({
        matches: query.includes('prefers-reduced-motion'),
        media: query,
        onchange: null,
        addListener: vi.fn(),
        removeListener: vi.fn(),
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
        dispatchEvent: vi.fn(),
    });
}

const DEFAULT_PAGE_PROPS: Record<string, unknown> = {
    auth: { user: null },
    flash: { success: null, error: null, info: null },
    demoLoginEnabled: false,
    today: '2026-06-17',
};
const DEFAULT_URL = '/';
const DEFAULT_COMPONENT = 'Home';

// Global Inertia mock — real Link/Head/usePage need an app context that
// unit tests don't bootstrap. Tests override usePage props via
// `setMockPage()`; state resets between tests so files don't bleed.
let mockPageProps: Record<string, unknown> = { ...DEFAULT_PAGE_PROPS };
let mockUrl = DEFAULT_URL;
let mockComponent = DEFAULT_COMPONENT;

/**
 * `component` is the Inertia page name, exposed because `usePage().component`
 * is read in app code and tests may need to vary it.
 */
// Deferred props: unit tests render a page with its props supplied directly,
// so <Deferred> resolves its children by default. `setMockDeferred([...])`
// holds those keys back, letting a test assert the fallback skeleton instead.
let mockPendingDeferred = new Set<string>();

export function setMockDeferred(keys: string[]) {
    mockPendingDeferred = new Set(keys);
}

export function setMockPage(
    props: Record<string, unknown>,
    url = DEFAULT_URL,
    component = DEFAULT_COMPONENT,
) {
    mockPageProps = { ...DEFAULT_PAGE_PROPS, ...props };
    mockUrl = url;
    mockComponent = component;
}

// Global useForm() mock — a stable object (not a fresh literal per call) so a
// component test can hold `formMock` and assert `formMock.post` was called
// with the expected url/options, the same way `router.post` is assertable
// below. `processing`/`data`/`errors` are plain fields a test can set directly
// before rendering (e.g. `formMock.processing = true`); everything resets to
// its default between tests so files don't bleed into each other.
const FORM_MOCK_DEFAULTS = {
    data: {} as Record<string, unknown>,
    errors: {} as Record<string, unknown>,
    processing: false,
};

export const formMock = {
    ...FORM_MOCK_DEFAULTS,
    post: vi.fn(),
    get: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
    submit: vi.fn(),
    reset: vi.fn(),
};

function resetFormMock() {
    Object.assign(formMock, FORM_MOCK_DEFAULTS);
    formMock.post.mockReset();
    formMock.get.mockReset();
    formMock.put.mockReset();
    formMock.patch.mockReset();
    formMock.delete.mockReset();
    formMock.submit.mockReset();
    formMock.reset.mockReset();
}

// Authenticated-user fixture for `usePage().props.auth.user`. Defaults to the
// demo user shape; pass overrides to vary name etc.
export function makeUser(overrides: Record<string, unknown> = {}) {
    return {
        id: 1,
        name: 'Ada Lovelace',
        first_name: 'Ada',
        avatar_url: null,
        is_demo: false,
        ...overrides,
    };
}

export const NARRATION_LINE_HEIGHT = 20;

// jsdom lays nothing out, so a clamped narration body never overflows unless
// every element reports this height and a NARRATION_LINE_HEIGHT line height.
export function stubNarrationLayout(height: number) {
    const computed = window.getComputedStyle.bind(window);
    const offsetHeight = vi
        .spyOn(HTMLElement.prototype, 'offsetHeight', 'get')
        .mockReturnValue(height);
    const computedStyle = vi
        .spyOn(window, 'getComputedStyle')
        .mockImplementation((element, pseudo) => {
            const style = computed(element, pseudo);

            return new Proxy(style, {
                get(target, property) {
                    if (property === 'lineHeight') {
                        return `${NARRATION_LINE_HEIGHT}px`;
                    }
                    const value: unknown = Reflect.get(
                        target,
                        property,
                        target,
                    );

                    return typeof value === 'function'
                        ? (value as () => unknown).bind(target)
                        : value;
                },
            });
        });
    onTestFinished(() => {
        offsetHeight.mockRestore();
        computedStyle.mockRestore();
    });
}

// Safe default fetch: any test that renders a component which fires fetch on
// mount/interaction but doesn't stub it gets a 404 Response instead of a real
// network call. A real Response satisfies both shapes the codebase reads off
// fetch (`res.ok`/`res.status`/`.json()`/`.blob()`). Tests that assert specific
// fetch behavior install their own `vi.stubGlobal('fetch', ...)`; the afterEach
// unstub resets back to this default so those overrides don't leak.
beforeEach(() => {
    vi.stubGlobal(
        'fetch',
        vi.fn(() => Promise.resolve(new Response('{}', { status: 404 }))),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    mockPageProps = { ...DEFAULT_PAGE_PROPS };
    mockUrl = DEFAULT_URL;
    mockComponent = DEFAULT_COMPONENT;
    mockPendingDeferred = new Set();
    resetFormMock();
});

vi.mock('@inertiajs/react', () => {
    // Inertia-specific props that React would warn about if they leaked onto a
    // raw <a>. Keep this aligned with @inertiajs/react Link's public surface.
    const INERTIA_LINK_PROPS = new Set([
        'preserveScroll',
        'preserveState',
        'replace',
        'only',
        'except',
        'data',
        'method',
        'as',
        'headers',
        'errorBag',
        'queryStringArrayFormat',
        'async',
        'prefetch',
        'cacheFor',
        'onStart',
        'onProgress',
        'onFinish',
        'onCancel',
        'onSuccess',
        'onError',
        'onCancelToken',
        'onBefore',
    ]);

    const linkComponent = ({
        href,
        children,
        className,
        dangerouslySetInnerHTML,
        ...rest
    }: {
        href: string;
        children?: ReactNode;
        className?: string;
        dangerouslySetInnerHTML?: { __html: string };
        [k: string]: unknown;
    }) => {
        const domProps: Record<string, unknown> = {};
        for (const [k, v] of Object.entries(rest)) {
            if (!INERTIA_LINK_PROPS.has(k)) domProps[k] = v;
        }
        return createElement(
            'a',
            { href, className, dangerouslySetInnerHTML, ...domProps },
            dangerouslySetInnerHTML ? undefined : children,
        );
    };

    const deferredComponent = ({
        children,
        data,
        fallback,
    }: {
        children: ReactNode | ((slot: { reloading: boolean }) => ReactNode);
        data: string | string[];
        fallback: ReactNode | (() => ReactNode);
    }) => {
        if (!fallback) {
            throw new Error('`<Deferred>` requires a `fallback` prop');
        }
        const keys = Array.isArray(data) ? data : [data];
        if (keys.some((key) => mockPendingDeferred.has(key))) {
            return typeof fallback === 'function' ? fallback() : fallback;
        }
        return typeof children === 'function'
            ? children({ reloading: false })
            : children;
    };

    return {
        Deferred: deferredComponent,
        Head: ({ children }: { children?: ReactNode }) => children ?? null,
        Link: linkComponent,
        usePage: () => ({
            props: mockPageProps,
            url: mockUrl,
            component: mockComponent,
        }),
        useForm: () => formMock,
        useRemember: <T>(initial: T) => useState(initial),
        router: {
            post: vi.fn(),
            get: vi.fn(),
            patch: vi.fn(),
            delete: vi.fn(),
            reload: vi.fn(),
            visit: vi.fn(),
            on: vi.fn(() => vi.fn()),
        },
        usePoll: vi.fn(() => ({ start: vi.fn(), stop: vi.fn() })),
    };
});

// jsdom stubs for browser APIs not implemented in the test environment.
// observe() replays the real API's first delivery, which components rely on
// for their initial measurement.
globalThis.ResizeObserver = class ResizeObserver {
    constructor(private readonly callback: ResizeObserverCallback) {}

    observe = vi.fn(() => {
        this.callback([], this);
    });

    unobserve = vi.fn();
    disconnect = vi.fn();
};

// jsdom has no viewport, so every observed element counts as on screen.
globalThis.IntersectionObserver = class IntersectionObserver {
    constructor(private readonly callback: IntersectionObserverCallback) {}

    root = null;
    rootMargin = '';
    scrollMargin = '';
    thresholds = [];

    observe = vi.fn((target: Element) => {
        this.callback(
            [{ target, isIntersecting: true } as IntersectionObserverEntry],
            this,
        );
    });

    unobserve = vi.fn();
    disconnect = vi.fn();
    takeRecords = vi.fn(() => []);
};

// jsdom has no layout engine, so scrollIntoView isn't implemented at all
// (not even as a no-op) — calling it throws "is not a function".
Element.prototype.scrollIntoView = vi.fn();

// react-chartjs-2 needs canvas — stub Chart components.
vi.mock('react-chartjs-2', () => ({
    Line: () => createElement('div', { 'data-testid': 'line-chart' }),
    Bar: () => createElement('div', { 'data-testid': 'bar-chart' }),
}));

// Icons are decorative (aria-hidden) and tests only need to assert which one
// rendered, not lucide's actual SVG output — stub a synchronous span that
// keeps the layout/aria props the components pass through and records the
// icon key as a queryable attribute.
vi.mock('@/components/ui/Icon', () => {
    const nameOf = (icon: unknown) =>
        typeof icon === 'function' ||
        (typeof icon === 'object' && icon !== null)
            ? ((icon as { displayName?: string; name?: string }).displayName ??
              (icon as { name?: string }).name)
            : undefined;

    return {
        Icon: ({ icon, ...rest }: { icon?: unknown; [k: string]: unknown }) =>
            createElement('span', { 'data-icon': nameOf(icon), ...rest }),
        StravaIcon: function StravaIcon() {
            return createElement('svg', { 'data-icon': 'StravaIcon' });
        },
        TelegramIcon: function TelegramIcon() {
            return createElement('svg', { 'data-icon': 'TelegramIcon' });
        },
    };
});

// Ahead of any listener a test adds, as app.tsx installs it ahead of Inertia's.
installOverlayHistory(router);
