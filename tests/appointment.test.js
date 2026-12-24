// Run with node tests/appointment.test.js. Uses a fake mail program; sends nothing.
const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawn, execFileSync } = require('child_process');

const root = path.join(__dirname, '..');
const work = fs.mkdtempSync(path.join(os.tmpdir(), 'appointment-'));
const read = file => fs.readFileSync(path.join(root, file), 'utf8').replaceAll('/home/tmp', work);
const check = (ok, message) => { if (!ok) throw new Error(message); };
const port = 20000 + process.pid % 20000;

async function run() {
  fs.mkdirSync(path.join(work, 'web'));
  fs.writeFileSync(path.join(work, 'web/appointment.php'), read('appointment.php'));
  const tool = command => execFileSync('php', ['--', command],
    { input: read('tools/appointment-requests.php'), encoding: 'utf8' });
  // Saves arguments and message; rejects recipients listed in the "reject" file.
  const fake = path.join(work, 'sendmail');
  fs.writeFileSync(fake, `#!/bin/sh
f=$(mktemp ${work}/mail.XXXXXX); { echo "ARGS $*"; cat; } > "$f"
to=$(grep -m1 '^To: ' "$f" | tr -d '\\r'); ! grep -qxF "$to" ${work}/reject
`, { mode: 0o755 });
  const reject = (...list) => fs.writeFileSync(path.join(work, 'reject'), list.map(a => `To: ${a}\n`).join(''));
  const mails = () => fs.readdirSync(work).filter(f => f.startsWith('mail.')).map(f => {
    const text = fs.readFileSync(path.join(work, f), 'utf8').replaceAll('\r', '');
    fs.unlinkSync(path.join(work, f));
    return text;
  });
  const server = spawn('php', ['-d', `sendmail_path=${fake} -t -i`, '-S', `127.0.0.1:${port}`,
    '-t', path.join(work, 'web')], { stdio: 'ignore' });
  const post = (extra = {}) => fetch(`http://127.0.0.1:${port}/appointment.php`, {
    method: 'POST', redirect: 'manual', body: new URLSearchParams({ name: 'Zoë Sample',
      email: 'customer@example.com', phone: '', town: 'Longview', when: 'Thursday', website: '', ...extra }) });
  const jen = 'jen@jentalent.com', copy = 'jeniffer@jeniffer.org';
  try {
    reject();
    for (let i = 0; ; i++) {
      try { await fetch(`http://127.0.0.1:${port}/appointment.php`); break; }
      catch (error) { if (i > 50) throw error; await new Promise(r => setTimeout(r, 100)); }
    }
    let response = await post();
    let sent = mails();
    check(response.status === 303 && response.headers.get('location') === '/thanks.html', 'success must redirect');
    check(sent.length === 2 && [jen, copy].every(a => sent.filter(m => m.includes(`\nTo: ${a}\n`)).length === 1),
      'each recipient must get one message');
    check(sent.every(m => m.split('\n')[0].includes(`-f${jen}`)), 'envelope sender must be on jentalent.com');
    check(sent.every(m => m.includes('\nReply-To: customer@example.com\n') && !/^bcc:/im.test(m)), 'Reply-To or Bcc is wrong');
    check(!sent.find(m => m.includes(`To: ${jen}\n`)).includes(copy), 'copy address leaked');
    check(tool('list').includes('customer@example.com'), 'request must be stored');

    for (const bad of [{ website: 'x' }, { email: 'nope' }, { email: 'a@b.com\r\nBcc: c@d.com' }, { town: '' }]) {
      check((await post(bad)).status >= 400 && mails().length === 0, 'invalid input must not send');
    }
    reject(copy);
    check((await post()).status === 303, 'one accepted message is enough');
    reject(jen, copy);
    response = await post();
    const page = await response.text();
    check(response.status === 503 && !page.includes(copy), 'total failure must be reported without the copy address');
    const status = tool('status');
    check((status.match(/FAILED/g) || []).length === 3 && !/Zoë|@|Longview/.test(status),
      'delivery log must record failures without personal details');
    check((tool('list').match(/customer@/g) || []).length === 3, 'failed requests must be recoverable');
    const mode = fs.statSync(path.join(work, 'appointment-requests/requests.sqlite')).mode & 0o777;
    check(mode === 0o660, 'store must be group writable and private');

    execFileSync('php', ['-r', `(new PDO('sqlite:${work}/appointment-requests/requests.sqlite'))->exec('UPDATE requests SET created=created-15*86400');`]);
    check(tool('purge').includes('Removed 3 requests and 0'), 'old requests must be purged');

    // A broken store must not block email.
    fs.renameSync(path.join(work, 'appointment-requests'), path.join(work, 'gone'));
    fs.writeFileSync(path.join(work, 'appointment-requests'), '');
    reject(); mails();
    check((await post()).status === 303 && mails().length === 2, 'storage failure must not stop email');
    await post();
    check((await post()).status === 429, 'rate limit must still apply');
    console.log('appointment tests passed');
  } finally {
    server.kill();
    fs.rmSync(work, { recursive: true, force: true });
  }
}
run().catch(error => { console.error(error); process.exitCode = 1; });
