// Layout checks run inside the page. Each returns { pass, details[] }.
async function pageChecks(page, { mobile, ignore }) {
    const found = await page.evaluate(
        ({ mobile }) => {
            const visible = (el) => {
                const r = el.getBoundingClientRect();
                if (r.width < 1 || r.height < 1) return false;
                const cs = getComputedStyle(el);
                return cs.visibility !== 'hidden' && cs.display !== 'none' && Number(cs.opacity) > 0.05;
            };
            const describe = (el) => {
                let s = el.tagName.toLowerCase();
                if (el.id) s += `#${el.id}`;
                const cls = (typeof el.className === 'string' ? el.className : '').trim().split(/\s+/).filter(Boolean).slice(0, 3);
                if (cls.length) s += '.' + cls.join('.');
                const text = (el.innerText || el.value || el.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 40);
                return text ? `${s} "${text}"` : s;
            };
            const doc = document.documentElement;
            const out = { overflow: [], clipped: [], smallText: [], tapTargets: [] };

            if (doc.scrollWidth > doc.clientWidth + 1) {
                // Name the widest offenders.
                const wide = [...document.querySelectorAll('body *')]
                    .filter((el) => visible(el) && el.getBoundingClientRect().right > doc.clientWidth + 1)
                    .filter((el) => !el.closest('[data-e2e-ignore-overflow]'))
                    .sort((a, b) => b.getBoundingClientRect().right - a.getBoundingClientRect().right)
                    .slice(0, 5)
                    .map((el) => `${describe(el)} right=${Math.round(el.getBoundingClientRect().right)}`);
                out.overflow.push(`page is ${doc.scrollWidth}px wide in a ${doc.clientWidth}px viewport`, ...wide);
            }

            for (const el of document.querySelectorAll('body *')) {
                if (!visible(el)) continue;
                const cs = getComputedStyle(el);
                const hiddenY = ['hidden', 'clip'].includes(cs.overflowY);
                const hiddenX = ['hidden', 'clip'].includes(cs.overflowX);
                if (!hiddenX && !hiddenY) continue;
                if (cs.textOverflow === 'ellipsis' || cs.webkitLineClamp !== 'none' && cs.webkitLineClamp) continue;
                if (el.clientWidth <= 2 || el.clientHeight <= 2) continue; // sr-only
                const overY = hiddenY && el.scrollHeight > el.clientHeight + 4;
                const overX = hiddenX && el.scrollWidth > el.clientWidth + 4;
                if (!overY && !overX) continue;
                // Only real content counts: some visible descendant actually sticks out.
                const box = el.getBoundingClientRect();
                // Leaves only: an element with its own text, or a control/image.
                // (A stretched h-full wrapper isn't clipped content.)
                const ownText = (n) => [...n.childNodes].some((c) => c.nodeType === 3 && c.textContent.trim());
                const sticksOut = [...el.querySelectorAll('*')].some((child) => {
                    if (!visible(child) || !(ownText(child) || ['INPUT', 'BUTTON', 'SELECT', 'TEXTAREA', 'IMG', 'svg', 'CANVAS'].includes(child.tagName))) return false;
                    const r = child.getBoundingClientRect();
                    return (overY && (r.bottom > box.bottom + 4 || r.top < box.top - 4)) || (overX && (r.right > box.right + 4 || r.left < box.left - 4));
                });
                if (!sticksOut) continue;
                out.clipped.push(`${describe(el)} content ${el.scrollWidth}x${el.scrollHeight} in box ${el.clientWidth}x${el.clientHeight}`);
            }

            if (mobile) {
                const seenText = new Set();
                const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
                while (walker.nextNode()) {
                    const node = walker.currentNode;
                    if (!node.textContent.trim()) continue;
                    const el = node.parentElement;
                    if (!el || !visible(el) || seenText.has(el)) continue;
                    seenText.add(el);
                    const size = parseFloat(getComputedStyle(el).fontSize);
                    if (size < 12) out.smallText.push(`${describe(el)} ${size}px`);
                }
                const selector = 'button, a[href], input:not([type=hidden]), select, textarea, [role=button], [role=checkbox], [role=switch], [role=tab], [role=menuitem], label[for]';
                for (const el of document.querySelectorAll(selector)) {
                    if (!visible(el)) continue;
                    // Inline links inside running text are exempt (WCAG target-size exception).
                    if (el.tagName === 'A' && getComputedStyle(el).display === 'inline' && el.parentElement && el.parentElement.innerText.trim().length > el.innerText.trim().length + 10) continue;
                    const toggle = (input) => input && input.tagName === 'INPUT' && ['checkbox', 'radio'].includes(input.type);
                    // A label is a tap target only for a checkbox/radio; a label over a text field just names it.
                    if (el.tagName === 'LABEL' && !toggle(el.control)) continue;
                    let target = el;
                    if (toggle(el)) {
                        // Checkboxes are tapped through their label: a separate label[for] is measured on its own,
                        // a wrapping <label> is measured instead of the bare box.
                        if (el.id && document.querySelector(`label[for="${CSS.escape(el.id)}"]`)) continue;
                        if (el.closest('label')) target = el.closest('label');
                    }
                    const r = target.getBoundingClientRect();
                    if (r.width < 31.5 || r.height < 31.5) out.tapTargets.push(`${describe(target)} ${Math.round(r.width)}x${Math.round(r.height)}`);
                }
            }
            for (const key of Object.keys(out)) out[key] = [...new Set(out[key])];
            return out;
        },
        { mobile },
    );

    const result = {};
    for (const [key, details] of Object.entries(found)) {
        const patterns = ignore[key] || [];
        const kept = details.filter((d) => !patterns.some((re) => re.test(d)));
        if (key === 'smallText' || key === 'tapTargets') {
            if (!mobile) continue;
        }
        result[key] = { pass: kept.length === 0, details: kept.slice(0, 40), total: kept.length };
    }
    return result;
}

/**
 * The app scrolls inside inner containers, so a "full page" screenshot would
 * only show the viewport. Let every scroller grow to its content first.
 */
async function expandForScreenshot(page) {
    await page.evaluate(() => {
        for (const el of [document.documentElement, document.body, ...document.querySelectorAll('body *')]) {
            const cs = getComputedStyle(el);
            if (['auto', 'scroll'].includes(cs.overflowY) && el.scrollHeight > el.clientHeight + 4 && el.clientHeight > 200) {
                el.style.overflowY = 'visible';
                el.style.height = 'auto';
                el.style.maxHeight = 'none';
                let parent = el.parentElement;
                while (parent && parent !== document.body) {
                    const pcs = getComputedStyle(parent);
                    if (pcs.height && (pcs.overflowY === 'hidden' || /h-(screen|full|dvh)/.test(parent.className))) {
                        parent.style.height = 'auto';
                        parent.style.maxHeight = 'none';
                        parent.style.overflow = 'visible';
                    }
                    parent = parent.parentElement;
                }
            }
        }
        document.documentElement.style.height = 'auto';
        document.body.style.height = 'auto';
    });
    await page.waitForTimeout(200);
}

module.exports = { pageChecks, expandForScreenshot };
