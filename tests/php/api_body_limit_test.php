<?php
/**
 * API JSON 请求体大小上限回归（安全 / 可用性）。
 *
 * 旧实现先把整个 php://input 读进内存再判断 strlen($raw) > 2MB；未认证请求
 * 带 application/json 即可让 PHP-FPM 分配超大字符串（受 post_max_size 上限
 * 约束时仍可能数十 MB），高并发下放大内存压力。现在：
 *   1. 先看 CONTENT_LENGTH，超限直接拒绝而不读正文；
 *   2. 实际读取最多多读 1 字节用于判定，超限即拒绝；
 *   3. 支持可注入的 $raw 供测试直接验证解析与上限逻辑。
 */
$root = dirname(__DIR__, 2);
$src = (string) @file_get_contents($root . '/data/kangle/nodewww/webftp/api/index.php');

$fn = '';
$pos = strpos($src, 'function ep_api_merge_json_body(');
if ($pos !== false) {
	$open = strpos($src, '{', $pos);
	if ($open !== false) {
		$depth = 0;
		$len = strlen($src);
		for ($i = $open; $i < $len; ++$i) {
			if ($src[$i] === '{') {
				++$depth;
			}
			else if ($src[$i] === '}') {
				--$depth;
				if ($depth === 0) {
					$fn = substr($src, $pos, $i - $pos + 1);
					break;
				}
			}
		}
	}
}

$pass = 0;
$fail = 0;
function api_body_check($label, $actual, $expected = true)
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

api_body_check('api/index.php 定义 ep_api_merge_json_body()', $fn !== '');
if ($fn === '') {
	printf("\nPHP api_body_limit_test: PASS=%d FAIL=%d\n", $pass, $fail);
	exit(1);
}

eval($fn);

function api_body_call($raw_exists, $raw, $ctype = 'application/json', $length = null)
{
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['CONTENT_TYPE'] = $ctype;
	if ($length === null) {
		unset($_SERVER['CONTENT_LENGTH']);
	}
	else {
		$_SERVER['CONTENT_LENGTH'] = $length;
	}
	$_REQUEST = array('a' => 'cert.apply', 'c' => 'cert');
	$GLOBALS['ep_api_json_body_merged'] = false;
	$had = false;

	if ($raw_exists) {
		$ok = ep_api_merge_json_body($had, $raw);
	}
	else {
		$ok = ep_api_merge_json_body($had);
	}

	return array('ok' => $ok, 'had' => $had, 'request' => $_REQUEST,
		'merged' => !empty($GLOBALS['ep_api_json_body_merged']));
}

$r = api_body_call(true, '{"x":1,"arr":[1,2],"a":"evil","_private":"skip"}');
api_body_check('合法 JSON 正文返回 true', $r['ok']);
api_body_check('合法 JSON 正文标记 had_body=true 与 merged', $r['had'] === true && $r['merged'] === true);
api_body_check('标量参数转为字符串并入 $_REQUEST', isset($r['request']['x']) && $r['request']['x'] === '1');
api_body_check('数组参数 JSON 编码后并入', isset($r['request']['arr']) && $r['request']['arr'] === '[1,2]');
api_body_check('保留键 a 不能被正文覆盖', $r['request']['a'] === 'cert.apply');
api_body_check('下划线前缀键被忽略', !isset($r['request']['_private']));

$r = api_body_call(true, '{bad json');
api_body_check('非法 JSON 拒绝（fail-closed）', $r['ok'] === false && $r['had'] === true);

$r = api_body_call(true, '{"x":1}', 'text/plain');
api_body_check('非 application/json 不读取正文', $r['ok'] === true && $r['had'] === false);

$r = api_body_call(false, null, 'application/json', 2097153);
api_body_check('声明 CONTENT_LENGTH 超限时未读正文即拒绝', $r['ok'] === false);

$big = '{"x":"' . str_repeat('a', 2097153) . '"}';
$r = api_body_call(true, $big);
api_body_check('实际正文超过 2MB 时拒绝', $r['ok'] === false && $r['had'] === true);

printf("\nPHP api_body_limit_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
