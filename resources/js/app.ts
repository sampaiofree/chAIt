import { createInertiaApp, router } from '@inertiajs/vue3';
import { createApp, h } from 'vue';
import AppNotifications from '@/components/AppNotifications.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { clearChatCache } from '@/lib/chatCache';

const cacheChannel =
    typeof BroadcastChannel !== 'undefined'
        ? new BroadcastChannel('chait-chat-cache')
        : null;
cacheChannel?.addEventListener('message', () => void clearChatCache());
document.addEventListener('submit', (event) => {
    const form = event.target;

    if (
        !(form instanceof HTMLFormElement) ||
        new URL(form.action).pathname !== '/logout'
    ) {
        return;
    }

    event.preventDefault();

    for (const key of Object.keys(sessionStorage)) {
        if (
            key.startsWith('chait-draft:') ||
            key.startsWith('chait-draft-contact:') ||
            key.startsWith('chait-navigation:')
        ) {
            sessionStorage.removeItem(key);
        }
    }

    cacheChannel?.postMessage('clear');
    void clearChatCache().finally(() => form.submit());
});

const updateVisibleViewport = () => {
    const viewport = window.visualViewport;
    const root = document.documentElement;
    root.style.setProperty(
        '--visible-viewport-height',
        `${viewport?.height ?? window.innerHeight}px`,
    );
    root.style.setProperty(
        '--visible-viewport-top',
        `${viewport?.offsetTop ?? 0}px`,
    );
};
updateVisibleViewport();
window.visualViewport?.addEventListener('resize', updateVisibleViewport);
window.visualViewport?.addEventListener('scroll', updateVisibleViewport);
window.addEventListener('resize', updateVisibleViewport);

let appName =
    document.querySelector<HTMLMetaElement>('meta[name="application-name"]')
        ?.content ||
    import.meta.env.VITE_APP_NAME ||
    'chAIt';
const pages = import.meta.glob<{ default: any }>('./pages/**/*.vue');

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: async (name) => {
        const page = pages[`./pages/${name}.vue`];

        if (!page) {
            throw new Error(`Page ${name} not found`);
        }

        const component = (await page()).default;

        if (
            !['welcome', 'support', 'legal'].includes(name) &&
            !name.startsWith('auth/')
        ) {
            component.layout = AppLayout;
        }

        return component;
    },
    setup({ el, App, props, plugin }) {
        const systemTheme = window.matchMedia('(prefers-color-scheme: dark)');
        let appearance =
            document.documentElement.dataset.appearance || 'system';
        const applyAppearance = () => {
            document.documentElement.classList.toggle(
                'dark',
                appearance === 'dark' ||
                    (appearance === 'system' && systemTheme.matches),
            );
        };

        applyAppearance();
        systemTheme.addEventListener('change', applyAppearance);
        router.on('navigate', (event) => {
            const previousName = appName;
            appName = String(event.detail.page.props.name || appName);
            const nameMeta = document.querySelector<HTMLMetaElement>(
                'meta[name="application-name"]',
            );

            if (nameMeta) {
                nameMeta.content = appName;
            }

            if (
                previousName !== appName &&
                document.title.endsWith(` - ${previousName}`)
            ) {
                document.title =
                    document.title.slice(0, -(previousName.length + 3)) +
                    ` - ${appName}`;
            }

            const brand = event.detail.page.props.brand as
                | { favicon_url?: string | null }
                | undefined;
            document
                .querySelector('link[data-tenant-favicon]')
                ?.setAttribute('href', brand?.favicon_url || 'data:,');
            appearance = String(event.detail.page.props.appearance || 'system');
            applyAppearance();
        });

        createApp({ render: () => [h(App, props), h(AppNotifications)] })
            .use(plugin)
            .mount(el);
        document.getElementById('app-startup')?.remove();
    },
    progress: false,
});
