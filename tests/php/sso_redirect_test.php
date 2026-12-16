<?php
/**
 * SSO 跳转白名单同源端口回归（可用性 + 安全）。
 *
 * 旧实现把当前请求端口默认成 80（parse_url('http://' . HTTP_HOST) 的默认端口），
 * 即使当前请求是 HTTPS 也一样。标准 HTTPS 部署（Host 头不带 :443）下，
 * 同源绝对地址 https://panel.example.com/xxx 会被算成 443 != 80 而拒绝，
 * SSO 交接链接只能退回 index.php；同时要保证降级到 http、换主机、换端口
 * 等危险跳转仍被拒绝。
 */
$root = dirname(__DIR__, 2);
$runtime = (string) @file_get_contents($root . '/data/kangle/nodewww/webftp/framework/runtime.php');

$fn = '';
$start = strpos($runtime, 'function ep_sso_safe_redirect(');
if ($start !== false) {
	$open = strpos($runtime, '{', $start);
	if ($open !== false) {
		$depth = 0;
		$len = strlen($runtime);
		for ($i = $open; $i < $len; ++$i) {
			if ($runtime[$i] === '{') {
				++$depth;
			}
			else if ($runtime[$i] === '}') {
				--$depth;
				if ($depth === 0) {
					$fn = substr($runtime, $start, $i - $start + 1);
					break;
				}
			}
		}
	}
}

$GLOBALS['sso_allowed_cfg'] = '';
function daocall($module, $method, $args = null)
{
	if ($module === 'setting' && $method === 'get') {
		return $GLOBALS['sso_allowed_cfg'];
	}

	return null;
}

$pass = 0;
$fail = 0;
function sso_redirect_check($label, $actual, $expected = true)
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

sso_redirect_check('runtime 定义 ep_sso_safe_redirect()', $fn !== '');
if ($fn === '') {
	printf("\nPHP sso_redirect_test: PASS=%d FAIL=%d\n", $pass, $fail);
	exit(1);
}

eval($fn);

function sso_redirect_case($https, $host, $url, $allowed = '')
{
	$GLOBALS['sso_allowed_cfg'] = $allowed;
	$_SERVER['HTTPS'] = $https ? 'on' : 'off';
	$_SERVER['HTTP_HOST'] = $host;
	unset($_SERVER['SERVER_PORT']);

	return ep_sso_safe_redirect($url);
}

/* HTTPS 标准端口（Host 不带 :443）：同源绝对地址必须放行。 */
sso_redirect_check('HTTPS 默认端口同源地址放行',
	sso_redirect_case(true, 'panel.example.com', 'https://panel.example.com/after?a=1'),
	'https://panel.example.com/after?a=1');
sso_redirect_check('HTTPS 显式 :443 同源地址放行',
	sso_redirect_case(true, 'panel.example.com:443', 'https://panel.example.com:443/after'),
	'https://panel.example.com:443/after');
sso_redirect_check('HTTPS 默认端口拒绝换主机',
	sso_redirect_case(true, 'panel.example.com', 'https://evil.example.com/after'),
	'');
sso_redirect_check('HTTPS 默认端口拒绝换端口',
	sso_redirect_case(true, 'panel.example.com', 'https://panel.example.com:8443/after'),
	'');
sso_redirect_check('HTTPS 默认端口拒绝降级到明文 http',
	sso_redirect_case(true, 'panel.example.com', 'http://panel.example.com/after'),
	'');
sso_redirect_check('HTTPS 默认端口拒绝 userinfo 混淆',
	sso_redirect_case(true, 'panel.example.com', 'https://user@panel.example.com/after'),
	'');
sso_redirect_check('HTTPS 默认端口拒绝反斜杠',
	sso_redirect_case(true, 'panel.example.com', 'https://panel.example.com\\evil'),
	'');
sso_redirect_check('HTTPS 下相对路径保持放行',
	sso_redirect_case(true, 'panel.example.com', '/vhost/?c=index'),
	'/vhost/?c=index');
sso_redirect_check('协议相对同源地址在 HTTPS 下继承 https 并放行',
	sso_redirect_case(true, 'panel.example.com', '//panel.example.com/after'),
	'//panel.example.com/after');
sso_redirect_check('HTTP 默认端口同源地址保持放行',
	sso_redirect_case(false, 'panel.example.com', 'http://panel.example.com/after'),
	'http://panel.example.com/after');

/* sso_allowed_hosts 白名单行为保持。 */
sso_redirect_check('白名单主机默认端口放行',
	sso_redirect_case(true, 'panel.example.com', 'https://sso.example.net/cb', "sso.example.net\n"),
	'https://sso.example.net/cb');
sso_redirect_check('白名单带端口主机需端口一致',
	sso_redirect_case(true, 'panel.example.com', 'https://sso.example.net:8443/cb', "sso.example.net:8443\n"),
	'https://sso.example.net:8443/cb');
sso_redirect_check('白名单带端口主机拒绝不同端口',
	sso_redirect_case(true, 'panel.example.com', 'https://sso.example.net:9443/cb', "sso.example.net:8443\n"),
	'');

printf("\nPHP sso_redirect_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
