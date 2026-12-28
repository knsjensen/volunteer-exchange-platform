/**
 * Browser tests of the fullscreen display and the forms. Usage: see tests/README.md.
 */
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');

const BASE = process.env.VEP_TEST_URL || 'http://localhost:8099';
const DISPLAY = BASE + '/wp-admin/admin.php?page=vep-event-display';
const COMPETITIONS = BASE + '/wp-admin/admin.php?page=volunteer-exchange-competitions';
const fixture = (...args) => execFileSync('php', [path.join(__dirname, '../php/fixture.php'), ...args.map(String)]).toString();
const wait = ms => new Promise(r => setTimeout(r, ms));

function check(actual, expected, what) {
    if (JSON.stringify(actual) !== JSON.stringify(expected)) {
        throw new Error(`${what}: expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`);
    }
}

/** Poll until fn() equals expected, or fail with the last value. */
async function eventually(fn, expected, what, ms = 6000) {
    const end = Date.now() + ms;
    let last;
    do {
        last = await fn();
        if (JSON.stringify(last) === JSON.stringify(expected)) return;
        await wait(200);
    } while (Date.now() < end);
    check(last, expected, what);
}

const view = p => p.evaluate(() => {
    if (document.getElementById('vep-fullscreen-display').style.display === 'none') return 'closed';
    const el = [...document.querySelectorAll('.vep-view')].find(x => x.style.display !== 'none');
    return el ? el.id.replace(/^vep-|-view$/g, '') : 'blank';
});
const winner = p => p.evaluate(() => document.getElementById('vep-winner-name').textContent);
const showing = async p => (await view(p)) + ':' + (await winner(p));
const visible = (p, sel) => p.evaluate(s => { const e = document.querySelector(s); return !!e && e.offsetParent !== null; }, sel);
const send = (p, fields) => p.evaluate(async f => {
    const d = new FormData();
    Object.entries({ action: 'vep_display_send_command', nonce: vepAdmin.nonce, event_id: 1, ...f }).forEach(([k, v]) => d.append(k, v));
    return (await fetch(vepAdmin.ajaxUrl, { method: 'POST', body: d })).json();
}, fields);

