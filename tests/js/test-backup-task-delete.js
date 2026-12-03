'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(process.env.MAINWP_BACKUPS_JS || require.resolve('../../assets/js/mainwp-backups.js'), 'utf8');
const start = source.indexOf('managebackups_remove = function');
const end = source.indexOf('\n};', start) + '\n};'.length;
assert.ok(start >= 0 && end > start);

// A detached node: records its text and children so tests can read what the dialog shows.
function domNode(tag) {
    const node = {
        tag, value: '', children: [],
        text(text) { node.value = text; return node; },
        append(child) { node.children.push(child); return node; },
        // Headings and rows land on the table node itself, in order.
        find() { return node; },
        flat() { return [node.value].concat(...node.children.map(child => child.flat())).filter(Boolean); }
    };
    return node;
}
const preview = (warnings, extra = {}) => ({ warnings, summary: [], snapshots: [], ...extra });
const scopeText = f => [].concat(...f.scope.children.map(child => child.flat()));

function fixture() {
    const posts = [];
    const modals = [];
    const messages = [];
    const status = [];
    const handlers = new Map();
    let warnings = { text: '', visible: false };
    let checked = true;
    let removed = 0;
    const element = { task_id: '12' };
    const scope = { children: [], empty() { this.children = []; return this; }, append(child) { this.children.push(child); return this; } };
    const jquery = value => {
        if (value === '<div>') {
            let text = '';
            return { text(value) { text = value; return this; }, html() { return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); } };
        }
        if (typeof value === 'string' && value.startsWith('<')) {
            return domNode(value);
        }
        if (value === '#mainwp-backup-task-delete-scope') {
            return scope;
        }
        const nodeWarnings = warnings;
        const node = {
            on(event, handler) { handlers.set(String(value) + ':' + event, handler); return node; },
            text(text) { nodeWarnings.text = text; return node; },
            toggle(visible) { nodeWarnings.visible = visible; return node; },
            modal(setting, name, handler) { assert.equal(setting, 'setting'); assert.equal(name, 'onApprove'); modals.at(-1).cb = handler; return node; },
            attr: name => value[name],
            is: () => checked,
            html: text => status.push(text),
            closest: () => ({ remove: () => removed++ })
        };
        return node;
    };
    jquery.post = (url, data, cb, type) => {
        const request = { url, data, cb, type };
        posts.push(request);
        return { fail(fn) { request.fail = fn; return this; } };
    };
    const context = {
        MainWP: { I18n: { t: text => text } }, ajaxurl: '/wp-admin/admin-ajax.php', jQuery: jquery,
        managebackups_init() {}, mainwp_confirm: (msg, cb) => { warnings = { text: '', visible: false }; modals.push({ msg, cb }); },
        mainwp_secure_data: data => ({ ...data, security: 'nonce' }),
        managebackups_show_message: (text, color) => messages.push({ text, color }), setHtml() {}
    };
    vm.createContext(context);
    vm.runInContext(source.slice(start, end), context);
    return { context, posts, modals, messages, status, element, scope, get warnings() { return warnings; }, change(value) { checked = value; const handler = handlers.get('#mainwp-backup-task-delete-snapshots:change'); assert.equal(typeof handler, 'function', 'The checkbox change must refresh the production preview.'); handler(); }, checked(value) { checked = value; }, removed: () => removed };
}
const begin = f => {
    assert.equal(f.context.managebackups_remove(f.element), false);
    assert.equal(f.modals.length, 0, 'No confirmation before an authorized preview succeeds.');
    assert.equal(f.posts.length, 1, 'Click requests only a preview.');
    assert.deepEqual({ ...f.posts[0].data }, { action: 'mainwp_removebackup', id: '12', dry_run: 1, delete_snapshots: 1, security: 'nonce' });
    assert.equal(f.posts[0].type, 'json');
};
for (const checked of [true, false]) {
    const f = fixture();
    begin(f);
    f.posts[0].cb(preview(['Protected <img src=x onerror=alert(1)> & copy', 'Second warning.']));
    assert.equal(f.modals.length, 1, 'Preview uses the existing single confirmation.');
    assert.match(f.modals[0].msg, /Are you sure you want to delete this backup task\?/);
    assert.match(f.modals[0].msg, /id="mainwp-backup-task-delete-snapshots" checked="checked"/);
    assert.match(f.modals[0].msg, /Protected &lt;img src=x onerror=alert\(1\)&gt; &amp; copy Second warning\./);
    assert.doesNotMatch(f.modals[0].msg, /<img/);
    assert.equal(f.posts.length, 1, 'There is no mutation until confirmation.');
    f.checked(checked);
    f.modals[0].cb();
    assert.equal(f.posts.length, 2);
    assert.deepEqual({ ...f.posts[1].data }, { action: 'mainwp_removebackup', id: '12', delete_snapshots: checked ? 1 : 0, security: 'nonce' });
    f.posts[1].cb({ result: 'SUCCESS' });
    assert.equal(f.removed(), 1);
}
const noWarning = fixture();
begin(noWarning);
noWarning.posts[0].cb(preview([]));
assert.equal(noWarning.modals.length, 1);
assert.doesNotMatch(noWarning.modals[0].msg, /class="ui yellow message">[^<]+/);

