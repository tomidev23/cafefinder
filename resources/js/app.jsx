import '../css/app.css';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { ThemeProvider } from '@/Context/ThemeContext';

const appName = import.meta.env.VITE_APP_NAME || 'CafeFinder';
const pageComponents = import.meta.glob('./Pages/**/*.jsx');

if (import.meta.env.DEV) {
    pageComponents['./Dev/PosPaymentPrototype.jsx'] = () => import('./Dev/PosPaymentPrototype.jsx');
}

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`.replace('./Pages/Dev/', './Dev/'),
            pageComponents,
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(
            <ThemeProvider>
                <App {...props} />
            </ThemeProvider>,
        );
    },
    progress: {
        color: '#8D4B00',
    },
});
