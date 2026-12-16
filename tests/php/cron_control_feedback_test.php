<?php
/**
 * 站点计划任务控制器的失败反馈与会话锁回归（可靠性 / 可用性 / 高并发）。
 *
 * CronAPI::add() 会做时间格式、公网 URL（含同步 DNS 解析）与配额校验；
 * sync() 会逐个复检 URL 并原子写 cron XML。旧 CronControl::add/del/sync 忽略
 * 返回值，校验失败、DNS 不可解析、磁盘写失败时仍刷新列表页面，用户以为保存
 * 成功；且这些动作持有文件会话锁等待 DNS 解析/写文件，阻塞同会话其它标签页。
 * 现失败时向模板传 msg 并在列表页显示，同时在 apicall 前释放会话锁。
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
	}
}
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return 'site1';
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
		$GLOBALS['cron_lock_released'] = isset($GLOBALS['cron_lock_released']) ? $GLOBALS['cron_lock_released'] + 1 : 1;
		return true;
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['cron_api_calls'][] = $module . '.' . $method;
		return !empty($GLOBALS['cron_api_ok']);
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		if ($module === 'cron' && $method === 'get') {
			return $GLOBALS['cron_rows'];
		}

		return false;
	}
}

require_once $web . '/vhost/control/cron.ctl.php';

class CronStubTpl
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
function cron_fb_check($label, $actual, $expected = true)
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

function cron_run_action($action, $api_ok, $rows = null)
{
	$GLOBALS['cron_api_ok'] = $api_ok;
	$GLOBALS['cron_api_calls'] = array();
	$GLOBALS['cron_lock_released'] = 0;
	$GLOBALS['cron_rows'] = $rows === null ? array() : $rows;
	$ctl = new CronControl();
	$ctl->_tpl = new CronStubTpl();
	$_REQUEST = array('id' => 3);
	$ret = $ctl->$action();
	return array($ret, $ctl->_tpl->vars);
}

/* add 失败：返回列表页且 msg 提示失败，同时释放会话锁。 */
list($ret, $vars) = cron_run_action('add', false, array(array('id' => 1, 'min' => '*', 'hour' => '*', 'day' => '*', 'month' => '*', 'mday' => '*', 'cmd' => 'https://example.com')));
cron_fb_check('cron::add 失败仍返回列表页', $ret === 'TPL:cron/index.html');
cron_fb_check('cron::add 失败给出明确 msg 提示',
	isset($vars['msg']) && strpos(strval($vars['msg']), '失败') !== false);
cron_fb_check('cron::add 在慢调用前释放会话锁', $GLOBALS['cron_lock_released'] > 0);

/* add 成功：不显示错误 msg。 */
list($ret, $vars) = cron_run_action('add', true, array());
cron_fb_check('cron::add 成功返回列表页', $ret === 'TPL:cron/index.html');
cron_fb_check('cron::add 成功不设置失败 msg', !isset($vars['msg']) || $vars['msg'] === '');
cron_fb_check('cron::add 成功也提前释放会话锁', $GLOBALS['cron_lock_released'] > 0);

/* del 失败/成功 */
list($ret, $vars) = cron_run_action('del', false, array());
cron_fb_check('cron::del 失败提示失败', isset($vars['msg']) && strpos(strval($vars['msg']), '失败') !== false);
cron_fb_check('cron::del 提前释放会话锁', $GLOBALS['cron_lock_released'] > 0);
list($ret, $vars) = cron_run_action('del', true, array());
cron_fb_check('cron::del 成功不设置失败 msg', !isset($vars['msg']) || $vars['msg'] === '');

/* sync 失败/成功 */
list($ret, $vars) = cron_run_action('sync', false, array());
cron_fb_check('cron::sync 失败提示失败', isset($vars['msg']) && strpos(strval($vars['msg']), '失败') !== false);
cron_fb_check('cron::sync 提前释放会话锁', $GLOBALS['cron_lock_released'] > 0);
list($ret, $vars) = cron_run_action('sync', true, array());
cron_fb_check('cron::sync 成功不设置失败 msg', !isset($vars['msg']) || $vars['msg'] === '');

/* DAO 查询失败时列表页 assign 空数组而不是 false（避免模板 foreach 告警）。 */
list($ret, $vars) = cron_run_action('sync', true, false);
cron_fb_check('cron::index 对 DAO false 兜底为空数组', isset($vars['crons']) && $vars['crons'] === array());

/* 模板必须真正渲染 msg，否则控制器赋值了用户也看不到。 */
$tpl = (string) @file_get_contents($web . '/vhost/view/default/cron/index.html');
cron_fb_check('cron/index.html 渲染 msg 提示',
	strpos($tpl, '{{if $msg}}') !== false && strpos($tpl, '{{$msg|escape}}') !== false);

printf("\nPHP cron_control_feedback_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