const tests = {
    async 'closing one screen leaves the others alone'(t) {
        const a = await t.screen(), b = await t.screen();
        await send(t.admin, { nav_action: 'showStatistics' });
        await eventually(() => view(b), 'statistics', 'screen b');
        await a.click('#vep-close-display'); await a.click('#vep-close-display');
        await send(t.admin, { nav_action: 'showClosing' });
        await eventually(() => view(b), 'closing', 'screen b after a closed');
        check(await view(a), 'closed', 'screen a');
    },

    async 'a hanging connection shows a notice and recovers'(t) {
        const s = await t.screen();
        await eventually(() => view(s), 'countdown', 'start');
        await s.evaluate(() => { const f = window.fetch; window.fetch = () => new Promise(() => {}); window.__restore = () => { window.fetch = f; }; });
        await wait(1200);
        await send(t.admin, { nav_action: 'showClosing' });
        await eventually(() => s.evaluate(() => getComputedStyle(document.getElementById('vep-display-notice')).display), 'block', 'notice', 12000);
        await s.evaluate(() => window.__restore());
        await eventually(() => view(s), 'closing', 'recovered view', 12000);
        await eventually(() => s.evaluate(() => getComputedStyle(document.getElementById('vep-display-notice')).display), 'none', 'notice gone');
    },

    async 'all screens show the same winner when an earlier competition gets one'(t) {
        const a = await t.screen();
        await send(t.admin, { nav_action: 'showWinner', competition_id: 2, winner_index: 0 });
        await eventually(() => showing(a), 'winner:Bent', 'screen a');
        fixture('winner', 1, 1);
        const b = await t.screen();
        await eventually(() => showing(b), 'winner:Bent', 'reopened screen');
        check(await showing(a), 'winner:Bent', 'screen a afterwards');
    },

    async 'next and previous follow the competition, not the position'(t) {
        fixture('text', 3, 'Team X');
        const a = await t.screen();
        fixture('option', 'vep_display_hide_buttons', 0);
        await send(t.admin, { nav_action: 'showWinner', competition_id: 2 });
        await eventually(() => showing(a), 'winner:Bent', 'start');
        fixture('winner', 1, 1);
        await eventually(() => visible(a, '#vep-winner-prev'), true, 'previous button appears', 8000);
        await a.click('#vep-winner-next');
        await eventually(() => showing(a), 'winner:Team X', 'next');
    },

    async 'a corrected winner reaches screens that show it'(t) {
        const a = await t.screen();
        await send(t.admin, { nav_action: 'showWinner', competition_id: 2, winner_index: 0 });
        await eventually(() => showing(a), 'winner:Bent', 'before');
        fixture('winner', 2, 3);
        await eventually(() => showing(a), 'winner:Carl', 'after', 8000);
        fixture('winner', 2, 0);
        await eventually(() => view(a), 'competitions', 'winner reset', 8000);
        fixture('winner', 2, 1);
        await eventually(() => showing(a), 'winner:Anna', 'chosen again', 8000);
    },

    async 'one failed request does not leave the wrong view'(t) {
        const s = await t.screen();
        await eventually(() => view(s), 'countdown', 'start');
        await wait(500);
        let failed = 0;
        await s.route('**/admin-ajax.php', r => ((r.request().postData() || '').includes('vep_get_event_competitions') && !failed++) ? r.abort() : r.continue());
        await send(t.admin, { nav_action: 'showWinner', competition_id: 2, winner_index: 0 });
        await eventually(() => showing(s), 'winner:Bent', 'after a failed request');
        check(failed > 0, true, 'a request failed');
    },

    async 'a competition with only a free-text winner is listed'(t) {
        fixture('winner', 2, 0);
        fixture('text', 3, 'Team X');
        const s = await t.screen();
        await send(t.admin, { nav_action: 'showCompetitions' });
        await eventually(() => s.evaluate(() => [...document.querySelectorAll('.vep-competition-display-title')].map(e => e.textContent)), ['Three'], 'cards');
    },

    async 'a shared first place shows every winner'(t) {
        const id = fixture('shared');
        const s = await t.screen();
        await send(t.admin, { nav_action: 'showWinner', competition_id: id });
        await eventually(() => showing(s), 'winner:Anna\nBent', 'winners');
        const heading = await s.evaluate(() => document.getElementById('vep-display-winner-heading').textContent);
        check(/Shared first place|Delt førsteplads/.test(heading), true, 'heading: ' + heading);
        check(await s.evaluate(() => document.getElementById('vep-winner-label').textContent), 'Vinderne er:', 'label');
        if (process.env.VEP_TEST_SHOTS) { await wait(3500); await s.screenshot({ path: process.env.VEP_TEST_SHOTS + '/shared.png' }); }
        await t.admin.goto(COMPETITIONS);
        const card = await t.admin.evaluate(i => document.querySelector(`[data-competition-id="${i}"] .vep-competition-winner`).textContent.trim(), id);
        check(/Anna, Bent$/.test(card), true, 'admin card: ' + card);
    },

    async 'who wins an agreement competition can be chosen'(t) {
        const id = fixture('first');
        const s = await t.screen();
        const heading = () => s.evaluate(() => document.getElementById('vep-display-winner-heading').textContent);
        const choose = async value => {
            await t.admin.goto(COMPETITIONS + '&action=edit&id=' + id);
            check(await visible(t.admin, '#agreement_winners'), true, 'setting');
            await t.admin.selectOption('#agreement_winners', value);
            await t.admin.click('.vep-competition-edit-page [type=submit]');
            await t.admin.waitForURL(/notice=success/);
        };
        await send(t.admin, { nav_action: 'showWinner', competition_id: id });
        await eventually(() => showing(s), 'winner:Anna\nBent', 'both by default');
        check(/Shared|Delt/.test(await heading()), false, 'no "shared first place" for one agreement');
        await choose('initiator');
        await eventually(() => showing(s), 'winner:Anna', 'initiator only', 8000);
        await choose('both');
        await eventually(() => showing(s), 'winner:Anna\nBent', 'both again', 8000);
        await t.admin.goto(COMPETITIONS + '&action=edit&id=1');
        check(await visible(t.admin, '#agreement_winners'), false, 'no setting on other competitions');
    },

    async 'leaderboard gives tied participants the same medal'(t) {
        fixture('shared');
        const s = await t.screen();
        await eventually(() => s.evaluate(() => [...document.querySelectorAll('.vep-leaderboard-position')].map(e => e.textContent.trim())), ['🥇', '🥇'], 'medals');
    },

    async 'editing only the winner of a competition saves it'(t) {
        await t.admin.goto(COMPETITIONS + '&action=edit&id=1');
        await t.admin.evaluate(() => { const s = document.querySelector('#winner_id'); const o = document.createElement('option'); o.value = '3'; s.appendChild(o); s.value = '3'; s.form.submit(); });
        await t.admin.waitForURL(/notice=/);
        check(/notice=success/.test(t.admin.url()), true, 'notice ' + t.admin.url());
        check(JSON.parse(fixture('row', 1)).winner_id, '3', 'winner');
    },

    async 'editing only the title keeps the chosen winner'(t) {
        await t.admin.goto(COMPETITIONS + '&action=edit&id=2');
        await t.admin.evaluate(() => { const f = document.querySelector('#winner_id').form; f.elements.title.value = 'Renamed'; f.submit(); });
        await t.admin.waitForURL(/notice=/);
        check((JSON.parse(fixture('row', 2)) || {}).winner_id, '2', 'winner');
    },

    async 'saving a competition keeps an automatic winner automatic'(t) {
        const id = fixture('shared');
        await t.admin.goto(COMPETITIONS + '&action=edit&id=' + id);
        await t.admin.evaluate(() => { const f = document.querySelector('#winner_id').form; f.elements.title.value = 'Renamed'; f.submit(); });
        await t.admin.waitForURL(/notice=/);
        const row = JSON.parse(fixture('row', id));
        check([row.is_manual, row.winner_ids], ['0', '1,2'], 'row');
    },

    async 'coming back to the page asks before reopening the display'(t) {
        const s = await t.screen();
        await eventually(() => view(s), 'countdown', 'start');
        await s.goto(COMPETITIONS);
        await s.goto(DISPLAY);
        await wait(1500);
        check(await view(s), 'closed', 'not opened by itself');
        await s.click('#vep-resume-display');
        await eventually(() => view(s), 'countdown', 'resumed');
        await s.goto(COMPETITIONS); await s.goto(DISPLAY);
        await s.click('#vep-resume-dismiss');
        await s.goto(COMPETITIONS); await s.goto(DISPLAY); await wait(500);
        check(await visible(s, '#vep-resume-prompt'), false, 'not asked again after "no"');
    },

    async 'reloading an open display reopens it without asking'(t) {
        const s = await t.screen();
        await eventually(() => view(s), 'countdown', 'start');
        await s.reload();
        await eventually(() => view(s), 'countdown', 'after reload');
    },

    async 'an open display keeps the screen awake'(t) {
        const s = await t.screen({ init: () => {
            window.__locks = 0;
            Object.defineProperty(navigator, 'wakeLock', { value: { request: async () => { window.__locks++; return { release: async () => { window.__locks--; }, addEventListener() {} }; } } });
        } });
        await eventually(() => s.evaluate(() => window.__locks), 1, 'lock held');
        await s.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        await wait(300);
        check(await s.evaluate(() => window.__locks), 1, 'one lock only');
        await s.click('#vep-close-display'); await s.click('#vep-close-display');
        await eventually(() => s.evaluate(() => window.__locks), 0, 'lock released');
    },

    async 'the navigation box stays when no screen is connected'(t) {
        await t.admin.goto(DISPLAY);
        const s = await t.screen();
        await send(t.admin, { nav_action: 'showStatistics' });
        await eventually(() => visible(t.admin, '#vep-nav-box'), true, 'box');
        await s.close({ runBeforeUnload: false });
        await eventually(() => t.admin.evaluate(() => /No screen connected|Ingen skærm forbundet/.test(document.getElementById('vep-nav-status').textContent)), true, 'status', 40000);
        check(await visible(t.admin, '#vep-nav-box'), true, 'box still visible');
        const again = await t.screen();
        await eventually(() => view(again), 'statistics', 'new screen continues');
    },

    async 'changed settings reach open screens'(t) {
        const s = await t.screen();
        await eventually(() => view(s), 'countdown', 'start');
        fixture('option', 'vep_display_title', 'New title');
        fixture('option', 'vep_display_background_type', 'solid');
        fixture('option', 'vep_display_background_solid_color', '#112233');
        fixture('option', 'vep_display_text_color', '#ffee00');
        fixture('option', 'vep_display_time_up_text', 'Stop!');
        fixture('option', 'vep_display_mode', 'none');
        await eventually(() => s.evaluate(() => [
            document.getElementById('vep-display-event-name').textContent,
            getComputedStyle(document.getElementById('vep-fullscreen-display')).backgroundColor,
            document.getElementById('vep-fullscreen-display').style.getPropertyValue('--vep-display-text-color'),
            document.getElementById('vep-countdown-expired-text').textContent,
            document.getElementById('vep-display-right').style.display
        ]), ['New title', 'rgb(17, 34, 51)', '#ffee00', 'Stop!', 'none'], 'settings');
        fixture('option', 'vep_display_closing_text', 'Bye');
        await send(t.admin, { nav_action: 'showClosing' });
        await eventually(() => s.evaluate(() => document.getElementById('vep-closing-text').textContent), 'Bye', 'closing text');
        fixture('option', 'vep_display_hide_buttons', 0);
        await eventually(() => visible(s, '#vep-closing-actions'), true, 'buttons');
    },

    async 'the agreement form works from a stale cached page'(t) {
        fixture('seed', '+30 min');
        const p = await t.browser.newPage();
        const res = await p.goto(`${BASE}/?page_id=${t.formPage}`);
        check(/no-cache|no-store/.test(res.headers()['cache-control'] || ''), true, 'not cacheable');
        await p.evaluate(() => {
            vepFrontend.nonce = 'expired123';
            const f = document.getElementById('vep-agreement-form');
            const set = (id, v) => { const s = f.querySelector('#' + id); s.innerHTML = `<option value="${v}" selected>x</option>`; };
            set('participant1_id', 1); set('participant2_id', 2);
            f.querySelector('[name=initiator]').checked = true;
            f.querySelector('#agreement_description').value = 'x';
            f.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
        });
        await eventually(() => p.evaluate(() => document.getElementById('vep-agreement-message').className), 'vep-message vep-success', 'message');
        check(fixture('agreements'), '1', 'stored');
        await p.close();
    },
};

