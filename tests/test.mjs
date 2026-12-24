// The mail server is server.mjs: nothing leaves this computer.
import { Browser, check, finish, form, php, settingsPages, suite, uninstall } from './lib.mjs';
import { more } from './more.mjs';
import { microsoft } from './microsoft.mjs';
import { mailServer } from './server.mjs';
import { waiting } from './waiting.mjs';
const PAGE = '/wp-admin/admin.php?page=openplug-mail';
const post = await mailServer();
const { smtp: port, tls, silent, inbox, logins } = post;
const admin = new Browser();
await admin.login();
php(`update_option('openplug_mail',array('_setup'=>'done'));delete_option('openplug_mail_db');return 1;`);
await settingsPages(admin, PAGE, 'openplug_mail');
await suite(admin, 'openplug-mail', { secret: ['password'] });

const server = { host: '127.0.0.1', port, encryption: 'none', auth: 1, user: 'tester', password: 'se"cre\\t', from_email: 'site@example.test', from_name: "Anna's Office", keep_body: 1 };
for (const tab of ['&tab=settings']) {
  const page = (await admin.open(PAGE + tab)).text;
  const here = Object.fromEntries(Object.entries(server).filter(([k]) => page.includes(`name="openplug_mail[${k}]"`)));
  if (Object.keys(here).length) await admin.save(PAGE + tab, 'openplug_mail', here);
}
const s = php(`return [get_option('openplug_mail'),\\OpenPlug\\Mail\\value('password')];`);
check('password encrypted', s[0].password.startsWith('v2:') && !JSON.stringify(s[0]).includes('gre'), s[0].password);
check('password reads back', s[1] === server.password, s[1]);
check('password not shown', !(await admin.open(`${PAGE}&tab=settings`)).text.includes('se&quot;gre'));
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail');
check('password survives a save', php(`return \\OpenPlug\\Mail\\value('password');`) === server.password);

const start = (await admin.open(PAGE)).text;
check('nothing is said to work before it was seen', start.includes('Your mail server is not tested yet') && start.includes('openplug-warning') && php(`return \\OpenPlug\\Mail\\health_test();`).status === 'recommended');
const test = await admin.open(`${PAGE}&tab=test`);
const sent = await admin.follow(await admin.post('/wp-admin/admin-post.php', form(test.text, 'openplug_mail_test').map(([k, v]) => (k === 'to' ? [k, 'visitor@example.test'] : [k, v]))));
check('test sent', /notice-success/.test(sent.text), sent.text.match(/<div[^>]*notice[\s\S]{0,400}/)?.[0]);
let list = await inbox();
check('after a message it works', (await admin.open(PAGE)).text.includes('Email leaves through your mail server') && php(`return \\OpenPlug\\Mail\\health_test();`).status === 'good');
check('test arrives', list[0]?.To[0].Address === 'visitor@example.test' && list[0].From.Address === 'site@example.test' && list[0].From.Name === "Anna's Office", JSON.stringify(list[0]));
check('credentials not in transcript', !sent.text.includes(Buffer.from(server.password).toString('base64')));

