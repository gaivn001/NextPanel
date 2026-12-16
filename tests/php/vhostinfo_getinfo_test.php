<?php
/**
 * VhostinfoDAO::getInfo() 的 type=0 过滤回归（可靠性 / 租户归属校验）。
 *
 * 旧实现用 `if ($type)` 判断是否过滤类型，而 type=0 表示「域名绑定」，
 * 0 在布尔判断里为假 → 按 type=0 查询实际返回该 vhost 全部类型的同名行。
 * 多个调用方（ssl.ctl / hsts.api / domain.ctl）都显式传 0 期望只取域名行；
 * 站点用户可先建一条同名 MIME(type=5) 记录，使 hsts.checkDomainOwned()
 * 把未绑定域名误判为「本站域名」通过归属校验。这里用真实 SQLite 覆盖。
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
require_once $web . '/framework/dao/vhostinfo.dao.php';
require_once $web . '/framework/api.php';
require_once $web . '/framework/api/hsts.api.php';

$GLOBALS['vi_pdo'] = new PDO('sqlite::memory:');
$GLOBALS['vi_pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['vi_pdo']->exec('CREATE TABLE vhost_info (vhost TEXT, type INTEGER, name TEXT, value TEXT, id INTEGER)');
$GLOBALS['vi_pdo']->exec("INSERT INTO vhost_info VALUES ('vh1',0,'example.com','wwwroot',1000)");
$GLOBALS['vi_pdo']->exec("INSERT INTO vhost_info VALUES ('vh1',5,'example.com','text/plain,0,0',1000)");
$GLOBALS['vi_pdo']->exec("INSERT INTO vhost_info VALUES ('vh1',1,'404','err.html',1000)");
$GLOBALS['vi_pdo']->exec("INSERT INTO vhost_info VALUES ('vh1',5,'unowned.com','text/plain,0,0',1000)");

class ProbeVhostinfoDAO extends VhostinfoDAO
{
	protected function connect()
	{
		return $GLOBALS['vi_pdo'];
	}

	protected function executex($sql, $type = 'result')
	{
		$pdo = $this->connect();

		if ($type === 'rows') {
			$st = $pdo->query($sql);
			return $st ? $st->fetchAll(PDO::FETCH_ASSOC) : false;
		}

		if ($type === 'row') {
			$st = $pdo->query($sql);
			return $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
		}

		return $pdo->exec($sql);
	}
}

$GLOBALS['vi_dao'] = new ProbeVhostinfoDAO();

if (!function_exists('checkDomain')) {
	function checkDomain($domain)
	{
		return is_string($domain) && $domain !== '' && strpos($domain, '.') !== false;
	}
}
if (!function_exists('getRole')) {
	function getRole($role)
	{
		return $role === 'vhost' ? 'vh1' : null;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		if ($module === 'vhostinfo' && $method === 'getInfo') {
			$args = is_array($args) ? $args : array();
			return call_user_func_array(array($GLOBALS['vi_dao'], 'getInfo'), $args);
		}

		return false;
	}
}

$pass = 0;
$fail = 0;
function vi_getinfo_check($label, $actual, $expected = true)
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

$dao = $GLOBALS['vi_dao'];

/* type=0 + name：只能命中 type=0 的域名行，不能混入同名 type=5 MIME 行。 */
$rows = $dao->getInfo('vh1', 0, 'example.com');
vi_getinfo_check('getInfo(vhost,0,name) 仅返回 type=0 行',
	is_array($rows) && count($rows) === 1 && $rows[0]['value'] === 'wwwroot');

/* type=0 且不带 name：只返回域名行（1 条），不能返回错误页/MIME 行。 */
$rows = $dao->getInfo('vh1', 0);
vi_getinfo_check('getInfo(vhost,0) 仅返回 type=0 行',
	is_array($rows) && count($rows) === 1 && $rows[0]['name'] === 'example.com');

/* 不传 type 的行为保持不变（返回全部类型 4 行）。 */
$rows = $dao->getInfo('vh1');
vi_getinfo_check('getInfo(vhost) 不过滤类型返回全部行',
	is_array($rows) && count($rows) === 4);

/* 非 0 类型仍正常过滤。 */
$rows = $dao->getInfo('vh1', 5);
vi_getinfo_check('getInfo(vhost,5) 仍只返回 type=5 行',
	is_array($rows) && count($rows) === 2);

/* 安全回归：只有同名 MIME 行、没有域名绑定的 "unowned.com" 不得被 HSTS 判为本站域名。 */
$hsts = new HstsApi();
$owned = $hsts->checkDomainOwned('unowned.com', 'vh1');
vi_getinfo_check('未绑定域名（仅有同名 MIME 行）HSTS 归属校验拒绝',
	is_array($owned) && empty($owned['ok']));

$owned = $hsts->checkDomainOwned('example.com', 'vh1');
vi_getinfo_check('真实绑定的域名 HSTS 归属校验通过',
	is_array($owned) && !empty($owned['ok']));

printf("\nPHP vhostinfo_getinfo_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
