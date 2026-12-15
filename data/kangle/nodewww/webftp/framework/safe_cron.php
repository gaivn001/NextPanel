<?php
/**
 * cron 公网 URL 取回器：每次执行重新解析、校验并在同一进程内钉住目标。
 * 仅由 CronAPI 生成命令调用；禁止内网、代理、重定向与非 HTTP(S) 协议。
 */
require_once __DIR__ . '/lib/httpclient.php';

/**
 * @param mixed  $url
 * @param string $curl 测试可注入伪客户端；生产始终使用 /usr/bin/curl
 * @return int 进程退出码
 */
function ep_safe_cron_fetch($url, $curl = null)
{
	$result = ep_safe_http_request($url, false, $curl);

	if ($result['body'] !== '') {
		echo $result['body'];
	}

	if ($result['error'] !== '') {
		fwrite(STDERR, $result['error']);

		if (substr($result['error'], -1) !== "\n") {
			fwrite(STDERR, "\n");
		}
	}

	return $result['code'];
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME'])
	&& realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
	exit(ep_safe_cron_fetch(isset($argv[1]) ? $argv[1] : ''));
}
