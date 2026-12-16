<?php
/**
 * 管理端 DNS 弹层存储型 XSS 与 AJAX 参数编码回归（安全 / 可用性）。
 *
 * server.js 的 ep_server_update / ep_slave_add / ep_slave_update 把数据库中的
 * server / slave / ns 直接拼进弹层 HTML，点击「修改」即可把恶意服务器名里的
 * 标签/引号当作 HTML 执行（存储型 XSS）；同时 data 用字符串拼接，名字含 & 时
 * 参数被截断。现弹层值统一经 ep_esc_html 转义，AJAX data 改为对象由 jQuery
 * 编码；服务端 serverAdd/serverUpdate 也拒绝 HTML 元字符。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$js = (string) @file_get_contents($web . '/admin/view/default/scripts/server.js');
$slaveTpl = (string) @file_get_contents($web . '/admin/view/default/slave/pagelist.html');
$serverTpl = (string) @file_get_contents($web . '/admin/view/default/servers/pagelist.html');
$serversCtl = (string) @file_get_contents($web . '/admin/control/servers.ctl.php');

function js_esc_extract($src, $fn)
{
	$pos = strpos($src, 'function ' . $fn . '(');
	if ($pos === false) {
		return null;
	}
	$start = strpos($src, '{', $pos);
	if ($start === false) {
		return null;
	}
	$depth = 0;
	$len = strlen($src);
	for ($i = $start; $i < $len; ++$i) {
		if ($src[$i] === '{') {
			++$depth;
		}
		else if ($src[$i] === '}') {
			--$depth;
			if ($depth === 0) {
				return substr($src, $pos, $i - $pos + 1);
			}
		}
	}
	return null;
}

$pass = 0;
$fail = 0;
function dns_js_check($label, $actual, $expected = true)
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

$esc = js_esc_extract($js, 'ep_esc_html');
dns_js_check('server.js 定义 HTML 转义帮助函数 ep_esc_html()', is_string($esc));
if (is_string($esc)) {
	dns_js_check('ep_esc_html 覆盖 & < > " \' 五类字符',
		strpos($esc, '&amp;') !== false && strpos($esc, '&lt;') !== false
		&& strpos($esc, '&gt;') !== false && strpos($esc, '&quot;') !== false
		&& strpos($esc, '&#39;') !== false);
}

foreach (array('ep_server_update', 'ep_slave_add', 'ep_slave_update') as $fn) {
	$body = js_esc_extract($js, $fn);
	dns_js_check('server.js::' . $fn . ' 对动态字段使用 ep_esc_html',
		is_string($body) && strpos($body, 'ep_esc_html(') !== false);
	dns_js_check('server.js::' . $fn . ' 不再直接拼接 value 属性',
		is_string($body) && strpos($body, "value='\" + server + \"'") === false
		&& strpos($body, "value='\" + slave + \"'") === false
		&& strpos($body, "value='\" + ns + \"'") === false);
}

/* AJAX 参数改对象编码，避免 & / 引号截断参数。 */
dns_js_check('server.js 添加服务器改用对象参数',
	strpos($js, 'data: {server: s, ns: n}') !== false);
dns_js_check('server.js 更新/删除从服务器改用对象参数',
	strpos($js, 'data: {server: s, slave: sl}') !== false
	&& strpos($js, 'var data = {server: server, slave: newslave, ns: ns, skey: skey, oldslave: oldslave};') !== false
	&& strpos($js, 'var data = {server: s, slave: i, ns: n, skey: sk};') !== false);
dns_js_check('server.js 不再保留 data 字符串拼接',
	strpos($js, "data:'server=' +") === false && strpos($js, "data = 'server=' +") === false);

dns_js_check('slave/pagelist.html 提交与删除改用对象参数',
	strpos($slaveTpl, "data: {server: s, slave: i, ns: n, skey: sk}") !== false
	&& strpos($slaveTpl, "data: {server: s, slave: sl}") !== false
	&& strpos($slaveTpl, "data:'server=' +") === false);
dns_js_check('servers/pagelist.html 状态检查改用对象参数',
	strpos($serverTpl, 'data : {slave: slave, server: server}') !== false);

/* 服务端名称校验（前端转义兜底旧数据，服务端阻止新脏数据入库）。 */
dns_js_check('serverAdd 拒绝 HTML 元字符与超长服务器名',
	strpos($serversCtl, "if (strlen(\$arr['server']) > 64 || preg_match(") !== false);
dns_js_check('serverUpdate 同样校验新服务器名',
	strpos($serversCtl, "if (strlen(\$newserver) > 64 || preg_match(") !== false);

printf("\nPHP admin_dns_js_escape_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
