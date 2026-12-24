// Messages that leave in the background, and the same message asked for twice: never lost, never sent two times,
// whatever breaks in the middle. Run by test.mjs, with its mail server.
import { Browser, check, form, php, wp } from './lib.mjs';

const NS = '\\OpenPlug\\Mail\\';
const PAGE = '/wp-admin/admin.php?page=openplug-mail';
const POST = '/wp-admin/admin-post.php';
const b64 = (text) => Buffer.from(text).toString('base64');
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const set = (values) => php(`${NS}settings()->update(json_decode(base64_decode('${b64(JSON.stringify(values))}'),true));return 1;`);
const rows = () => php(`global $wpdb;return $wpdb->get_results("SELECT * FROM {$wpdb->prefix}openplug_mail_log ORDER BY id DESC LIMIT 50");`);
const row = (subject) => rows().find((r) => r.subject === subject);
const empty = () => php(`global $wpdb;$wpdb->query("DELETE FROM {$wpdb->prefix}openplug_mail_log");delete_option('test_boom');delete_option('openplug_mail_failing');return 1;`);
const boom = (how) => php(`update_option('test_boom','${how}');return 1;`);
const due = () => php(`global $wpdb;$wpdb->query("UPDATE {$wpdb->prefix}openplug_mail_log SET due='2020-01-01 00:00:00' WHERE status='queued'");return 1;`);

