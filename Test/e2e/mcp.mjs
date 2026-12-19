// The invoice tools against the invoice pages: same hours, same money. Started by mcp.sh.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
const project_id = seed.project;
const range = {start_date: '2026-03-01', end_date: '2026-03-31'};

async function rpc(as, method, params = {}) {
    const res = await fetch(origin + '/mcp', {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    assert.equal(res.status, 200, method + ' HTTP ' + res.status);
    return res.json();
}
async function call(as, name, args) {
    const {result, error} = await rpc(as, 'tools/call', {name: 'timeinvoice_' + name, arguments: args});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}

// A signed-in web session, without a browser.
const unescape = text => text.replace(/&(lt|gt|quot|amp|#0?39);/g, (_, name) => ({lt: '<', gt: '>', quot: '"', amp: '&'})[name] ?? "'");
async function signIn(name) {
    const jar = {};
    const go = async (url, options = {}) => {
        // Links carry the configured address; the session lives on this port.
        const {pathname, search} = new URL(url, origin);
        const res = await fetch(origin + pathname + search, {redirect: 'manual', ...options,
            headers: {...options.headers, Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')}});
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return res;
    };
    const login = await (await go('/?controller=AuthController&action=login')).text();
    const csrf_token = login.match(/name="csrf_token" value="([^"]+)"/)[1];
    const res = await go('/?controller=AuthController&action=check', {
        method: 'POST', body: new URLSearchParams({csrf_token, username: name, password: seed.users[name].password})
    });
    assert.equal(res.status, 302, name + ' did not sign in');
    return go;
}
async function page(session, url) {
    const res = await session(url);
    assert.equal(res.status, 200, url + ' HTTP ' + res.status);
    return res.text();
}
const money = text => Number(text.replace(/[^0-9.]/g, ''));
/** The line items and totals printed on an invoice page. */
function printed(html) {
    const rows = [...html.matchAll(/<tr[^>]*>(.*?)<\/tr>/gs)].map(([, row]) =>
        [...row.matchAll(/<td[^>]*>(.*?)<\/td>/gs)].map(([, cell]) => unescape(cell.replace(/<[^>]+>/g, '')).trim()));
    // The sums are the rows of two cells; a line item can also be called Total.
    const last = label => money(rows.find(row => row.length === 2 && row[0].startsWith(label))?.[1] ?? '0');
    return {
        items: rows.filter(row => row.length === 4).map(([label, hours, , amount]) => ({label, hours: Number(hours), amount: money(amount)})),
        subtotal: last('Subtotal'), tax: last('Tax'), total: last('Total'),
    };
}
async function assertPageEquals(session, reply) {
    assert.deepEqual(printed(await page(session, reply.url)),
        {items: reply.line_items, subtotal: reply.subtotal, tax: reply.tax.amount, total: reply.total});
}

const tools = async as => Object.fromEntries((await rpc(as, 'tools/list')).result.tools.filter(t => t.name.startsWith('timeinvoice_')).map(t => [t.name, t]));
if (!seed.timereport) {
    assert.deepEqual([await tools('reader'), await tools('member')], [{}, {}]);
    assert.match(await page(await signIn('member'), '/?controller=InvoiceController&action=list&plugin=TimeInvoice'), /requires the TimeReport plugin/);
    console.log('PASS without TimeReport no invoice tool is listed and Kanboard still loads');
    process.exit(0);
}
assert.deepEqual(Object.keys(await tools('reader')), ['timeinvoice_invoices']);
const all = await tools('member');
assert.deepEqual(Object.keys(all).sort(), ['timeinvoice_draft', 'timeinvoice_invoices']);
const bytes = Object.values(all).map(tool => JSON.stringify(tool.inputSchema).length);
assert.ok(Math.max(...bytes) < 5000);
assert.deepEqual(await call('reader', 'draft', {action: 'create', project_id, ...range}), {error: 'unknown tool'});
console.log('PASS read-only token sees only timeinvoice_invoices and cannot create; schemas', bytes.join(' and '), 'bytes');

// Hours: 1.5 + 2.33 + 1.25 (02:30 UTC on 1 April is 31 March in New York).
const web = await signIn('member');
const form = await page(web, `/?controller=InvoiceController&action=form&plugin=TimeInvoice&project_id=${project_id}`);
const post = async (action, values) => web(`/?controller=InvoiceController&action=${action}&plugin=TimeInvoice`, {
    method: 'POST', body: new URLSearchParams({csrf_token: form.match(/name="csrf_token" value="([^"]+)"/)[1], project_id, ...values})
});
const fields = {...range, granularity: 'task', rate: '95.5', tax_enabled: '1', tax_rate: '8.875', terms_days: '14', client_name: 'Globex & Co'};
const preview = await call('reader', 'invoices', {action: 'preview', project_id, ...range});
const live = await (await post('previewTotals', fields)).json();
assert.deepEqual([preview.hours, preview.line_count, preview.subtotal, preview.tax.amount, preview.total], [live.hours, live.line_count, live.subtotal, live.tax, live.total]);
assert.equal(preview.hours, 5.08);
assert.deepEqual(preview.billed_user, {user_id: seed.users.member.id, name: 'Member'});
console.log('PASS preview equals the form:', preview.hours, 'h,', preview.total, preview.currency);

const bad = await post('previewTotals', {...fields, start_date: '2026-02-31'});
assert.equal(bad.status, 400);
assert.match((await bad.json()).error, /real dates/);
const refused = await post('saveDraft', {...fields, start_date: '2026-02-31', notes: 'typed'});
const again = await refused.text();
assert.equal(refused.status, 200);
assert.match(again, /real dates/);
assert.match(again, /typed<\/textarea>/);
assert.equal((await call('member', 'invoices', {action: 'list'})).invoices.length, 0);
console.log('PASS the form shows the error for 31 February, keeps what was typed and saves nothing');

const draft = await call('member', 'draft', {action: 'create', project_id, ...range});
assert.deepEqual([draft.rate, draft.client.name, draft.status, draft.number, draft.total], [95.5, 'Globex & Co', 'draft', null, preview.total]);
assert.equal(draft.approve_url, draft.url);
assert.deepEqual(draft.unbilled, {people: null, hours: null});
assert.match(await page(web, draft.approve_url), />Issue</);
await assertPageEquals(web, draft);
console.log('PASS create uses the project defaults; the page shows the same', draft.line_count, 'lines and', draft.total);

const id = {project_id, invoice_id: draft.invoice_id};
for (const group_by of ['day', 'week', 'total', 'task']) {
    const updated = await call('member', 'draft', {action: 'update', ...id, group_by, rate: 101.25});
    assert.deepEqual([updated.group_by, updated.rate, updated.client.name], [group_by, 101.25, 'Globex & Co']);
    await assertPageEquals(web, updated);
    const {approve_url, warnings, ...same} = updated;
    assert.deepEqual(await call('reader', 'invoices', {action: 'show', ...id}), same);
}
const seen = await call('manager', 'invoices', {action: 'show', ...id});
assert.deepEqual([seen.hours, seen.unbilled, seen.billed_user.name], [5.08, {people: 1, hours: 4}, 'Member']);
console.log('PASS update, show and the page agree for every grouping; the manager sees 4 h unbilled');

const overview = `/?controller=InvoiceController&action=project&plugin=TimeInvoice&project_id=${project_id}`;
const issue = unescape((await page(web, draft.approve_url)).match(/href="([^"]+)"[^>]*timeinvoice-send/)[1]);
assert.equal((await web(issue)).status, 302);
const issued = await call('reader', 'invoices', {action: 'show', ...id});
assert.deepEqual([issued.status, issued.number !== null, issued.total], ['issued', true, seen.total]);
await assertPageEquals(web, issued);
const {invoices: [row], outstanding} = await call('reader', 'invoices', {action: 'list', status: 'issued'});
assert.deepEqual([row.invoice_id, row.number, row.total, row.currency], [draft.invoice_id, issued.number, issued.total, 'EUR']);
assert.deepEqual(outstanding, [{currency: 'EUR', total: issued.total, invoices: 1}]);
assert.ok((await page(web, overview)).includes('Outstanding: €' + issued.total.toFixed(2)));
assert.match((await call('member', 'draft', {action: 'update', ...id, rate: 1})).error, /Only draft/);
console.log('PASS a person issues it on the page:', issued.number, 'outstanding', issued.total, 'EUR, then update is refused');

assert.equal((await call('viewer', 'invoices', {action: 'list', project_id})).invoices.length, 1);
assert.deepEqual(await call('viewer', 'draft', {action: 'create', project_id, ...range}), {error: 'Access denied'});
for (const [tool, args] of [['invoices', {action: 'list', project_id}], ['invoices', {action: 'show', ...id}], ['invoices', {action: 'preview', project_id, ...range}],
    ['draft', {action: 'create', project_id, ...range}], ['draft', {action: 'update', ...id, rate: 1}]]) {
    assert.deepEqual(await call('stranger', tool, args), {error: 'Access denied'}, tool + ' ' + args.action);
}
for (const args of [{start_date: '2026-02-31'}, {rate: -1}, {tax_rate: 101}, {terms_days: 366}, {notes: 'a'.repeat(5001)}]) {
    assert.ok((await call('member', 'draft', {action: 'create', project_id, ...range, ...args})).error, JSON.stringify(args).slice(0, 40));
}
assert.equal((await call('member', 'invoices', {action: 'list'})).invoices.length, 1);
console.log('PASS viewer reads and cannot write, stranger denied on 5 actions, 5 bad drafts refused, still 1 invoice');