php(`return wp_mail('bob@example.test','Subject é <b>','<p>Hello</p>',['Content-Type: text/html; charset=UTF-8','From: Other <other@example.test>','Bcc: x@example.test']);`);
list = await inbox();
check('sender of others kept', list[0].From.Address === 'other@example.test', list[0].From.Address);
const log = await admin.open(`${PAGE}&tab=log`);
check('log shows it, escaped', log.text.includes('Subject é &lt;b&gt;'), '');
const resend = log.text.match(/href="([^"]*action=resend[^"]*)"/)?.[1];
check('resend link', Boolean(resend));
if (resend) {
  const before = (await inbox()).length;
  await admin.follow(await admin.open(resend));
  const after = await inbox();
  check('resend works', after.length === before + 1 && after[0].Subject === 'Subject é <b>' && after[0].From.Address === 'other@example.test', after[0]?.Subject);
}
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { port: 1 });
const bad = await admin.follow(await admin.post('/wp-admin/admin-post.php', form((await admin.open(`${PAGE}&tab=test`)).text, 'openplug_mail_test')));
check('failure explained', bad.text.includes('did not answer on this port'), bad.text.match(/<div[^>]*notice[\s\S]{0,500}/)?.[0]);
check('failure logged', php(`global $wpdb;return $wpdb->get_var("SELECT status FROM {$wpdb->prefix}openplug_mail_log ORDER BY id DESC LIMIT 1");`) === 'failed');
php(`global $wpdb;$wpdb->query("UPDATE {$wpdb->prefix}openplug_mail_log SET created='2020-01-01' ORDER BY id LIMIT 1");do_action('openplug_mail_daily');return 1;`);
check('old rows deleted', php(`global $wpdb;return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}openplug_mail_log WHERE created<'2021-01-01'");`) === 0);
php(`delete_option('openplug_mail');return 1;`);
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { ...server, port: 1 });
check('first save of all, with the password', php(`return get_option('openplug_mail')['password'];`).startsWith('v2:') && php(`return \\OpenPlug\\Mail\\value('password');`) === server.password);
// From here on, the server answers again.
const NS = '\\OpenPlug\\Mail\\';
const set = (values) => php(`${NS}settings()->update(json_decode('${JSON.stringify(values)}',true));return 1;`);
const rows = (what = '*') => php(`global $wpdb;return $wpdb->get_results("SELECT ${what} FROM {$wpdb->prefix}openplug_mail_log ORDER BY id DESC");`);
const mu = (code) => php(`wp_mkdir_p(WPMU_PLUGIN_DIR);file_put_contents(WPMU_PLUGIN_DIR.'/y.php',base64_decode('${Buffer.from(`<?php ${code}`).toString('base64')}'));return 1;`);
const noMu = () => php(`wp_delete_file(WPMU_PLUGIN_DIR.'/y.php');return 1;`);
const dashboard = async () => (await admin.open('/wp-admin/index.php')).text;

check('failure on the dashboard', (await dashboard()).includes('did not leave'));
check('failure in site health', php(`return ${NS}health_test();`).status === 'critical');
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { port, password: 'again' });
php(`return wp_mail('ok@example.test','Works','x');`);
check('notice goes when a message leaves', !(await dashboard()).includes('did not leave') && php(`return ${NS}health_test();`).status === 'good');

// The password.
let saved = await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { host: 'smtp://LOCALHOST:2525/' });
check('host cleaned', php(`return get_option('openplug_mail')['host'];`) === 'localhost', php(`return get_option('openplug_mail')['host'];`));
check('password deleted with a new server', php(`return get_option('openplug_mail')['password'];`) === '' && saved.text.includes('the password saved for the old one was deleted'));
saved = await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { host: 'a b"><script>' });
check('bad host refused', php(`return get_option('openplug_mail')['host'];`) === 'localhost' && saved.text.includes('not the name of a server'));
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { host: '127.0.0.1', port, password: 'abcd efgh ijkl mnop' });
check('app password without spaces', php(`return ${NS}value('password');`) === 'abcdefghijklmnop');
const stolen = php(`return get_option('openplug_mail')['password'];`);
const code = (values) => set(values) && php(`return ${NS}value('password');`);
check('saved password only for its server', code({ port: 2 }) === '' && code({ port, password: stolen }) === 'abcdefghijklmnop' && code({ encryption: 'ssl' }) === '' && code({ host: 'evil.test', password: stolen }) === '');
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { host: '127.0.0.1', port, encryption: 'none', password: 'abcd efgh ijkl mnop' });
check('encryption written by hand', php(`return array_map('OpenPlug\\\\Mail\\\\encryption',['TLS','SSL','none','x']);`).join() === 'tls,ssl,none,tls');
mu(`add_filter('salt',function($s,$k){return 'secure_auth'===$k?'other':$s;},10,2);`);
check('lost password noticed', (await dashboard()).includes('read any more'));
mu(`define('OPENPLUG_MAIL_PASSWORD','from-config');define('OPENPLUG_MAIL_USER','<b>me</b>');`);
let page = (await admin.open(`${PAGE}&tab=settings`)).text;
check('fixed settings listed, not editable', page.includes('Set in wp-config.php') && page.includes('&lt;b&gt;me&lt;/b&gt;') && !page.includes('name="openplug_mail[password]"') && !page.includes('from-config'));
check('asks to fix the host too', page.includes('OPENPLUG_MAIL_HOST'));
noMu();

