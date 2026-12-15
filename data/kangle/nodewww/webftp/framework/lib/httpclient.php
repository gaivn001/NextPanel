<?php
/** 公网 HTTP(S) 客户端：解析、校验和连接共用同一次 IP 结果。 */
require_once __DIR__ . '/urlguard.php';

/**
 * @param mixed       $url
 * @param bool        $https_only 应用元数据/软件包等完整性敏感请求传 true
 * @param string|null $curl       测试可注入伪客户端，生产使用系统绝对路径
 * @param array|null  $resolved_ips 仅供离线测试注入解析结果
 * @param array       $options      可选 method/body/headers/timeout；POST 正文走 stdin
 * @return array code/body/error；code=2 表示在启动客户端前拒绝
 */
function ep_safe_http_request($url, $https_only = false, $curl = null, $resolved_ips = null, $options = array())
{
	if ($https_only && (!is_string($url) || strtolower(strval(parse_url($url, PHP_URL_SCHEME))) !== 'https')) {
		return array('code' => 2, 'body' => '', 'error' => 'refused: HTTPS is required');
	}

	$target = ep_http_target($url, true, $resolved_ips);

	if ($curl === null) {
		$curl = DIRECTORY_SEPARATOR === '\\' ? 'C:\\Windows\\System32\\curl.exe' : '/usr/bin/curl';
	}

	if ($target === false || !is_string($curl) || $curl === '' || !preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $curl)) {
		return array('code' => 2, 'body' => '', 'error' => 'refused: URL must resolve only to public HTTP(S) addresses');
	}

	$method = 'GET';
	$body = null;
	$headers = array();
	$timeout = 300;

	if (!is_array($options)) {
		return array('code' => 2, 'body' => '', 'error' => 'refused: invalid request options');
	}

	if (isset($options['method'])) {
		$method = is_string($options['method']) ? strtoupper($options['method']) : '';
	}

	if (!in_array($method, array('GET', 'POST'), true)) {
		return array('code' => 2, 'body' => '', 'error' => 'refused: unsupported HTTP method');
	}

	if (array_key_exists('body', $options)) {
		if (!is_string($options['body'])) {
			return array('code' => 2, 'body' => '', 'error' => 'refused: invalid request body');
		}
		$body = $options['body'];
	}

	if (isset($options['headers'])) {
		if (!is_array($options['headers'])) {
			return array('code' => 2, 'body' => '', 'error' => 'refused: invalid request headers');
		}
		foreach ($options['headers'] as $header) {
			if (!is_string($header) || preg_match('/[\r\n\0]/', $header)) {
				return array('code' => 2, 'body' => '', 'error' => 'refused: invalid request header');
			}
			$headers[] = $header;
		}
	}

	if (isset($options['timeout'])) {
		if (!is_numeric($options['timeout']) || intval($options['timeout']) < 1 || intval($options['timeout']) > 300) {
			return array('code' => 2, 'body' => '', 'error' => 'refused: invalid timeout');
		}
		$timeout = intval($options['timeout']);
	}

	$protocols = $https_only ? '=https' : '=http,https';
	$command = array(
		$curl,
		'--fail', '--silent', '--show-error',
		'--proto', $protocols, '--proto-redir', $protocols,
		'--noproxy', '*',
		'--max-redirs', '0',
		'--connect-timeout', strval(min(10, $timeout)),
		'--max-time', strval($timeout),
	);

	if ($method !== 'GET') {
		$command[] = '--request';
		$command[] = $method;
	}

	foreach ($headers as $header) {
		$command[] = '--header';
		$command[] = $header;
	}

	if ($body !== null) {
		$command[] = '--data-binary';
		$command[] = '@-';
	}

	$command[] = '--resolve';
	$command[] = $target['resolve'];
	$command[] = '--';
	$command[] = $target['url'];
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$process = @proc_open($command, $spec, $pipes);

	if (!is_resource($process)) {
		return array('code' => 1, 'body' => '', 'error' => 'fetch failed: cannot start curl');
	}

	$write_ok = true;

	if ($body !== null) {
		$written = 0;
		$length = strlen($body);
		while ($written < $length) {
			$n = @fwrite($pipes[0], substr($body, $written));
			if ($n === false || $n === 0) {
				$write_ok = false;
				break;
			}
			$written += $n;
		}
	}

	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$code = proc_close($process);
	if (!$write_ok) {
		return array('code' => 1, 'body' => '', 'error' => 'fetch failed: cannot send request body');
	}
	return array('code' => intval($code), 'body' => $out, 'error' => $err);
}
