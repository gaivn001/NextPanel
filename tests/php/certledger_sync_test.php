<?php
/**
 * 证书台账同步查询/写入优化回归（低负载 / 高并发）。
 *
 * CertledgerControl::list() 每次打开都会 syncLiveCerts() 把当前站点证书与
 * 单域名证书 upsert 进 cert_ledger。旧实现逐证书执行 SELECT id 再无条件
 * UPDATE/INSERT：N 张证书产生 N 次 SELECT + N 次写入，即使证书完全没变也
 * 在每次 GET 页面时拿 SQLite 写锁。优化后先一次取回该 vhost 的同步行建立
 * 索引，内容一致跳过写入，仅变更行 UPDATE、缺失行 INSERT。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (!defined('DBPRE')) {
	define('DBPRE', '');
}
if (!defined('FILE_ACCESS_TABLE')) {
	define('FILE_ACCESS_TABLE', '!file_access');
}

/* ── 控制器运行环境桩 ───────────────────────────────────────── */
if (!function_exists('needRole')) {
	function needRole($role)
	{
	}
}
if (!class_exists('Control')) {
	class Control
	{
		public $__out;
		public $_tpl;

		public function __construct()
		{
		}
	}
}
if (!function_exists('change_to_user')) {
	function change_to_user($user, $group)
	{
		$GLOBALS['cl_user_calls'][] = array($user, $group);
	}
}
if (!function_exists('change_to_super')) {
	function change_to_super()
	{
		$GLOBALS['cl_super_calls'] = isset($GLOBALS['cl_super_calls']) ? $GLOBALS['cl_super_calls'] + 1 : 1;
	}
}
if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}

$GLOBALS['cl_vhost'] = array(
	'name' => 'vh1',
	'doc_root' => '/srv/vh1',
	'uid' => 1001,
	'gid' => 1001,
	'certificate' => 'ssl.crt',
	'certificate_key' => 'ssl.key',
);
$GLOBALS['cl_infos'] = array(
	array('type' => 0, 'name' => 'd1.example.com', 'value' => 'server://proto=http/nodes=1.2.3.4:80;d1.crt|d1.key'),
	array('type' => 0, 'name' => 'd2.example.com', 'value' => 'server://proto=http/nodes=1.2.3.4:80;d2.crt|d2.key'),
	array('type' => 0, 'name' => 'bad.example.com', 'value' => 'server://x;bad.pem|bad.key'),
	array('type' => 1, 'name' => 'ignored.example.com', 'value' => 'x'),
);
$GLOBALS['cl_parse_calls'] = array();

if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		if ($module === 'vhost' && $method === 'getVhost') {
			return $GLOBALS['cl_vhost'];
		}
		if ($module === 'vhostinfo' && $method === 'getInfo') {
			return $GLOBALS['cl_infos'];
		}

		return false;
	}
}
if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		if ($module !== 'certinfo') {
			return false;
		}

		if ($method === 'readFile') {
			$root = isset($args[0]) ? strval($args[0]) : '';
			$name = isset($args[1]) ? strval($args[1]) : '';
			if ($name === 'ssl.crt' || $name === 'd1.crt' || $name === 'd2.crt') {
				return 'PEM:' . $name;
			}

			return '';
		}

		if ($method === 'parse') {
			$pem = isset($args[0]) ? strval($args[0]) : '';
			$domain = isset($args[1]) ? $args[1] : null;
			$GLOBALS['cl_parse_calls'][] = array($pem, $domain);

			if ($pem === 'PEM:ssl.crt') {
				return array(
					'brand' => 'BrandA',
					'subject_cn' => 'vh1.example.com',
					'sans' => array('vh1.example.com'),
					'san_text' => 'vh1.example.com',
					'not_before' => 1000,
					'not_after' => 2000,
				);
			}
			if ($pem === 'PEM:d1.crt') {
				$cn = $domain === null ? 'd1.example.com' : strval($domain);
				return array(
					'brand' => 'BrandD1',
					'subject_cn' => $cn,
					'sans' => array($cn),
					'san_text' => $cn,
					'not_before' => 1000,
					'not_after' => 3000,
				);
			}
			if ($pem === 'PEM:d2.crt') {
				$cn = $domain === null ? 'd2.example.com' : strval($domain);
				return array(
					'brand' => 'BrandD2',
					'subject_cn' => $cn,
					'sans' => array($cn),
					'san_text' => $cn,
					'not_before' => 1000,
					'not_after' => 4000,
				);
			}
		}

		return false;
	}
}