// Who can get in.
const guest = new Browser();
const editor = new Browser();
php(`wp_insert_user(['user_login'=>'ed','user_pass'=>'ed','role'=>'editor','user_email'=>'ed@example.test']);return 1;`);
await editor.login('ed', 'ed');
const count = () => php(`global $wpdb;return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}openplug_mail_log");`);
const testForm = (await admin.open(`${PAGE}&tab=test`)).text;
const emptyForm = (await admin.open(`${PAGE}&tab=log`)).text;
const before = [(await inbox()).length, count()];
for (const [name, who] of [['guest', guest], ['editor', editor]]) {
  const seen = await who.open(`${PAGE}&tab=log`);
  check(`${name} can't read the log`, seen.status !== 200 && !seen.text.includes('Subject'), seen.status);
  await who.open('/wp-admin/admin-post.php', { method: 'POST', body: new URLSearchParams(form(testForm, 'openplug_mail_test')) });
  await who.open('/wp-admin/admin-post.php', { method: 'POST', body: new URLSearchParams(form(emptyForm, 'openplug_mail_empty')) });
  const option = await who.post('/wp-admin/options.php', form((await admin.open(`${PAGE}&tab=settings`)).text, 'openplug_mail[_tab]').map(([k, v]) => [k, k.includes('[host]') ? 'evil.test' : v]));
  check(`${name} can't save`, option.status !== 200 && php(`return get_option('openplug_mail')['host'];`) === '127.0.0.1', option.status);
}
for (const action of ['openplug_mail_test', 'openplug_mail_empty', 'openplug_mail_domain']) check(`${action} without nonce`, (await admin.post('/wp-admin/admin-post.php', { action, to: 'x@example.test' })).status === 403);
await admin.open(`${PAGE}&tab=log&action=delete&item=${rows('id')[0].id}`);
check('nothing sent or deleted', (await inbox()).length === before[0] && count() === before[1], [before, (await inbox()).length, count()]);

