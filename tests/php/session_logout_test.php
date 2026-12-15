<?php
/** 管理端与站点端退出登录的请求方法及模板回归。 */
$root = dirname(__DIR__, 2);

if (isset($argv[1]) && $argv[1] === '--child') {
	define('EP_LOGIN_GUARD_LOADED', 1);
	function ep_session_start() {}
	require_once $root . '/data/kangle/nodewww/webftp/framework/control.php';
	$side = $argv[2];
	require_once $root . '/data/kangle/nodewww/webftp/' . $side . '/control/session.ctl.php';

	class LogoutTestControl extends SessionControl
	{
		public function loginForm()
		{
			return 'LOGIN_FORM';
		}
	}

	$_SERVER['REQUEST_METHOD'] = $argv[3];
	$ref = new ReflectionClass('LogoutTestControl');
	$control = $ref->newInstanceWithoutConstructor();
	session_save_path(sys_get_temp_dir());
	session_id('ep-logout-' . $side . '-' . getmypid());
	session_start();
	$_SESSION['logout_probe'] = 'alive';
	register_shutdown_function(function () {
		echo '|SHUTDOWN:' . (isset($_SESSION['logout_probe']) ? 'ALIVE' : 'CLEARED');
	});
	ob_start();
	$result = $control->logout();
	ob_end_clean();
	echo $result . '|' . (isset($_SESSION['logout_probe']) ? 'SESSION_ALIVE' : 'SESSION_CLEARED');
	exit(0);
}

function logout_request($root, $side, $verb)
{
	$command = array(PHP_BINARY, __FILE__, '--child', $side, $verb);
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
	return array('code' => proc_close($process), 'out' => $out, 'err' => $err);
}

$pass = 0;
$fail = 0;
function logout_check($label, $actual, $expected = true)
{
	global $pass, $fail;
	if ($actual === $expected) {
		++$pass;
		echo '[PASS] ' . $label . "\n";
	}
	else {
		++$fail;
		echo '[FAIL] ' . $label . ' expected=' . var_export($expected, true)
			. ' actual=' . var_export($actual, true) . "\n";
	}
}

foreach (array('admin', 'vhost') as $side) {
	$get = logout_request($root, $side, 'GET');
	$post = logout_request($root, $side, 'POST');
	logout_check($side . ' GET 不得销毁会话', $get['code'] === 0
		&& strpos($get['out'] . $get['err'], 'SHUTDOWN:ALIVE') !== false
		&& strpos($get['out'] . $get['err'], 'LOGIN_FORM') === false);
	logout_check($side . ' POST 正常退出并返回登录页', $post['code'] === 0
		&& trim($post['out']) === 'LOGIN_FORM|SESSION_CLEARED|SHUTDOWN:CLEARED' && $post['err'] === '');

	$template = file_get_contents($root . '/data/kangle/nodewww/webftp/' . $side . '/view/default/common/head.html');
	logout_check($side . ' 两个退出入口均改为 data-ep-post',
		substr_count($template, 'data-ep-post="?c=session&amp;a=logout"') === 2);
	logout_check($side . ' 不再保留可直接触发退出的 GET 链接',
		strpos($template, '<a href="?c=session&amp;a=logout"') === false);
}

printf("\nPHP session_logout_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
