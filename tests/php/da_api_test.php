<?php
/**
 * DA 兼容 API 的写请求边界回归。
 *
 * 直接加载真实 Control::require_post() 与 DaControl，用独立子进程承接业务方法
 * 的 exit()。测试不只检查源码字符串，而是观察删除、改套餐、建站、改密和登录
 * 是否在请求守卫之前实际到达业务层。
 */

$root = dirname(__DIR__, 2);

if (isset($argv[1]) && $argv[1] === '--child') {
	$case = json_decode(base64_decode($argv[2], true), true);

	// 避免加载登录节流的文件实现；本测试只关心控制器请求边界。
	define('EP_LOGIN_GUARD_LOADED', 1);

	function ep_request_str($key, $default = '', $src = null, $trim = true)
	{
		if ($src === null) {
			$src = $_REQUEST;
		}
		if (!is_array($src) || !isset($src[$key]) || !is_scalar($src[$key])) {
			return $default;
		}
		$value = strval($src[$key]);
		return $trim ? trim($value) : $value;
	}

	function filterParam($value)
	{
		return is_scalar($value) ? trim(strval($value)) : '';
	}

	function daocall($module, $method, $args = array())
	{
		if ($module === 'setting' && $method === 'get') {
			return 'test-skey';
		}
		if ($module === 'product' && $method === 'getProductByName') {
			return array('id' => 7, 'product_name' => strval($args[0]));
		}
		if (!in_array($method, array('get', 'getProductByName'), true)) {
			echo 'MUTATE:dao.' . $module . '.' . $method . "\n";
		}
		return true;
	}

	function apicall($module, $method, $args = array())
	{
		if ($module === 'vhost' && $method === 'checkPassword') {
			return array('name' => 'victim');
		}
		echo 'MUTATE:api.' . $module . '.' . $method . "\n";
		return true;
	}

	function ep_login_guard_check($scope)
	{
		return 0;
	}
	function ep_login_guard_fail($scope) {}
	function ep_login_guard_clear($scope) {}
	function ep_session_start() {}
	function registerRole($role, $name)
	{
		echo 'LOGIN:' . $role . ':' . $name . "\n";
	}

	require_once $root . '/data/kangle/nodewww/webftp/framework/control.php';
	require_once $root . '/data/kangle/nodewww/webftp/api/control/da.ctl.php';

	$_SERVER['REQUEST_METHOD'] = $case['verb'];
	$_SERVER['AUTH_PASSWORD'] = 'test-skey';
	$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
	if (!empty($case['api_header'])) {
		$_SERVER['HTTP_X_EP_DA_API'] = '1';
	}
	$_POST = $case['verb'] === 'POST' ? $case['params'] : array();
	$_REQUEST = $case['params'];

	$ref = new ReflectionClass('DaControl');
	$control = $ref->newInstanceWithoutConstructor();
	$method = $case['action'];
	ob_start();
	$control->$method();
	exit(0);
}

/**
 * @return array code/out/err
 */
