<?php
/**
 * API 防重放 nonce 复用已有业务库连接（低负载 / 高并发）。
 *
 * api/index.php 的 verificationSkey() 先通过 SettingDAO 建立 $dbs['vhs'] 连接，
 * 随后 ep_api_nonce_consume() 又调用 ep_api_nonce_db_consume()；旧实现后者
 * 每次 db_connectx($dsn) 新建一个 PDO，并重复执行 busy_timeout / WAL /
 * secure_delete 与数据库文件权限保护，等于每个 API 请求多开一条 SQLite 连接。
 * 优化后当默认库 DSN 与 DAO 连接的 vhs.db 一致时复用 $GLOBALS['dbs']['vhs']，
 * 并同时兼容共享连接的 SILENT（PHP 7.4 默认）与 EXCEPTION（PHP 8 默认）错误模式。
 *
 * 探针用 :memory: PDO 作为共享连接：若函数复用该连接，表会建在内存库中可被
 * 本进程直接查到；若仍新建连接（旧实现），内存库里不会出现 ep_api_nonce 表。
 */
$root = dirname(__DIR__, 2);

if (isset($argv[1]) && $argv[1] === '--child') {
	$mode = $argv[2];
	define('SYS_ROOT', $root . '/data/kangle/nodewww/webftp/framework');
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	$_SERVER['HTTP_HOST'] = 'localhost';

	require_once $root . '/data/kangle/nodewww/webftp/config.php';
	require_once $root . '/data/kangle/nodewww/webftp/framework/runtime.php';

	$tmp = sys_get_temp_dir() . '/np-nonce-' . getmypid() . '-' . $mode;
	@mkdir($tmp, 0700, true);
	$GLOBALS['safe_dir'] = $tmp . '/';
	$GLOBALS['db_cfg']['default']['dsn'] = 'sqlite:' . $GLOBALS['safe_dir'] . 'vhs.db';

	// 与真实 API 路径一致：DAO 连接前会 load_lib('pub:db') 定义 db_connectx。
	load_lib('pub:db');

	$shared = new PDO('sqlite::memory:');
	$shared->setAttribute(
		PDO::ATTR_ERRMODE,
		$mode === 'exception' ? PDO::ERRMODE_EXCEPTION : PDO::ERRMODE_SILENT
	);
	$GLOBALS['dbs'] = array('vhs' => $shared);

	$nonce = 'probe-nonce-' . $mode . '-' . uniqid('', true);
	$first = null;
	$second = null;
	$err = '';
	try {
		$first = ep_api_nonce_db_consume($nonce, 600);
		$second = ep_api_nonce_db_consume($nonce, 600);
	}
	catch (Throwable $e) {
		$err = get_class($e) . ':' . $e->getMessage();
	}

	$shared_rows = null;
	try {
		$st = $shared->query('SELECT COUNT(*) FROM ep_api_nonce');
		$shared_rows = $st ? intval($st->fetchColumn()) : null;
	}
	catch (Throwable $e) {
		$shared_rows = null;
	}

	echo json_encode(array(
		'first' => $first,
		'second' => $second,
		'err' => $err,
		'shared_rows' => $shared_rows,
	));
	exit(0);
}

function nonce_child($root, $mode)
{
	$command = array(PHP_BINARY, __FILE__, '--child', $mode);
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$process = proc_open($command, $spec, $pipes);
	if (!is_resource($process)) {
		return array('code' => 1, 'out' => '', 'err' => 'cannot start child', 'data' => null);
	}
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$code = proc_close($process);
	return array('code' => $code, 'out' => $out, 'err' => $err, 'data' => json_decode(trim($out), true));
}

$pass = 0;
$fail = 0;
function nonce_check($label, $actual, $expected = true)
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

foreach (array('silent', 'exception') as $mode) {
	$r = nonce_child($root, $mode);
	$d = $r['data'];
	$clean = $r['code'] === 0 && $r['err'] === '' && is_array($d);

	nonce_check($mode . ' 模式子进程正常执行', $clean);
	nonce_check($mode . ' 首次消费返回 false', $clean && $d['first'] === false);
	nonce_check($mode . ' 重放同一 nonce 返回 true', $clean && $d['second'] === true);
	nonce_check($mode . ' 复用共享 PDO 建表并写入 1 条记录', $clean && $d['shared_rows'] === 1);

	if (!$clean) {
		echo '  rc=' . $r['code'] . ' out=' . str_replace("\n", '\\n', $r['out']) . ' err=' . str_replace("\n", '\\n', $r['err']) . "\n";
	}
}

printf("\nPHP api_nonce_reuse_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