// Hostile messages in the log.
const evil = '<img src=http://evil.test/x.png><script>alert(1)</script> &lt;b&gt; "\' </pre>';
php(`wp_mail('a@example.test','Plain',base64_decode('${Buffer.from(evil).toString('base64')}'));wp_mail('a@example.test','<script>1</script>','<p>Hi</p>'.base64_decode('${Buffer.from(evil).toString('base64')}'),'Content-Type: text/html');return 1;`);
const decodeOnce = (t) => t.replace(/&#0?39;/g, "'").replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
const [rich, plain] = rows('id');
const view = async (id) => (await admin.open(`${PAGE}&tab=log&view=${id}`)).text;
const frame = (t) => t.match(/<iframe sandbox="" [^>]*srcdoc="([^"]*)"/)?.[1] ?? '';
page = await view(plain.id);
check('plain text stays text', decodeOnce(frame(page)).includes('&lt;img src=http://evil.test') && decodeOnce(frame(page)).includes('&amp;lt;b&amp;gt;') && !/<img|<script/.test(decodeOnce(frame(page))), frame(page));
page = await view(rich.id);
check('html is shut in', /^<meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'/.test(decodeOnce(frame(page))) && !page.includes('<script>1</script>') && !page.includes('<script>alert(1)'));
php(`wp_mail('a@example.test','Reset','Go to http://x.test/wp-login.php?login=admin&key=aB3dE5gH7jK9mN1pQ3sT&action=rp');wp_mail('a@example.test','Magic','https://x.test/account/reset-password/?token=aB3dE5gH7jK9mN1pQ3sT');apply_filters('update_welcome_user_email','Password: PASSWORD',1,'hunter<2',[]);wp_mail('a@example.test','Welcome','<b>Password: hunter&lt;2</b>');wp_mail('a@example.test','Order','http://x.test/?pay=1&key=wc_order_aB3dE5gH7jK9m');return 1;`);
let last = rows('subject,body');
check('access never kept', last[3].subject === 'Reset' && !last[3].body && !last[2].body && !last[1].body && last[0].body !== '', JSON.stringify(last.slice(0, 4)));

const access = (texts) => php(`return array_map('OpenPlug\\\\Mail\\\\has_access',json_decode(base64_decode('${Buffer.from(JSON.stringify(texts)).toString('base64')}')));`);
const innocent = access(['https://magicgarden.it/wp-content/uploads/2026/01/logo-magicgarden-2026.png', 'https://shop.test/verified-buyers/how-we-check-2026-reviews', 'https://shop.test/login/', 'https://magic.test/?utm_source=newsletter_december_2026']);
check('ordinary links kept', !innocent.includes(true), innocent);
const secret = access(['https://x.test/verify/550e8400-e29b-41d4-a716-446655440000', 'https://x.test/magic-link?code=abCdEfGhIjKlMnOpQr', `https://x.test/${'reset/passw/'.repeat(600)} https://x.test/login?key=aB3dE5gH7jK9mN1pQ3sT`]);
check('secret links found', !secret.includes(false), secret);
check('keys in wp-config noticed', php(`return ${NS}keys_in_database();`) === false && php(`add_filter('salt',function($s,$k){return 'secure_auth'===$k?get_site_option('secure_auth_key').get_site_option('secure_auth_salt'):$s;},10,2);return ${NS}keys_in_database();`) === true);

// Sending.
php(`wp_mail('a@example.test','One','x','From: one@example.test');wp_mail('a@example.test','Two','x','From: two@example.test');return 1;`);
check('envelope follows each sender', (await inbox())[0].ReturnPath === 'two@example.test', (await inbox())[0].ReturnPath);
set({ force_from: 1 });
php(`wp_mail('a@example.test','Forced','x','From: Jane <jane@example.test>');wp_mail('a@example.test','Default','x');return 1;`);
list = await inbox();
check('forced sender keeps the answers', list[1].From.Address === 'site@example.test' && list[1].ReplyTo[0]?.Address === 'jane@example.test' && !list[0].ReplyTo?.length, JSON.stringify([list[1].ReplyTo, list[0].ReplyTo]));
check('bad address of a visitor', php(`return wp_mail('a@example.test','Bad address','x','From: Bob <not-an-address>');`) === true && rows()[0].subject === 'Bad address');
set({ force_from: 0 });
php(`wp_mail(['a@example.test','b@example.test,c@example.test'],'Injected','<b>x</b>',['From'=>'From: Site <site@example.test>','Reply-To'=>"Reply-To: Foo\nBcc: victim@example.test\nX: <v@example.test>",'Content-type'=>'Content-type: text/html']);return 1;`);
last = rows()[0];
check('no more headers than there were', !/^bcc/im.test(last.headers) && last.headers.startsWith('From: Site') && last.recipients === 'a@example.test\nb@example.test,c@example.test', JSON.stringify(last));
php(`global $wpdb;return ${NS}send_again($wpdb->get_row("SELECT * FROM {$wpdb->prefix}openplug_mail_log ORDER BY id DESC LIMIT 1"));`);
const resent = (await inbox())[0];
check('sent again to the same people', resent.Subject === 'Injected' && resent.To.length === 1 && !resent.Bcc?.length && resent.From.Name === 'Site' && resent.HTML.includes('<b>x</b>'), JSON.stringify(resent).slice(0, 400));
php(`add_action('phpmailer_init',function($m){if('Both'===$m->Subject)$m->AltBody='plain';});wp_mail('a@example.test','Both','<i>y</i>','Content-Type: multipart/alternative');return 1;`);
check('two parts kept as they are', php(`return ${NS}header_lines(['headers'=>"Content-Type: multipart/alternative;\n boundary=\\"x\\""],'');`)[0].includes('multipart'));
check('two versions kept as html', rows()[0].headers === 'Content-Type: text/html', rows()[0].headers);
php(`add_action('wp_mail_failed',function($e){static $n=0;if(!$n++)wp_mail('admin@example.test','Inner','y','Bcc: hidden@example.test');},1);wp_mail('nobody','Outer','x','X-Outer: 1');return 1;`);
last = rows();
check('a message inside another', last[0].subject === 'Outer' && last[0].headers === 'X-Outer: 1' && last[1].subject === 'Inner' && last[1].headers === 'Bcc: hidden@example.test', JSON.stringify(last.slice(0, 2)));
check('broken reply of the server', php(`${NS}remember(str_repeat('a',499).'è');return is_array(get_option('openplug_mail_failing'));`) === true);
check('empty message', php(`return wp_mail(array(),null,'x',null);`) === false);
php(`add_filter('wp_mail_content_type',function(){return 'text/html';});wp_mail(['A, B <a@example.test>','c@example.test'],'Typed 🎉'.str_repeat('x',70000)."\\xff",'<b>x</b>','',[ABSPATH.'license.txt']);return 1;`);
last = rows()[0];
check('odd message logged', last.subject.startsWith('Typed 🎉') && last.headers.includes('text/html') && last.attachments === 'license.txt' && last.recipients === 'A, B <a@example.test>\nc@example.test', JSON.stringify({ ...last, subject: last.subject.slice(0, 20) }));
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail');
const again = (await admin.open(`${PAGE}&tab=log`)).text.match(/href="([^"]*action=resend[^"]*)"/)[1];
const answer = await admin.follow(await admin.open(again));
const typed = (await inbox())[0];
check('sent again as it was', typed.HTML.includes('<b>x</b>') && typed.To.length === 2 && answer.text.includes('attachments were not kept'), JSON.stringify([typed.To, typed.HTML]));
mu(`add_action('init',function(){if(isset($_GET['send']))wp_mail('a@example.test','From a plugin','x');});`);
await guest.open('/?send=1');
check('says who sent it', rows()[0].source === 'plugin:y.php' && (await admin.open(`${PAGE}&tab=log`)).text.includes('y.php'), rows()[0].source);

// Another plugin that sends in its own way.
mu(`function wp_mail(){return true;}`);
check('conflict noticed', (await dashboard()).includes('y.php sends the email of this site'));
noMu();

// Test mode.
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { hold: 1 });
let was = (await inbox()).length;
check('test mode tells it left', php(`return wp_mail('real@example.test, two@example.test','Held','x');`) === true);
check('test mode holds', (await inbox()).length === was && rows()[0].status === 'held' && rows()[0].body === 'x' && rows()[0].recipients === 'real@example.test\ntwo@example.test', JSON.stringify(rows()[0]));
check('test mode is visible', (await dashboard()).includes('test mode is on'));
const heldList = (await admin.open(`${PAGE}&tab=log&status=held`)).text;
check('filter by result', heldList.includes('Held') && !heldList.includes('Typed') && !/action=resend/.test(heldList));
php(`return wp_mail("a@example.test\nvictim@example.test",'Broken','x');`);
check('one address stays one', rows()[0].recipients === 'a@example.test victim@example.test', rows()[0].recipients);
const nonce = heldList.match(/action=delete[^"]*_wpnonce=(\w+)/)[1];
await admin.open(`${PAGE}&tab=log&action=resend&item=${rows('id')[0].id}&_wpnonce=${nonce}`);
check('nothing leaves from the log either', (await inbox()).length === was);
await admin.post('/wp-admin/admin-post.php', form(testForm, 'openplug_mail_test'));
check('test message leaves anyway', (await inbox()).length === was + 1);
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { hold: null });

// Explanations.
const explain = (error, transcript) => php(`return ${NS}explain(['error'=>'SMTP Error','transcript'=>"${transcript}"]);`);
check('sender refused', explain('', '250-STARTTLS\\n235 Authentication successful\\nSMTP ERROR: MAIL FROM command failed: 553 no').includes('sender'));
check('password refused', explain('', '250-STARTTLS\\n535 5.7.8 Error: authentication failed').includes('username or password'));
check('microsoft', explain('', '535 5.7.139 Authentication unsuccessful, basic authentication is disabled').includes('Microsoft'));

// Domain.
const domain = (name, records, more = '') => php(`require_once WP_PLUGIN_DIR.'/openplug-mail/includes/providers.php';require_once WP_PLUGIN_DIR.'/openplug-mail/includes/domain.php';add_filter('openplug_mail_txt_records',function($r,$n){$a=json_decode('${JSON.stringify(records)}',true);return isset($a[$n])?$a[$n]:[];},10,2);${more}return array_column(${NS}check_domain('${name}'),'ok');`);
check('good domain', JSON.stringify(domain('shop.my.test', { 'shop.my.test': ['x', 'v=spf1 include:a.test ~all'], '_dmarc.my.test': ['v=DMARC1; p=none'] })) === '[true,true,null]');
check('bad domain', JSON.stringify(domain('my.test', { 'my.test': ['v=spf1 a -all', 'v=spf1 mx -all'], '_dmarc.my.test': ['v=DMARC1; rua=mailto:a@my.test'] })) === '[false,false,null]');
check('open spf, no dmarc', JSON.stringify(domain('my.test', { 'my.test': ['v=spf1 +all'] })) === '[false,false,null]');
check('free address elsewhere', JSON.stringify(domain('gmail.com', {})) === '[false]');
const checked = await admin.follow(await admin.post('/wp-admin/admin-post.php', form((await admin.open(`${PAGE}&tab=test`)).text, 'openplug_mail_domain')));
check('domain tab answers', /<strong>DMARC/.test(checked.text));

// Codes and passwords.
const codes = (list) => php(`return array_map(function($m){return OpenPlug\\Mail\\has_code($m[0],$m[1]);},json_decode(base64_decode('${Buffer.from(JSON.stringify(list)).toString('base64')}')));`);
const found = codes([['Your code', '<style>a{color:#123456}</style><p>Use <b>482 913</b> to sign in.</p>'], ['', 'Il tuo codice di verifica è 48291377'], ['', 'Tu código de acceso: 482913'], ['Hi', 'Username: jo\nPassword: Hunter2'], ['x', '<b>Password:</b> <i>a</i>']]);
check('codes and passwords found', !found.includes(false), found);
const ordinary = codes([['Order 123456', 'Thank you. Your order 123456 will leave soon. Postcode 482913.'], ['Password changed', 'Your password was changed on 2026-12-22.'], ['Choose it', 'Password: https://x.test/a'], ['Prices', 'Promo code SAVE20, valid for 10 minutes, total 100000.00'], ['News', `Our code of conduct, log in to read. ${'Many words. '.repeat(300)} 482913`]]);
check('ordinary messages kept', !ordinary.includes(true), ordinary);
php(`wp_mail('a@example.test','482913 is your login code','Your login code is 482913');return 1;`);
check('a code is not in the list, nor in the subject', rows()[0].subject === '****** is your login code' && rows()[0].body === '' && (await inbox())[0].Subject.startsWith('482913'), JSON.stringify(rows()[0]));
check('time on a text made on purpose', php(`$t=microtime(true);foreach(array('<style','password ','code 1','<','482913 ','&') as $w)OpenPlug\\Mail\\has_code('x',substr(str_repeat($w,200000),0,199999));return microtime(true)-$t;`) < 1);

// The list.
php(`$to=array();for($i=0;$i<4000;$i++)$to[]="person$i@example.test";OpenPlug\\Mail\\write(array('to'=>$to,'subject'=>'Crowd','message'=>'x'),'sent');return 1;`);
check('too many people to send again', rows()[0].subject === 'Crowd' && rows()[0].body === '');
php(`wp_mail('a@example.test','Embeds','<img src="cid:logo">','Content-Type: text/html',array(),array('logo'=>ABSPATH.'wp-admin/images/wordpress-logo.png'));wp_mail('a@example.test','Link','<LINK rel=preconnect href=http://evil.test><p>Hi','Content-Type: text/html');return 1;`);
const [linked, embedded] = rows();
check('a picture inside is named', embedded.attachments === 'wordpress-logo.png', embedded.attachments);
check('the message shown connects to nobody', !/<link/i.test(decodeOnce(frame(await view(linked.id)))) && frame(await view(linked.id)).includes('preconnect'));
const many = count();
check('the list has an end', php(`${NS}shorten(5);return 1;`) && many > 5 && count() === 5 && rows()[0].subject === 'Link', count());
check('in a network the list goes with its site', php(`return array_values(apply_filters('wpmu_drop_tables',array(),1));`).some((t) => t.endsWith('openplug_mail_log')));

// Servers that are not what they seem, or don't answer.
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { host: 'localhost', port: tls, encryption: 'tls', password: 'secret' });
const sendTest = async () => (await admin.follow(await admin.post('/wp-admin/admin-post.php', form((await admin.open(`${PAGE}&tab=test`)).text, 'openplug_mail_test')))).text;
const reached = async () => (await logins()).filter((l) => l.server === 'tls').length;
page = await sendTest();
check('a certificate nobody signed is refused, before the password', page.includes('The secure connection failed') && (await reached()) === 0, page.match(/What went wrong[\s\S]{0,300}/)?.[0]);
mu(`add_action('phpmailer_init',function($m){$m->SMTPOptions=array('ssl'=>array('verify_peer'=>false,'verify_peer_name'=>false));});`);
page = await sendTest();
check('who turns off the check is told', page.includes('turns off the check of the certificate') && (await reached()) === 1 && !page.includes('did not go through your mail server'));
noMu();
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { host: '127.0.0.1', port: silent, encryption: 'none', password: 'secret' });
const waits = php(`$w=array();add_action('phpmailer_init',function($m)use(&$w){$s=$m->getSMTPInstance();$w[]=array($m->Timeout,$s->Timelimit);$s->Timelimit=min(11,$s->Timelimit);},99);$t=time();$r=array(wp_mail('a@example.test','One','x'),wp_mail('a@example.test','Two','x'));return array($w,$r,time()-$t);`);
check('a server that says nothing is not waited for long', JSON.stringify(waits[0]) === '[[20,30],[5,5]]' && !waits[1].includes(true) && waits[2] < 20, JSON.stringify(waits));
await admin.save(`${PAGE}&tab=settings`, 'openplug_mail', { host: '127.0.0.1', port, encryption: 'none', password: 'again' });