function da_api_request(array $case)
{
	$command = array(PHP_BINARY, __FILE__, '--child', base64_encode(json_encode($case)));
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

$write_params = array('select0' => 'victim', 'delete' => 'yes');
$cases = array(
	'只读管理员列表仍允许 GET' => array(
		array('action' => 'CMD_API_SHOW_ADMINS', 'verb' => 'GET', 'params' => array()),
		'allow', 'list[]=admin', '',
	),
	'批量删除拒绝 GET（即使带 API 头）' => array(
		array('action' => 'CMD_API_SELECT_USERS', 'verb' => 'GET', 'params' => $write_params, 'api_header' => true),
		'deny', '', '',
	),
	'批量删除拒绝可被跨站表单构造的普通 POST' => array(
		array('action' => 'CMD_API_SELECT_USERS', 'verb' => 'POST', 'params' => $write_params),
		'deny', '', '',
	),
	'批量删除接受带专用头的已认证 POST' => array(
		array('action' => 'CMD_API_SELECT_USERS', 'verb' => 'POST', 'params' => $write_params, 'api_header' => true),
		'allow', 'MUTATE:api.vhost.del', '',
	),
	'修改套餐拒绝 GET' => array(
		array('action' => 'CMD_API_MODIFY_USER', 'verb' => 'GET', 'params' => array('package' => 'default', 'user' => 'victim'), 'api_header' => true),
		'deny', '', '',
	),
	'修改套餐拒绝普通 POST' => array(
		array('action' => 'CMD_API_MODIFY_USER', 'verb' => 'POST', 'params' => array('package' => 'default', 'user' => 'victim')),
		'deny', '', '',
	),
	'修改套餐接受合法 API POST' => array(
		array('action' => 'CMD_API_MODIFY_USER', 'verb' => 'POST', 'params' => array('package' => 'default', 'user' => 'victim'), 'api_header' => true),
		'allow', 'MUTATE:dao.vhost.updateVhost', '',
	),
	'产品删除拒绝 GET' => array(
		array('action' => 'CMD_API_MANAGE_USER_PACKAGES', 'verb' => 'GET', 'params' => array('delete' => '1', 'delete1' => 'default'), 'api_header' => true),
		'deny', '', '',
	),
	'产品新增拒绝普通 POST' => array(
		array('action' => 'CMD_API_MANAGE_USER_PACKAGES', 'verb' => 'POST', 'params' => array('packagename' => 'new', 'quota' => '1')),
		'deny', '', '',
	),
	'产品新增接受合法 API POST' => array(
		array('action' => 'CMD_API_MANAGE_USER_PACKAGES', 'verb' => 'POST', 'params' => array('packagename' => 'new', 'quota' => '1'), 'api_header' => true),
		'allow', 'MUTATE:api.vhostproduct.add', '',
	),
	'建站拒绝普通 POST' => array(
		array('action' => 'CMD_API_ACCOUNT_USER', 'verb' => 'POST', 'params' => array('username' => 'newsite', 'passwd' => 'secret', 'package' => 'default')),
		'deny', '', '',
	),
	'建站接受合法 API POST' => array(
		array('action' => 'CMD_API_ACCOUNT_USER', 'verb' => 'POST', 'params' => array('username' => 'newsite', 'passwd' => 'secret', 'package' => 'default'), 'api_header' => true),
		'allow', 'MUTATE:api.vhost.addVhost', '',
	),
	'改密拒绝普通 POST' => array(
		array('action' => 'CMD_API_USER_PASSWD', 'verb' => 'POST', 'params' => array('username' => 'victim', 'passwd' => 'newpass')),
		'deny', '', '',
	),
	'改密接受合法 API POST' => array(
		array('action' => 'CMD_API_USER_PASSWD', 'verb' => 'POST', 'params' => array('username' => 'victim', 'passwd' => 'newpass'), 'api_header' => true),
		'allow', 'MUTATE:api.vhost.changePassword', '',
	),
	'会话登录拒绝普通跨站 POST' => array(
		array('action' => 'CMD_LOGIN', 'verb' => 'POST', 'params' => array('username' => 'victim', 'password' => 'secret')),
		'deny', '', '',
	),
	'会话登录接受合法 API POST' => array(
		array('action' => 'CMD_LOGIN', 'verb' => 'POST', 'params' => array('username' => 'victim', 'password' => 'secret'), 'api_header' => true),
		'allow', 'LOGIN:vhost:victim', '',
	),
	'经销商产品写接口拒绝 GET 成功响应' => array(
		array('action' => 'CMD_API_MANAGE_RESELLER_PACKAGES', 'verb' => 'GET', 'params' => array(), 'api_header' => true),
		'deny', '', 'error=0',
	),
	'经销商账号写接口拒绝 GET 成功响应' => array(
		array('action' => 'CMD_ACCOUNT_RESELLER', 'verb' => 'GET', 'params' => array(), 'api_header' => true),
		'deny', '', 'created successfully',
	),
);

$pass = 0;
$fail = 0;
foreach ($cases as $label => $spec) {
	list($case, $mode, $needle, $forbidden) = $spec;
	$result = da_api_request($case);
	$out = $result['out'] . $result['err'];
	$clean = $result['code'] === 0 && strpos($out, 'MUTATE:') === false && strpos($out, 'LOGIN:') === false;
	if ($forbidden !== '') {
		$clean = $clean && strpos($out, $forbidden) === false;
	}
	if ($mode === 'allow') {
		$ok = $result['code'] === 0 && $needle !== '' && strpos($out, $needle) !== false;
		if ($case['action'] === 'CMD_API_SHOW_ADMINS') {
			$ok = $result['code'] === 0 && trim($result['out']) === $needle;
		}
	}
	else {
		$ok = $clean;
	}
	if ($ok) {
		++$pass;
		echo '[PASS] ' . $label . "\n";
	}
	else {
		++$fail;
		echo '[FAIL] ' . $label . "\n  mode=" . $mode . ' expected=' . $needle
			. "\n  rc=" . $result['code'] . ' output=' . str_replace("\n", '\\n', $out) . "\n";
	}
}

printf("\nPHP da_api_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