export async function waiting(admin, { smtp, inbox }) {
  const guest = new Browser();
  // A page that sends, and other plugins that break in the middle: for the messages called "Boom".
  php(`wp_mkdir_p(WPMU_PLUGIN_DIR);file_put_contents(WPMU_PLUGIN_DIR.'/w.php',base64_decode('${b64(`<?php
add_action('init',function(){
  if(isset($_GET['fire'])){foreach(explode(',',$_GET['fire']) as $s)wp_mail('w@example.test',$s,'Hello '.$s);echo 'fired';exit;}
  if(isset($_GET['shop'])){foreach(array('For the buyer','For the owner') as $s){$on=true;add_action('phpmailer_init',function($m)use(&$on,$s){if($on===$s){$m->AltBody='Plain '.$s;$on=false;}});$on=$s;wp_mail('w@example.test',$s,'<b>'.$s.'</b>',array('Content-Type: text/html'));unset($on);}exit;}
  if(isset($_GET['picture'])){$f=function($m){$m->addStringEmbeddedImage('GIF89a','logo','logo.png');};add_action('phpmailer_init',$f);wp_mail('w@example.test','Picture','<img src="cid:logo">',array('Content-Type: text/html'));remove_action('phpmailer_init',$f);exit;}
  if(isset($_GET['go'])){do_action('openplug_mail_queue');echo 'gone';exit;}
},99);
function test_boom($how,$subject){return $how===get_option('test_boom')&&'Boom'===$subject;}
add_action('wp_mail_succeeded',function($m){if(test_boom('after',$m['subject']))exit;if(test_boom('throw-after',$m['subject']))throw new Error('Broken after');},-5);
add_action('wp_mail_failed',function($e){if(test_boom('warn',$e->get_error_data()['subject'])){OpenPlug\\Mail\\settings()->update(array('port'=>'${smtp}','password'=>'new:good'));wp_mail('boss@example.test','Warning','Broken');}},20);
add_action('phpmailer_init',function($m){
  $q=OpenPlug\\Mail\\mode()['queue'];
  if($q&&test_boom('before',$m->Subject))exit;
  if(test_boom('throw',$m->Subject))throw new Error('Broken before');
  if(test_boom('middle',$m->Subject)){$m->SMTPDebug=3;$m->Debugoutput=function($l){if(false!==strpos($l,'250 Kept'))exit;};}else{$m->SMTPDebug=0;}
},99);`)}'));return 1;`);
  const first = { host: '127.0.0.1', port: smtp, encryption: 'none', auth: 1, user: 'one', from_email: 'site@example.test', _setup: 'done', second: 'off', signin: 'password', hold: 0, log: 1 };
  const good = () => set({ ...first, password: 'new:good', background: 1 });
  good();
  empty();
  await sleep(2200);
  const got = async (subject) => (await inbox()).filter((m) => m.Subject === subject).length;
  const go = async () => { due(); await guest.open('/?go=1'); await sleep(700); };
  const until = async (subject, status) => { for (let i = 0; i < 40; i++) { const r = row(subject); if (r?.status === status) return r; await sleep(150); } return row(subject); };

  await guest.open('/?fire=Calm');
  check('it leaves after the page', (await until('Calm', 'sent'))?.status === 'sent' && await got('Calm') === 1, row('Calm')?.error);
  // The site stops at the worst moments.
  for (const [how, say] of [['after', 'right after it left'], ['throw-after', 'in another plugin, once it left'], ['middle', 'while the server was answering']]) {
    empty();
    const had = await got('Boom');
    const next = `After ${how}`;
    boom(how);
    await guest.open(`/?fire=Boom,${encodeURIComponent(next)}`);
    await sleep(700);
    await go();
    boom('');
    await go();
    await go();
    check(`the site stops ${say}: it is not sent again`, await got('Boom') === had + 1 && ['sent', 'failed'].includes(row('Boom').status), `${await got('Boom') - had} ${row('Boom').status} ${row('Boom').error}`);
    check(`and the one after it leaves once (${how})`, await got(next) === 1 && row(next).status === 'sent', `${await got(next)} ${row(next).status}`);
  }
  check('when nobody knows whether it arrived, it says so, and does not send it with the others', row('Boom').status === 'failed' && !php(`return ${NS}waiting();`).includes(Number(row('Boom').id)) && /so it may have arrived/.test((await admin.open(`${PAGE}&tab=log`)).text));
  empty();
  let had = await got('Boom');
  boom('throw');
  await guest.open('/?fire=Boom,Later');
  await until('Later', 'sent');
  check('one that breaks does not stop the others', row('Later').status === 'sent' && row('Boom').status === 'queued' && /Broken before/.test(row('Boom').error), JSON.stringify(rows().map((r) => [r.subject, r.status, r.error])));
  boom('');
  await go();
  check('and leaves when it can', await got('Boom') === had + 1 && row('Boom').status === 'sent');
  empty();
  had = await got('Boom');
  boom('before');
  await guest.open('/?fire=Boom,Behind');
  for (let i = 0; i < 7; i++) await go();
  check('one that stops the site each time is given up, and told', row('Boom').status === 'failed' && await got('Boom') === had && row('Behind').status === 'sent' && await got('Behind') === 1 && /Something stops the site while this message leaves/.test((await admin.open(`${PAGE}&tab=log`)).text), JSON.stringify(rows().map((r) => [r.subject, r.status, r.tries, r.error])));
  boom('');
  empty();
  set({ port: 1, password: 'new:good' });
  boom('warn');
  await guest.open('/?fire=Boom');
  await sleep(900);
  check('a warning sent by another plugin does not pass for the message', row('Boom').status === 'queued' && row('Boom').body !== '' && rows().some((r) => r.subject === 'Warning'), JSON.stringify(rows().map((r) => [r.subject, r.status, r.error])));
  boom('');

  // A shop has the plain text of one message at a time ready, and gives it to the next one that leaves.
  empty();
  await guest.open('/?shop=1');
  await until('For the owner', 'sent');
  const two = (await inbox()).filter((m) => /^For the/.test(m.Subject)).slice(0, 2);
  check('each message has its own plain text, and nobody reads that of another', two.length === 2 && two.every((m) => m.Text.trim() === `Plain ${m.Subject}` && m.HTML.includes(`<b>${m.Subject}</b>`)), JSON.stringify(two.map((m) => [m.Subject, m.Text, m.HTML])));
  empty();
  await guest.open('/?picture=1');
  await sleep(700);
  check('a picture added at the last moment is not lost', (await inbox())[0].Subject === 'Picture' && (await inbox())[0].Files?.[0]?.name === 'logo.png', JSON.stringify(rows().map((r) => [r.subject, r.status])));

  // Several at once.
  empty();
  set({ port: 1, password: 'new:good' });
  await guest.open('/?fire=Many1,Many2,Many3');
  await sleep(700);
  check('with the server off they wait', rows().every((r) => r.status === 'queued' && r.body), JSON.stringify(rows().map((r) => [r.subject, r.status, r.error])));
  good();
  due();
  await Promise.all(Array.from({ length: 6 }, () => guest.open('/?go=1')));
  await sleep(700);
  check('when it is back each leaves once, also from six visits together', (await Promise.all(['Many1', 'Many2', 'Many3'].map(got))).join() === '1,1,1', (await Promise.all(['Many1', 'Many2', 'Many3'].map(got))).join());

  // The same button, twice.
  empty();
  set({ background: 0, port: 1, password: 'new:good' });
  php(`return array(wp_mail('w@example.test','Twice','Hello'),wp_mail('w@example.test','Twice too','Hello'));`);
  good();
  set({ background: 0 });
  php(`return wp_mail('w@example.test','Works','x');`);
  php(`file_put_contents(WPMU_PLUGIN_DIR.'/slow.php','<?php add_action("phpmailer_init",function(){usleep(400000);},5);');return 1;`);
  await sleep(2200);
  const again = (await admin.open(`${PAGE}&tab=log`)).text;
  const link = again.match(new RegExp(`href="([^"]*action=resend[^"]*item=${row('Twice').id}\\b[^"]*)"`))?.[1] ?? again.match(new RegExp(`href="([^"]*item=${row('Twice').id}\\b[^"]*action=resend[^"]*)"`))?.[1];
  await Promise.all(Array.from({ length: 4 }, () => admin.open(link)));
  check('“Send again” pressed many times sends once', await got('Twice') === 1 && rows().some((r) => r.subject === 'Twice' && r.status === 'resent'), await got('Twice'));
  const button = form(again, 'openplug_mail_waiting');
  await Promise.all(Array.from({ length: 4 }, () => admin.post(POST, button)));
  check('“Send them now” too', await got('Twice too') === 1, await got('Twice too'));
  php(`wp_delete_file(WPMU_PLUGIN_DIR.'/slow.php');return 1;`);

  // A copy for somebody else.
  empty();
  set({ background: 0, port: 1, password: 'new:good' });
  php(`return wp_mail('w@example.test','For Ann','Hello',array('Cc: c@example.test','BCC : d@example.test'));`);
  good();
  await admin.follow(await admin.post(POST, form((await admin.open(`${PAGE}&tab=log&view=${row('For Ann').id}`)).text, 'openplug_mail_forward').map(([k, v]) => [k, k === 'to' ? 'boss@example.test' : v])));
  const copy = (await inbox())[0];
  check('a copy goes only to that address', copy.Subject === 'For Ann' && copy.To.map((t) => t.Address).join() === 'boss@example.test' && !copy.Cc.length && !copy.Bcc.length, JSON.stringify([copy.To, copy.Cc, copy.Bcc]));
  const still = rows().filter((r) => r.subject === 'For Ann');
  check('and who never got it still waits for it', still.some((r) => r.status === 'failed' && r.body && r.recipients === 'w@example.test') && php(`return count(${NS}waiting());`) === 1, JSON.stringify(still.map((r) => [r.status, r.recipients, r.body])));

  // A very long list.
  empty();
  set({ port: 1, background: 1, password: 'new:good' });
  await guest.open('/?fire=Old');
  await sleep(500);
  php(`global $wpdb;$t=$wpdb->prefix.'openplug_mail_log';for($i=0;$i<5;$i++)$wpdb->insert($t,array('created'=>gmdate('Y-m-d H:i:s'),'status'=>'sent','subject'=>'n'.$i,'recipients'=>'','error'=>'','headers'=>'','body'=>'','attachments'=>'','files'=>''));${NS}shorten(3);return 1;`);
  check('a list that is cut keeps what has to leave', row('Old')?.status === 'queued' && rows().length === 4, JSON.stringify(rows().map((r) => r.subject)));

  // Turned off while something waits.
  good();
  due();
  wp('plugin', 'deactivate', 'openplug-mail');
  check('turned off, what was waiting leaves', await got('Old') === 1, await got('Old'));
  wp('plugin', 'activate', 'openplug-mail');
  set({ port: 1, background: 1, password: 'new:good' });
  await guest.open('/?fire=Stuck');
  await sleep(500);
  wp('plugin', 'deactivate', 'openplug-mail');
  wp('plugin', 'activate', 'openplug-mail');
  good();
  await go();
  check('what can’t is shown as not sent, and does not leave by itself months later', row('Stuck').status === 'failed' && await got('Stuck') === 0 && php(`return ${NS}waiting();`).includes(Number(row('Stuck').id)), `${row('Stuck').status} ${row('Stuck').error}`);
  set({ hold: 1 });
  await guest.open('/?fire=Kept');
  await sleep(300);
  check('test mode holds the background too', row('Kept').status === 'held' && await got('Kept') === 0);
  set({ hold: 0, background: 0 });

  // The attachments of the list, for who guesses.
  empty();
  set({ keep_body: 1, keep_files: 1 });
  php(`file_put_contents('/tmp/openplug-mail-test.txt','private words');$r=wp_mail('w@example.test','Filed','Hello','',array("in voice\\n.php"=>'/tmp/openplug-mail-test.txt'));unlink('/tmp/openplug-mail-test.txt');return $r;`);
  const folder = php(`return get_option('openplug_mail_folder');`);
  const file = JSON.parse(row('Filed').files)[0].file;
  const seen = await Promise.all([`/wp-content/uploads/${folder}/`, `/wp-content/uploads/${folder}/index.php`, '/wp-content/uploads/'].map((u) => guest.open(u)));
  check('the folder of the attachments can’t be listed', /^[a-zA-Z0-9]{24}$/.test(folder.replace('openplug-mail-', '')) && seen.every((r) => !r.text.includes(file) && !r.text.includes(folder)), seen.map((r) => r.status).join());
  const shown = await Promise.all(['', '&tab=log', `&tab=log&view=${row('Filed').id}`, '&tab=settings'].map((t) => admin.open(PAGE + t)));
  check('its name is written nowhere', shown.every((r) => !r.text.includes(folder) && !r.text.includes(file)));
  const save = shown[2].text.match(/href="([^"]*openplug_mail_file[^"]*)"/)[1];
  const down = await admin.open(save);
  check('only who runs the site can take one', down.text === 'private words' && /attachment/.test(down.headers.get('content-disposition')) && !/\n|\r/.test(down.headers.get('content-disposition')) && !(await guest.open(save)).text.includes('private words'));
  set({ keep_body: 0, keep_files: 0 });
  empty();
  php(`wp_delete_file(WPMU_PLUGIN_DIR.'/w.php');wp_clear_scheduled_hook('openplug_mail_queue');return 1;`);
  await sleep(2200);
}
