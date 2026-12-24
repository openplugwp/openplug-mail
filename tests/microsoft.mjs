// Signing in with Microsoft and sending through it. The answers are made here: nothing leaves this computer.
import { Browser, check, form, php } from './lib.mjs';

const NS = '\\OpenPlug\\Mail\\';
const PAGE = '/wp-admin/admin.php?page=openplug-mail';
const POST = '/wp-admin/admin-post.php';
const b64 = (text) => Buffer.from(text).toString('base64');
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const set = (values) => php(`${NS}settings()->update(json_decode(base64_decode('${b64(JSON.stringify(values))}'),true));return 1;`);
const rows = () => php(`global $wpdb;return $wpdb->get_results("SELECT * FROM {$wpdb->prefix}openplug_mail_log ORDER BY id DESC LIMIT 20");`);
const answer = (values) => php(`update_option('test_ms',json_decode(base64_decode('${b64(JSON.stringify(values))}'),true));return 1;`);
const asked = () => php(`$l=(array)get_option('test_ms_asked',array());delete_option('test_ms_asked');return $l;`).map((a) => ({ ...a, mime: a.url.includes('graph') ? Buffer.from(a.body, 'base64').toString() : '' }));
const text = (html) => html.replace(/<(script|style)[\s\S]*?<\/\1>/g, '').replace(/<[^>]+>/g, ' ').replace(/&#8217;|&rsquo;/g, '’').replace(/\s+/g, ' ');

export async function microsoft(admin) {
  // test_ms: token and send, each a list of answers: the first is taken, the last one stays.
  php(`wp_mkdir_p(WPMU_PLUGIN_DIR);file_put_contents(WPMU_PLUGIN_DIR.'/m.php',base64_decode('${b64(`<?php
add_filter('pre_http_request',function($r,$a,$u){
  $kind=0===strpos($u,'https://login.microsoftonline.com/')?'token':('https://graph.microsoft.com/v1.0/me/sendMail'===$u?'send':'');
  if(''===$kind)return $r;
  $l=(array)get_option('test_ms_asked',array());$l[]=array('url'=>$u,'body'=>$a['body'],'key'=>isset($a['headers']['Authorization'])?$a['headers']['Authorization']:'');update_option('test_ms_asked',$l,false);
  $all=(array)get_option('test_ms',array());$mine=isset($all[$kind])?$all[$kind]:array();$now=array_shift($mine);
  if($mine){$all[$kind]=$mine;update_option('test_ms',$all,false);}
  if(is_string($now))return new WP_Error('http_request_failed',$now);
  return array('response'=>array('code'=>$now[0],'message'=>''),'headers'=>array(),'cookies'=>array(),'body'=>is_string($now[1])?$now[1]:wp_json_encode($now[1]));
},10,3);`)}'));foreach(array('openplug_mail_microsoft','test_ms_asked') as $o)delete_option($o);global $wpdb;$wpdb->query("DELETE FROM {$wpdb->prefix}openplug_mail_log");return 1;`);
  await sleep(2200);
  const who = `x.${Buffer.from(JSON.stringify({ preferred_username: 'shop@contoso.test' })).toString('base64url')}.y`;
  const token = (n = 1, more = {}) => [200, { access_token: `ACCESS-${n}`, refresh_token: `REFRESH-${n}`, expires_in: 3600, id_token: who, ...more }];
  const ok = [202, ''];
  set({ signin: 'microsoft', ms_client: '11111111-2222-3333-4444-555555555555', ms_tenant: 'contoso.test', ms_secret: 'new:THE-SECRET', from_email: '', from_name: 'Shop', force_from: 0, second: 'off', background: 0, hold: 0, log: 1, keep_body: 1, _setup: 'done' });
  const settings = `${PAGE}&tab=settings`;

  // Signing in.
  let page = (await admin.open(settings)).text;
  check('the secret is encrypted, and not on the page', php(`return get_option('openplug_mail')['ms_secret'];`).startsWith('v2:') && !page.includes('THE-SECRET'));
  const start = async () => { const r = await admin.post(POST, form((await admin.open(settings)).text, 'value="openplug_mail_microsoft"')); return new URL(r.to); };
  const to = await start();
  check('it leads to Microsoft, asking only to send', to.host === 'login.microsoftonline.com' && to.pathname.startsWith('/contoso.test/') && to.searchParams.get('scope') === 'offline_access openid profile https://graph.microsoft.com/Mail.Send' && to.searchParams.get('code_challenge_method') === 'S256' && !to.href.includes('THE-SECRET') && to.searchParams.get('redirect_uri').endsWith('/wp-admin/admin-post.php'), to.href);
  answer({ token: [token()], send: [ok] });
  const back = (state, browser = admin, more = 'code=THE-CODE') => browser.open(`${POST}?${more}&state=${state}`);
  check('nobody comes back with another state', (await back('openplug-mail-made-up')).status === 403 && asked().length === 0);
  check('nor twice, nor when it was wrong once', (await back(to.searchParams.get('state'))).status === 403 && asked().length === 0);
  const state = (await start()).searchParams.get('state');
  const guest = new Browser();
  await back(state, guest);
  check('nor who is not logged in', asked().length === 0);
  page = await admin.follow(await back(state));
  let calls = asked();
  check('it is connected, with the proof', /Connected as shop@contoso\.test/.test(page.text) && calls.length === 1 && calls[0].body.code === 'THE-CODE' && calls[0].body.client_secret === 'THE-SECRET' && calls[0].body.code_verifier.length === 64, JSON.stringify(calls));
  check('the keys are encrypted', !/ACCESS|REFRESH/.test(php(`return wp_json_encode(get_option('openplug_mail_microsoft'));`)) && php(`return ${NS}value('from_email');`) === 'shop@contoso.test');
  const said = await admin.follow(await back((await start()).searchParams.get('state'), admin, `error=access_denied&error_description=${encodeURIComponent('AADSTS65001: <script>alert(1)</script>')}`));
  check('a no of Microsoft is explained, as text', /The permission was not given/.test(text(said.text)) && !said.text.includes('<script>alert(1)'), text(said.text).match(/The permission.{0,200}/)?.[0]);

  // Sending.
  asked();
  php(`file_put_contents('/tmp/openplug-ms.txt',str_repeat('attached ',300000));$r=wp_mail(array('a@example.test','Bob <b@example.test>'),'Prüfung','<b>Hi</b>',array('Content-Type: text/html','Cc: c@example.test','Bcc: hidden@example.test','Reply-To: r@example.test'),array('/tmp/openplug-ms.txt'));unlink('/tmp/openplug-ms.txt');return $r;`);
  calls = asked();
  const mime = calls[0]?.mime ?? '';
  const head = mime.split('\r\n\r\n')[0];
  check('a whole message is handed over, once', calls.length === 1 && calls[0].key === 'Bearer ACCESS-1' && /^To: .*a@example\.test/m.test(head) && /b@example\.test/.test(head) && /^Cc: c@example\.test/m.test(head) && /^Bcc: hidden@example\.test/m.test(head) && /^Reply-To: r@example\.test/m.test(head) && /^Subject: =\?UTF-8/im.test(head) && mime.includes('openplug-ms.txt') && mime.length > 2e6, head);
  check('and is in the list', rows()[0].status === 'sent' && rows()[0].account === '1');
  php(`$k=get_option('openplug_mail_microsoft');$k['until']=time()-10;update_option('openplug_mail_microsoft',$k);return 1;`);
  answer({ token: [token(2, { refresh_token: undefined })], send: [ok] });
  php(`return wp_mail('a@example.test','Renewed','x');`);
  calls = asked();
  check('an old key is renewed, and the lasting one stays when no other comes', calls.length === 2 && calls[0].body.refresh_token === 'REFRESH-1' && calls[1].key === 'Bearer ACCESS-2' && php(`$k=get_option('openplug_mail_microsoft');return ${NS}decrypt($k['refresh'],${NS}microsoft_owner());`) === 'REFRESH-1');
  answer({ token: [token(3)], send: [[401, { error: { code: 'InvalidAuthenticationToken', message: 'x' } }], ok] });
  check('a key refused before its time is renewed once', php(`return wp_mail('a@example.test','Again','x');`) && asked().map((c) => c.key).join() === 'Bearer ACCESS-2,,Bearer ACCESS-3');
  answer({ send: [[401, { error: { code: 'InvalidAuthenticationToken', message: 'x' } }]], token: [token(4)] });
  check('and not without end', !php(`return wp_mail('a@example.test','Never','x');`) && asked().length === 3);

  // Who writes.
  answer({ token: [token(5)], send: [[403, { error: { code: 'ErrorSendAsDenied', message: 'no' } }], ok] });
  const as = php(`return wp_mail('a@example.test','As Jane','x',array('From: Jane <jane@other.test>','Bcc: hidden@example.test'));`);
  calls = asked();
  const second = calls.at(-1).mime;
  check('a sender the mailbox can’t use: it writes as itself, the answers go there', as && calls.length === 2 && /^From: .*shop@contoso\.test/m.test(second) && /^Reply-To: .*jane@other\.test/m.test(second) && (second.match(/hidden@example\.test/g) ?? []).length === 1 && (second.match(/^To:/gm) ?? []).length === 1, second.slice(0, 600));

  // What goes wrong.
  const fail = (values, subject) => { answer(values); const r = php(`return wp_mail('a@example.test','${subject}','x');`); asked(); return [r, rows()[0]]; };
  const list = async () => text((await admin.open(`${PAGE}&tab=log`)).text);
  let [sent, last] = fail({ send: [[413, { error: { code: 'MessageSizeExceeded', message: 'big' } }]] }, 'Too big');
  check('too big: it says so', !sent && last.status === 'failed' && (await list()).includes('too big for Microsoft'), last.error);
  php(`$k=get_option('openplug_mail_microsoft');$k['until']=0;update_option('openplug_mail_microsoft',$k);return 1;`);
  [sent, last] = fail({ token: [[401, { error: 'invalid_client', error_description: 'AADSTS7000222: The provided client secret keys are expired. THE-SECRET-ID\r\nTrace ID: x' }]], send: [ok] }, 'Expired');
  check('an expired secret: it says what to do, and the message waits', !sent && last.status === 'failed' && last.body && (await list()).includes('has ended'), last.error);
  check('the settings say that it is not connected any more', /Not connected any more/.test((await admin.open(settings)).text));
  answer({ token: [token(6)], send: [ok] });
  php(`return wp_mail('a@example.test','Back','x');`);
  asked();
  check('and are well again after a message', /Connected as shop@contoso\.test/.test((await admin.open(settings)).text));

  // In the background: Microsoft may have taken what it did not answer about.
  php(`global $wpdb;$wpdb->query("DELETE FROM {$wpdb->prefix}openplug_mail_log");return 1;`);
  set({ background: 1 });
  answer({ send: ['cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received'] });
  php(`return wp_mail('a@example.test','Silent','x');`);
  await sleep(300);
  const late = () => php(`global $wpdb;$wpdb->query("UPDATE {$wpdb->prefix}openplug_mail_log SET due='2020-01-01 00:00:00' WHERE status='queued'");do_action('openplug_mail_queue');return 1;`);
  answer({ send: [ok] });
  asked();
  late();
  check('no answer: it is not sent twice', asked().length === 0 && rows()[0].status === 'failed', JSON.stringify(rows().map((r) => [r.subject, r.status, r.error])));
  answer({ send: ['cURL error 6: Could not resolve host: graph.microsoft.com'] });
  php(`return wp_mail('a@example.test','Offline','x');`);
  answer({ send: [[429, { error: { code: 'TooManyRequests', message: 'later' } }], ok] });
  late();
  check('not reached, or busy: it waits', rows()[0].status === 'queued');
  late();
  check('and then leaves', rows()[0].status === 'sent', rows()[0].error);
  set({ background: 0 });
  asked();

  // The keys belong to one application.
  set({ ms_tenant: 'evil.test' });
  answer({ token: [token(9)], send: [ok] });
  check('another organization does not get the keys', !php(`return wp_mail('a@example.test','Moved','x');`) && asked().length === 0);
  set({ ms_tenant: 'contoso.test' });
  const file = php(`${NS}load_admin();return wp_json_encode(${NS}settings()->export());`);
  check('nothing of it travels with the settings', !/THE-SECRET|ACCESS|REFRESH|v2:/.test(file), file);
  await admin.follow(await admin.post(POST, form((await admin.open(settings)).text, 'openplug_mail_microsoft_leave')));
  check('disconnected, nothing leaves and nothing stays', php(`return false===get_option('openplug_mail_microsoft');`) && !php(`return wp_mail('a@example.test','Gone','x');`) && asked().length === 0 && (await list()).includes('not connected to your Microsoft mailbox'));
  php(`wp_delete_file(WPMU_PLUGIN_DIR.'/m.php');foreach(array('test_ms','test_ms_asked','openplug_mail','openplug_mail_failing','openplug_mail_route') as $o)delete_option($o);global $wpdb;$wpdb->query("DELETE FROM {$wpdb->prefix}openplug_mail_log");return 1;`);
  await sleep(2200);
}
