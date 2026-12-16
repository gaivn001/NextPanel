<?php
/**
 * ACME DNS bridge hook token 域范围回归（安全）。
 *
 * issueHookToken($credId, $domain) 生成的一次性 hook token 绑定了签发目标域名，
 * 但旧实现 hookHandle() 完全忽略 token 行里的 domain 字段：只要拿到某次签发
 * 的 token，就能用任意 fulldomain 调用 hook，借同一条 DNS 凭据修改该账号下
 * 其它域名的 TXT 记录（越权操作解析记录）。长效续签 token（checkPermToken
 * 返回 domain=''）才允许跨域名使用。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

require_once $web . '/framework/api.php';
require_once $web . '/framework/api/dnsapi.api.php';

class HookScopeProbeDnsApi extends DnsapiApi
{
	public $addCalls = array();
	public $removeCalls = array();

	public function addTxt($credId, $fulldomain, $txtvalue)
	{
		$this->addCalls[] = array($credId, $fulldomain, $txtvalue);
		return array('code' => 0, 'msg' => 'stub');
	}

	public function removeTxt($credId, $fulldomain, $txtvalue)
	{
		$this->removeCalls[] = array($credId, $fulldomain, $txtvalue);
		return array('code' => 0, 'msg' => 'stub');
	}
}

$tmp = sys_get_temp_dir() . '/np-hookscope-' . getmypid() . '-' . substr(md5(uniqid('', true)), 0, 8);
@mkdir($tmp, 0700, true);
$GLOBALS['safe_dir'] = $tmp;
@file_put_contents($tmp . '/dns_cred.key', str_repeat('k', 64));

$pass = 0;
$fail = 0;
function hook_scope_check($label, $actual, $expected = true)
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

$api = new HookScopeProbeDnsApi();
$api->ensureTables();
$pdo = new PDO('sqlite:' . $tmp . '/vhs.db');
$pdo->exec("INSERT INTO dns_credential (id,provider,name,credential,is_default) VALUES (42,'xinnet','c42','{}',1)");
$pdo = null;

$token = $api->issueHookToken(42, 'example.com');
hook_scope_check('一次性 hook token 生成成功', is_string($token) && preg_match('/^[0-9a-f]{64}$/', $token) === 1);

/* 目标域名的 ACME challenge 记录：必须放行。 */
$ok = $api->hookHandle($token, 'add', '_acme-challenge.example.com', 'v1');
hook_scope_check('token 可操作绑定域名的 _acme-challenge 记录',
	$ok === true && count($api->addCalls) === 1
	&& $api->addCalls[0][0] === 42
	&& $api->addCalls[0][1] === '_acme-challenge.example.com');

$ok = $api->hookHandle($token, 'rm', '_acme-challenge.example.com', 'v1');
hook_scope_check('token 可删除绑定域名的 _acme-challenge 记录',
	$ok === true && count($api->removeCalls) === 1);

/* 其它域名：必须拒绝且不能触达 addTxt/removeTxt。 */
$beforeAdd = count($api->addCalls);
$beforeRm = count($api->removeCalls);
$ok = $api->hookHandle($token, 'add', '_acme-challenge.evil.com', 'v2');
hook_scope_check('token 不能操作其它域名的 TXT 记录', $ok === false);
hook_scope_check('越权 add 不触达 DNS API', count($api->addCalls) === $beforeAdd);

$ok = $api->hookHandle($token, 'rm', '_acme-challenge.evil.com', 'v2');
hook_scope_check('token 不能删除其它域名的 TXT 记录', $ok === false);
hook_scope_check('越权 rm 不触达 DNS API', count($api->removeCalls) === $beforeRm);

/* 后缀伪装：example.com.evil.com 不能通过后缀匹配。 */
$ok = $api->hookHandle($token, 'add', '_acme-challenge.example.com.evil.com', 'v3');
hook_scope_check('后缀伪装域名被拒绝', $ok === false && count($api->addCalls) === $beforeAdd);

/* 子域限定：签发给 sub.example.com 的 token 不能改 example.com 本身。 */
$subToken = $api->issueHookToken(42, 'sub.example.com');
$ok = $api->hookHandle($subToken, 'add', '_acme-challenge.example.com', 'v4');
hook_scope_check('子域 token 不能操作父域记录', $ok === false);
$ok = $api->hookHandle($subToken, 'add', '_acme-challenge.sub.example.com', 'v4');
hook_scope_check('子域 token 可操作自身域记录', $ok === true);

/* 长效续签 token（domain=''）仍允许续签任意域（兼容 acme.sh --cron）。 */
$perm = $api->permHookToken(42);
$before = count($api->addCalls);
$ok = $api->hookHandle($perm, 'add', '_acme-challenge.other.example.org', 'v5');
hook_scope_check('长效续签 token 仍可操作任意域续签', $ok === true && count($api->addCalls) === $before + 1);

/* 清理临时数据库 */
$pdo = null;
$files = array($tmp . '/vhs.db', $tmp . '/vhs.db-wal', $tmp . '/vhs.db-shm', $tmp . '/dns_cred.key', $tmp . '/dnsapi.log');
foreach ($files as $f) {
	if (is_file($f)) {
		@unlink($f);
	}
}
@rmdir($tmp);

printf("\nPHP dnsapi_hook_scope_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
