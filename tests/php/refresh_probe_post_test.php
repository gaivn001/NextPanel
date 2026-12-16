<?php
/**
 * 强制重探测 / 域名归属切换入口的 POST + CSRF 回归（安全 / 可用性）。
 *
 * 1. http3::recheck / webwaf::recheck / geoip::checkSource(refresh=1) 会强制
 *    重新探测内核（grep 46MB ELF / 调 WHM）并写 setting 缓存，旧实现允许
 *    匿名 GET 触发：跨站 <img>/<a> 或预取即可借用户会话反复触发高开销探测，
 *    且无 CSRF token 校验。现要求这些强制刷新走 POST（CSRF 守卫强制 token），
 *    并在慢探测前释放会话锁；前端 $.get 同步改为 $.post。
 * 2. admin dnsdomain::imLoginDomain 会 registerRole('dns', ...) 切换/写入会话
 *    角色，旧实现是 GET 链接且无 require_post()，属状态变更型 CSRF；与
 *    vhost::impLogin 对齐改为 POST 按钮 + require_post()。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

function post_guard_extract($src, $method)
{
	$needle = 'function ' . $method . '(';
	$pos = strpos($src, $needle);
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
				return substr($src, $start, $i - $start + 1);
			}
		}
	}
	return null;
}

$pass = 0;
$fail = 0;
function post_guard_check($label, $actual, $expected = true)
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

function post_guard_order($body, $first, $second)
{
	if (!is_string($body)) {
		return false;
	}
	$p1 = strpos($body, $first);
	$p2 = strpos($body, $second);
	return $p1 !== false && $p2 !== false && $p1 < $p2;
}

/* ── http3::recheck ── */
$http3 = (string) @file_get_contents($web . '/vhost/control/http3.ctl.php');
$b = post_guard_extract($http3, 'recheck');
post_guard_check('http3::recheck 强制 POST 且在强制探测前校验',
	post_guard_order($b, 'require_post()', "apicall('http3', 'supportsHttp3', array(true))"));
post_guard_check('http3::recheck 探测前释放会话锁',
	post_guard_order($b, 'ep_session_release_lock()', "apicall('http3', 'supportsHttp3', array(true))"));
$tpl = (string) @file_get_contents($web . '/vhost/view/default/http3/form.html');
post_guard_check('http3 前端重检使用 $.post 携带 CSRF',
	strpos($tpl, "\$.post('?c=http3&a=recheck'") !== false
	&& strpos($tpl, "\$.get('?c=http3&a=recheck'") === false);

/* ── webwaf::recheck ── */
$webwaf = (string) @file_get_contents($web . '/vhost/control/webwaf.ctl.php');
$b = post_guard_extract($webwaf, 'recheck');
post_guard_check('webwaf::recheck 强制 POST 且在强制探测前校验',
	post_guard_order($b, 'require_post()', "apicall('webwaf', 'probe', array(true))"));
post_guard_check('webwaf::recheck 探测前释放会话锁',
	post_guard_order($b, 'ep_session_release_lock()', "apicall('webwaf', 'probe', array(true))"));
$tpl = (string) @file_get_contents($web . '/vhost/view/default/webwaf/form.html');
post_guard_check('webwaf 前端重检使用 $.post 携带 CSRF',
	strpos($tpl, "\$.post('?c=webwaf&a=recheck'") !== false
	&& strpos($tpl, "\$.get('?c=webwaf&a=recheck'") === false);

/* ── geoip::checkSource refresh=1 ── */
$geoip = (string) @file_get_contents($web . '/vhost/control/geoip.ctl.php');
$b = post_guard_extract($geoip, 'checkSource');
post_guard_check('geoip::checkSource 仅 refresh=1 要求 POST',
	is_string($b) && strpos($b, 'if ($refresh)') !== false
	&& post_guard_order($b, 'if ($refresh)', 'require_post()')
	&& post_guard_order($b, 'require_post()', '$this->status($refresh)'));
post_guard_check('geoip::checkSource 探测前释放会话锁',
	post_guard_order($b, 'ep_session_release_lock()', '$this->status($refresh)'));
$tpl = (string) @file_get_contents($web . '/vhost/view/default/geoip/form.html');
$geo_pos = strpos($tpl, '?c=geoip&a=checkSource&refresh=1');
post_guard_check('geoip 前端重检改为 POST 请求',
	$geo_pos !== false
	&& preg_match('/type\s*:\s*[\'"]post[\'"]/i', substr($tpl, max(0, $geo_pos - 200), 400)) === 1);

/* ── admin dnsdomain::imLoginDomain ── */
$dnsdomain = (string) @file_get_contents($web . '/admin/control/dnsdomain.ctl.php');
$b = post_guard_extract($dnsdomain, 'imLoginDomain');
post_guard_check('dnsdomain::imLoginDomain 强制 POST 后再 registerRole',
	post_guard_order($b, 'require_post()', "registerRole('dns'"));
$tpl = (string) @file_get_contents($web . '/admin/view/default/dnsdomain/pagelist.html');
post_guard_check('dnsdomain 前端登录按钮改为 POST（data-ep-post）',
	strpos($tpl, 'data-ep-post="?c=dnsdomain&amp;a=imLoginDomain') !== false
	&& strpos($tpl, 'href="?c=dnsdomain&a=imLoginDomain') === false);

printf("\nPHP refresh_probe_post_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