/* ── 假 PDO：记录 prepare/execute，返回预置同步行 ─────────────── */
class CertledgerFakeStmt
{
	public $sql;
	public $params = array();
	private $rows;

	public function __construct($sql, $rows)
	{
		$this->sql = $sql;
		$this->rows = $rows;
	}

	public function execute($params = null)
	{
		$this->params = is_array($params) ? $params : array();
		$GLOBALS['cl_pdo']->executed[] = array('sql' => $this->sql, 'params' => $this->params);

		return true;
	}

	public function fetchAll($mode = null)
	{
		return $this->rows;
	}

	public function fetch($mode = null)
	{
		return count($this->rows) > 0 ? $this->rows[0] : false;
	}
}

class CertledgerFakePdo
{
	public $prepares = array();
	public $executed = array();
	public $existing = array();

	public function setAttribute($attr, $value)
	{
	}

	public function prepare($sql, $options = array())
	{
		$this->prepares[] = $sql;
		$rows = array();
		if (stripos($sql, 'SELECT') === 0) {
			$rows = $this->existing;
		}

		return new CertledgerFakeStmt($sql, $rows);
	}
}

$GLOBALS['cl_pdo'] = new CertledgerFakePdo();
if (!function_exists('db_connect')) {
	function db_connect($dsn = null)
	{
		/* 保证返回同一假对象，避免 pdo() 的 static 与测试替换后失联 */
		if (!isset($GLOBALS['cl_pdo']) || !($GLOBALS['cl_pdo'] instanceof CertledgerFakePdo)) {
			$GLOBALS['cl_pdo'] = new CertledgerFakePdo();
		}

		return $GLOBALS['cl_pdo'];
	}
}

require_once $web . '/vhost/control/certledger.ctl.php';

$pass = 0;
$fail = 0;
function certledger_check($label, $actual, $expected = true)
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

function certledger_reset_fake($existing)
{
	/* CertledgerControl::pdo() 用 static 缓存连接，跨场景保持同一假 PDO 对象，
	 * 只重置其记录与预置结果（否则后续场景仍写入第一次创建的对象）。 */
	if (!isset($GLOBALS['cl_pdo']) || !($GLOBALS['cl_pdo'] instanceof CertledgerFakePdo)) {
		$GLOBALS['cl_pdo'] = new CertledgerFakePdo();
	}
	$GLOBALS['cl_pdo']->prepares = array();
	$GLOBALS['cl_pdo']->executed = array();
	$GLOBALS['cl_pdo']->existing = $existing;
}

function certledger_run_sync()
{
	$ref = new ReflectionClass('CertledgerControl');
	$ctl = $ref->newInstanceWithoutConstructor();
	$m = new ReflectionMethod('CertledgerControl', 'syncLiveCerts');
	$m->setAccessible(true);
	$m->invoke($ctl, 'vh1');
}

function certledger_count_kind($prefix)
{
	$n = 0;
	foreach ($GLOBALS['cl_pdo']->prepares as $sql) {
		if (stripos(ltrim($sql), $prefix) === 0) {
			++$n;
		}
	}

	return $n;
}

