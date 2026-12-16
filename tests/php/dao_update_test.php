<?php
/**
 * DAO::update() 空可更新字段回归（可靠性）。
 *
 * 传入空数组、仅含未知键、或仅含自增字段时，旧实现仍拼出
 * `UPDATE tbl SET  WHERE ...` 并执行，产生 SQL 语法错误（db_query 记录错误
 * 日志并返回 false，PHP 8 异常模式下更会抛 PDOException）。应在进入数据库前
 * 直接返回 false。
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

class UpdateProbeDAO extends DAO
{
	public $queries = array();

	public function __construct()
	{
		$this->MAP_ARR = array('id' => 'id', 'name' => 'name', 'auto' => 'auto');
		$this->MAP_TYPE = array('id' => FIELD_TYPE_AUTO | FIELD_TYPE_INT, 'auto' => FIELD_TYPE_AUTO);
		$this->_TABLE = 'probe_table';
	}

	protected function executex($sql, $type = 'result')
	{
		$this->queries[] = $sql;
		return true;
	}
}

$pass = 0;
$fail = 0;
function dao_update_check($label, $actual, $expected = true)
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

$dao = new UpdateProbeDAO();

$dao->queries = array();
$ret = $dao->update(array(), "id='1'");
dao_update_check('空更新数组返回 false', $ret, false);
dao_update_check('空更新数组不执行任何 SQL', count($dao->queries), 0);

$dao->queries = array();
$ret = $dao->update(array('unknown' => 'x'), "id='1'");
dao_update_check('仅未知字段返回 false', $ret, false);
dao_update_check('仅未知字段不执行任何 SQL', count($dao->queries), 0);

$dao->queries = array();
$ret = $dao->update(array('id' => 9, 'auto' => 1), "id='1'");
dao_update_check('仅自增字段返回 false', $ret, false);
dao_update_check('仅自增字段不执行任何 SQL', count($dao->queries), 0);

$dao->queries = array();
$ret = $dao->update(array('name' => "a'b"), "id='1'");
dao_update_check('合法更新仍返回 true', $ret, true);
dao_update_check('合法更新生成完整 SQL',
	count($dao->queries) === 1
	&& strpos($dao->queries[0], "UPDATE probe_table SET `name`='a''b' WHERE id='1'") !== false);

printf("\nPHP dao_update_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
