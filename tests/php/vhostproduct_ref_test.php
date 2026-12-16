<?php
/**
 * 产品删除引用检查低负载回归：VhostDAO::countVhostByProduct()。
 *
 * VhostproductControl::delProduct() 旧实现调用 getAllVhostByProduct_id() 把该
 * 产品下全部站点完整行取回 PHP 再 count()，只是判断「有没有引用」。现改为单条
 * SELECT COUNT(*) 只回传 1 行；查询失败必须返回 false 让控制器中止删除，不能
 * 当成 0 引用误删仍被站点使用的产品（保留旧实现的 fail-closed 语义）。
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
require_once $web . '/framework/dao/vhost.dao.php';

class ProductRefProbeDAO extends VhostDAO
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
function proref_check($label, $actual, $expected = true)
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

$dao = new ProductRefProbeDAO();
proref_check('VhostDAO 提供 countVhostByProduct()', method_exists($dao, 'countVhostByProduct'));

if (method_exists($dao, 'countVhostByProduct')) {
	$dao->result = array('count' => '3');
	proref_check('countVhostByProduct 返回整数引用数', $dao->countVhostByProduct(7), 3);
	$last = count($dao->queries) > 0 ? end($dao->queries) : '';
	proref_check('使用单条 SELECT COUNT(*) 查询',
		preg_match('/^\s*SELECT\s+COUNT\(\*\)\s+AS\s+`?count`?\s+FROM\s+/i', $last) === 1);
	proref_check('按 product_id 精确过滤', strpos($last, 'product_id') !== false && strpos($last, '7') !== false);

	$dao->result = array('count' => '0');
	proref_check('无引用返回 0', $dao->countVhostByProduct(7), 0);

	$dao->result = false;
	proref_check('查询失败返回 false（不得当 0 引用）', $dao->countVhostByProduct(7), false);
	$dao->result = array();
	proref_check('结果缺 count 键返回 false', $dao->countVhostByProduct(7), false);
}

$ctl = (string) @file_get_contents($web . '/admin/control/vhostproduct.ctl.php');
proref_check('delProduct 接入 countVhostByProduct 低负载计数',
	strpos($ctl, "'countVhostByProduct'") !== false);
proref_check('delProduct 不再拉取全部站点行只为 count',
	strpos($ctl, "'getAllVhostByProduct_id'") === false);
proref_check('引用查询失败仍中止删除（fail-closed）',
	strpos($ctl, '查询产品引用失败，已中止删除') !== false);

printf("\nPHP vhostproduct_ref_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
