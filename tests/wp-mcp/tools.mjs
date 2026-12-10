// Perxel WP MCP tools of Perxel Image Optimizer (the module, includes/Wp_Mcp.php), end to end over
// MCP on the local perxel-theme DDEV site (Perxel WP MCP plan 011 step 5). Dev only (/tests is in
// .distignore). Free: no AI calls. Everything it makes is deleted and every option it touches put
// back in `finally`.
//
//   node tests/wp-mcp/tools.mjs
//
// Run it inside the test-site lock, with the plugin copy under test on the site (plan 011 step 7):
//   /Users/bmp/PHUC-LOCAL/perxel/wp-ai-builder/tests/headless/locked.sh perl -e 'alarm shift; exec @ARGV' 1800 bash /tmp/pxwm-011-run.sh
// This script never takes the lock itself.
//
// Auth: the demo `editor`'s application password in /tmp/pxwm-mcp-apppass (made here when
// missing); a temporary administrator and contributor (`@pxwm-tests.invalid`) with their own.
// PXWM_SITE (the DDEV project folder) and PXWM_BASE override the site.
import { execFileSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';

const SITE = process.env.PXWM_SITE || `${os.homedir()}/PHUC-LOCAL/perxel/perxel-theme`;
const BASE = process.env.PXWM_BASE || 'https://perxel-theme.ddev.site';
const ROOT = '/var/www/html/public';
const CLIENT = '/Users/bmp/PHUC-LOCAL/perxel/wp-ai-builder/tests/headless/mcp-client.mjs';
const PASSFILE = '/tmp/pxwm-mcp-apppass';
const MARKER = '/tmp/pxwm-011-marker'; // made by the run script before the test; "newer than" cleanup
if (!process.env.NODE_EXTRA_CA_CERTS) {
  process.env.NODE_EXTRA_CA_CERTS = `${execFileSync('mkcert', ['-CAROOT'], { encoding: 'utf8' }).trim()}/rootCA.pem`;
  const r = (await import('node:child_process')).spawnSync(process.execPath, process.argv.slice(1), { stdio: 'inherit', env: process.env, timeout: 1500000 });
  process.exit(r.status ?? 1);
}
const { connect } = await import(CLIENT);

let fail = 0;
let count = 0;
function ok(label, cond, detail) {
  count++;
  if (!cond) fail++;
  console.log((cond ? 'ok   ' : 'FAIL ') + label + (cond || detail === undefined ? '' : '\n     ' + JSON.stringify(detail).slice(0, 700)));
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const b64 = (s) => Buffer.from(s).toString('base64');

/** Run PHP in WordPress (as user 1 unless the code switches); returns stdout trimmed. */
function wp(php, timeout = 120000) {
  const name = `pxwm-011-${process.pid}-${crypto.randomBytes(4).toString('hex')}.php`;
  const file = `${SITE}/public/${name}`;
  fs.writeFileSync(file, `<?php use Perxel_Image_Optimizer as P; wp_set_current_user( 1 ); ${php}`);
  try {
    return execFileSync('ddev', ['exec', '-s', 'web', `wp --path=${ROOT} eval-file ${ROOT}/${name} 2>/dev/null`], { cwd: SITE, encoding: 'utf8', timeout }).trim();
  } finally {
    fs.rmSync(file, { force: true });
  }
}
const wpJson = (php) => {
  const out = wp(php);
  try { return JSON.parse(out); } catch { throw new Error(`not JSON: ${out.slice(0, 500)}`); }
};
const sh = (cmd, timeout = 120000) => execFileSync('ddev', ['exec', '-s', 'web', cmd], { cwd: SITE, encoding: 'utf8', timeout }).trim();
const asUser = (login) => `wp_set_current_user( get_user_by( "login", "${login}" )->ID );`;

/** A setting changed through the plugin's own Settings::update() (it takes every switch, as `wp perxel-image settings set` does). */
const setting = (key, value) => wp(`$a = P\\Settings::all(); $a["${key}"] = json_decode( base64_decode( "${b64(JSON.stringify(value))}" ), true ); P\\Settings::update( $a ); echo 1;`);
/** The kill switch has no update() key and no screen: written into the stored settings. */
const killSwitch = (on) => wp(`$a = P\\Settings::all(); $a["disabled"] = ${on ? 'true' : 'false'}; update_option( P\\Settings::OPTION, $a, false ); echo 1;`);
const toggle = (tool, on) => wp(`$s = get_option( "pxwm_abilities", array() ); $s = is_array( $s ) ? $s : array(); $s["${tool}"] = ${on ? 'true' : 'false'}; update_option( "pxwm_abilities", $s ); echo 1;`);

// Options put back byte for byte at the end (serialized, base64).
const OPTIONS = [
  'perxel_image_optimizer_settings', 'pxwm_abilities', 'perxel_image_optimizer_job', 'perxel_image_optimizer_shrink',
  'perxel_image_optimizer_scan', 'perxel_image_optimizer_failures', 'perxel_image_optimizer_pace',
  'perxel_image_optimizer_pace_fast', 'perxel_image_optimizer_serve_mode',
];
const TRACKED = ['perxel_image_optimizer_settings', 'pxwm_abilities', 'perxel_image_optimizer_job', 'perxel_image_optimizer_shrink'];
const snapshot = () => wpJson(`$o = array(); foreach ( json_decode( base64_decode( "${b64(JSON.stringify(OPTIONS))}" ), true ) as $k ) { $v = get_option( $k, "__absent__" ); $o[ $k ] = "__absent__" === $v ? null : base64_encode( maybe_serialize( $v ) ); } echo wp_json_encode( $o );`);
const restoreOptions = (snap) => wp(`foreach ( json_decode( base64_decode( "${b64(JSON.stringify(snap))}" ), true ) as $k => $v ) { if ( null === $v ) { delete_option( $k ); } else { update_option( $k, maybe_unserialize( base64_decode( $v ) ), false ); } } echo 1;`);

const PID = process.pid;
const admin = `pxwm-test-admin-${PID}`;
const contributor = `pxwm-test-contrib-${PID}`;
const IMG = `${SITE}/public/pxwm-011-img-${PID}`; // generated images (host side of the mount)
const made = []; // attachment IDs made by the test
const htaccess = `${SITE}/public/.htaccess`;
const markerIn = `pxwm-011-marker-${PID}`; // the same moment, inside the container (public/)
const blockAs = `${SITE}/public/wp-content/mu-plugins/pxwm-011-hold-scheduler.php`;
let baseline;
let htBefore = null;
let logBefore = 0;
let editorPass = '';
let mcpDeactivated = false;
const conns = [];

async function as(who) {
  if (who === 'editor') delete process.env.PXWM_MCP_AUTH;
  else process.env.PXWM_MCP_AUTH = who;
  const c = await connect();
  conns.push(c);
  return c;
}
const names = async (c) => (await c.list()).map((t) => t.name);
const call = async (c, tool, args) => c.call(tool, args).catch((e) => ({ ok: false, text: e.message, data: null }));
async function upload(c, file, alt) {
  const r = await call(c, 'upload_media', { data: fs.readFileSync(`${IMG}/${file}`).toString('base64'), filename: file, alt });
  const id = r.ok ? Number(r.data?.id) : 0;
  if (id) made.push(id);
  return { r, id };
}
const meta = (id) => wpJson(`echo wp_json_encode( P\\Converter::get_meta( ${id} ) );`);
const pathOf = (id) => wp(`echo get_attached_file( ${id} );`);
const exists = (p) => wp(`echo file_exists( "${p}" ) ? 1 : 0;`) === '1';
const auditRow = (tool, id) => wpJson(`global $wpdb; echo wp_json_encode( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE tool = %s AND post_id = %d ORDER BY id DESC LIMIT 1", $wpdb->prefix . "pxwm_log", "${tool}", ${id} ), ARRAY_A ) );`);
const tick = () => fetch(`${BASE}/wp-cron.php?doing_wp_cron=${Date.now() / 1000}`, { signal: AbortSignal.timeout(15000) }).catch(() => {});

let adminAuth = '';
let contribAuth = '';
try {
  // ---- T0 baseline ----
  baseline = snapshot();
  htBefore = fs.existsSync(htaccess) ? fs.readFileSync(htaccess) : null;
  logBefore = Number(sh(`sh -c 'test -f ${ROOT}/wp-content/debug.log && wc -l < ${ROOT}/wp-content/debug.log || echo 0'`)) || 0;
  if (!fs.existsSync(MARKER)) fs.writeFileSync(MARKER, String(Date.now()));
  fs.writeFileSync(`${SITE}/public/${markerIn}`, String(Date.now()));
  if (!fs.existsSync(PASSFILE)) {
    const p = sh(`wp --path=${ROOT} user application-password create editor pxwm-test --porcelain 2>/dev/null`);
    fs.writeFileSync(PASSFILE, p + '\n', { mode: 0o600 });
  }
  editorPass = fs.readFileSync(PASSFILE, 'utf8').trim();
  fs.mkdirSync(IMG, { recursive: true });
  wp(`
    $dir = ABSPATH . "pxwm-011-img-${PID}/";
    // Photo-like: a gradient, soft shapes, light grain (pure noise would make WebP larger than JPEG: "no gain").
    $noisy = static function ( $w, $h, $path, $type, $q ) {
      $im = imagecreatetruecolor( $w, $h );
      $c1 = array( wp_rand( 0, 255 ), wp_rand( 0, 255 ), wp_rand( 0, 255 ) );
      $c2 = array( wp_rand( 0, 255 ), wp_rand( 0, 255 ), wp_rand( 0, 255 ) );
      for ( $y = 0; $y < $h; $y++ ) {
        $t = $y / $h;
        imageline( $im, 0, $y, $w, $y, imagecolorallocate( $im, (int) ( $c1[0] + ( $c2[0] - $c1[0] ) * $t ), (int) ( $c1[1] + ( $c2[1] - $c1[1] ) * $t ), (int) ( $c1[2] + ( $c2[2] - $c1[2] ) * $t ) ) );
      }
      for ( $i = 0; $i < 60; $i++ ) {
        imagefilledellipse( $im, wp_rand( 0, $w ), wp_rand( 0, $h ), wp_rand( 40, (int) ( $w / 3 ) ), wp_rand( 40, (int) ( $h / 3 ) ), imagecolorallocatealpha( $im, wp_rand( 0, 255 ), wp_rand( 0, 255 ), wp_rand( 0, 255 ), 80 ) );
      }
      if ( "png" !== $type ) {
        for ( $y = 0; $y < $h; $y += 3 ) {
          for ( $x = ( $y % 2 ); $x < $w; $x += 5 ) {
            $rgb = imagecolorat( $im, $x, $y );
            $d   = mt_rand( -14, 14 );
            imagesetpixel( $im, $x, $y, imagecolorallocate( $im, max( 0, min( 255, ( ( $rgb >> 16 ) & 255 ) + $d ) ), max( 0, min( 255, ( ( $rgb >> 8 ) & 255 ) + $d ) ), max( 0, min( 255, ( $rgb & 255 ) + $d ) ) ) );
          }
        }
      }
      "png" === $type ? imagepng( $im, $path, 6 ) : imagejpeg( $im, $path, $q );
      imagedestroy( $im );
    };
    $noisy( 1600, 1000, $dir . "pxwm-test-a.jpg", "jpg", 92 );
    $noisy( 3000, 2000, $dir . "pxwm-test-big.jpg", "jpg", 97 );
    $noisy( 800, 500, $dir . "pxwm-test.png", "png", 0 );
    $noisy( 800, 500, $dir . "pxwm-test-b.png", "png", 0 );
    for ( $i = 1; $i <= 3; $i++ ) { $noisy( 900, 600, $dir . "pxwm-test-s$i.jpg", "jpg", 92 ); }
    for ( $i = 1; $i <= 10; $i++ ) { $noisy( 1600, 1000, $dir . "pxwm-test-bulk$i.jpg", "jpg", 92 ); }
    file_put_contents( $dir . "pxwm-test.txt", "pxwm test" );
    echo 1;
  `, 300000);
  const sizeA = fs.statSync(`${IMG}/pxwm-test-a.jpg`).size;
  const sizeBig = fs.statSync(`${IMG}/pxwm-test-big.jpg`).size;
  ok(`T0 baseline saved, test images made (a.jpg ${Math.round(sizeA / 1024)} KB, big.jpg ${(sizeBig / 1048576).toFixed(1)} MB)`, sizeA > 100000 && sizeBig > 1500000 && baseline && TRACKED.every((k) => k in baseline), { sizeA, sizeBig });

  // Temporary users.
  const adminPw = wp(`$id = wp_insert_user( array( "user_login" => "${admin}", "user_pass" => wp_generate_password( 24 ), "role" => "administrator", "user_email" => "${admin}@pxwm-tests.invalid" ) ); list( $p ) = WP_Application_Passwords::create_new_application_password( $id, array( "name" => "pxwm-test" ) ); echo $p;`);
  const contribPw = wp(`$id = wp_insert_user( array( "user_login" => "${contributor}", "user_pass" => wp_generate_password( 24 ), "role" => "contributor", "user_email" => "${contributor}@pxwm-tests.invalid" ) ); list( $p ) = WP_Application_Passwords::create_new_application_password( $id, array( "name" => "pxwm-test" ) ); echo $p;`);
  adminAuth = `${admin}:${adminPw}`;
  contribAuth = `${contributor}:${contribPw}`;

  // Default switches for our 6 tools (whatever the site had: put back at the end).
  wp(`$s = get_option( "pxwm_abilities", array() ); $s = is_array( $s ) ? $s : array(); foreach ( array( "optimization_status", "optimize_media", "get_bulk_progress", "start_bulk_optimize", "control_bulk_optimize", "resize_media" ) as $t ) { unset( $s[ $t ] ); } update_option( "pxwm_abilities", $s ); echo 1;`);
  setting('convert_on_upload', true);
  setting('convert_png', true);

  // ---- T1 switches and roles ----
  const OURS = ['optimization_status', 'optimize_media', 'get_bulk_progress', 'start_bulk_optimize', 'control_bulk_optimize', 'resize_media'];
  const OFF = ['start_bulk_optimize', 'control_bulk_optimize', 'resize_media'];
  let ce = await as('editor');
  let ca = await as(adminAuth);
  const le = await names(ce);
  const la = await names(ca);
  ok('T1 Editor, defaults: optimization_status and optimize_media listed; get_bulk_progress and the 3 off tools not', le.includes('optimization_status') && le.includes('optimize_media') && !le.includes('get_bulk_progress') && !OFF.some((t) => le.includes(t)), le.filter((t) => OURS.includes(t)));
  ok('T1 Administrator, defaults: optimization_status, optimize_media, get_bulk_progress; not the 3 off tools', ['optimization_status', 'optimize_media', 'get_bulk_progress'].every((t) => la.includes(t)) && !OFF.some((t) => la.includes(t)), la.filter((t) => OURS.includes(t)));
  OFF.forEach((t) => toggle(t, true));
  const la2 = await names(ca);
  const le2 = await names(ce);
  ok('T1 the 3 off tools switched on: the Administrator sees all 6', OURS.every((t) => la2.includes(t)), la2.filter((t) => OURS.includes(t)));
  ok('T1 ... the Editor still none of the manage_options ones', !['get_bulk_progress', ...OFF].some((t) => le2.includes(t)), le2.filter((t) => OURS.includes(t)));
  const mod = wpJson(`$r = new \\Perxel_Wp_Mcp\\Registry(); $r->group( "media", array( "label" => "Media" ) ); P\\Wp_Mcp::register( $r ); $o = array(); foreach ( $r->tools() as $n => $d ) { $o[ $n ] = array( $d["group"], $d["module"], $d["cap"], $d["default"], $d["destructive"], $d["readonly"] ); } echo wp_json_encode( array( "tools" => $o, "notices" => $r->notices() ) );`);
  const WANT = {
    optimization_status: ['media', 'perxel-image-optimizer', 'upload_files', true, false, true],
    get_bulk_progress: ['media', 'perxel-image-optimizer', 'manage_options', true, false, true],
    optimize_media: ['media', 'perxel-image-optimizer', 'upload_files', true, false, false],
    start_bulk_optimize: ['media', 'perxel-image-optimizer', 'manage_options', false, false, false],
    control_bulk_optimize: ['media', 'perxel-image-optimizer', 'manage_options', false, false, false],
    resize_media: ['media', 'perxel-image-optimizer', 'manage_options', false, true, false],
  };
  ok('T1 module definitions: group media, module perxel-image-optimizer, caps and defaults as the plan says, no notices', Object.keys(WANT).length === Object.keys(mod.tools).length && Object.entries(WANT).every(([k, v]) => JSON.stringify(mod.tools[k]) === JSON.stringify(v)) && mod.notices.length === 0, mod);

  // ---- T2 capability refusals in words ----
  const e2 = await call(ce, 'get_bulk_progress', {});
  ok('T2 Editor calling get_bulk_progress over MCP: refused', !e2.ok && (/not found/i.test(e2.text) || /manage_options/.test(e2.text)), e2);
  const e2b = wp(`${asUser('editor')} $r = \\Perxel_Wp_Mcp\\Tools::call( "get_bulk_progress", array(), "test" ); echo is_wp_error( $r ) ? $r->get_error_message() : "ALLOWED";`);
  ok('T2 ... the refusal names manage_options and the Editor role', /"manage_options"/.test(e2b) && /Your role is Editor/.test(e2b), e2b);

  // ---- T4 an upload through Perxel WP MCP is converted by the plugin's catch-up ----
  const t4start = Date.now();
  const { r: up, id: idA } = await upload(ce, 'pxwm-test-a.jpg', 'pxwm test a');
  ok('T4 upload_media (Editor, base64): uploaded', up.ok && idA > 0, up);
  // T2 Contributor on the Editor's attachment.
  const cc = await as(contribAuth);
  const c2 = await call(cc, 'optimize_media', { ids: [idA] });
  const c2b = wp(`${asUser(contributor)} $r = \\Perxel_Wp_Mcp\\Tools::call( "optimize_media", array( "ids" => array( ${idA} ) ), "test" ); echo is_wp_error( $r ) ? $r->get_error_message() : "ALLOWED";`);
  ok('T2 Contributor calling optimize_media on the Editor\'s image: refused (upload_files)', !c2.ok && /"upload_files"/.test(c2b) && /Your role is Contributor/.test(c2b), { c2, c2b });

  let pathA = pathOf(idA);
  let m = null;
  let ranQueue = false;
  while (Date.now() - t4start < 150000) {
    await tick();
    m = meta(idA);
    if (m && m.status === 'done') break;
    await sleep(8000);
  }
  if (!(m && m.status === 'done')) {
    ranQueue = true;
    try {
      sh(`wp --path=${ROOT} action-scheduler run --force 2>/dev/null`, 180000);
    } catch {
      wp('ActionScheduler_QueueRunner::instance()->run(); echo 1;', 180000);
    }
    m = meta(idA);
  }
  const webpA = `${pathA}.webp`;
  const fileOut = exists(webpA) ? sh(`file ${webpA}`) : '';
  const sizesA = wpJson(`$o = array(); foreach ( P\\Converter::attachment_files( ${idA} ) as $s => $i ) { $o[ $s ] = file_exists( $i["path"] . ".webp" ); } echo wp_json_encode( $o );`);
  const smaller = Number(wp(`echo filesize( "${webpA}" ) < filesize( "${pathA}" ) ? 1 : 0;`)) === 1;
  ok(`T4 the catch-up converted it (${Math.round((Date.now() - t4start) / 1000)} s${ranQueue ? ', after running the queue by hand' : ''}): status done, .webp for every size`, m?.status === 'done' && Object.values(sizesA).every(Boolean), { m, sizesA });
  ok('T4 the .webp is valid WebP and smaller than the JPEG', /Web\/P/i.test(fileOut) && smaller, fileOut);

  // ---- T3 optimization_status ----
  const s3 = await call(ca, 'optimization_status', { refresh: true, ids: [idA] });
  const truth = wpJson('echo wp_json_encode( array( "stats" => P\\Scan::stats(), "settings" => P\\Settings::all(), "fail" => P\\Failures::counts() ) );');
  const lib = s3.data?.library || {};
  ok('T3 Administrator: library figures equal Scan::stats()', s3.ok && lib.attachments === truth.stats.attachments && lib.converted === truth.stats.converted && lib.settled === truth.stats.settled && lib.coverage_pct === truth.stats.coverage_pct && lib.saved_bytes === truth.stats.saved_bytes, { lib, stats: truth.stats });
  const st = s3.data?.settings || {};
  ok('T3 ... settings equal Settings::all(), failures equal Failures::counts(), bulk phase given', st.jpeg_quality === truth.settings.jpeg_quality && st.png_quality === truth.settings.png_quality && st.convert_png === truth.settings.convert_png && st.serve === truth.settings.serve && st.max_size === truth.settings.max_size && st.delete_originals === truth.settings.delete_originals && st.convert_on_upload === truth.settings.convert_on_upload && JSON.stringify(s3.data.failures) === JSON.stringify(truth.fail) && typeof s3.data.bulk?.phase === 'string', s3.data);
  ok('T3 ... per-image status equals Converter::get_meta()', s3.data?.images?.[0]?.id === idA && s3.data.images[0].status === meta(idA).status && s3.data.images[0].sizes_done === Object.values(meta(idA).sizes).filter((x) => x.ok).length && !String(s3.data.images[0].file).startsWith('/'), s3.data?.images);
  const s3e = await call(ce, 'optimization_status', { refresh: true, ids: [idA] });
  ok('T3 Editor: no settings / bulk / failures, the answer says so, refresh ignored in words', s3e.ok && !('settings' in s3e.data) && !('bulk' in s3e.data) && !('failures' in s3e.data) && s3e.data.notes.some((n) => /administrators only/.test(n)) && s3e.data.notes.some((n) => /refresh was ignored/.test(n)) && s3e.data.images[0].status === 'done', s3e.data);
  ok('T3 no server path in any answer', !JSON.stringify(s3.data).includes('/var/www') && !JSON.stringify(s3e.data).includes('/var/www'));

  // ---- T5 served ----
  const urlA = wp(`echo wp_get_attachment_url( ${idA} );`);
  const modeOn = wp('$s = new P\\Serve(); $r = $s->enable(); echo $r["mode"];');
  const hw = await fetch(urlA, { headers: { Accept: 'image/webp,*/*' }, signal: AbortSignal.timeout(15000) });
  const hj = await fetch(urlA, { headers: { Accept: 'image/jpeg' }, signal: AbortSignal.timeout(15000) });
  ok(`T5 served (Apache, mode ${modeOn}): Accept image/webp -> image/webp, Accept image/jpeg -> image/jpeg`, modeOn === 'apache' && hw.headers.get('content-type') === 'image/webp' && hj.headers.get('content-type') === 'image/jpeg', { modeOn, webp: hw.headers.get('content-type'), jpeg: hj.headers.get('content-type') });
  wp('$s = new P\\Serve(); $s->disable(); echo 1;');
  const htAfter = fs.existsSync(htaccess) ? fs.readFileSync(htaccess) : null;
  const htSame = (htBefore === null && htAfter === null) || (htBefore && htAfter && htBefore.equals(htAfter));
  if (!htSame && htBefore) fs.writeFileSync(htaccess, htBefore);
  ok('T5 serving off again: .htaccess byte-identical to before' + (htSame ? '' : ' (was not: written back)'), htSame);

  // ---- T6 optimize_media ----
  setting('convert_on_upload', false);
  const { id: idP } = await upload(ce, 'pxwm-test.png', 'pxwm test png');
  const { id: idPb } = await upload(ce, 'pxwm-test-b.png', 'pxwm test png b');
  const small = [];
  for (let i = 1; i <= 3; i++) small.push((await upload(ce, `pxwm-test-s${i}.jpg`, `pxwm test s${i}`)).id);
  const idTxt = Number(wp(`${asUser('editor')} $up = wp_upload_dir(); $f = $up["path"] . "/pxwm-test-${PID}.txt"; copy( ABSPATH . "pxwm-011-img-${PID}/pxwm-test.txt", $f ); echo wp_insert_attachment( array( "post_mime_type" => "text/plain", "post_title" => "pxwm-test-txt", "post_status" => "inherit" ), $f );`));
  if (idTxt) made.push(idTxt);
  ok('T6 unconverted uploads (convert_on_upload off): png and 3 jpg have no status', idP > 0 && idPb > 0 && small.every(Boolean) && meta(idP) === null && small.every((id) => meta(id) === null));
  const o1 = await call(ce, 'optimize_media', { ids: [idP] });
  const pathP = pathOf(idP);
  ok('T6 Editor optimize_media: done, .webp exists, a changes line', o1.ok && o1.data.images[0].status === 'done' && o1.data.images[0].converted > 0 && exists(`${pathP}.webp`) && /^Converted "pxwm-test(-\d+)?\.png" \(post \d+\): \d+ sizes? to WebP, saved /.test(o1.data.changes[0] || '') && o1.data.post_id === idP, o1.data || o1.text);
  const row = auditRow('optimize_media', idP);
  ok('T6 ... audit row (tool optimize_media, via mcp, the changes line)', row && row.tool === 'optimize_media' && /mcp/.test(row.via) && JSON.parse(row.changes)[0] === o1.data.changes[0], row);
  const o2 = await call(ce, 'optimize_media', { ids: [idP] });
  ok('T6 again: nothing new, no error, no changes', o2.ok && o2.data.images[0].converted === 0 && o2.data.changes.length === 0 && /Already converted/.test(o2.data.images[0].note), o2.data || o2.text);
  const o3 = await call(ce, 'optimize_media', { ids: [idP], force: true });
  ok('T6 force: reconverted', o3.ok && o3.data.images[0].converted > 0 && o3.data.changes.length === 1, o3.data || o3.text);
  const o4 = await call(ce, 'optimize_media', { ids: [idPb, idTxt] });
  ok('T6 a non-image id: refused in words, the other image not converted', !o4.ok && /is not an image/.test(o4.text) && meta(idPb) === null, o4);
  const o5 = await call(ce, 'optimize_media', { ids: [idPb, 999999999] });
  ok('T6 a missing id: refused in words, nothing converted', !o5.ok && /999999999/.test(o5.text) && meta(idPb) === null, o5);
  const o6 = await call(ce, 'optimize_media', { ids: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11] });
  ok('T6 11 ids: refused in words', !o6.ok && /At most 10 images per call|at most 10 items/i.test(o6.text), o6);
  const t6 = Date.now();
  const o7 = await call(ce, 'optimize_media', { ids: small });
  ok(`T6 3 unconverted images: all done within the budget (${Math.round((Date.now() - t6) / 1000)} s), not_done empty, 3 changes lines`, o7.ok && o7.data.images.every((x) => x.status === 'done') && o7.data.not_done.length === 0 && o7.data.changes.length === 3 && !('post_id' in o7.data), o7.data || o7.text);

  // ---- T7 bulk ----
  const bulk = [];
  for (let i = 1; i <= 10; i++) bulk.push((await upload(ce, `pxwm-test-bulk${i}.jpg`, `pxwm test bulk ${i}`)).id);
  const month = wp('echo P\\Sections::months()[0]["ym"];');
  // Part 1, deterministic: Action Scheduler held (a temporary mu-plugin: no queue runner batch may
  // start), so no chunk runs while pause / resume / cancel are checked. A chunk that is running
  // when Pause is pressed writes its own state back after each image (the plugin's, not the tools').
  fs.mkdirSync(`${SITE}/public/wp-content/mu-plugins`, { recursive: true });
  fs.writeFileSync(blockAs, "<?php\n// Plan 011 test: hold Action Scheduler (removed by the test).\nadd_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero', 999 );\n");
  const b1 = await call(ca, 'start_bulk_optimize', { scope: 'months', months: [month] });
  ok(`T7 start_bulk_optimize months [${month}]: started, total_candidates given`, b1.ok && b1.data.started === true && b1.data.total_candidates >= 10 && b1.data.driver === 'background' && /^Started the bulk WebP conversion of \d+ images uploaded in /.test(b1.data.changes[0]), b1.data || b1.text);
  const b2 = await call(ca, 'start_bulk_optimize', { scope: 'all' });
  ok('T7 a second start: refused, a run is active', !b2.ok && /bulk WebP conversion is (running|paused)/.test(b2.text), b2);
  const r7 = await call(ca, 'resize_media', { ids: [idA] });
  ok('T7 resize_media during the run: refused naming the bulk run', !r7.ok && /bulk WebP conversion/.test(r7.text) && /control_bulk_optimize/.test(r7.text), r7);
  const g1 = await call(ca, 'get_bulk_progress', {});
  ok('T7 get_bulk_progress: running, total = total_candidates', g1.ok && g1.data.phase === 'running' && g1.data.total === b1.data?.total_candidates, g1.data);
  const p1 = await call(ca, 'control_bulk_optimize', { action: 'pause' });
  ok('T7 pause: phase paused', p1.ok && p1.data.phase === 'paused' && /^Paused the bulk WebP conversion/.test(p1.data.changes[0]), p1.data || p1.text);
  const p1b = await call(ca, 'control_bulk_optimize', { action: 'pause' });
  ok('T7 pause again: refused (already paused)', !p1b.ok && /already paused/.test(p1b.text), p1b);
  const p2 = await call(ca, 'control_bulk_optimize', { action: 'resume' });
  ok('T7 resume: running again', p2.ok && p2.data.phase === 'running' && p2.data.driver === 'background', p2.data || p2.text);
  const p3 = await call(ca, 'control_bulk_optimize', { action: 'cancel' });
  ok('T7 cancel: idle, finish_reason cancelled, "keep their WebP copies"', p3.ok && p3.data.phase === 'idle' && p3.data.finish_reason === 'cancelled' && /keep their WebP copies/.test(p3.data.changes[0]), p3.data || p3.text);
  const p4 = await call(ca, 'control_bulk_optimize', { action: 'pause' });
  ok('T7 control with no run: refused in words', !p4.ok && /No bulk conversion is running or paused/.test(p4.text), p4);
  const b3 = await call(ca, 'start_bulk_optimize', { scope: 'months', months: ['1999-01'] });
  ok('T7 a bad month: refused, the months listed', !b3.ok && /1999-01/.test(b3.text) && new RegExp(month).test(b3.text), b3);
  // Part 2: the scheduler free again, a run really moves in the background.
  fs.rmSync(blockAs, { force: true });
  const b4 = await call(ca, 'start_bulk_optimize', { scope: 'months', months: [month] });
  let g2 = (await call(ca, 'get_bulk_progress', {})).data || {};
  const tp = Date.now();
  while (b4.ok && g2.phase === 'running' && !(g2.processed > 0) && Date.now() - tp < 120000) {
    await tick();
    await sleep(5000);
    g2 = (await call(ca, 'get_bulk_progress', {})).data || {};
  }
  ok(`T7 a second run moves in the background (polled ${Math.round((Date.now() - tp) / 1000)} s): ${g2.processed} of ${g2.total}, phase ${g2.phase}`, b4.ok && b4.data.started && (g2.processed > 0 || g2.phase === 'complete'), { b4: b4.data || b4.text, g2 });
  if (g2.phase === 'running' || g2.phase === 'paused') await call(ca, 'control_bulk_optimize', { action: 'cancel' });
  await sleep(3000);
  const g3 = (await call(ca, 'get_bulk_progress', {})).data || {};
  console.log(`     after cancelling the second run: phase ${g3.phase}, ${g3.processed} of ${g3.total}`);
  // A chunk already running writes its state back after each image: settle to idle (up to 60 s).
  for (let i = 0, quiet = 0; i < 12 && quiet < 2; i++) {
    const phase = wp('$p = P\\Runner::state()["phase"]; if ( in_array( $p, array( "running", "paused" ), true ) ) { P\\Runner::cancel(); } echo $p;');
    quiet = phase === 'running' || phase === 'paused' ? 0 : quiet + 1;
    await sleep(5000);
  }

  // ---- T8 resize ----
  setting('delete_originals', false);
  const { id: idBig } = await upload(ce, 'pxwm-test-big.jpg', 'pxwm test big');
  const bigMeta = wpJson(`$m = wp_get_attachment_metadata( ${idBig} ); $f = get_attached_file( ${idBig} ); $o = empty( $m["original_image"] ) ? "" : path_join( dirname( $f ), $m["original_image"] ); echo wp_json_encode( array( "original" => $o, "size" => $o && file_exists( $o ) ? filesize( $o ) : 0 ) );`);
  ok('T8 big upload with delete_originals off: WordPress kept the original beside -scaled', bigMeta.original !== '' && bigMeta.size > 0, bigMeta);
  const d1 = await call(ca, 'resize_media', { ids: [idBig] });
  ok('T8 resize_media, default dry run: "Nothing was changed", the original still there, bytes = its size', d1.ok && d1.data.dry_run === true && /^Nothing was changed\. This is what would happen:/.test(d1.data.note) && exists(bigMeta.original) && d1.data.images[0].original_bytes === bigMeta.size && d1.data.changes.length === 0, d1.data || d1.text);
  const d2 = await call(ca, 'resize_media', { ids: [idBig], dry_run: false });
  const after = wpJson(`$m = wp_get_attachment_metadata( ${idBig} ); echo wp_json_encode( array( "has" => ! empty( $m["original_image"] ) ) );`);
  ok('T8 dry_run false: original deleted from disk, original_image gone, a changes line', d2.ok && !exists(bigMeta.original) && after.has === false && /^Shrank "pxwm-test-big(-\d+)?(-scaled)?\.jpg" \(post \d+\): original [\d.]+ MB deleted/.test(d2.data.changes[0] || ''), { d: d2.data || d2.text, after });
  const row8 = auditRow('resize_media', idBig);
  ok('T8 ... audit row', row8 && row8.tool === 'resize_media' && JSON.parse(row8.changes)[0] === d2.data.changes[0], row8);
  const d3 = await call(ca, 'resize_media', { ids: [idBig], dry_run: false });
  ok('T8 again: nothing changes', d3.ok && d3.data.changes.length === 0 && d3.data.freed_bytes === 0, d3.data || d3.text);
  const d4 = wp(`${asUser('editor')} $r = \\Perxel_Wp_Mcp\\Tools::call( "resize_media", array( "ids" => array( ${idBig} ) ), "test" ); echo is_wp_error( $r ) ? $r->get_error_message() : "ALLOWED";`);
  const d5 = await call(cc, 'resize_media', { ids: [idBig] });
  ok('T8 the Editor and a Contributor: refused (manage_options)', /"manage_options"/.test(d4) && /Your role is Editor/.test(d4) && !d5.ok, { d4, d5 });
  const d6 = await call(ca, 'resize_media', { ids: Array.from({ length: 21 }, (_, i) => i + 1) });
  ok('T8 21 ids: refused in words', !d6.ok && /At most 20 images per call|at most 20 items/i.test(d6.text), d6);
  setting('delete_originals', true);

  // ---- T9 kill switch ----
  const before9 = JSON.stringify(meta(idPb));
  killSwitch(true);
  const k1 = await call(ca, 'optimization_status', {});
  const k2 = await call(ce, 'optimize_media', { ids: [idPb] });
  const k3 = await call(ca, 'start_bulk_optimize', {});
  const k4 = await call(ca, 'resize_media', { ids: [idBig] });
  killSwitch(false);
  ok('T9 disabled: optimization_status says so', k1.ok && k1.data.plugin.disabled === true && k1.data.plugin.can_convert === false && /switched off/.test(k1.data.plugin.why_not), k1.data || k1.text);
  ok('T9 disabled: optimize_media, start_bulk_optimize, resize_media refuse in words', [k2, k3, k4].every((k) => !k.ok && /switched off on this site/.test(k.text)) && JSON.stringify(meta(idPb)) === before9, [k2.text, k3.text, k4.text]);

  for (const c of conns.splice(0)) await c.close();

  // ---- T10 no Perxel WP MCP ----
  sh(`wp --path=${ROOT} plugin deactivate perxel-wp-mcp 2>&1`);
  mcpDeactivated = true;
  const front = await fetch(`${BASE}/`, { signal: AbortSignal.timeout(30000) });
  const status10 = sh(`wp --path=${ROOT} perxel-image status 2>&1; echo "exit=$?"`);
  const cls = wp('echo ( defined( "PXWM_API_VERSION" ) ? "api" : "noapi" ) . "," . ( class_exists( "Perxel_Image_Optimizer\\\\Wp_Mcp", false ) ? "loaded" : "not" );');
  sh(`wp --path=${ROOT} plugin activate perxel-wp-mcp 2>&1`);
  mcpDeactivated = false;
  const logAfter = Number(sh(`sh -c 'test -f ${ROOT}/wp-content/debug.log && wc -l < ${ROOT}/wp-content/debug.log || echo 0'`)) || 0;
  const newLines = logAfter > logBefore ? sh(`sh -c 'tail -n ${logAfter - logBefore} ${ROOT}/wp-content/debug.log'`) : '';
  const ours = newLines.split('\n').filter((l) => /perxel-image-optimizer|Perxel_Image_Optimizer|Wp_Mcp/i.test(l));
  ok('T10 Perxel WP MCP off: front page 200, wp perxel-image status runs, Wp_Mcp never loaded', front.status === 200 && /exit=0/.test(status10) && cls === 'noapi,not', { status: front.status, status10: status10.slice(-200), cls });
  ok(`T10 no PHP error lines from this plugin in debug.log during the test (${logAfter - logBefore} new lines in all)`, ours.length === 0, ours.slice(0, 5));
} catch (e) {
  ok('the script ran to the end', false, String(e?.stack || e));
} finally {
  for (const c of conns.splice(0)) await c.close().catch(() => {});
  delete process.env.PXWM_MCP_AUTH;
  if (mcpDeactivated) { try { sh(`wp --path=${ROOT} plugin activate perxel-wp-mcp 2>&1`); } catch {} }
  // ---- T11 cleanup ----
  try {
    wp('P\\Runner::cancel(); echo 1;');
    const files = made.length ? wpJson(`$o = array();  foreach ( json_decode( "${JSON.stringify(made)}" ) as $id ) { foreach ( P\\Converter::attachment_files( $id ) as $i ) { $o[] = $i["path"]; $o[] = $i["path"] . ".webp"; } $m = wp_get_attachment_metadata( $id ); $f = get_attached_file( $id ); if ( $f ) { $o[] = $f; } if ( ! empty( $m["original_image"] ) ) { $o[] = path_join( dirname( $f ), $m["original_image"] ); $o[] = path_join( dirname( $f ), $m["original_image"] ) . ".webp"; } } echo wp_json_encode( array_values( array_unique( $o ) ) );`) : [];
    if (made.length) sh(`wp --path=${ROOT} post delete ${made.join(' ')} --force 2>&1`);
    // Checked on the host side of the mount (the container's public/ is SITE/public).
    const left = files.filter((f) => typeof f === 'string' && f.startsWith(`${ROOT}/`) && fs.existsSync(`${SITE}/public/${f.slice(ROOT.length + 1)}`));
    const outside = files.filter((f) => typeof f === 'string' && f !== '' && !f.startsWith(`${ROOT}/`));
    if (outside.length) left.push(...outside.map((f) => `outside public/: ${f}`));
    ok(`T11 the ${made.length} test attachments deleted, their files and .webp siblings gone`, left.length === 0 && wp(`echo count( get_posts( array( "post_type" => "attachment", "post__in" => json_decode( "${JSON.stringify(made.length ? made : [0])}" ), "post_status" => "any" ) ) );`) === '0', left);
    // .webp files made for other images (newer than the marker, uploads only).
    const stray = sh(`sh -c 'find ${ROOT}/wp-content/uploads -type f -name "*.webp" -newer ${ROOT}/${markerIn} 2>/dev/null || true'`).split('\n').filter(Boolean);
    console.log(`     .webp files newer than the start marker left for other images: ${stray.length}`);
    for (const f of stray) sh(`rm -f '${f.replace(/'/g, '')}'`);
    restoreOptions(baseline);
    const now = snapshot();
    ok('T11 settings, Runner, Resizer options and pxwm_abilities equal the baseline byte for byte', TRACKED.every((k) => now[k] === baseline[k]), TRACKED.filter((k) => now[k] !== baseline[k]));
    wp(`require_once ABSPATH . "wp-admin/includes/user.php"; foreach ( array( "${admin}", "${contributor}" ) as $l ) { $u = get_user_by( "login", $l ); if ( $u ) { wp_delete_user( $u->ID, 1 ); } } echo 1;`);
    ok('T11 temporary users deleted', wp(`echo ( get_user_by( "login", "${admin}" ) || get_user_by( "login", "${contributor}" ) ) ? 1 : 0;`) === '0');
    if (htBefore && !fs.readFileSync(htaccess).equals(htBefore)) fs.writeFileSync(htaccess, htBefore);
  } catch (e) {
    ok('T11 cleanup ran', false, String(e?.stack || e));
  }
  fs.rmSync(IMG, { recursive: true, force: true });
  fs.rmSync(`${SITE}/public/${markerIn}`, { force: true });
  fs.rmSync(blockAs, { force: true });
}
console.log(`\npassed: ${count - fail}/${count}`);
process.exit(fail ? 1 : 0);
