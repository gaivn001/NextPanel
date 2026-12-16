<?php
/**
 * 安全设置页 CDN / DNS / 全套严格预设控制器回归。
 *
 * 覆盖：applyCdnPreset、applyDnsPreset、applyFullPreset 的 POST/会话锁释放、
 * 参数校验、API 结果汇总、策略与时间单事务保存、成功/部分失败/服务不可用提示、
 * 审计结果，以及 addFrom() 对 CDN/DNS 预设状态的模板回显。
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
			$GLOBALS['spf_require_post'] = isset($GLOBALS['spf_require_post']) ? $GLOBALS['spf_require_post'] + 1 : 1;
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
		$GLOBALS['spf_lock'] = isset($GLOBALS['spf_lock']) ? $GLOBALS['spf_lock'] + 1 : 1;
		return true;
	}
}
if (!function_exists('audit')) {
	function audit($module, $action, $target, $result, $detail = array())
	{
		$GLOBALS['spf_audit'][] = array($module, $action, $target, $result, $detail);
		return true;
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['spf_apicalls'][] = array($module, $method, $args);
		$key = $module . '::' . $method;
		return array_key_exists($key, $GLOBALS['spf_results']) ? $GLOBALS['spf_results'][$key] : false;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['spf_daocalls'][] = array($module, $method, $args);

		if ($module === 'setting' && $method === 'getAll') {
			return $GLOBALS['spf_settings'];
		}

		if ($module === 'setting' && $method === 'addMany') {
			return $GLOBALS['spf_addmany_ret'];
		}

		return true;
	}
}

require_once $web . '/admin/control/security.ctl.php';

class SpfStubTpl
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
function spf_check($label, $actual, $expected = true)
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

function spf_reset($method, $results, $addRet = true, $settings = array())
{
	$GLOBALS['spf_results'] = $results;
	$GLOBALS['spf_addmany_ret'] = $addRet;
	$GLOBALS['spf_settings'] = is_array($settings) ? $settings : array();
	$GLOBALS['spf_apicalls'] = array();
	$GLOBALS['spf_daocalls'] = array();
	$GLOBALS['spf_audit'] = array();
	$GLOBALS['spf_lock'] = 0;
	$GLOBALS['spf_require_post'] = 0;
	$_REQUEST = $method === null ? array() : array('mode' => $method);
	$_GET = array();
	$ctl = new SecurityControl();
	$ctl->_tpl = new SpfStubTpl();
	return $ctl;
}

function spf_calls_of($module, $method)
{
	$out = array();
	foreach ($GLOBALS['spf_apicalls'] as $c) {
		if ($c[0] === $module && $c[1] === $method) {
			$out[] = $c[2];
		}
	}
	return $out;
}

function spf_addmany_payloads()
{
	$out = array();
	foreach ($GLOBALS['spf_daocalls'] as $d) {
		if ($d[0] === 'setting' && $d[1] === 'addMany') {
			$out[] = $d[2];
		}
	}
	return $out;
}

/* ── applyCdnPreset ── */
$cdnOk = array(
	'ok' => true, 'changed' => true, 'mode' => 'strict', 'sites_ok' => 2, 'sites_failed' => 0,
	'features_applied' => 14, 'features_skipped' => 9, 'sync' => true, 'errors' => array(),
);
$ctl = spf_reset('strict', array('cdnpreset::apply' => $cdnOk));
$ret = $ctl->applyCdnPreset();
spf_check('CDN 严格预设成功返回页面并强制 POST/释放锁',
	$ret === 'TPL:security/add.html' && $GLOBALS['spf_require_post'] === 1 && $GLOBALS['spf_lock'] === 1);
spf_check('CDN 预设调用 cdnpreset.apply(strict)',
	spf_calls_of('cdnpreset', 'apply') === array(array('strict')));
$payloads = spf_addmany_payloads();
spf_check('CDN 预设保存 mode/time 单事务',
	count($payloads) === 1 && $payloads[0][0]['cdn_preset_mode'] === 'strict'
	&& intval($payloads[0][0]['cdn_preset_time']) > 0);
spf_check('CDN 预设成功提示含站点与防护链统计',
	strpos($ctl->_tpl->vars['msg'], 'CDN') !== false
	&& strpos($ctl->_tpl->vars['msg'], '2 个站点成功') !== false
	&& strpos($ctl->_tpl->vars['msg'], '14 项') !== false
	&& $GLOBALS['spf_audit'][0][3] === 'success');

$cdnPartial = array(
	'ok' => false, 'changed' => true, 'mode' => 'strict', 'sites_ok' => 1, 'sites_failed' => 1,
	'features_applied' => 9, 'features_skipped' => 0, 'sync' => true, 'errors' => array('site2: 写入失败'),
);
$ctl = spf_reset(null, array('cdnpreset::apply' => $cdnPartial));
$ret = $ctl->applyCdnPreset();
spf_check('CDN 缺省 mode 按 strict 执行', spf_calls_of('cdnpreset', 'apply') === array(array('strict')));
spf_check('CDN 部分失败如实提示并保存策略与记 error 审计',
	strpos($ctl->_tpl->vars['msg'], '1 个站点部分失败') !== false
	&& strpos($ctl->_tpl->vars['msg'], 'site2') !== false
	&& count(spf_addmany_payloads()) === 1
	&& $GLOBALS['spf_audit'][0][3] === 'error');

