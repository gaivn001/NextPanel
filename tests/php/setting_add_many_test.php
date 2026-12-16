<?php
/**
 * 批量设置写入事务化回归（可靠性 / 高并发低负载）。
 *
 * 备份设置、远程备份、安全设置、健康探测选项、节点设置页此前都逐个
 * daocall('setting','add') 自动提交：第 N 项失败时前 N-1 项已生效（半套配置），
 * 且每项都触发一次 SQLite 写事务。新增 SettingDAO::addMany() 把整批写入放进
 * 一个事务，任一项失败/提交失败整批回滚；事务不可用时退回逐项写入。
 * 本探针用假 DAO 记录 begin/add/commit/rollback 顺序与返回，并检查 5 个
 * 控制器确实改为调用 addMany（不再保留逐项 add 循环）。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}

require_once $web . '/framework/dao.php';
require_once $web . '/framework/dao/setting.dao.php';

class AddManyProbeDAO extends SettingDAO
{
	public $calls = array();
	public $add_fail = '';
	public $begin_ok = true;
	public $commit_ok = true;

	public function begin()
	{
		$this->calls[] = 'begin';
		return $this->begin_ok;
	}

	public function commit()
	{
		$this->calls[] = 'commit';
		return $this->commit_ok;
	}

	public function rollback()
	{
		$this->calls[] = 'rollback';
		return true;
	}

	public function add($name, $value)
	{
		$this->calls[] = 'add:' . $name;
		return $this->add_fail === $name ? false : true;
	}
}

$pass = 0;
$fail = 0;
function addmany_check($label, $actual, $expected = true)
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

$dao = new AddManyProbeDAO();
addmany_check('SettingDAO 提供 addMany()', method_exists($dao, 'addMany'));

if (method_exists($dao, 'addMany')) {
	/* 1. 空数组：不开启事务 */
	$dao->calls = array();
	$ret = $dao->addMany(array());
	addmany_check('空数组直接返回 true', $ret === true);
	addmany_check('空数组不产生任何事务/写入调用', count($dao->calls) === 0);

	/* 2. 全部成功：单事务、每项一次 add、提交一次 */
	$dao->calls = array();
	$dao->add_fail = '';
	$dao->begin_ok = true;
	$dao->commit_ok = true;
	$ret = $dao->addMany(array('a' => '1', 'b' => '2'));
	addmany_check('全部成功返回 true', $ret === true);
	addmany_check('成功路径开启事务 1 次', count(array_keys($dao->calls, 'begin', true)) === 1);
	addmany_check('成功路径提交 1 次', count(array_keys($dao->calls, 'commit', true)) === 1);
	addmany_check('成功路径不回滚', count(array_keys($dao->calls, 'rollback', true)) === 0);
	addmany_check('成功路径依次写入两项',
		count(array_keys($dao->calls, 'add:a', true)) === 1
		&& count(array_keys($dao->calls, 'add:b', true)) === 1);

	/* 3. 第二项写失败：回滚且不提交，返回失败键名 */
	$dao->calls = array();
	$dao->add_fail = 'b';
	$ret = $dao->addMany(array('a' => '1', 'b' => '2'));
	addmany_check('中途写失败返回失败键名', $ret === 'b');
	addmany_check('写失败回滚 1 次且不提交',
		count(array_keys($dao->calls, 'rollback', true)) === 1
		&& count(array_keys($dao->calls, 'commit', true)) === 0);
	addmany_check('写失败立即停止后续写入',
		count(array_keys($dao->calls, 'add:b', true)) === 1);

	/* 4. 提交失败：回滚并返回 __commit__ */
	$dao->calls = array();
	$dao->add_fail = '';
	$dao->commit_ok = false;
	$ret = $dao->addMany(array('a' => '1'));
	addmany_check('提交失败返回 __commit__', $ret === '__commit__');
	addmany_check('提交失败尝试回滚 1 次', count(array_keys($dao->calls, 'rollback', true)) === 1);

	/* 5. 事务不可用：退回逐项写入且不报错 */
	$dao->calls = array();
	$dao->begin_ok = false;
	$dao->commit_ok = true;
	$ret = $dao->addMany(array('a' => '1', 'b' => '2'));
	addmany_check('事务不可用仍返回 true', $ret === true);
	addmany_check('事务不可用仍写入两项', count(array_keys($dao->calls, 'add:b', true)) === 1);
	addmany_check('事务不可用不调用提交/回滚',
		count(array_keys($dao->calls, 'commit', true)) === 0
		&& count(array_keys($dao->calls, 'rollback', true)) === 0);
}

/* 6. 控制器接线：5 个多设置保存入口都走 addMany，不再保留逐项 add 循环 */
$files = array(
	'backup.ctl.php' => 0,
	'backupremote.ctl.php' => 0,
	'security.ctl.php' => 0,
	'health.ctl.php' => 0,
);
foreach ($files as $file => $expected_single) {
	$src = (string) @file_get_contents($web . '/admin/control/' . $file);
	addmany_check($file . ' 已接入 setting.addMany',
		strpos($src, "'addMany'") !== false);
	addmany_check($file . ' 不再保留逐项 setting.add 自动提交',
		substr_count($src, "daocall('setting', 'add',") === $expected_single);
}

$nodes = (string) @file_get_contents($web . '/admin/control/nodes.ctl.php');
addmany_check('nodes.ctl.php 主设置批已接入 addMany',
	strpos($nodes, "'addMany'") !== false);
addmany_check('nodes.ctl.php 不再保留逐项主设置 add 循环',
	substr_count($nodes, "daocall('setting', 'add',") <= 1);

printf("\nPHP setting_add_many_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
