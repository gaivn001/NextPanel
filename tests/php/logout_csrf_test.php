<?php
/**
 * 退出登录后登录页 CSRF 令牌必须可持久化并被下一次登录提交接受。
 *
 * 根因：logout() 先 session_unset() + session_destroy()，随后直接渲染登录页。
 * 登录页的隐藏域由 csrf_token() 现场生成；session_destroy() 后会话状态为
 * PHP_SESSION_NONE，token 只写进内存数组、请求结束不会落盘。用户在下一次
 * POST 登录时携带的仍是这个 token，而新会话里没有它，CSRF 守卫会拒绝（403）。
 *
 * 正确行为：清空会话数据并轮换会话 ID（旧会话文件删除），但保持会话 ACTIVE，
 * 让登录页生成的 token 落盘；下一次请求（新会话 ID）能读回同一 token，
 * 且旧角色/探针数据已被清除。
 */
$root = dirname(__DIR__, 2);

if (isset($argv[1]) && $argv[1] === '--logout') {
	$side = $argv[2];
	define('SYS_ROOT', $root . '/data/kangle/nodewww/webftp/framework');
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	$_SERVER['HTTP_HOST'] = 'localhost';

	require_once $root . '/data/kangle/nodewww/webftp/config.php';
	require_once $root . '/data/kangle/nodewww/webftp/framework/runtime.php';
	require_once $root . '/data/kangle/nodewww/webftp/framework/control.php';
	require_once $root . '/data/kangle/nodewww/webftp/' . $side . '/control/session.ctl.php';

	class LogoutCsrfProbeControl extends SessionControl
	{
		public function loginForm()
		{
			// 与真实登录页渲染等价：页面内 {{csrf_field}} 会调用 csrf_token()。
			return csrf_token();
		}
	}

	$orig_sid = session_id();
	$_SESSION['janbao_role'] = array($side => 'probe');
	$_SESSION['logout_probe'] = 'alive';
	csrf_token();

	$ref = new ReflectionClass('LogoutCsrfProbeControl');
	$control = $ref->newInstanceWithoutConstructor();
	$token_after = $control->logout();
	$new_sid = session_id();
	$save_path = rtrim(session_save_path(), '/\\');
	$old_file = $save_path . '/sess_' . $orig_sid;

	echo json_encode(array(
		'token' => $token_after,
		'orig_sid' => $orig_sid,
		'new_sid' => $new_sid,
		'status_after' => session_status(),
		'role_left' => isset($_SESSION['janbao_role']),
		'probe_left' => isset($_SESSION['logout_probe']),
		'old_file_exists' => is_file($old_file),
	));
	exit(0);
}

if (isset($argv[1]) && $argv[1] === '--check') {
	$sid = $argv[2];
	$token = $argv[3];
	define('SYS_ROOT', $root . '/data/kangle/nodewww/webftp/framework');
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	$_SERVER['HTTP_HOST'] = 'localhost';

	// 模拟浏览器带着退出后返回的新会话 Cookie 发起下一次请求。
	session_id($sid);
	require_once $root . '/data/kangle/nodewww/webftp/config.php';
	require_once $root . '/data/kangle/nodewww/webftp/framework/runtime.php';

	$persisted = isset($_SESSION[CSRF_SESSION_KEY]) ? $_SESSION[CSRF_SESSION_KEY] : null;
	echo json_encode(array(
		'role_left' => isset($_SESSION['janbao_role']),
		'probe_left' => isset($_SESSION['logout_probe']),
		'token_match' => is_string($persisted) && hash_equals($persisted, $token),
	));
	exit(0);
}

function logout_csrf_child($root, $args)
{
	$command = array_merge(array(PHP_BINARY, __FILE__), $args);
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
function logout_csrf_check($label, $actual, $expected = true)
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

foreach (array('admin', 'vhost') as $side) {
	$a = logout_csrf_child($root, array('--logout', $side));
	$da = $a['data'];
	$clean = $a['code'] === 0 && $a['err'] === '' && is_array($da);

	logout_csrf_check($side . ' logout 子进程正常结束', $clean);
	logout_csrf_check($side . ' logout 后会话仍为 ACTIVE（登录页 token 可落盘）',
		$clean && $da['status_after'] === PHP_SESSION_ACTIVE);
	logout_csrf_check($side . ' logout 轮换会话 ID 且旧会话文件已删除',
		$clean && $da['new_sid'] !== '' && $da['new_sid'] !== $da['orig_sid'] && $da['old_file_exists'] === false);
	logout_csrf_check($side . ' logout 清空角色与探针数据',
		$clean && $da['role_left'] === false && $da['probe_left'] === false);

	$b = logout_csrf_child($root, array('--check', $clean ? $da['new_sid'] : 'none', $clean ? $da['token'] : 'none'));
	$db = $b['data'];
	$bclean = $b['code'] === 0 && $b['err'] === '' && is_array($db);
	logout_csrf_check($side . ' 登录页 CSRF token 已持久化并可在新会话读回',
		$bclean && $db['token_match'] === true);
	logout_csrf_check($side . ' 新会话不携带旧登录角色/数据',
		$bclean && $db['role_left'] === false && $db['probe_left'] === false);

	if (!$clean) {
		echo '  logout rc=' . $a['code'] . ' out=' . str_replace("\n", '\\n', $a['out'])
			. ' err=' . str_replace("\n", '\\n', $a['err']) . "\n";
	}
	if (!$bclean) {
		echo '  check rc=' . $b['code'] . ' out=' . str_replace("\n", '\\n', $b['out'])
			. ' err=' . str_replace("\n", '\\n', $b['err']) . "\n";
	}
}

printf("\nPHP logout_csrf_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
