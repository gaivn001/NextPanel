<?php
/** 双端 SSO 初始化不得借 GET 清空既有会话。 */
$root = dirname(__DIR__, 2);

if (isset($argv[1]) && $argv[1] === '--child') {
	$side = $argv[2];

	function ep_request_str($key, $default = '', $src = null, $trim = true)
	{
		if ($src === null) {
			$src = $_REQUEST;
		}
		if (!is_array($src) || !isset($src[$key]) || !is_scalar($src[$key])) {
			return $default;
		}
		$value = strval($src[$key]);
		return $trim ? trim($value) : $value;
	}

	function ep_sso_safe_redirect($url)
	{
		return $url;
	}

	function ep_session_start()
	{
		if (session_status() === PHP_SESSION_NONE) {
			session_start();
		}
		return session_status() === PHP_SESSION_ACTIVE;
	}

	require_once $root . '/data/kangle/nodewww/webftp/framework/control.php';
	require_once $root . '/data/kangle/nodewww/webftp/' . $side . '/control/sso.ctl.php';

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_REQUEST = array('url' => 'index.php');
	session_save_path(sys_get_temp_dir());
	$old_id = 'np-sso-' . $side . '-' . getmypid();
	session_id($old_id);
	session_start();
	$_SESSION = array(
		'janbao_role' => array('admin' => 'admin', 'vhost' => 'tenant-a'),
		'keep' => 'yes',
		'sess_key_admin' => 'old-admin-key',
		'sess_key_vhost' => 'old-vhost-key',
	);
	$key = $side === 'admin' ? 'sess_key_admin' : 'sess_key_vhost';
	$other = $side === 'admin' ? 'sess_key_vhost' : 'sess_key_admin';

	register_shutdown_function(function () use ($old_id, $key, $other) {
		$current = isset($_SESSION[$key]) && is_string($_SESSION[$key]) ? $_SESSION[$key] : '';
		$roles = isset($_SESSION['janbao_role']) && is_array($_SESSION['janbao_role']) ? $_SESSION['janbao_role'] : array();
		echo json_encode(array(
			'admin' => isset($roles['admin']) ? $roles['admin'] : null,
			'vhost' => isset($roles['vhost']) ? $roles['vhost'] : null,
			'keep' => isset($_SESSION['keep']) ? $_SESSION['keep'] : null,
			'current_len' => strlen($current),
			'current_changed' => $current !== '' && $current !== ($key === 'sess_key_admin' ? 'old-admin-key' : 'old-vhost-key'),
			'other' => isset($_SESSION[$other]) ? $_SESSION[$other] : null,
			'old_id' => $old_id,
			'new_id' => session_id(),
			'active' => session_status() === PHP_SESSION_ACTIVE,
		));
	});

	$ref = new ReflectionClass('SsoControl');
	$control = $ref->newInstanceWithoutConstructor();
	$control->hello();
	exit(0);
}

function sso_session_request($root, $side)
{
	$command = array(PHP_BINARY, __FILE__, '--child', $side);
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
	$code = proc_close($process);
	$data = json_decode(trim($out), true);
	if (is_array($data)) {
		foreach (array('old_id', 'new_id') as $key) {
			$id = isset($data[$key]) && is_string($data[$key]) ? $data[$key] : '';
			if ($id !== '' && preg_match('/^[A-Za-z0-9,-]+$/D', $id)) {
				@unlink(sys_get_temp_dir() . '/sess_' . $id);
			}
		}
	}
	return array('code' => $code, 'out' => $out, 'err' => $err, 'data' => $data);
}

$pass = 0;
$fail = 0;
function sso_session_check($label, $actual)
{
	global $pass, $fail;
	if ($actual === true) {
		++$pass;
		echo '[PASS] ' . $label . "\n";
	}
	else {
		++$fail;
		echo '[FAIL] ' . $label . "\n";
	}
}

foreach (array('admin', 'vhost') as $side) {
	$result = sso_session_request($root, $side);
	$data = $result['data'];
	$clean = $result['code'] === 0 && $result['err'] === '' && is_array($data);
	$other_expected = $side === 'admin' ? 'old-vhost-key' : 'old-admin-key';
	sso_session_check($side . ' SSO 初始化保留现有角色与会话数据', $clean
		&& $data['admin'] === 'admin' && $data['vhost'] === 'tenant-a' && $data['keep'] === 'yes');
	sso_session_check($side . ' SSO 初始化轮换本端一次性密钥', $clean
		&& $data['current_len'] === 32 && $data['current_changed'] === true);
	sso_session_check($side . ' SSO 初始化保留另一端密钥', $clean && $data['other'] === $other_expected);
	sso_session_check($side . ' SSO 初始化仍轮换会话 ID', $clean
		&& $data['active'] === true && $data['new_id'] !== '' && $data['new_id'] !== $data['old_id']);
	if (!$clean) {
		echo '  rc=' . $result['code'] . ' output=' . str_replace("\n", '\\n', $result['out'] . $result['err']) . "\n";
	}
}

printf("\nPHP sso_session_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
