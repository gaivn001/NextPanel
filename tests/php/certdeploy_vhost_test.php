<?php
/**
 * 证书分发页候选站点列表低负载回归：VhostDAO::listCertVhostNames()。
 *
 * certdeploy::pageList() 只需要「配置了证书的站点名」用于新建分发表单，
 * 旧实现调用 listVhostNotcdn() 把整个 vhost 表所有列（含 doc_root、passwd
 * 哈希、配额等）加载进 PHP 再逐个过滤。改为单条只查 name 列的 SQL 并在
 * 数据库侧过滤非 CDN、certificate/certificate_key 非空；大站点量下显著减少
 * 传输与内存分配。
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

class CertVhostProbeDAO extends VhostDAO
{
	public $queries = array();
	public $rows = array();

	protected function executex($sql, $type = 'result')
	{
		$this->queries[] = $sql;
		return $this->rows;
	}
}

$pass = 0;
$fail = 0;
function certdeploy_vhost_check($label, $actual, $expected = true)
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

$dao = new CertVhostProbeDAO();
certdeploy_vhost_check('VhostDAO 提供 listCertVhostNames()', method_exists($dao, 'listCertVhostNames'));

if (method_exists($dao, 'listCertVhostNames')) {
	$dao->rows = array(
		array('name' => 'site1'),
		array('name' => 'site2'),
		array('name' => ''),
		array('other' => 'x'),
		'bad',
	);
	$names = $dao->listCertVhostNames();
	certdeploy_vhost_check('返回持证站点名数组并跳过空/畸形行',
		$names === array('site1', 'site2'));
	$sql = count($dao->queries) === 1 ? $dao->queries[0] : '';
	certdeploy_vhost_check('只发出 1 条数据库查询', count($dao->queries) === 1);
	certdeploy_vhost_check('只查询 name 列（不读取整行）',
		preg_match('/^\s*SELECT\s+`?name`?(?:\s+AS\s+`?name`?)?\s+FROM\s+/i', $sql) === 1);
	certdeploy_vhost_check('SQL 在数据库侧过滤非 CDN 站点',
		stripos($sql, "substr(`name`,0,1)!='@'") !== false || stripos($sql, "substr(`name`,0,1) != '@'") !== false);
	certdeploy_vhost_check('SQL 在数据库侧过滤证书与私钥非空',
		stripos($sql, 'certificate') !== false && stripos($sql, 'certificate_key') !== false
		&& stripos($sql, '<>') !== false);

	$dao->rows = false;
	certdeploy_vhost_check('查询失败返回空数组', $dao->listCertVhostNames() === array());
}

$ctl = (string) @file_get_contents($web . '/admin/control/certdeploy.ctl.php');
certdeploy_vhost_check('certdeploy::pageList 改用 listCertVhostNames()',
	strpos($ctl, "'listCertVhostNames'") !== false
	&& strpos($ctl, "'listVhostNotcdn'") === false);

printf("\nPHP certdeploy_vhost_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
