/**
 * Plug-and-play module registry.
 *
 * Every Modules/<Name>/Resources/assets/js/module.js is eagerly globbed at
 * build time and contributes lazy page loaders keyed by nav item key:
 *
 *   export default {
 *       name: 'Accounting',
 *       pages: { accounting: () => import('./index.js') },
 *   };
 *
 * Deleting a module folder yields an empty map — the build never breaks,
 * and pages simply unmount. Direction is strictly module → core.
 */
const manifests = import.meta.glob('../../Modules/*/Resources/assets/js/module.js', { eager: true });

export const modulePages = Object.fromEntries(
    Object.values(manifests).flatMap((manifest) =>
        Object.entries(manifest?.default?.pages ?? {})
    )
);

// Nav key → module name ({ crm: 'Crm', accounting: 'Accounting' }) — the
// footer uses it to show the active module's version.
export const moduleNameForKey = Object.fromEntries(
    Object.values(manifests).flatMap((manifest) =>
        Object.keys(manifest?.default?.pages ?? {}).map((key) => [key, manifest.default.name])
    )
);