// Other plugins that send in their own way.
mu(`add_action('phpmailer_init',function($m){$m->SMTPAuth=false;$m->Host='localhost';},99);`);
await guest.open('/');
php(`return wp_mail('a@example.test','Elsewhere','x');`);
check('another server is noticed', (await dashboard()).includes('did not go through your mail server') && (await admin.open(PAGE)).text.includes('Email leaves another way') && (await sendTest()).includes('did not go through your mail server'));
mu(`add_action('plugins_loaded',function(){require_once ABSPATH.WPINC.'/PHPMailer/PHPMailer.php';require_once ABSPATH.WPINC.'/PHPMailer/SMTP.php';require_once ABSPATH.WPINC.'/PHPMailer/Exception.php';class Other_Mailer extends PHPMailer\\PHPMailer\\PHPMailer{public function send(){return true;}}$GLOBALS['phpmailer']=new Other_Mailer(true);});`);
check('another mailer is noticed', (await sendTest()).includes('did not go through your mail server'));
mu(`add_filter('pre_wp_mail','__return_true');`);
page = await sendTest();
check('so is who takes the message before', page.includes('Another plugin took the message') && !page.includes('Sent. Check the inbox'));
noMu();
php(`return wp_mail('a@example.test','Ours','x');`);
check('and forgotten when it is over', !(await dashboard()).includes('did not go through your mail server'));
php(`add_filter('wp_mail_from',function(){return 'orders@example.test';});add_filter('wp_mail_from_name',function(){return "Orders\\n<b>";});wp_mail('a@example.test','Filtered','x');${NS}settings()->update(array('hold'=>1));wp_mail('a@example.test','Filtered and held','x');${NS}settings()->update(array('hold'=>0));return 1;`);
const senders = rows().slice(0, 2);
check('the sender chosen with a filter is kept', senders.every((r) => r.headers === 'From: Orders  b  <orders@example.test>') && senders[0].status === 'held', JSON.stringify(senders.map((r) => [r.status, r.headers])));
php(`global $wpdb;return ${NS}send_again($wpdb->get_row("SELECT * FROM {$wpdb->prefix}openplug_mail_log ORDER BY id DESC LIMIT 1"));`);
check('and used to send again', (await inbox())[0].From.Address === 'orders@example.test' && (await inbox())[0].Subject === 'Filtered and held', JSON.stringify((await inbox())[0].From));
set({ hold: 1 });
const deaf = php(`$n=0;add_filter('pre_wp_mail',function($sent,$mail)use(&$n){$n++;return true;},10,2);wp_mail('a@example.test','First','x');wp_mail('a@example.test','Second','x');return $n;`);
check('test mode stops also who sends without asking', deaf === 0 && rows()[0].subject === 'Second' && rows()[0].status === 'held' && rows()[1].status === 'held', deaf);
set({ hold: 0 });