/* 场景 1：3 张证书均已入库且字段完全一致 → 仅 1 条批量 SELECT，0 写入。 */
certledger_reset_fake(array(
	array('id' => 11, 'source' => 'vhost', 'cert_file' => 'ssl.crt', 'domain' => 'vh1.example.com',
		'brand' => 'BrandA', 'sans' => 'vh1.example.com', 'not_before' => 1000, 'not_after' => 2000),
	array('id' => 12, 'source' => 'domain', 'cert_file' => 'd1.crt', 'domain' => 'd1.example.com',
		'brand' => 'BrandD1', 'sans' => 'd1.example.com', 'not_before' => 1000, 'not_after' => 3000),
	array('id' => 13, 'source' => 'domain', 'cert_file' => 'd2.crt', 'domain' => 'd2.example.com',
		'brand' => 'BrandD2', 'sans' => 'd2.example.com', 'not_before' => 1000, 'not_after' => 4000),
));
$err = null;
try {
	certledger_run_sync();
}
catch (Throwable $e) {
	$err = $e;
}
certledger_check('syncLiveCerts 无异常', $err === null);
certledger_check('无变更时只发 1 条 SELECT', certledger_count_kind('SELECT'), 1);
certledger_check('无变更时不发 UPDATE/INSERT 写入',
	certledger_count_kind('UPDATE') === 0 && certledger_count_kind('INSERT') === 0);
certledger_check('批量查询限定当前 vhost 且带参数绑定',
	count($GLOBALS['cl_pdo']->executed) === 1
	&& stripos($GLOBALS['cl_pdo']->executed[0]['sql'], 'WHERE vhost = :vhost') !== false
	&& isset($GLOBALS['cl_pdo']->executed[0]['params'][':vhost'])
	&& $GLOBALS['cl_pdo']->executed[0]['params'][':vhost'] === 'vh1');

/* 场景 2：只有 d2 的品牌变化 → 1 SELECT + 仅 1 条 UPDATE（针对 id=13）。 */
certledger_reset_fake(array(
	array('id' => 11, 'source' => 'vhost', 'cert_file' => 'ssl.crt', 'domain' => 'vh1.example.com',
		'brand' => 'BrandA', 'sans' => 'vh1.example.com', 'not_before' => 1000, 'not_after' => 2000),
	array('id' => 12, 'source' => 'domain', 'cert_file' => 'd1.crt', 'domain' => 'd1.example.com',
		'brand' => 'BrandD1', 'sans' => 'd1.example.com', 'not_before' => 1000, 'not_after' => 3000),
	array('id' => 13, 'source' => 'domain', 'cert_file' => 'd2.crt', 'domain' => 'd2.example.com',
		'brand' => 'OldBrand', 'sans' => 'd2.example.com', 'not_before' => 1000, 'not_after' => 4000),
));
$err = null;
try {
	certledger_run_sync();
}
catch (Throwable $e) {
	$err = $e;
}
$updates = array();
foreach ($GLOBALS['cl_pdo']->executed as $ex) {
	if (stripos(ltrim($ex['sql']), 'UPDATE') === 0) {
		$updates[] = $ex;
	}
}
certledger_check('变更场景无异常', $err === null);
certledger_check('变更场景只发 1 条 SELECT', certledger_count_kind('SELECT'), 1);
certledger_check('仅变更的 1 行发 UPDATE（且 id=13）',
	certledger_count_kind('UPDATE') === 1
	&& isset($updates[0]['params'][':id'])
	&& intval($updates[0]['params'][':id']) === 13);
certledger_check('未变更行不写 INSERT', certledger_count_kind('INSERT') === 0);

/* 场景 3：全部不存在 → 1 SELECT + 3 INSERT（旧实现 3 SELECT + 3 INSERT）。 */
certledger_reset_fake(array());
$err = null;
try {
	certledger_run_sync();
}
catch (Throwable $e) {
	$err = $e;
}
certledger_check('首次同步无异常', $err === null);
certledger_check('首次同步只发 1 条 SELECT', certledger_count_kind('SELECT'), 1);
certledger_check('首次同步为 3 张证书各 1 条 INSERT', certledger_count_kind('INSERT'), 3);

printf("\nPHP certledger_sync_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
