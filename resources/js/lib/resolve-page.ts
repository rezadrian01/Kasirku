import type { ComponentType } from 'react';

type PageModule = { default: ComponentType };

const pages = import.meta.glob<PageModule>('../pages/**/*.tsx');

/**
 * Lazily load an Inertia page component by name (e.g. "admin/orders/index").
 */
export async function resolvePage(name: string): Promise<ComponentType> {
    const page = pages[`../pages/${name}.tsx`];

    if (!page) {
        throw new Error(`Inertia page not found: ${name}`);
    }

    return (await page()).default;
}