const failures = [null, false, '0', '-1', {}, { notask: true }, { error: 'Denied.' }, { error: 'Denied.', warnings: [] }, { warnings: 'invalid' }, { warnings: [null] }, { warnings: [] }, { warnings: [], summary: [1], snapshots: [] }, { warnings: [], summary: [], snapshots: 'x' }];
for (const response of failures) {
    const f = fixture();
    begin(f);
    f.posts[0].cb(response);
    assert.equal(f.modals.length, 0, 'A refused or malformed preview never opens confirmation: ' + JSON.stringify(response));
    assert.equal(f.posts.length, 1);
    assert.equal(f.removed(), 0);
    assert.equal(f.messages.length, 1);
    assert.equal(f.messages[0].color, 'red');
}
const network = fixture();
begin(network);
network.posts[0].fail();
assert.equal(network.modals.length, 0);
assert.equal(network.posts.length, 1);
assert.equal(network.messages.length, 1);
assert.equal(network.messages[0].color, 'red');
const failedDelete = fixture();
begin(failedDelete);
failedDelete.posts[0].cb(preview([]));
failedDelete.modals[0].cb();
failedDelete.posts[1].cb({ error: 'Deletion refused.' });
assert.equal(failedDelete.removed(), 0);
assert.equal(failedDelete.messages[0].text, 'Deletion refused.');
assert.equal(failedDelete.modals.length, 1);
for (const failure of ['network', 'parsererror']) {
    const f = fixture();
    begin(f);
    f.posts[0].cb(preview([]));
    f.modals[0].cb();
    assert.equal(typeof f.posts[1].fail, 'function', 'Confirmed deletion must handle ' + failure);
    f.posts[1].fail({}, failure);
    assert.equal(f.status.at(-1), '');
    assert.equal(f.removed(), 0);
    assert.equal(f.posts.length, 2, 'An uncertain result must not retry the mutation.');
    assert.equal(f.modals.length, 1);
    assert.equal(f.messages.at(-1).color, 'red');
    assert.match(f.messages.at(-1).text, /Reload the page before trying again/);
}
for (const checked of [false, true]) {
    const f = fixture();
    begin(f);
    f.posts[0].cb(preview(['Initial minimum']));
    f.change(checked);
    assert.equal(f.posts.length, 2);
    assert.deepEqual({ ...f.posts[1].data }, { action: 'mainwp_removebackup', id: '12', dry_run: 1, delete_snapshots: checked ? 1 : 0, security: 'nonce' });
    f.posts[1].cb(preview(checked ? ['Current <minimum>'] : []));
    assert.equal(f.warnings.visible, checked);
    assert.equal(f.warnings.text, checked ? 'Current <minimum>' : '');
    f.modals[0].cb();
    assert.equal(f.posts[2].data.delete_snapshots, checked ? 1 : 0);
    assert.equal(f.posts[2].data.dry_run, undefined);
}
const stale = fixture();
begin(stale);
stale.posts[0].cb(preview(['Initial']));
stale.change(false);
stale.change(true);
stale.posts[2].cb(preview(['Newest']));
stale.posts[1].cb(preview([]));
assert.equal(stale.warnings.text, 'Newest');
assert.equal(stale.warnings.visible, true);
stale.posts[1].fail();
assert.equal(stale.warnings.text, 'Newest', 'A stale failure cannot replace the current warnings.');
for (const result of ['pending', 'network', 'invalid']) {
    const f = fixture();
    begin(f);
    f.posts[0].cb(preview([]));
    f.change(false);
    if (result === 'network') f.posts[1].fail();
    if (result === 'invalid') f.posts[1].cb({ warnings: 'invalid' });
    assert.equal(f.modals[0].cb(), false, 'An unavailable changed preview keeps the modal open.');
    assert.equal(f.posts.length, 2, 'No mutation with an unavailable changed preview: ' + result);
    assert.equal(f.removed(), 0);
}
const refusedRefresh = fixture();
begin(refusedRefresh);
refusedRefresh.posts[0].cb(preview([]));
refusedRefresh.change(false);
refusedRefresh.posts[1].cb({ error: 'Task <busy> & retry', warnings: [] });
assert.equal(refusedRefresh.warnings.text, 'Task <busy> & retry', 'Changed previews retain the specific refusal as text.');
assert.equal(refusedRefresh.modals[0].cb(), false, 'An unavailable preview keeps the existing modal open.');
assert.equal(refusedRefresh.posts.length, 2);