$ctl = spf_reset('strict', array('cdnpreset::apply' => false));
$ret = $ctl->applyCdnPreset();
spf_check('CDN 预设服务不可用时失败且不保存错误策略',
	strpos($ctl->_tpl->vars['msg'], 'CDN 预设失败') !== false
	&& count(spf_addmany_payloads()) === 0
	&& $GLOBALS['spf_audit'][0][3] === 'error');

$ctl = spf_reset('off', array('cdnpreset::apply' => array('ok' => true, 'changed' => false, 'mode' => 'off')));
$ret = $ctl->applyCdnPreset();
$offPayload = spf_addmany_payloads();
spf_check('CDN 关闭预设调用 off 并保存 mode=off',
	spf_calls_of('cdnpreset', 'apply') === array(array('off'))
	&& count($offPayload) === 1 && $offPayload[0][0]['cdn_preset_mode'] === 'off'
	&& strpos($ctl->_tpl->vars['msg'], '关闭 CDN 预设') !== false);

/* ── applyDnsPreset ── */
$dnsOk = array(
	'ok' => true, 'changed' => true, 'skipped' => false, 'mode' => 'strict',
	'features' => array('recursion_off', 'transfer_restrict', 'hide_version', 'minimal_responses', 'rate_limit'),
	'message' => 'DNS 安全预设已应用', 'errors' => array(),
);
$ctl = spf_reset('strict', array('dnspreset::apply' => $dnsOk));
$ret = $ctl->applyDnsPreset();
spf_check('DNS 严格预设成功保存 mode/time 并提示',
	$ret === 'TPL:security/add.html' && $GLOBALS['spf_require_post'] === 1 && $GLOBALS['spf_lock'] === 1
	&& spf_calls_of('dnspreset', 'apply') === array(array('strict')));
$payloads = spf_addmany_payloads();
spf_check('DNS 预设成功保存并审计 success',
	count($payloads) === 1 && $payloads[0][0]['dns_preset_mode'] === 'strict'
	&& intval($payloads[0][0]['dns_preset_time']) > 0
	&& strpos($ctl->_tpl->vars['msg'], 'DNS') !== false
	&& $GLOBALS['spf_audit'][0][3] === 'success');

$dnsSkip = array(
	'ok' => true, 'changed' => false, 'skipped' => true, 'mode' => 'balanced',
	'features' => array('recursion_off'),
	'message' => 'BIND 尚未初始化，预设策略将在初始化时生效', 'errors' => array(),
);
$ctl = spf_reset('balanced', array('dnspreset::apply' => $dnsSkip));
$ret = $ctl->applyDnsPreset();
spf_check('BIND 未初始化时保存策略并提示待初始化生效',
	spf_calls_of('dnspreset', 'apply') === array(array('balanced'))
	&& spf_addmany_payloads()[0][0]['dns_preset_mode'] === 'balanced'
	&& strpos($ctl->_tpl->vars['msg'], 'BIND 尚未初始化') !== false
	&& $GLOBALS['spf_audit'][0][3] === 'success');

$dnsBad = array(
	'ok' => false, 'changed' => false, 'skipped' => false, 'mode' => 'strict',
	'features' => array(), 'message' => '', 'errors' => array('named-checkconf 校验失败'),
);
$ctl = spf_reset('strict', array('dnspreset::apply' => $dnsBad));
$ret = $ctl->applyDnsPreset();
spf_check('DNS 应用失败时不保存策略并提示错误详情',
	strpos($ctl->_tpl->vars['msg'], 'DNS 预设失败') !== false
	&& strpos($ctl->_tpl->vars['msg'], 'named-checkconf') !== false
	&& count(spf_addmany_payloads()) === 0
	&& $GLOBALS['spf_audit'][0][3] === 'error');

$ctl = spf_reset('off', array('dnspreset::apply' => array('ok' => true, 'changed' => true, 'skipped' => false, 'mode' => 'off', 'errors' => array())));
$ret = $ctl->applyDnsPreset();
spf_check('DNS 关闭预设调用 off 并保存 mode=off',
	spf_calls_of('dnspreset', 'apply') === array(array('off'))
	&& spf_addmany_payloads()[0][0]['dns_preset_mode'] === 'off'
	&& strpos($ctl->_tpl->vars['msg'], '关闭 DNS 预设') !== false);

/* ── applyFullPreset ── */
$webOk = array('success' => true, 'sites_ok' => 2, 'sites_failed' => 0, 'features_applied' => 18, 'features_skipped' => 0, 'errors' => array());
$ctl = spf_reset(null, array(
	'secpreset::applyAll' => $webOk,
	'cdnpreset::apply' => $cdnOk,
	'dnspreset::apply' => $dnsOk,
));
$ret = $ctl->applyFullPreset();
spf_check('全套严格按 Web→CDN→DNS 依次应用 strict',
	$ret === 'TPL:security/add.html'
	&& spf_calls_of('secpreset', 'applyAll') === array(array('strict'))
	&& spf_calls_of('cdnpreset', 'apply') === array(array('strict'))
	&& spf_calls_of('dnspreset', 'apply') === array(array('strict')));
