import { createInertiaApp } from '@inertiajs/react';
import createServer from '@inertiajs/react/server';
import ReactDOMServer from 'react-dom/server';
import { type Config, route } from 'ziggy-js';
import { resolvePage } from './lib/resolve-page';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createServer((page) =>
    createInertiaApp({
        page,
        render: ReactDOMServer.renderToString,
        title: (title) => (title ? `${title} - ${appName}` : appName),
        resolve: resolvePage,
        setup: ({ App, props }) => {
            const ziggy = page.props.ziggy as Config & { location: string };

            // Expose route() during server rendering, bound to this request's URL.
            (globalThis as unknown as { route: typeof route }).route = ((name?: string, params?: unknown, absolute?: boolean) =>
                route(name as never, params as never, absolute, {
                    ...ziggy,
                    location: new URL(ziggy.location),
                })) as typeof route;

            return <App {...props} />;
        },
    }),
);
