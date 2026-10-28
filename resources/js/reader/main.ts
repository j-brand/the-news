import { createPinia } from 'pinia';
import { createApp } from 'vue';
import { initializeTheme } from '@/composables/useAppearance';
import { installI18n } from '@/lib/i18n';
import App from './App.vue';
import { registerServiceWorker } from './lib/pwa';
import { router } from './router';
import { useSyncStore } from './stores/sync';
import '../../css/reader.css';

const app = createApp(App);

installI18n(app);
app.use(createPinia());
app.use(router);
app.mount('#reader');

registerServiceWorker({
    onSyncRequest: () => void useSyncStore().sync(),
    onNavigate: (path) => void router.push(path),
});

initializeTheme();