$payloads = spf_addmany_payloads();
$saved = count($payloads) === 1 ? $payloads[0][0] : array();
spf_check('全套严格一次 addMany 保存三套策略与时间',
	count($payloads) === 1
	&& $saved['security_preset_mode'] === 'strict'
	&& $saved['cdn_preset_mode'] === 'strict'
	&& $saved['dns_preset_mode'] === 'strict'
	&& intval($saved['security_preset_time']) > 0
	&& intval($saved['cdn_preset_time']) > 0
	&& intval($saved['dns_preset_time']) > 0);
spf_check('全套严格提示包含 Web/CDN/DNS 结果并审计 success',
	strpos($ctl->_tpl->vars['msg'], 'Web') !== false
	&& strpos($ctl->_tpl->vars['msg'], 'CDN') !== false
	&& strpos($ctl->_tpl->vars['msg'], 'DNS') !== false
	&& $GLOBALS['spf_audit'][0][3] === 'success');

$ctl = spf_reset(null, array(
	'secpreset::applyAll' => $webOk,
	'cdnpreset::apply' => $cdnPartial,
	'dnspreset::apply' => $dnsBad,
));
$ret = $ctl->applyFullPreset();
$payloads = spf_addmany_payloads();
$saved = count($payloads) === 1 ? $payloads[0][0] : array();
spf_check('全套严格部分失败仍保存有效档位并汇总失败原因',
	isset($saved['security_preset_mode'], $saved['cdn_preset_mode'])
	&& !isset($saved['dns_preset_mode'])
	&& strpos($ctl->_tpl->vars['msg'], '部分') !== false
	&& strpos($ctl->_tpl->vars['msg'], 'named-checkconf') !== false
	&& $GLOBALS['spf_audit'][0][3] === 'error');

$ctl = spf_reset(null, array(
	'secpreset::applyAll' => false,
	'cdnpreset::apply' => false,
	'dnspreset::apply' => false,
));
$ret = $ctl->applyFullPreset();
spf_check('全套严格服务全部不可用时提示失败且不保存策略',
	strpos($ctl->_tpl->vars['msg'], '全套严格防御失败') !== false
	&& count(spf_addmany_payloads()) === 0
	&& $GLOBALS['spf_audit'][0][3] === 'error');

/* ── addFrom 回显 CDN/DNS 状态与模板接线 ── */
$GLOBALS['spf_settings'] = array(
	'security_preset_mode' => 'strict', 'security_preset_time' => 1700000000,
	'cdn_preset_mode' => 'strict', 'cdn_preset_time' => 1700000100,
	'dns_preset_mode' => 'balanced', 'dns_preset_time' => 1700000200,
);
$_REQUEST = array();
$_GET = array();
$ctl = new SecurityControl();
$ctl->_tpl = new SpfStubTpl();
$ctl->addFrom();
spf_check('addFrom 回显 Web/CDN/DNS 预设状态与时间',
	$ctl->_tpl->vars['preset_mode'] === 'strict' && intval($ctl->_tpl->vars['preset_applied']) === 1
	&& $ctl->_tpl->vars['cdn_preset_mode'] === 'strict' && intval($ctl->_tpl->vars['cdn_preset_applied']) === 1
	&& intval($ctl->_tpl->vars['cdn_preset_time']) === 1700000100
	&& $ctl->_tpl->vars['dns_preset_mode'] === 'balanced' && intval($ctl->_tpl->vars['dns_preset_applied']) === 1
	&& intval($ctl->_tpl->vars['dns_preset_time']) === 1700000200
	&& $ctl->_tpl->vars['cdn_preset_time_text'] !== ''
	&& $ctl->_tpl->vars['dns_preset_time_text'] !== '');

$tpl = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
spf_check('模板包含 Web/CDN/DNS 与全套严格防御表单及 CSRF',
	strpos($tpl, 'a=applyPreset') !== false
	&& strpos($tpl, 'a=applyCdnPreset') !== false
	&& strpos($tpl, 'a=applyDnsPreset') !== false
	&& strpos($tpl, 'a=applyFullPreset') !== false
	&& substr_count($tpl, '{{$csrf_field}}') >= 4
	&& strpos($tpl, '一键开启严格防御') !== false
	&& strpos($tpl, 'CDN 预设安全保护') !== false
	&& strpos($tpl, 'DNS 预设安全保护') !== false
	&& strpos($tpl, '全套严格防御') !== false);

$mk = (string) @file_get_contents($root . '/Makefile');
spf_check('Makefile 已接入 CDN/DNS 预设测试',
	strpos($mk, 'security_preset_ext_test.php') !== false
	&& strpos($mk, 'security_preset_full_ctl_test.php') !== false);

printf("\nPHP security_preset_full_ctl_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
