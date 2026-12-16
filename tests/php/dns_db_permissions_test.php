<?php
/**
 * DNS 数据库及 WAL/SHM 边车文件权限回归（安全）。
 *
 * vhs.db 含管理员口令哈希与站点凭据；dns.db 同样含 DNS 账号口令（domains.passwd/
 * salt）、TSIG 密钥（slaves.skey）与全部解析记录，默认按 umask 创建为 0644。
 * 旧实现只在 basename === 'vhs.db' 时调用 ep_sqlite_protect_files()，dns.db
 * 及其 -wal/-shm 对同机其它用户可读；createDnsDb() 直接 new PDO 建库同样未收紧。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

require_once $web . '/framework/lib/db.lib.php';

$old_umask = umask(0022);
$base = sys_get_temp_dir() . '/np-dnsperm-' . getmypid() . '-' . substr(md5(uniqid('', true)), 0, 8);
@mkdir($base, 0700, true);

$pass = 0;
$fail = 0;
function dns_db_perm_check($label, $actual, $expected = true)
{
	global $pass, $fail;
	if ($actual === $expected) {
		++$pass;
		echo "[PASS] $label\n";
	}
	else {
		++$fail;
		echo '[FAIL] ' . $label . ' expected=' . var_export($expected, true)
			. ' actual=' . var_export($actual, true) . "\n";
	}
}

function dns_db_perm_mode($file)
{
	clearstatcache(true, $file);
	if (!is_file($file)) {
		return null;
	}

	$p = @fileperms($file);
	return $p === false ? null : ($p & 0777);
}

function dns_db_perm_cleanup($files)
{
	foreach ($files as $f) {
		if (is_file($f) || is_link($f)) {
			@unlink($f);
		}
	}
}

/* ── A. db_connectx 连接 dns.db 后必须把库与边车文件收紧到 0600 ── */
$dir_a = $base . '/a';
@mkdir($dir_a, 0700, true);
$dns_a = $dir_a . '/dns.db';
$seed = new PDO('sqlite:' . $dns_a);
$seed->exec('CREATE TABLE t (x TEXT)');
$seed = null;
@chmod($dns_a, 0644);
dns_db_perm_check('前置：dns.db 初始为 0644', dns_db_perm_mode($dns_a), 0644);

$link = db_connectx('sqlite:' . $dns_a);
dns_db_perm_check('db_connectx 成功打开 dns.db', ($link instanceof PDO) ? true : false);
dns_db_perm_check('dns.db 权限收紧为 0600', dns_db_perm_mode($dns_a), 0600);
foreach (array('-wal', '-shm') as $suffix) {
	if (is_file($dns_a . $suffix)) {
		dns_db_perm_check('dns.db' . $suffix . ' 权限收紧为 0600', dns_db_perm_mode($dns_a . $suffix), 0600);
	}
}
$link = null;

/* ── B. vhs.db 原有保护不回归 ── */
$dir_b = $base . '/b';
@mkdir($dir_b, 0700, true);
$vhs_b = $dir_b . '/vhs.db';
$seed = new PDO('sqlite:' . $vhs_b);
$seed->exec('CREATE TABLE t (x TEXT)');
$seed = null;
@chmod($vhs_b, 0644);
$link = db_connectx('sqlite:' . $vhs_b);
dns_db_perm_check('vhs.db 仍收紧为 0600', dns_db_perm_mode($vhs_b), 0600);
$link = null;

/* ── C. UtilsAPI::createDnsDb() 从零建库后同样收紧权限 ── */
$dir_c = $base . '/c';
@mkdir($dir_c, 0700, true);
$GLOBALS['safe_dir'] = $dir_c . '/';
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/utils.api.php';
$utils = new UtilsAPI();
$ok = false;
try {
	$ok = $utils->createDnsDb();
}
catch (Throwable $e) {
	$ok = false;
}
$dns_c = $dir_c . '/dns.db';
dns_db_perm_check('createDnsDb 建库成功', $ok === true);
dns_db_perm_check('createDnsDb 创建后 dns.db 为 0600', dns_db_perm_mode($dns_c), 0600);

dns_db_perm_cleanup(array(
	$dns_a, $dns_a . '-wal', $dns_a . '-shm',
	$vhs_b, $vhs_b . '-wal', $vhs_b . '-shm',
	$dns_c, $dns_c . '-wal', $dns_c . '-shm',
));
@rmdir($dir_a);
@rmdir($dir_b);
@rmdir($dir_c);
@rmdir($base);
umask($old_umask);

printf("\nPHP dns_db_permissions_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
