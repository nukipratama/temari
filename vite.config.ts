import { defineConfig, type Plugin } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';

const CATALOGUE = '?catalogue';

/** Singletons the app boots once, which the catalogue must share rather than copy. */
const SHARED_WITH_THE_APP = [
    /\/node_modules\/(?:react|react-dom|scheduler|@inertiajs\/[a-z]+)\//,
    /\/resources\/js\/hooks\/useOverlayHistory\.ts$/,
];

/**
 * Gives the design catalogue its own copy of every module it reaches, so the
 * devtools-only examples never change how the production pages are chunked.
 */
function isolateDesignCatalogue(): Plugin {
    return {
        name: 'isolate-design-catalogue',
        apply: 'build',
        enforce: 'pre',
        async resolveId(source, importer, options) {
            if (importer === undefined) {
                return null;
            }
            const inside = importer.endsWith(CATALOGUE);
            const resolved = await this.resolve(
                source,
                inside ? importer.slice(0, -CATALOGUE.length) : importer,
                { ...options, skipSelf: true },
            );
            if (resolved === null || resolved.external === true) {
                return resolved;
            }
            const enters =
                inside ||
                resolved.id.includes('/resources/js/components/catalogue/');
            if (
                !enters ||
                resolved.id.startsWith('\0') ||
                !/\.[cm]?[jt]sx?$/.test(resolved.id) ||
                SHARED_WITH_THE_APP.some((shared) => shared.test(resolved.id))
            ) {
                return resolved;
            }

            return { ...resolved, id: resolved.id + CATALOGUE };
        },
    };
}

const JS_PRELOAD_GOES_HERE =
    'if (!failedCssLink && preloadedHrefSet.has(dep.href)) return;';

/**
 * Downloads a dynamic import's files with `fetch` instead of Vite's
 * `modulepreload` links, and imports them only once all have arrived. WebKit
 * keeps a failed link in memory and answers every later import of that file
 * with it, reloads included, so a retry on an iPhone would never be sent.
 */
function preloadWithFetch(): Plugin {
    return {
        name: 'preload-with-fetch',
        apply: 'build',
        transform: {
            filter: { id: /vite\/preload-helper/ },
            handler(code) {
                if (!code.includes(JS_PRELOAD_GOES_HERE)) {
                    this.error(
                        'Vite changed its preload helper; update preloadWithFetch to match.',
                    );
                }

                return code.replace(
                    JS_PRELOAD_GOES_HERE,
                    `${JS_PRELOAD_GOES_HERE}
                    if (!isCss) return fetch(dep.href).then((response) => {
                        if (!response.ok) throw new Error('Unable to preload ' + dep.href);
                        return response.arrayBuffer();
                    });`,
                );
            },
        },
    };
}

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/fonts.css',
                'resources/css/app.css',
                'resources/js/app.tsx',
            ],
            refresh: true,
        }),
        react(),
        tailwindcss(),
        isolateDesignCatalogue(),
        preloadWithFetch(),
    ],
    build: {
        rolldownOptions: {
            // The catalogue renders every example at once, so its copies of
            // lazy islands can never split; the app's own copies still warn.
            onLog(level, log, handler) {
                if (
                    log.code === 'INEFFECTIVE_DYNAMIC_IMPORT' &&
                    log.id?.endsWith(CATALOGUE)
                ) {
                    return;
                }
                handler(level, log);
            },
            output: {
                // Split heavy vendors into their own chunks so a page that doesn't use
                // charts/maps/animation doesn't pull the whole bundle.
                //
                // `codeSplitting` groups, not `manualChunks`: explicit groups give
                // react-vendor a priority that wins; see
                // docs/architecture/frontend-architecture.md.
                codeSplitting: {
                    groups: [
                        {
                            name: 'react-vendor',
                            test: (id) =>
                                id.includes('node_modules/react/') ||
                                id.includes('node_modules/react-dom/') ||
                                id.includes('node_modules/scheduler/'),
                            priority: 100,
                        },
                        {
                            // lucide's shared runtime only — never the icon
                            // modules, which must stay loose so Rolldown can
                            // attribute each one to the routes that render it.
                            name: 'lucide-runtime',
                            test: (id) =>
                                !id.endsWith(CATALOGUE) &&
                                id.includes('node_modules/lucide-react/') &&
                                !id.includes('/icons/'),
                            priority: 10,
                        },
                        {
                            name: 'charts',
                            test: (id) =>
                                id.includes('node_modules/chart.js') ||
                                id.includes('node_modules/react-chartjs-2'),
                            priority: 10,
                        },
                        {
                            name: 'maps',
                            test: (id) =>
                                id.includes('node_modules/leaflet') ||
                                id.includes('node_modules/react-leaflet'),
                            priority: 10,
                        },
                        {
                            name: 'base-ui',
                            test: (id) =>
                                !id.endsWith(CATALOGUE) &&
                                (id.includes('node_modules/@base-ui') ||
                                    id.includes('node_modules/@floating-ui')),
                            priority: 10,
                            // Without this the group merges every Base UI part
                            // into one chunk, so a part reached only from a
                            // `lazy()` boundary is still loaded on first paint.
                            entriesAware: true,
                        },
                    ],
                },
            },
        },
    },
    resolve: {
        tsconfigPaths: true,
    },
    server: {
        host: '0.0.0.0',
        ws: { host: 'localhost' },
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
