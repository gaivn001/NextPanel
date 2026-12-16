<?php
/**
 * 后台预设安全保护控制器回归（可用性 / 可靠性）。
 *
 * SecurityControl::applyPreset() 必须：
 *   - 强制 POST、释放文件会话锁后调用 SecpresetAPI::applyAll；
 *   - 成功/部分失败/关闭预设都如实显示站点数、防护链数量与错误详情；
 *   - 保存 security_preset_mode/time（单事务 addMany），保存失败明确告警；
 *   - mode 缺省或非法时默认按 strict 处理；off 不触发站点遍历；
 *   - addFrom() 正确回显当前预设状态与时间，且模板始终显示 msg。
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
if (!function_exists('imageCreate')) {
	function imageCreate()
	{
	}
}
if (!function_exists('ep_request_str')) {
	function ep_request_str($key, $default = '', $src = null, $trim = true)
	{
		if ($src === null) {
			$src = $_REQUEST;
		}

		if (!is_array($src) || !isset($src[$key]) || !is_scalar($src[$key])) {
			return $default;
		}

		$v = strval($src[$key]);
		return $trim ? trim($v) : $v;
	}
}
if (!function_exists('ep_session_release_lock')) {
	function ep_session_release_lock()
	{
		$GLOBALS['spc_lock'] = isset($GLOBALS['spc_lock']) ? $GLOBALS['spc_lock'] + 1 : 1;
		return true;
	}
}
if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['spc_audit'][] = array($module, $action, $target, $result, $detail);
		return true;
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['spc_apicalls'][] = array($module, $method, $args);
		return $GLOBALS['spc_apply_result'];
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['spc_daocalls'][] = array($module, $method, $args);

		if ($module === 'setting' && $method === 'getAll') {
			return $GLOBALS['spc_settings'];
		}

		if ($module === 'setting' && $method === 'addMany') {
			return $GLOBALS['spc_addmany_ret'];
		}

		return true;
	}
}

require_once $web . '/admin/control/security.ctl.php';

class SpcStubTpl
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
function spc_check($label, $actual, $expected = true)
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

function spc_run_apply($mode, $applyResult, $addRet = true, $settings = array())
{
	$GLOBALS['spc_apply_result'] = $applyResult;
	$GLOBALS['spc_addmany_ret'] = $addRet;
	$GLOBALS['spc_settings'] = is_array($settings) ? $settings : array();
	$GLOBALS['spc_apicalls'] = array();
	$GLOBALS['spc_daocalls'] = array();
	$GLOBALS['spc_audit'] = array();
	$GLOBALS['spc_lock'] = 0;
	$_REQUEST = $mode === null ? array() : array('mode' => $mode);
	$_GET = array();
	$ctl = new SecurityControl();
	$ctl->_tpl = new SpcStubTpl();
	$ret = $ctl->applyPreset();
	return array($ret, $ctl->_tpl->vars);
}

$okResult = array(
	'success' => true, 'mode' => 'strict', 'total' => 2, 'sites_ok' => 2, 'sites_failed' => 0,
	'features_applied' => 5, 'features_skipped' => 1, 'errors' => array(),
);
list($ret, $vars) = spc_run_apply('strict', $okResult);
spc_check('严格预设成功返回页面', $ret === 'TPL:security/add.html');
spc_check('严格预设调用 applyAll(strict)', count($GLOBALS['spc_apicalls']) === 1
	&& $GLOBALS['spc_apicalls'][0][0] === 'secpreset'
	&& $GLOBALS['spc_apicalls'][0][1] === 'applyAll'
	&& $GLOBALS['spc_apicalls'][0][2] === array('strict'));
spc_check('严格预设提示包含站点数与防护链统计',
	isset($vars['msg']) && strpos($vars['msg'], '严格防御') !== false
	&& strpos($vars['msg'], '2 个站点成功') !== false
	&& strpos($vars['msg'], '5 项') !== false
	&& strpos($vars['msg'], '跳过 1 项') !== false);
spc_check('严格预设保存 mode/time 且释放会话锁',
	$GLOBALS['spc_lock'] > 0
	&& count($GLOBALS['spc_daocalls']) > 0
	&& $GLOBALS['spc_daocalls'][0][1] === 'addMany'
	&& isset($GLOBALS['spc_daocalls'][0][2][0]['security_preset_mode'])
	&& $GLOBALS['spc_daocalls'][0][2][0]['security_preset_mode'] === 'strict'
	&& intval($GLOBALS['spc_daocalls'][0][2][0]['security_preset_time']) > 0);

/* 部分失败如实提示与审计 error */
$partial = array(
	'success' => false, 'mode' => 'strict', 'total' => 2, 'sites_ok' => 1, 'sites_failed' => 1,
	'features_applied' => 3, 'features_skipped' => 0, 'errors' => array('site2: addChain failed'),
);
list($ret, $vars) = spc_run_apply('strict', $partial);
spc_check('部分失败提示失败站点与详情',
	isset($vars['msg']) && strpos($vars['msg'], '1 个站点部分失败') !== false
	&& strpos($vars['msg'], '失败详情') !== false
	&& strpos($vars['msg'], 'site2') !== false);