// Personal data.
php(`wp_mail('bob@example.test','For Bob','Secret for Bob');wp_mail('jimbob@example.test','For Jimbob','x');wp_mail('info@example.test','Request','x','Reply-To: BOB@example.test');return 1;`);
const data = php(`return ${NS}export_personal_data('bob@example.test');`);
check('export', data.done && data.data.some((d) => d.data.some((x) => x.value === 'Secret for Bob')) && !JSON.stringify(data).includes('Jimbob') && JSON.stringify(data).includes('Request'), JSON.stringify(data).slice(0, 300));
php(`return ${NS}erase_personal_data('bob@example.test');`);
php(`${NS}remember('Refused: <bob@example.test>');${NS}erase_personal_data('bob@example.test');return 1;`);
check('erase also from the notice', php(`return get_option('openplug_mail_failing')[1]['error'];`) === 'Refused: <…>');
php(`${NS}remember('');return 1;`);
const kept = rows('subject').map((r) => r.subject);
check('erase', kept.includes('For Jimbob') && !kept.includes('For Bob') && !kept.includes('Request'));

await more(admin, post);
await microsoft(admin);
await waiting(admin, post);

// Update from the first version, with a message sent before anyone opens the dashboard.
php(`global $wpdb;$wpdb->query("ALTER TABLE {$wpdb->prefix}openplug_mail_log DROP COLUMN attachments, DROP COLUMN source");update_option('openplug_mail_db','0.0.2');return 1;`);
php(`return wp_mail('a@example.test','After update','x');`);
php(`wp_clear_scheduled_hook('openplug_mail_daily');return 1;`);
await dashboard();
check('cleaning scheduled again', php(`return (bool)wp_next_scheduled('openplug_mail_daily');`));
check('update', rows()[0].subject === 'After update' && 'source' in rows()[0]);

php(`update_option('openplug_mail_db','0.2.0');return 1;`);
await guest.open('/');
check('updated at the first visit', php(`global $wpdb;return $wpdb->get_var("SELECT option_value FROM $wpdb->options WHERE option_name='openplug_mail_db'");`) !== '0.2.0');

const emptied = await admin.follow(await admin.post('/wp-admin/admin-post.php', form((await admin.open(`${PAGE}&tab=log`)).text, 'openplug_mail_empty')));
check('log emptied', count() === 0 && emptied.text.includes('The list is empty'));
const left = uninstall('openplug-mail');
check('nothing left', left.length === 0, left);
finish('mail');
