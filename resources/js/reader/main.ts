import { createPinia } from 'pinia';
import { createApp } from 'vue';
import { initializeTheme } from '@/composables/useAppearance';
import { installI18n } from '@/lib/i18n';
import App from './App.vue';
import { router } from './router';
import '../../css/reader.css';

const app = createApp(App);

installI18n(app);
app.use(createPinia());
app.use(router);
app.mount('#reader');

initializeTheme();
