import type { App } from 'vue';
import { i18nVue } from 'laravel-vue-i18n';

/**
 * German-only UI: bundle the JSON eagerly so strings exist offline and on
 * first paint. Shared by the Inertia app and the reader SPA.
 */
export function installI18n(app: App): void {
    app.use(i18nVue, {
        lang: 'de',
        fallbackLang: 'de',
        resolve: (lang: string) => {
            const langs = import.meta.glob<{
                default: Record<string, string>;
            }>('../../../lang/*.json', { eager: true });

            return langs[`../../../lang/${lang}.json`].default;
        },
    });
}
