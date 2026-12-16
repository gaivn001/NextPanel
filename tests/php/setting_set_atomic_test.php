<?php
/**
 * 批量保存系统设置：应在一个事务里完成，避免「写了一半失败」留下部分生效配置。
 *
 * SettingControl::set() 逐项校验并 daocall('setting','add') 写库。旧实现没有事务：
 * 第 N 项写入失败时前 N-1 项已落库并会被写入 setting.cfg.php，界面提示保存失败，
 * 但实际已是半套配置；同时每项都是一次独立 SQLite 提交。
 * 本探针用桩记录 begin/commit/rollBack/add 调用，验证：
 *   1. 全部成功时 begin 1 次、add 各次、commit 1 次、不 rollBack；
 *   2. 中途写库失败时 rollBack 1 次且不 commit，并返回带失败提示的页面；
 *   3. 中途环境校验失败同样回滚；
 *   4. 提交失败时尝试回滚并报错；
 *   5. 数据库不支持事务（begin=false）时退回旧行为，仍逐项写入且不报错。
 */
$root = dirname(__DIR__, 2);

if (!defined('ENV_CHECK_SUCCESS')) {
	define('ENV_CHECK_SUCCESS', 1);
}
if (!defined('NEXPANEL_VERSION')) {
	define('NEXPANEL_VERSION', '9.9.9');
}

$GLOBALS['ssa_calls'] = array();
$GLOBALS['ssa_add_fail'] = '';
$GLOBALS['ssa_env_fail'] = '';
$GLOBALS['ssa_begin_ok'] = true;
$GLOBALS['ssa_commit_ok'] = true;
$GLOBALS['ssa_assigns'] = array();
$GLOBALS['ssa_writecfg'] = 0;

function needRole($role)
{
}

function load_conf($name)
{
	$GLOBALS['settingrule'] = array(
		'g' => array(
			'a' => array('label' => 'A'),
			'b' => array('label' => 'B'),
			'c' => array('label' => 'C'),
		),
	);
}

function ep_request_str($key, $default = '', $src = null, $trim = true)
{
	if (isset($_REQUEST[$key]) && is_scalar($_REQUEST[$key])) {
		return strval($_REQUEST[$key]);
	}

	return $default;
}

function ep_locale()
{
	return 'zh';
}

function apicall($module, $method, $args = null)
{
	$GLOBALS['ssa_calls'][] = 'api:' . $module . '.' . $method;

	if ($module === 'tplenv' && $method === 'checkEnv') {
		$name = is_array($args) && isset($args[0]) ? strval($args[0]) : '';

		if ($GLOBALS['ssa_env_fail'] !== '' && $name === $GLOBALS['ssa_env_fail']) {
			return 0;
		}

		return ENV_CHECK_SUCCESS;
	}

	if ($module === 'utils' && $method === 'writeConfig') {
		++$GLOBALS['ssa_writecfg'];
		return true;
	}

	return true;
}

function daocall($module, $method, $args = null)
{
	$GLOBALS['ssa_calls'][] = 'dao:' . $module . '.' . $method;

	if ($module === 'setting') {
		if ($method === 'begin') {
			return $GLOBALS['ssa_begin_ok'];
		}
		if ($method === 'commit') {
			return $GLOBALS['ssa_commit_ok'];
		}
		if ($method === 'rollBack') {
			return true;
		}
		if ($method === 'add') {
			$name = is_array($args) && isset($args[0]) ? strval($args[0]) : '';
			if ($GLOBALS['ssa_add_fail'] !== '' && $name === $GLOBALS['ssa_add_fail']) {
				return false;
			}
			return true;
		}
		if ($method === 'getAll') {
			return array('a' => '1');
		}
	}

	return true;
}

require_once $root . '/data/kangle/nodewww/webftp/framework/control.php';
require_once $root . '/data/kangle/nodewww/webftp/admin/control/setting.ctl.php';

class SsaStubTpl
{
	public function assign($name, $value = null)
	{
		$GLOBALS['ssa_assigns'][$name] = $value;
		return true;
	}

