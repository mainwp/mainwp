const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = process.argv[2] || path.resolve(__dirname, '../..');
const requests = [];
const chain = new Proxy({}, { get: (target, key) => key === Symbol.toPrimitive ? () => '' : () => chain });
const jquery = () => chain;
jquery.ajax = options => requests.push(options.data);
jquery.post = (url, data) => requests.push(data);
const context = vm.createContext({
    jQuery: jquery,
    document: {},
    window: {},
    MainWP: { I18n: { t: text => text } },
    mainwp_secure_data: data => data,
    mainwpPopup: () => ({ getContentEl: () => chain }),
    appendToDiv: () => {},
    ajaxurl: '/wp-admin/admin-ajax.php',
    setTimeout: () => 0,
    setInterval: () => 0,
    console
});
for (const file of ['mainwp-backups.js', 'mainwp-managesites-update.js']) {
    vm.runInContext(fs.readFileSync(path.join(root, 'assets/js', file), 'utf8'), context);
}
const size = 3251657114;
for (const call of [
    `backup_download_file(1,'full','backup.tar.gz','local.tar.gz','pattern',${size},'',[])`,
    `updatesoverview_backupnow_download_file(1,'Site','full','backup.tar.gz','local.tar.gz','pattern',${size},'')`,
    `managesites_backupnow_download_file({id:1,name:'Site'},'full','backup.tar.gz','local.tar.gz',${size})`
]) {
    requests.length = 0;
    vm.runInContext(call, context);
    const download = requests.filter(request => request.action === 'mainwp_backup_download_file');
    assert.equal(download.length, 1, call);
    assert.equal(download[0].size, size, 'The AJAX download must receive the known archive size: ' + call);
}
console.log('All three manual backup callers pass the known archive size.');
