<?php
/**
 * 高并发：ep_session_release_lock() 提前释放会话文件锁。
 *
 * 文件型会话从 session_start 持有独占锁直到请求结束，同浏览器并发请求会被串行
 * 排队（多标签页 / AJAX 轮询 / 大文件下载）。本探针验证：
 *   1. 调用后会话由 ACTIVE 变为 NONE（锁已释放）；
 *   2. 释放前写入的数据已落盘（重新 session_start 能读回，不是被丢弃）；
 *   3. 无活动会话时再次调用幂等返回 false，不报错。
 */
$root = dirname(__DIR__, 2);

if (isset($argv[1]) && $argv[1] === '--child') {
	define('SYS_ROOT', $root . '/data/kangle/nodewww/webftp/framework');
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	$_SERVER['HTTP_HOST'] = 'localhost';

	require_once $root . '/data/kangle/nodewww/webftp/config.php';
	require_once $root . '/data/kangle/nodewww/webftp/framework/runtime.php';

	// runtime 入口已自动 session_start；写入一个探针值。
	$_SESSION['np_lock_probe'] = 'persisted';
	$active_before = session_status() === PHP_SESSION_ACTIVE;

	$released = ep_session_release_lock();
	$active_after = session_status() === PHP_SESSION_ACTIVE;
	$none_after = session_status() === PHP_SESSION_NONE;

	// 重新打开会话：若 release 只是丢弃而非落盘，这里读不到探针值。
	@session_start();
	$persisted = isset($_SESSION['np_lock_probe']) && $_SESSION['np_lock_probe'] === 'persisted';

	// 幂等：关闭后再调应返回 false 且不报错。
	session_write_close();
	$second_call = ep_session_release_lock();

	echo json_encode(array(
		'active_before' => $active_before,
		'released' => $released,
		'active_after' => $active_after,
		'none_after' => $none_after,
		'persisted' => $persisted,
		'second_call' => $second_call,
	));
	exit(0);
}

function session_lock_request($root)
{
	$command = array(PHP_BINARY, __FILE__, '--child');
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$process = proc_open($command, $spec, $pipes);
	if (!is_resource($process)) {
		return array('code' => 1, 'out' => '', 'err' => 'cannot start child');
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
function session_lock_check($label, $actual)
{
	global $pass, $fail;
	if ($actual === true) {
		++$pass;
		echo "[PASS] $label\n";
	} else {
		++$fail;
		echo "[FAIL] $label\n";
	}
}

$result = session_lock_request($root);
$data = $result['data'];
$clean = $result['code'] === 0 && $result['err'] === '' && is_array($data);

session_lock_check('runtime 成功加载且会话已启动', $clean && $data['active_before'] === true);
session_lock_check('ep_session_release_lock 返回 true（已释放）', $clean && $data['released'] === true);
session_lock_check('释放后会话状态为 NONE（不再是 ACTIVE）', $clean && $data['active_after'] === false && $data['none_after'] === true);
session_lock_check('释放前写入的数据已落盘（重开可回读）', $clean && $data['persisted'] === true);
session_lock_check('无活动会话时调用幂等返回 false', $clean && $data['second_call'] === false);

if (!$clean) {
	echo '  rc=' . $result['code'] . ' output=' . str_replace("\n", '\\n', $result['out'] . $result['err']) . "\n";
}

printf("\nPHP session_lock_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