spc_check('部分失败仍保存预设模式并记 error 审计',
	$GLOBALS['spc_daocalls'][0][1] === 'addMany'
	&& !empty($GLOBALS['spc_audit'])
	&& $GLOBALS['spc_audit'][0][3] === 'error');

/* 缺省模式默认 strict */
list($ret, $vars) = spc_run_apply(null, $okResult);
spc_check('缺少 mode 时默认按 strict 执行',
	$GLOBALS['spc_apicalls'][0][2] === array('strict'));

/* 非法模式回落 strict */
list($ret, $vars) = spc_run_apply('turbo', $okResult);
spc_check('非法 mode 回落 strict', $GLOBALS['spc_apicalls'][0][2] === array('strict'));

/* 关闭预设：不遍历站点，保存 off */
list($ret, $vars) = spc_run_apply('off', $okResult);
spc_check('关闭预设不调用 applyAll', count($GLOBALS['spc_apicalls']) === 0);
spc_check('关闭预设保存 mode=off 并提示',
	$GLOBALS['spc_daocalls'][0][1] === 'addMany'
	&& $GLOBALS['spc_daocalls'][0][2][0]['security_preset_mode'] === 'off'
	&& isset($vars['msg']) && strpos($vars['msg'], '关闭预设') !== false);

/* 预设策略写库失败明确告警 */
list($ret, $vars) = spc_run_apply('strict', $okResult, false);
spc_check('策略保存失败明确提示且审计 error',
	isset($vars['msg']) && strpos($vars['msg'], '策略保存失败') !== false
	&& !empty($GLOBALS['spc_audit']) && $GLOBALS['spc_audit'][0][3] === 'error');

/* applyAll API 不可用 */
list($ret, $vars) = spc_run_apply('strict', false);
$hasAddMany = false;
foreach ($GLOBALS['spc_daocalls'] as $dc) {
	if (isset($dc[1]) && $dc[1] === 'addMany') {
		$hasAddMany = true;
	}
}
spc_check('预设 API 不可用时提示失败且不保存错误策略',
	isset($vars['msg']) && strpos($vars['msg'], '应用安全预设失败') !== false
	&& !$hasAddMany);

/* addFrom 回显 */
$GLOBALS['spc_settings'] = array(
	'admin_login_img' => 0,
	'security_preset_mode' => 'strict',
	'security_preset_time' => 1700000000,
);
$_REQUEST = array();
$_GET = array();
$ctl = new SecurityControl();
$ctl->_tpl = new SpcStubTpl();
$ret = $ctl->addFrom();
spc_check('addFrom 回显当前预设模式/时间/已应用标记',
	$ret === 'TPL:security/add.html'
	&& isset($ctl->_tpl->vars['preset_mode']) && $ctl->_tpl->vars['preset_mode'] === 'strict'
	&& intval($ctl->_tpl->vars['preset_time']) === 1700000000
	&& intval($ctl->_tpl->vars['preset_applied']) === 1
	&& isset($ctl->_tpl->vars['msg']) && $ctl->_tpl->vars['msg'] === '');

$GLOBALS['spc_settings'] = array();
$ctl = new SecurityControl();
$ctl->_tpl = new SpcStubTpl();
$ret = $ctl->addFrom();
spc_check('未应用过预设时显示未应用状态',
	isset($ctl->_tpl->vars['preset_applied']) && intval($ctl->_tpl->vars['preset_applied']) === 0
	&& isset($ctl->_tpl->vars['preset_recommended']) && $ctl->_tpl->vars['preset_recommended'] === 'strict');

printf("\nPHP security_preset_ctl_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
