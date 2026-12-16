<?php
/** ACME 管理 alertGo() 的 JavaScript/HTML 输出边界回归。 */
$root = dirname(__DIR__, 2);

if (isset($argv[1]) && $argv[1] === '--child') {
	function needRole($role) {}
	function ep_json_for_script($value)
	{
		$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
			$flags |= JSON_INVALID_UTF8_SUBSTITUTE;
		}
		$json = json_encode($value, $flags);
		return $json === false ? 'null' : $json;
	}
	require_once $root . '/data/kangle/nodewww/webftp/framework/control.php';
	require_once $root . '/data/kangle/nodewww/webftp/admin/control/acmessl.ctl.php';
	$ref = new ReflectionClass('AcmesslControl');
	$control = $ref->newInstanceWithoutConstructor();
	$method = new ReflectionMethod('AcmesslControl', 'alertGo');
	$method->setAccessible(true);
	$method->invoke($control, base64_decode($argv[2], true), base64_decode($argv[3], true));
	exit(0);
}

function acme_output_request($root, $msg, $goto)
{
	$command = array(PHP_BINARY, __FILE__, '--child', base64_encode($msg), base64_encode($goto));
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$process = proc_open($command, $spec, $pipes);
	if (!is_resource($process)) {
		return array('code' => 1, 'out' => '', 'err' => 'cannot start child');
	}
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	return array('code' => proc_close($process), 'out' => $out, 'err' => $err);
}

$pass = 0;
$fail = 0;
function acme_output_check($label, $actual, $result)
{
	global $pass, $fail;
	$ok = $actual === true && $result['code'] === 0 && $result['err'] === '';
	if ($ok) {
		++$pass;
		echo '[PASS] ' . $label . "\n";
	}
	else {
		++$fail;
		echo '[FAIL] ' . $label . "\n  rc=" . $result['code']
			. ' output=' . str_replace("\n", '\\n', $result['out'] . $result['err']) . "\n";
	}
}

$message = "bad\\';</script><script>alert(1)</script>";
$back = acme_output_request($root, $message, 'back');
acme_output_check('错误消息不能闭合并新增 script 块', substr_count($back['out'], '<script>') === 1
	&& substr_count($back['out'], '</script>') === 1
	&& strpos($back['out'], '</script><script>') === false, $back);
acme_output_check('错误消息中的标签与引号按 JS 字符串编码', strpos($back['out'], '\\u003C') !== false
	&& strpos($back['out'], '\\u0027') !== false
	&& strpos($back['out'], 'bad\\') !== false, $back);

$jump = acme_output_request($root, 'ok', "x';alert(1);//</script>");
acme_output_check('跳转地址同样不能逃逸内联脚本', substr_count($jump['out'], '<script>') === 1
	&& substr_count($jump['out'], '</script>') === 1
	&& strpos($jump['out'], "x';alert(1);") === false, $jump);

$normal = acme_output_request($root, 'Saved', '?c=acmessl&a=index');
acme_output_check('普通提示与跳转语义保留', strpos($normal['out'], 'Saved') !== false
	&& strpos($normal['out'], 'acmessl') !== false && strpos($normal['out'], 'index') !== false
	&& strpos($normal['out'], 'location.href=') !== false, $normal);

printf("\nPHP acme_output_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
