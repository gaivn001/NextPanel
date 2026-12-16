<?php
/**
 * 证书 API 按域名定位站点：必须使用批量域名查询，不能逐站点 N+1。
 *
 * CertControl::resolveVhost() 在请求只带域名、不带 vhost 时，需要遍历所有
 * 非 CDN 站点找出绑定该域名的站点。旧实现每个站点调用一次
 * daocall('vhostinfo','getDomain')，站点多时一次证书申请就放大成 N 次
 * SQLite 查询；DAO 已有 getDomainMap() 批量接口却未被这里使用。
 * 本探针用 stub 计数验证：
 *   1. 正常匹配（含泛域名绑定的裸域/wildcard）结果与旧逻辑一致；
 *   2. 仅调用 1 次 getDomainMap，不再逐站点 getDomain；
 *   3. 显式指定 vhost 时走 getVhost 快路径，不做域名批量查。
 */
$root = dirname(__DIR__, 2);

$GLOBALS['crv_calls'] = array();
$GLOBALS['crv_domain_single'] = 0;
$GLOBALS['crv_domain_map_calls'] = array();
$GLOBALS['crv_vhs'] = array();
$GLOBALS['crv_map'] = array();
$GLOBALS['crv_explicit'] = array();

function daocall($module, $method, $args = null)
{
	$GLOBALS['crv_calls'][] = $module . '.' . $method;

	if ($module === 'vhost' && $method === 'listVhostNotcdn') {
		return $GLOBALS['crv_vhs'];
	}

	if ($module === 'vhost' && $method === 'getVhost') {
		return isset($GLOBALS['crv_explicit'][$args[0]]) ? $GLOBALS['crv_explicit'][$args[0]] : false;
	}

	if ($module === 'vhostinfo' && $method === 'getDomainMap') {
		$GLOBALS['crv_domain_map_calls'][] = $args[0];
		return $GLOBALS['crv_map'];
	}

	if ($module === 'vhostinfo' && $method === 'getDomain') {
		++$GLOBALS['crv_domain_single'];
		$vh = $args[0];
		return isset($GLOBALS['crv_map'][$vh]) ? $GLOBALS['crv_map'][$vh] : false;
	}

	return false;
}

require_once $root . '/data/kangle/nodewww/webftp/framework/control.php';
require_once $root . '/data/kangle/nodewww/webftp/api/control/cert.ctl.php';

$pass = 0;
$fail = 0;
function crv_check($label, $actual, $expected = true)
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

function crv_reset()
{
	$GLOBALS['crv_calls'] = array();
	$GLOBALS['crv_domain_single'] = 0;
	$GLOBALS['crv_domain_map_calls'] = array();
}

$GLOBALS['crv_vhs'] = array(
	array('name' => 'vh1', 'doc_root' => '/r1'),
	array('name' => 'vh2', 'doc_root' => '/r2'),
	array('name' => 'vh3', 'doc_root' => ''),
);
$GLOBALS['crv_map'] = array(
	'vh1' => array(array('vhost' => 'vh1', 'name' => 'one.test', 'value' => '1.1.1.1')),
	'vh2' => array(array('vhost' => 'vh2', 'name' => '*.example.com', 'value' => '2.2.2.2')),
	'vh3' => array(array('vhost' => 'vh3', 'name' => 'emptyroot.test', 'value' => '3.3.3.3')),
);
$GLOBALS['crv_explicit'] = array(
	'vh2' => array('name' => 'vh2', 'doc_root' => '/r2'),
);

$ref = new ReflectionClass('CertControl');
$ctl = $ref->newInstanceWithoutConstructor();
$m = new ReflectionMethod('CertControl', 'resolveVhost');
$m->setAccessible(true);

// 1. 普通域名精确命中
crv_reset();
$ret = $m->invoke($ctl, '', array('one.test'));
crv_check('普通域名命中正确站点', is_array($ret) && $ret['name'] === 'vh1');
crv_check('域名解析只调用 1 次 getDomainMap', count($GLOBALS['crv_domain_map_calls']) === 1);
crv_check('不再逐站点调用 getDomain（N+1 消除）', $GLOBALS['crv_domain_single'] === 0);
crv_check('批量查询参数只含有效 doc_root 站点',
	isset($GLOBALS['crv_domain_map_calls'][0])
	&& $GLOBALS['crv_domain_map_calls'][0] === array('vh1', 'vh2'));

// 2. 泛域名证书请求可匹配站点上的裸域 / www 绑定与通配绑定本身
$GLOBALS['crv_map']['vh2'] = array(array('vhost' => 'vh2', 'name' => '*.example.com', 'value' => '2.2.2.2'));
crv_reset();
$ret = $m->invoke($ctl, '', array('*.example.com'));
crv_check('通配请求可匹配站点的 *.example.com 绑定', is_array($ret) && $ret['name'] === 'vh2');
crv_check('泛域名匹配同样不逐站点查询', $GLOBALS['crv_domain_single'] === 0);

$GLOBALS['crv_map']['vh2'] = array(array('vhost' => 'vh2', 'name' => 'example.com', 'value' => '2.2.2.2'));
crv_reset();
$ret = $m->invoke($ctl, '', array('*.example.com'));
crv_check('通配请求可回退匹配站点的裸域绑定', is_array($ret) && $ret['name'] === 'vh2');
crv_check('裸域回退同样不逐站点查询', $GLOBALS['crv_domain_single'] === 0);

$GLOBALS['crv_map']['vh2'] = array(array('vhost' => 'vh2', 'name' => 'www.example.com', 'value' => '2.2.2.2'));
crv_reset();
$ret = $m->invoke($ctl, '', array('*.example.com'));
crv_check('通配请求可回退匹配站点的 www 绑定', is_array($ret) && $ret['name'] === 'vh2');

// 3. 未匹配返回 null
crv_reset();
$ret = $m->invoke($ctl, '', array('missing.test'));
crv_check('未匹配域名返回 null', $ret === null);
crv_check('未匹配时仍只批量查询一次', count($GLOBALS['crv_domain_map_calls']) === 1 && $GLOBALS['crv_domain_single'] === 0);

// 4. 显式 vhost 快路径
crv_reset();
$ret = $m->invoke($ctl, 'vh2', array());
crv_check('显式 vhost 直接 getVhost 返回', is_array($ret) && $ret['name'] === 'vh2');
crv_check('显式 vhost 不触发 listVhostNotcdn / 域名查询',
	$GLOBALS['crv_domain_single'] === 0 && count($GLOBALS['crv_domain_map_calls']) === 0
	&& !in_array('vhost.listVhostNotcdn', $GLOBALS['crv_calls'], true));

crv_reset();
$ret = $m->invoke($ctl, 'not-exist', array());
crv_check('显式不存在的 vhost 返回 false', $ret === false);

// 5. 批量接口失败/返回非数组时安全降级
crv_reset();
$GLOBALS['crv_map'] = false;
$ret = $m->invoke($ctl, '', array('one.test'));
crv_check('getDomainMap 失败时返回 null 且不报错', $ret === null);

printf("\nPHP cert_resolve_vhost_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
