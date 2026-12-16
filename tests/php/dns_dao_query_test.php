<?php
/**
 * DNS 解析列表查询回归（低负载 / 安全 / 可靠性）。
 *
 * 1. DomainsDAO::domainPageList() 旧实现 SELECT passwd, salt 等全部字段返回给
 *    PHP/模板，而域名列表模板只用 name/max_record/server/status；口令哈希与
 *    salt 平白进入模板变量且增大传输。现只选必要列。
 * 2. DomainsDAO::domainPageList() / RecordsDAO::recordPageList() 多个过滤条件
 *    是 `$where = ...` 覆盖而非 AND 组合，同时传 server+name 或 id+domain+view
 *    时只剩最后一个条件。现统一 AND 组合。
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
require_once $web . '/framework/dao/domains.dao.php';
require_once $web . '/framework/dao/records.dao.php';

class QueryProbeDomainsDAO extends DomainsDAO
{
	public $captured = array();

	public function selectPage($fields, $where, $order_field, $desc, $page, $page_count, &$count)
	{
		$this->captured = array('fields' => $fields, 'where' => $where, 'order' => $order_field);
		$count = 7;
		return array();
	}
}

class QueryProbeRecordsDAO extends RecordsDAO
{
	public $captured = array();

	public function selectPage($fields, $where, $order_field, $desc, $page, $page_count, &$count)
	{
		$this->captured = array('fields' => $fields, 'where' => $where, 'order' => $order_field);
		$count = 9;
		return array();
	}
}

$pass = 0;
$fail = 0;
function dao_query_check($label, $actual, $expected = true)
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

$dd = new QueryProbeDomainsDAO();
$count = 0;
$dd->domainPageList(1, 20, $count, array('server' => 'ns1', 'name' => 'example.com'));
$f = isset($dd->captured['fields']) ? $dd->captured['fields'] : array();
$w = isset($dd->captured['where']) ? strval($dd->captured['where']) : '';

dao_query_check('域名分页只查询必要列（不含 passwd/salt）',
	is_array($f)
	&& !in_array('passwd', $f, true)
	&& !in_array('salt', $f, true)
	&& in_array('name', $f, true)
	&& in_array('max_record', $f, true)
	&& in_array('server', $f, true)
	&& in_array('status', $f, true));
dao_query_check('域名分页 server+name 条件同时保留',
	strpos($w, 'server') !== false && strpos($w, 'ns1') !== false
	&& strpos($w, 'example.com') !== false && strpos($w, 'AND') !== false);
dao_query_check('域名分页默认按 name 排序', $dd->captured['order'] === 'name');

$dd->domainPageList(1, 20, $count, array('server' => 'ns2'));
$w = isset($dd->captured['where']) ? strval($dd->captured['where']) : '';
dao_query_check('域名分页单条件 server 正常工作', strpos($w, 'server') !== false && strpos($w, 'ns2') !== false);

$rd = new QueryProbeRecordsDAO();
$rd->recordPageList(1, 20, $count, array('id' => 5, 'domain' => 'example.com', 'view' => '默认'));
$w = isset($rd->captured['where']) ? strval($rd->captured['where']) : '';
dao_query_check('解析分页 id+domain+view 条件 AND 组合',
	strpos($w, 'id') !== false && strpos($w, 'domain') !== false
	&& strpos($w, 'view') !== false && strpos($w, 'AND') !== false);
dao_query_check('解析分页默认按 id 排序', $rd->captured['order'] === 'id');

$rd->recordPageList(1, 20, $count, array('domain' => 'example.com'));
$w = isset($rd->captured['where']) ? strval($rd->captured['where']) : '';
dao_query_check('解析分页单条件 domain 正常工作', strpos($w, 'domain') !== false && strpos($w, 'example.com') !== false);

printf("\nPHP dns_dao_query_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