const reopened = fixture();
begin(reopened);
reopened.posts[0].cb(preview(['Task A minimum']));
reopened.change(false);
reopened.context.managebackups_remove({ task_id: '34' });
reopened.posts[2].cb(preview(['Task B minimum']));
reopened.change(true);
reopened.posts[3].cb(preview(['Task B current minimum']));
reopened.posts[1].cb(preview([]));
assert.equal(reopened.warnings.text, 'Task B current minimum', 'A closed modal reply cannot replace the next modal warning.');
assert.equal(reopened.warnings.visible, true);
reopened.posts[1].fail();
assert.equal(reopened.warnings.text, 'Task B current minimum', 'A closed modal failure cannot replace the next modal warning.');
reopened.modals[1].cb();
assert.equal(reopened.posts[4].data.id, '34');
assert.equal(reopened.posts[4].data.delete_snapshots, 1);
const large = fixture();
begin(large);
const rows = Array.from({ length: 500 }, (_, i) => ({ site: i ? 'Site ' + i : '<b>Shop</b> & Co', type: 'Full', created: 'Nov 1, 2026', cloud: i % 2 ? 'S3' : '' }));
large.posts[0].cb(preview([], { summary: ['This also deletes 812 snapshots.', 'The list shows the first 500 of 812 snapshots.'], snapshots: rows }));
assert.equal(large.modals.length, 1);
const shown = scopeText(large);
assert.ok(shown.includes('This also deletes 812 snapshots.'), 'The dialog states the full total.');
assert.ok(shown.includes('The list shows the first 500 of 812 snapshots.'), 'The dialog says the list is truncated.');
assert.ok(shown.includes('<b>Shop</b> & Co'), 'Site names are set as text, not markup.');
assert.equal(shown.filter(text => text === 'Nov 1, 2026').length, 500, 'Every listed snapshot gets a row.');
assert.doesNotMatch(large.modals[0].msg, /<b>Shop/);
large.change(false);
assert.equal(large.scope.children.length, 0, 'A changed choice clears the old scope while the new preview loads.');
large.posts[1].cb(preview([], { summary: ['The snapshots are kept.'] }));
assert.deepEqual(scopeText(large), ['The snapshots are kept.']);
large.modals[0].cb();
assert.equal(large.posts[2].data.delete_snapshots, 0);
assert.match(String(large.status.at(-1)), /Removing the task/);
console.log('OK (task delete previews, checkbox refresh, stale replies and failure scenarios)');
