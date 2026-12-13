// AdminLTE (upstream) behaviour that is intentional:
const ADMIN_IGNORE = {
    // The sidebar is off-canvas on phones and slides in from the menu button.
    clipped: [/^section\.sidebar /],
    // Footer "Copyright ... BlueprintFramework and Hydrodactyl" links are running text.
    tapTargets: [/^a "(BlueprintFramework|Hydrodactyl)"/],
};

// Pages the UI run visits. `as` picks the signed-in user; `ignore` lists
// findings that are intentional (with the reason next to them).
const PAGES = (seed) => {
    const fabric = seed.servers.fabric.identifier;
    return [
        { name: 'login', url: '/auth/login', as: 'anon' },
        { name: 'dashboard', url: '/', as: 'player' },
        {
            name: 'server-create',
            url: '/',
            as: 'player',
            prepare: async (page) => {
                await page.getByRole('button', { name: /New server/i }).click();
                await page.waitForTimeout(800);
                // Pick the Fabric egg so the Minecraft version picker shows (round 3).
                const fabricEgg = page.getByRole('button', { name: /^Fabric$/ });
                if (await fabricEgg.count()) {
                    await fabricEgg.first().click();
                    await page.waitForTimeout(1500);
                }
            },
            expect: ['Minecraft version'],
        },
        { name: 'console', url: `/server/${fabric}`, as: 'player', settle: 1500 },
        { name: 'settings', url: `/server/${fabric}/settings`, as: 'player', settle: 1500, expect: ['Minecraft version', 'Auto-sleep', 'Auto-optimize', 'Cord'] },
        ...['extensions', 'box-guard', 'cord', 'optimize', 'sleep', 'sleep/doorbell'].map((page) => ({
            name: `admin-${page.replace('sleep/', '')}`,
            url: `/admin/dacatz/${page}`,
            as: 'admin',
            ignore: ADMIN_IGNORE,
        })),
    ];
};

// Admin pages whose checkboxes must toggle visibly and survive Save + reload.
const ADMIN_CHECKBOX_PAGES = [
    { name: 'extensions', url: '/admin/dacatz/extensions' },
    { name: 'box-guard', url: '/admin/dacatz/box-guard' },
    { name: 'cord', url: '/admin/dacatz/cord', actions: ['clear_token'] },
    { name: 'optimize', url: '/admin/dacatz/optimize' },
    { name: 'sleep', url: '/admin/dacatz/sleep' },
    { name: 'doorbell', url: '/admin/dacatz/sleep/doorbell' },
];

module.exports = { PAGES, ADMIN_CHECKBOX_PAGES };
