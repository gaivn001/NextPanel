<?php
/**
 * 站点 HTTP 认证（.htpasswd）控制器失败反馈回归（可靠性 / 可用性）。
 *
 * HttpauthAPI::add/del/changePassword/sync 会把结果写入 last_error 并返回 false：
 * 校验失败、数据库异常、.htpasswd 临时文件短写/rename 失败时，旧控制器完全忽略
 * 返回值并直接刷新列表，用户以为用户已添加/删除/改密或已重建，实际认证文件
 * 未更新。现失败时把 API last_error（或兜底说明）写入 msg 在列表页展示；列表
 * 对 DAO false 兜底为空数组；四个写动作在鉴权后释放会话锁。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}
if (!class_exists('Control')) {
	class Control
	{
		public $_tpl;

		public function __construct()
		{
		}

		public function require_post()
		{
		}

		public function assign($name, $value = null)
		{
			if ($this->_tpl) {
				$this->_tpl->assign($name, $value);
			}
		}
	}
}
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return 'site1';
	}
}
if (!function_exists('filterParam')) {
	function filterParam($param, $type = 'param')
	{
		return is_scalar($param) ? trim(strval($param)) : '';
	}
}
if (!function_exists('ep_request_str')) {
	function ep_request_str($key, $default = '', $src = null, $trim = true)
	{
		return isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key]) ? strval($_REQUEST[$key]) : $default;
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['ha_lock_released'] = isset($GLOBALS['ha_lock_released']) ? $GLOBALS['ha_lock_released'] + 1 : 1;
		return true;
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['ha_api_calls'][] = $module . '.' . $method;

		if (!empty($GLOBALS['ha_api_ok'])) {
			return true;
		}

		if (!empty($GLOBALS['ha_api_error'])) {
			$GLOBALS['last_error'] = $GLOBALS['ha_api_error'];
		}

		return false;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		if ($module === 'httpauth' && $method === 'getAll') {
			return $GLOBALS['ha_rows'];
		}

		return false;
	}
}

require_once $web . '/vhost/control/httpauth.ctl.php';

class HttpauthStubTpl
{
	public $vars = array();

	public function assign($name, $value = null)
	{
		$this->vars[$name] = $value;
		return true;
	}

	public function fetch($name)
	{
		return 'TPL:' . $name;
	}
}

$pass = 0;
$fail = 0;
function ha_check($label, $actual, $expected = true)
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

function ha_run($action, $api_ok, $req = array(), $api_error = '')
{
	$GLOBALS['ha_api_ok'] = $api_ok;
	$GLOBALS['ha_api_error'] = $api_error;
	$GLOBALS['ha_api_calls'] = array();
	$GLOBALS['ha_lock_released'] = 0;
	$GLOBALS['ha_rows'] = array(array('user' => 'alice'));
	$ctl = new HttpauthControl();
	$ctl->_tpl = new HttpauthStubTpl();
	$_REQUEST = array_merge(array('httpuser' => 'alice', 'passwd' => 'password123'), $req);
	$ret = $ctl->$action();
	return array($ret, $ctl->_tpl->vars);
}

foreach (array('add', 'del', 'changePassword', 'sync') as $action) {
	list($ret, $vars) = ha_run($action, false, array(), '写入 /vhs/kangle/etc/httpauth/site1.txt 不完整');
	ha_check('httpauth::' . $action . ' 失败仍返回列表页', $ret === 'TPL:httpauth/index.html');
	ha_check('httpauth::' . $action . ' 失败展示明确 msg',
		isset($vars['msg']) && strpos(strval($vars['msg']), '写入 /vhs/kangle/etc/httpauth/site1.txt 不完整') !== false);
	ha_check('httpauth::' . $action . ' 在慢调用前释放会话锁',
		$GLOBALS['ha_lock_released'] > 0);

	list($ret, $vars) = ha_run($action, true);
	ha_check('httpauth::' . $action . ' 成功不设置失败 msg',
		!isset($vars['msg']) || $vars['msg'] === '');
	ha_check('httpauth::' . $action . ' 成功也提前释放会话锁', $GLOBALS['ha_lock_released'] > 0);
}

/* 无 API last_error 时仍需给出兜底失败提示。 */
list($ret, $vars) = ha_run('add', false, array(), '');
ha_check('httpauth::add 无具体错误时给出兜底提示',
	isset($vars['msg']) && strpos(strval($vars['msg']), '失败') !== false);

/* DAO 查询失败时列表 assign 空数组。 */
$GLOBALS['ha_rows'] = false;
$ctl = new HttpauthControl();
$ctl->_tpl = new HttpauthStubTpl();
$ret = $ctl->index();
ha_check('httpauth::index 对 DAO false 兜底为空数组',
	$ret === 'TPL:httpauth/index.html'
	&& isset($ctl->_tpl->vars['httpusers'])
	&& $ctl->_tpl->vars['httpusers'] === array());

/* 模板必须真正渲染 msg。 */
$tpl = (string) @file_get_contents($web . '/vhost/view/default/httpauth/index.html');
ha_check('httpauth/index.html 渲染 msg 提示',
	strpos($tpl, '{{if $msg}}') !== false && strpos($tpl, '{{$msg|escape}}') !== false);

printf("\nPHP httpauth_feedback_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