(async () => {
    const browser = await chromium.launch();
    const context = await browser.newContext({ viewport: { width: 1280, height: 720 } });
    const admin = await context.newPage();
    await admin.goto(BASE + '/wp-login.php');
    await admin.fill('#user_login', process.env.VEP_TEST_USER || 'admin');
    await admin.fill('#user_pass', process.env.VEP_TEST_PASS || 'admin');
    await admin.click('#wp-submit');
    await admin.waitForURL(/wp-admin/);

    let failed = 0, ran = 0;
    for (const [name, test] of Object.entries(tests)) {
        if (process.argv[2] && !name.includes(process.argv[2])) continue;
        ran++;
        const pages = [];
        const formPage = fixture('seed');
        const screen = async (opts = {}) => {
            const p = await context.newPage();
            pages.push(p);
            p.on('dialog', d => d.accept());
            if (opts.init) await p.addInitScript(opts.init);
            await p.goto(DISPLAY);
            await p.click('#vep-start-event-display');
            return p;
        };
        try {
            await admin.goto(COMPETITIONS);
            await test({ admin, browser, screen, formPage });
            console.log('PASS  ' + name);
        } catch (e) {
            failed++;
            console.log('FAIL  ' + name + '\n      ' + e.message.split('\n')[0]);
        }
        for (const p of pages) if (!p.isClosed()) await p.close();
    }
    fixture('seed');
    await browser.close();
    console.log(`\n${ran - failed}/${ran} passed`);
    process.exit(failed ? 1 : 0);
})();
