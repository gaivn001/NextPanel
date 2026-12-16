<?php
/**
 * 管理首页站点计数低负载回归：VhostDAO::countVhost()。
 *
 * 旧实现调用 daocall('vhost','listVhost', array(null,'rows',array('name')))，
 * 把所有站点名全部取回 PHP 再 count()；站点多时每次打开后台首页都要传输并
 * 分配 N 行结果。改为一条 SELECT COUNT(*) 只回传 1 行，查询失败返回 0。
 */
$root = dirname(__DIR__, 2);

if (!defined('DBPRE')) {
	define('DBPRE', '');
}

if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}

require_once $root . '/data/kangle/nodewww/webftp/framework/dao.php';
require_once $root . '/data/kangle/nodewww/webftp/framework/dao/vhost.dao.php';

class CountingVhostDAO extends VhostDAO
{
	public $queries = array();
	public $result = null;

	protected function executex($sql, $type = 'result')
	{
		$this->queries[] = $sql;
		return $this->result;
	}
}

$pass = 0;
$fail = 0;
function vhost_count_check($label, $actual, $expected = true)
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

$dao = new CountingVhostDAO();
vhost_count_check('VhostDAO 提供 countVhost()', method_exists($dao, 'countVhost'));

if (method_exists($dao, 'countVhost')) {
	$dao->result = array('count' => '4321');
	vhost_count_check('countVhost 返回整数计数', $dao->countVhost(), 4321);
	$last = count($dao->queries) > 0 ? end($dao->queries) : '';
	vhost_count_check('countVhost 使用单条 COUNT(*) 查询',
		preg_match('/^\s*SELECT\s+COUNT\(\*\)\s+AS\s+`?count`?\s+FROM\s+/i', $last) === 1);
	vhost_count_check('查询目标是 vhost 表', stripos($last, 'vhost') !== false);

	$dao->result = false;
	vhost_count_check('查询失败返回 0（不抛 TypeError）', $dao->countVhost(), 0);
	$dao->result = array();
	vhost_count_check('结果缺 count 键返回 0', $dao->countVhost(), 0);
}

$indexSrc = (string) @file_get_contents($root . '/data/kangle/nodewww/webftp/admin/control/index.ctl.php');
vhost_count_check('后台首页通过 countVhost 统计站点数',
	strpos($indexSrc, "'countVhost'") !== false);

printf("\nPHP vhost_count_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
