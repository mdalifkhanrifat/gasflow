import { createApp } from 'vue';
import { initializeTheme } from '@/composables/useTheme';
import '@/composables/useInstallPrompt';
import { restoreLocale } from '@/composables/useLocale';
import { registerServiceWorker } from '@/composables/useServiceWorker';
import { loadStatusCatalogue } from '@/composables/useStatusCatalogue';
import { startSending } from '@/composables/useUnsent';
import router from '@/router';
import App from './App.vue';
import './styles/app.css';

initializeTheme();
void restoreLocale();
void loadStatusCatalogue();
createApp(App).use(router).mount('#app');
registerServiceWorker();
startSending();
