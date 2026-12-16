<?php
/**
 * 会话目录权限收敛：低负载优化不改安全语义。
 *
 * runtime 每请求都无条件 chmod 会话目录（root: 0700，非 root: 01777），
 * 即使权限已经正确也会刷新目录 ctime/元数据。抽出 ep_ensure_dir_mode()
 * 先看 fileperms（命中 stat 缓存），权限一致时跳过 chmod；但外部把权限
 * 放宽后，下一次调用必须仍能收紧回来（不能因为「跳过」而失去保护）。
 */
$root = dirname(__DIR__, 2);

if (isset($argv[1]) && $argv[1] === '--child') {
	define('SYS_ROOT', $root . '/data/kangle/nodewww/webftp/framework');
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	$_SERVER['HTTP_HOST'] = 'localhost';
	require_once $root . '/data/kangle/nodewww/webftp/config.php';
	require_once $root . '/data/kangle/nodewww/webftp/framework/runtime.php';

	if (!function_exists('ep_ensure_dir_mode')) {
		echo json_encode(array('missing' => true));
		exit(0);
	}

	$dir = sys_get_temp_dir() . '/np-dirmode-' . getmypid();
	@mkdir($dir, 0700, true);
	chmod($dir, 0777);

	$fix = ep_ensure_dir_mode($dir, 0700);
	clearstatcache(true, $dir);
	$p1 = fileperms($dir) & 07777;
	$again = ep_ensure_dir_mode($dir, 0700);
	clearstatcache(true, $dir);
	$p2 = fileperms($dir) & 07777;

	chmod($dir, 0755);
	clearstatcache(true, $dir);
	$retighten = ep_ensure_dir_mode($dir, 0700);
	clearstatcache(true, $dir);
	$p3 = fileperms($dir) & 07777;

	$sticky = ep_ensure_dir_mode($dir, 01777);
	clearstatcache(true, $dir);
	$p4 = fileperms($dir) & 07777;

	$missing = ep_ensure_dir_mode($dir . '/nope', 0700);

	chmod($dir, 0700);
	@rmdir($dir);

	echo json_encode(array(
		'missing_fn' => false,
		'fix' => $fix,
		'p1' => $p1,
		'again' => $again,
		'p2' => $p2,
		'retighten' => $retighten,
		'p3' => $p3,
		'sticky' => $sticky,
		'p4' => $p4,
		'missing' => $missing,
	));
	exit(0);
}

$command = array(PHP_BINARY, __FILE__, '--child');
$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
$process = proc_open($command, $spec, $pipes);
$res = array('code' => 1, 'out' => '', 'err' => 'cannot start child');
if (is_resource($process)) {
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$res = array('code' => proc_close($process), 'out' => $out, 'err' => $err);
}
$data = json_decode(trim($res['out']), true);
$clean = $res['code'] === 0 && $res['err'] === '' && is_array($data) && empty($data['missing_fn']);

$pass = 0;
$fail = 0;
function dir_mode_check($label, $actual, $expected = true)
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

dir_mode_check('runtime 加载并暴露 ep_ensure_dir_mode', $clean);
dir_mode_check('0777 目录被收紧为 0700', $clean && $data['fix'] === true && $data['p1'] === 0700);
dir_mode_check('权限已正确时再次调用仍成功', $clean && $data['again'] === true && $data['p2'] === 0700);
dir_mode_check('外部放宽为 0755 后仍会被收紧回 0700', $clean && $data['retighten'] === true && $data['p3'] === 0700);
dir_mode_check('01777（含 sticky 位）被正确保留', $clean && $data['sticky'] === true && $data['p4'] === 01777);
dir_mode_check('不存在的目录返回 false 且不报错', $clean && $data['missing'] === false);

if (!$clean) {
	echo '  rc=' . $res['code'] . ' out=' . str_replace("\n", '\\n', $res['out'])
		. ' err=' . str_replace("\n", '\\n', $res['err']) . "\n";
}

printf("\nPHP session_dir_mode_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
