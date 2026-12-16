<?php
/**
 * 管理端 Database 升级动作不得被匿名 GET 触发。
 *
 * upgrade.php 已收敛为跳转登录页，但 admin 控制器里仍保留了公开的
 * `SessionControl::upgrade()`：模块版本与面板版本不一致时，未登录者直接
 * GET `?c=session&a=upgrade` 会执行 upgrade_sql()、写版本号与计划任务。
 * 登录流程本身已在密码验证通过后自动执行升级，因此该动作必须要求
 * POST + 管理员角色，匿名请求一律不得进入写库路径。
 */
$root = dirname(__DIR__, 2);

if (isset($argv[1]) && $argv[1] === '--child') {
	$method = $argv[2];
	$role = isset($argv[3]) ? $argv[3] : '';

	define('NEXPANEL_VERSION', '9.9.9');
	$GLOBALS['probe_calls'] = array();

	function ep_db_version()
	{
		return '1.0.0';
	}

	function db_connect($dsn = null)
	{
		return new stdClass();
	}

	function apicall($module, $method, $args = null)
	{
		$GLOBALS['probe_calls'][] = $module . '.' . $method;
		return true;
	}

	function daocall($module, $method, $args = null)
	{
		$GLOBALS['probe_calls'][] = 'dao:' . $module . '.' . $method;
		return true;
	}

	function getrole($role)
	{
		return isset($_SESSION['janbao_role'][$role]) ? $_SESSION['janbao_role'][$role] : null;
	}

	function isrole($role)
	{
		return getrole($role) !== null && getrole($role) !== '';
	}

	function needRole($role)
	{
		if (!isrole($role)) {
			echo 'NEED_ROLE_DENY';
			exit(0);
		}
	}

	function setLastError($msg)
	{
		$GLOBALS['probe_calls'][] = 'setLastError';
	}

	require_once $root . '/data/kangle/nodewww/webftp/framework/control.php';
	require_once $root . '/data/kangle/nodewww/webftp/admin/control/session.ctl.php';

	class ProbeTemplate
	{
		public function assign($name, $value = null)
		{
			return true;
		}

		public function fetch($name)
		{
			return 'TPL';
		}
	}

	class UpgradeGuardProbeControl extends SessionControl
	{
		public function display($template)
		{
			return 'DISPLAY:' . $template;
		}

		public function fetch($template)
		{
			return 'FETCH:' . $template;
		}
	}

	$_SERVER['REQUEST_METHOD'] = $method;
	$_SESSION = array();

	if ($role !== '') {
		$_SESSION['janbao_role'] = array($role => 'probe');
	}

	register_shutdown_function(function () {
		echo '|CALLS=' . implode(',', $GLOBALS['probe_calls']);
	});

	$ref = new ReflectionClass('UpgradeGuardProbeControl');
	$control = $ref->newInstanceWithoutConstructor();
	$control->_tpl = new ProbeTemplate();
	$result = $control->upgrade();
	echo '|RESULT=' . (is_string($result) ? $result : gettype($result));
	exit(0);
}

function upgrade_guard_child($root, $method, $role)
{
	$command = array(PHP_BINARY, __FILE__, '--child', $method, $role);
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
function upgrade_guard_check($label, $actual, $expected = true)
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

$get_anon = upgrade_guard_child($root, 'GET', '');
	upgrade_guard_check('匿名 GET 不得触发升级 SQL',
	strpos($get_anon['out'], 'install.executeSql') === false
	&& strpos($get_anon['out'], 'install.writeVersion') === false
	&& strpos($get_anon['out'], 'dao:setting.add') === false);
upgrade_guard_check('匿名 GET 被 require_post 拒绝（提示必须 POST）',
	strpos($get_anon['out'], 'POST') !== false);

$post_anon = upgrade_guard_child($root, 'POST', '');
upgrade_guard_check('匿名 POST 不得触发升级 SQL',
	strpos($post_anon['out'], 'install.executeSql') === false
	&& strpos($post_anon['out'], 'install.writeVersion') === false
	&& strpos($post_anon['out'], 'dao:setting.add') === false);
upgrade_guard_check('匿名 POST 被角色校验拒绝', strpos($post_anon['out'], 'NEED_ROLE_DENY') !== false);

$post_admin = upgrade_guard_child($root, 'POST', 'admin');
upgrade_guard_check('已登录管理员 POST 仍可执行升级',
	strpos($post_admin['out'], 'install.executeSql') !== false
	&& strpos($post_admin['out'], 'RESULT=DISPLAY:msg.html') !== false);

echo "\nPHP upgrade_guard_test: PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
