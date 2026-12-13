// The panel loads icons, fonts and a few scripts from public CDNs. Sandboxes
// often block those, which would make screenshots and text metrics unlike prod.
// Serve the same files from their npm packages instead; anything else external
// is answered with an empty body and listed in the results.
const fs = require('fs');
const path = require('path');
const NM = path.resolve(__dirname, '..', 'node_modules');

const fontFace = (family, file, weight = '200 800', style = 'normal') =>
    `@font-face{font-family:'${family}';font-style:${style};font-display:swap;font-weight:${weight};src:url(https://e2e.local/font/${file}) format('woff2');}`;

const MAP = [
    [/^https:\/\/cdnjs\.cloudflare\.com\/ajax\/libs\/font-awesome\/4\.7\.0\/(.+)$/, (m) => `font-awesome/${m[1]}`],
    [/^https:\/\/cdnjs\.cloudflare\.com\/ajax\/libs\/ionicons\/2\.0\.1\/(.+)$/, (m) => `ionicons/${m[1]}`],
    [/^https:\/\/cdnjs\.cloudflare\.com\/ajax\/libs\/jets\/0\.14\.1\/(.+)$/, (m) => `jets/${m[1]}`],
    [/^https:\/\/cdn\.jsdelivr\.net\/npm\/bootstrap-icons@1\.11\.3\/(.+)$/, (m) => `bootstrap-icons/${m[1]}`],
    [/^https:\/\/cdn\.jsdelivr\.net\/npm\/lodash@4\.17\.10\/(.+)$/, (m) => `lodash/${m[1]}`],
    [/^https:\/\/unpkg\.com\/@highlightjs\/cdn-assets@11\.6\.0\/(.+)$/, (m) => `@highlightjs/cdn-assets/${m[1]}`],
    [/^https:\/\/e2e\.local\/font\/(.+)$/, (m) => m[1]],
];

const FONT_CSS = [
    [/fonts\.bunny\.net\/css2\?family=Plus\+Jakarta\+Sans/, () =>
        fontFace('Plus Jakarta Sans', '@fontsource-variable/plus-jakarta-sans/files/plus-jakarta-sans-latin-wght-normal.woff2') +
        fontFace('Plus Jakarta Sans', '@fontsource-variable/plus-jakarta-sans/files/plus-jakarta-sans-latin-wght-italic.woff2', '200 800', 'italic')],
    [/fonts\.bunny\.net\/css\?family=Source\+Code\+Pro/, () => fontFace('Source Code Pro', '@fontsource/source-code-pro/files/source-code-pro-latin-400-normal.woff2', '400')],
    [/fonts\.googleapis\.com\/css\?family=Open\+Sans/, () => fontFace('Open Sans', '@fontsource/open-sans/files/open-sans-latin-400-normal.woff2', '400')],
];

// 32x32 grey PNG for Gravatar.
const AVATAR = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAIAAAD8GO2jAAAAKklEQVR42u3NMQEAAAgDoK1/aY3hHnBDqRlcqVmrVq1atWrVqlWrVq1aLRfVtwFFZMzNagAAAABJRU5ErkJggg==',
    'base64',
);

const TYPES = { '.css': 'text/css', '.js': 'application/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.eot': 'application/vnd.ms-fontobject', '.svg': 'image/svg+xml' };

async function routeExternal(context, base, stubbed) {
    const origin = new URL(base).origin;
    await context.route((url) => url.origin !== origin, async (route) => {
        const url = route.request().url();
        for (const [re, file] of MAP) {
            const m = url.split('?')[0].match(re);
            if (!m) continue;
            const full = path.join(NM, file(m));
            if (fs.existsSync(full)) {
                return route.fulfill({ status: 200, body: fs.readFileSync(full), contentType: TYPES[path.extname(full)] || 'application/octet-stream' });
            }
        }
        for (const [re, css] of FONT_CSS) {
            if (re.test(url)) return route.fulfill({ status: 200, body: css(), contentType: 'text/css' });
        }
        if (/gravatar\.com\/avatar/.test(url)) return route.fulfill({ status: 200, body: AVATAR, contentType: 'image/png' });
        stubbed.add(url.split('?')[0]);
        return route.fulfill({ status: 204, body: '' });
    });
}

module.exports = { routeExternal };
