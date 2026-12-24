// A mail server that delivers nothing: it keeps what it gets and shows it over HTTP, newest first.
// It runs as its own process, because WP-CLI stops the one of the tests while it works.
import { execFileSync, spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer as http } from 'node:http';
import { createServer as tcp } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { TLSSocket } from 'node:tls';
import { fileURLToPath } from 'node:url';

/** Starts it. Ports: smtp; tls, with a certificate nobody signed; silent, which never answers. */
export async function mailServer() {
  const child = spawn(process.execPath, [fileURLToPath(import.meta.url), 'run'], { stdio: ['pipe', 'pipe', 'inherit'] });
  process.on('exit', () => child.kill());
  const ports = JSON.parse(await new Promise((resolve) => child.stdout.once('data', resolve)));
  const get = async (path) => (await fetch(`http://127.0.0.1:${ports.http}/${path}`, {})).json();
  return { ...ports, inbox: () => get('messages'), logins: () => get('logins') };
}

const messages = [];
const logins = [];
const word = (text) => text.replace(/\?=\s+=\?/g, '?==?').replace(/=\?[\w-]+\?([bq])\?([^?]*)\?=/gi, (all, kind, data) => (/b/i.test(kind) ? Buffer.from(data, 'base64') : quoted(data.replace(/_/g, ' '))).toString('latin1'));
const quoted = (text) => Buffer.from(text.replace(/=\r?\n/g, '').replace(/=([0-9a-f]{2})/gi, (all, hex) => String.fromCharCode(parseInt(hex, 16))), 'latin1');
const utf8 = (text) => Buffer.from(text, 'latin1').toString('utf8');
const people = (text = '') => (text.match(/(?:"(?:\\.|[^"])*"|[^,"])+/g) ?? []).map((one) => {
  const [, name, address] = one.match(/^\s*(.*?)\s*<([^>]*)>\s*$/) ?? [null, '', one.trim()];
  return { Name: utf8(word(name)).replace(/^"|"$/g, '').replace(/\\(.)/g, '$1'), Address: address };
});
function part(source) {
  const at = source.search(/\r\n\r\n/);
  const headers = {};
  for (const line of source.slice(0, at).replace(/\r\n[ \t]+/g, ' ').split('\r\n')) headers[line.split(':')[0].toLowerCase()] ??= line.slice(line.indexOf(':') + 1).trim();
  const type = headers['content-type'] ?? 'text/plain';
  const body = source.slice(at + 4);
  const boundary = type.match(/^multipart\/.*boundary="?([^";]+)/i)?.[1];
  const result = { headers, Text: '', HTML: '', Files: [] };
  if (boundary) {
    for (const piece of body.split(`--${boundary}`).slice(1, -1).map((p) => part(p.replace(/^\r\n/, '')))) {
      result.Text ||= piece.Text;
      result.HTML ||= piece.HTML;
      result.Files.push(...piece.Files);
    }
    return result;
  }
  const encoding = (headers['content-transfer-encoding'] ?? '').toLowerCase();
  const data = encoding === 'base64' ? Buffer.from(body, 'base64') : encoding === 'quoted-printable' ? quoted(body) : Buffer.from(body, 'latin1');
  const file = type.match(/name="?([^";]+)/i)?.[1];
  if (file) result.Files.push({ name: file, size: data.length });
  else result[/^text\/html/i.test(type) ? 'HTML' : 'Text'] = data.toString('utf8');
  return result;
}
function keep(from, to, source) {
  const { headers, ...content } = part(source);
  const seen = [...people(headers.to), ...people(headers.cc)];
  messages.unshift({ Subject: utf8(word(headers.subject ?? '')), From: people(headers.from)[0], To: people(headers.to), Cc: people(headers.cc), ReplyTo: people(headers['reply-to']), Bcc: to.filter((a) => !seen.some((s) => s.Address === a)), ReturnPath: from, ...content });
}

function talk(socket, server, secure = null) {
  let from = '';
  let to = [];
  let data = null;
  let login = null;
  let rest = '';
  const say = (text) => socket.write(`${text}\r\n`);
  const enter = (user, password) => {
    logins.push({ server, user, password, secure: Boolean(secure) });
    say(password === 'refused' ? '535 5.7.8 Error: authentication failed' : '235 Welcome');
  };
  const plain = (text) => Buffer.from(text, 'base64').toString();
  if (!secure) say('220 fake ESMTP');
  socket.on('error', () => {});
  const read = (chunk) => {
    rest += chunk.toString('latin1');
    for (let end; (end = rest.indexOf('\r\n')) >= 0;) {
      const line = rest.slice(0, end);
      rest = rest.slice(end + 2);
      if (data) {
        if (line !== '.') data.push(line.replace(/^\./, ''));
        else {
          keep(from, to, data.join('\r\n'));
          data = null;
          say('250 Kept');
        }
      } else if (login) {
        login.push(plain(line));
        if (login.length < 2) say('334 UGFzc3dvcmQ6');
        else {
          enter(...login);
          login = null;
        }
      } else if (/^EHLO/i.test(line)) say(`250-fake\r\n250-8BITMIME\r\n${server === 'tls' && !secure ? '250-STARTTLS\r\n' : ''}250 AUTH LOGIN PLAIN`);
      else if (/^STARTTLS/i.test(line)) {
        socket.removeListener('data', read);
        say('220 Go ahead');
        talk(new TLSSocket(socket, { isServer: true, ...certificate }), server, true);
        return;
      } else if (/^AUTH LOGIN/i.test(line)) {
        login = [];
        say('334 VXNlcm5hbWU6');
      } else if (/^AUTH PLAIN /i.test(line)) enter(...plain(line.slice(11)).split('\0').slice(1));
      else if (/^MAIL FROM/i.test(line)) {
        from = line.match(/<(.*?)>/)[1];
        to = [];
        say('250 OK');
      } else if (/^RCPT TO:<refused@/i.test(line)) say('550 No such person');
      else if (/^RCPT TO/i.test(line)) {
        to.push(line.match(/<(.*?)>/)[1]);
        say('250 OK');
      } else if (/^DATA/i.test(line)) {
        data = [];
        say('354 Go on');
      } else if (/^QUIT/i.test(line)) {
        say('221 Bye');
        socket.end();
      } else say('250 OK');
    }
  };
  socket.on('data', read);
}

let certificate;
if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const folder = mkdtempSync(join(tmpdir(), 'mail-'));
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-subj', '/CN=localhost', '-keyout', `${folder}/key`, '-out', `${folder}/cert`], { stdio: 'ignore' });
  certificate = { key: readFileSync(`${folder}/key`), cert: readFileSync(`${folder}/cert`) };
  rmSync(folder, { recursive: true });
  const open = (server) => new Promise((resolve) => server.listen(0, () => resolve(server.address().port)));
  const ports = {
    smtp: await open(tcp((socket) => talk(socket, 'smtp'))),
    tls: await open(tcp((socket) => talk(socket, 'tls'))),
    silent: await open(tcp((socket) => socket.on('error', () => {}))),
    http: await open(http((request, response) => response.end(JSON.stringify(request.url === '/logins' ? logins : messages)))),
  };
  console.log(JSON.stringify(ports));
  process.stdin.on('end', () => process.exit()).resume(); // The tests are over.
}
