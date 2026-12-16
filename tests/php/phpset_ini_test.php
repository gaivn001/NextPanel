<?php
/**
 * phpset.ctl.php 读取站点 php.ini 当前值时，把配置键直接拼进正则：
 *   preg_match("/$name = (.*)/", ...)
 * 未做 preg_quote。键里的 "." 会变成通配、"+" 会变成量词，导致：
 *   - opcache.enable 误匹配 opcacheXenable
 *   - a+b 误匹配 ab / aab
 * 从而把错误行的值写回面板「当前配置」。本探针锁定字面匹配行为。
 */
$root = dirname(__DIR__, 2);
require_once $root . '/data/kangle/nodewww/webftp/framework/lib/phpini.lib.php';

$pass = 0;
$fail = 0;

function check($label, $expected, $actual)
{
	global $pass, $fail;
	if ($actual === $expected) {
		$pass++;
		echo "PASS: $label\n";
	} else {
		$fail++;
		echo "FAIL: $label (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
	}
}

// 1. 含 "+" 的键必须按字面匹配，不能退化为量词匹配 ab=2
$data = "a+b = 1\nab = 2\naab = 3\n";
check('literal plus key matches its own line', '1', np_ini_match_value($data, 'a+b'));

// 2. 含 "." 的键必须按字面匹配，不能把 "." 当通配误中诱饵行（诱饵在前）
$data = "opcacheXenable = Evil\nopcache.enable = On\n";
check('dot key does not match decoy', 'On', np_ini_match_value($data, 'opcache.enable'));

// 3. 常规键：等号两侧有空格
$data = "memory_limit = 128M\npost_max_size = 100M\n";
check('normal spaced key', '128M', np_ini_match_value($data, 'memory_limit'));
check('normal spaced key 2', '100M', np_ini_match_value($data, 'post_max_size'));

// 4. 常规键：等号两侧无空格
$data = "upload_max_filesize=64M\n";
check('normal no-space key', '64M', np_ini_match_value($data, 'upload_max_filesize'));

// 5. 只取当前行的值，不跨到下一行
$data = "max_execution_time = 30\nmemory_limit = 128M\n";
check('value does not leak across lines', '30', np_ini_match_value($data, 'max_execution_time'));

// 6. 不存在的键返回 null
check('absent key returns null', null, np_ini_match_value("x = 1\n", 'absent'));

echo "\nphpset_ini: PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
