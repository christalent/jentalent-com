// Run with node tests/recovery.test.js. No live requests or client data.
const fs = require('fs');
const path = require('path');
const read = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');
function check(ok, message) {
  if (!ok) throw new Error(message);
}

async function run() {
  const targets = [...read('404.html').matchAll(/(?:href|src)="([^"]+)"/g)]
    .map(match => match[1]).filter(url => !/^(data:|#|https:|tel:|mailto:)/.test(url));
  check(targets.includes('/index.html') && targets.every(url => /^\/[^/]/.test(url)),
    '404 navigation and assets must resolve from the site root');

  const fields = {};
  for (const id of ['entryId', 'entryDate', 'clientName', 'documentType', 'notarizationType',
    'notes', 'venue', 'county', 'saveEntryBtn', 'entryImage', 'formError', 'modalTitle']) {
    fields[id] = { value: id === 'entryId' ? '' : 'sample' };
  }
  const container = { classList: { remove() {} } };
  fields.entryModal = container;
  const document = { body: container, documentElement: container, getElementById: id => fields[id] };
  const ids = [];
  let attempts = 0;
  const fetch = async (url, options) => {
    if (url.endsWith('=save')) {
      const entry = JSON.parse(options.body).entry;
      ids.push(entry.id);
      return { ok: true, json: async () => ({ entry: { ...entry, id: 'row1' } }) };
    }
    check(url.endsWith('=upload'), 'unexpected request');
    return { ok: ++attempts > 1, status: attempts === 1 ? 500 : 200, json: async () => ({}) };
  };
  const source = read('log.js').split('  if (document.readyState')[0];
  const save = new Function('document', 'fetch', 'FormData',
    'return ' + source.slice(source.indexOf('(function ()')) +
    'pendingImageFile = {}; return saveEntry; })();')(document, fetch, class { append() {} });
  const event = { preventDefault() {} };
  await Promise.all([save(event), save(event)]);
  check(ids.length === 1 && fields.formError.textContent.includes('Entry saved'),
    'partial success must be reported and concurrent submits ignored');
  await save(event);
  check(ids.join(',') === ',row1' && attempts === 2 && fields.formError.hidden,
    'retry must update the saved entry and clear the error');
}
run().catch(error => { console.error(error); process.exitCode = 1; });