	public function fetch($name)
	{
		return 'TPL';
	}
}

class SsaSettingControl extends SettingControl
{
	public function index()
	{
		return 'INDEX';
	}
}

$pass = 0;
$fail = 0;
function ssa_check($label, $actual, $expected = true)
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

function ssa_count($call)
{
	return count(array_keys($GLOBALS['ssa_calls'], $call, true));
}

function ssa_run($names, $globals = array())
{
	$GLOBALS['ssa_calls'] = array();
	$GLOBALS['ssa_assigns'] = array();
	$GLOBALS['ssa_writecfg'] = 0;
	$GLOBALS['ssa_add_fail'] = '';
	$GLOBALS['ssa_env_fail'] = '';
	$GLOBALS['ssa_begin_ok'] = true;
	$GLOBALS['ssa_commit_ok'] = true;

	foreach ($globals as $k => $v) {
		$GLOBALS[$k] = $v;
	}

	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_REQUEST = array('sub' => 'g', 'name' => $names);
	foreach ($names as $n) {
		$_REQUEST[$n] = 'v_' . $n;
	}

	$ref = new ReflectionClass('SsaSettingControl');
	$ctl = $ref->newInstanceWithoutConstructor();
	$ctl->_tpl = new SsaStubTpl();

	$ret = null;
	try {
		$ret = $ctl->set();
	}
	catch (Throwable $e) {
		$ret = 'EXCEPTION:' . $e->getMessage();
	}

	return $ret;
}

// 1. 全部成功
$ret = ssa_run(array('a', 'b'));
ssa_check('全部成功返回列表页', $ret === 'INDEX');
ssa_check('成功路径开启事务 1 次', ssa_count('dao:setting.begin') === 1);
ssa_check('成功路径提交事务 1 次', ssa_count('dao:setting.commit') === 1);
ssa_check('成功路径不执行回滚', ssa_count('dao:setting.rollBack') === 0);
ssa_check('成功路径写入两条设置', ssa_count('dao:setting.add') === 2);

// 2. 第二项写库失败 → 回滚且不提交
$ret = ssa_run(array('a', 'b'), array('ssa_add_fail' => 'b'));
ssa_check('写库失败仍返回页面', $ret === 'INDEX');
ssa_check('写库失败执行回滚 1 次', ssa_count('dao:setting.rollBack') === 1);
ssa_check('写库失败不提交事务', ssa_count('dao:setting.commit') === 0);
ssa_check('写库失败提示包含失败项',
	isset($GLOBALS['ssa_assigns']['msg']) && strpos($GLOBALS['ssa_assigns']['msg'], '保存失败') !== false);

// 3. 第二项环境校验失败 → 回滚且不提交
$ret = ssa_run(array('a', 'b'), array('ssa_env_fail' => 'b'));
ssa_check('校验失败执行回滚 1 次', ssa_count('dao:setting.rollBack') === 1);
ssa_check('校验失败不提交事务', ssa_count('dao:setting.commit') === 0);
ssa_check('校验失败只写入了第一项', ssa_count('dao:setting.add') === 1);

// 4. 提交失败 → 尝试回滚并提示
$ret = ssa_run(array('a'), array('ssa_commit_ok' => false));
ssa_check('提交失败尝试回滚', ssa_count('dao:setting.rollBack') === 1);
ssa_check('提交失败提示保存失败',
	isset($GLOBALS['ssa_assigns']['msg']) && strpos($GLOBALS['ssa_assigns']['msg'], '保存失败') !== false);

// 5. 事务不可用时退回旧行为
$ret = ssa_run(array('a', 'b'), array('ssa_begin_ok' => false));
ssa_check('事务不可用仍返回列表页', $ret === 'INDEX');
ssa_check('事务不可用仍写入两条设置', ssa_count('dao:setting.add') === 2);
ssa_check('事务不可用不调用提交/回滚',
	ssa_count('dao:setting.commit') === 0 && ssa_count('dao:setting.rollBack') === 0);

printf("\nPHP setting_set_atomic_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
