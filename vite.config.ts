import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { VitePWA } from 'vite-plugin-pwa';
import { defineConfig, lazyPlugins, loadEnv } from 'vite-plus';

const env = loadEnv('', process.cwd(), '');

/**
 * Where the browser reaches the dev server: THENEWS_VITE_URL behind the dev VM's reverse proxy (its own host
 * name with TLS and WebSockets, the page itself is on APP_URL), else http://localhost:<port> (port forwarding).
 * The server binds to all interfaces (devenv.nix), so the address it listens on is no URL for the browser.
 */
const publicDevServer = env.THENEWS_VITE_URL
    ? new URL(env.THENEWS_VITE_URL)
    : null;

const devServer = publicDevServer
    ? {
          origin: publicDevServer.origin,
          allowedHosts: [publicDevServer.hostname],
          hmr: {
              protocol: publicDevServer.protocol === 'https:' ? 'wss' : 'ws',
              host: publicDevServer.hostname,
              clientPort:
                  Number(publicDevServer.port) ||
                  (publicDevServer.protocol === 'https:' ? 443 : 80),
          },
          // laravel-vite-plugin allows only `origin` once it is set: the pages come from APP_URL.
          cors: {
              origin: [
                  ...(env.APP_URL ? [new URL(env.APP_URL).origin] : []),
                  /^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/,
              ],
          },
      }
    : { hmr: { host: 'localhost' } };

export default defineConfig({
    plugins: lazyPlugins(() => [
        // Not under Vitest: the tests need no entry points, and in CI (`CI` set) the plugin refuses to start a
        // dev server, which is what Vitest runs.
        !process.env.VITEST &&
            laravel({
                input: [
                    'resources/css/app.css',
                    'resources/js/app.ts',
                    'resources/js/reader/main.ts',
                ],
                refresh: true,
                fonts: [
                    bunny('Inter', {
                        weights: [400, 500, 600, 700],
                    }),
                    // Article font ("Aa" menu); only needed once an article is open.
                    bunny('Literata', {
                        weights: [400, 700],
                        styles: ['normal', 'italic'],
                        preload: false,
                    }),
                ],
            }),
        inertia(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            formVariants: true,
        }),
        VitePWA({
            strategies: 'injectManifest',
            srcDir: 'resources/js',
            filename: 'sw.ts',
            injectRegister: false,
            base: '/',
            scope: '/',
            buildBase: '/build/',
            manifest: false,
            injectManifest: {
                globDirectory: 'public/build',
                globPatterns: ['**/*.{js,css,woff2}'],
                // Served as /sw.js (scope /), so precache URLs need the build prefix.
                modifyURLPrefix: { '': '/build/' },
                rollupFormat: 'iife',
            },
        }),
    ]),
    test: {
        include: ['resources/js/**/*.test.ts'],
        environment: 'node',
        setupFiles: ['resources/js/reader/test/setup.ts'],
    },
    server: {
        ...devServer,
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/vendor/**',
            ],
        },
    },
    lint: {
        ignorePatterns: [
            'vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'tailwind.config.js',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            'composer.json',
            'resources/js/components/ui/*',
            'resources/views/mail/*',
            // Test input: must stay byte for byte (charset tests read Latin-1 files).
            'tests/Fixtures/**',
            // Written by Laravel Boost (boost:install/update), reformatted on every composer update.
            'boost.json',
            'CLAUDE.md',
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
