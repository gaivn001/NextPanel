<?php
/**
 * NP-08（可选，默认关闭）：独立 phpXX-fpm 容器的请求级 open_basedir 收紧。
 *
 * 背景：kangle 的 per-site ini（/vhs/kangle/phpini/php-<vhost>.ini）依赖
 * cmd: 模式下的 pre_event + PHPRC，仅对主容器内置 php74 生效；add_php.sh 注册的
 * 远程 <server> 模式没有等价通道，因此 phpXX 站点之间可互相读写 /home/ftp，
 * 也可读取同容器共享 /tmp 下其它站点的 session 文件（同为 www-data）。
 *
 * 机制：本文件经 auto_prepend_file 在每个请求最前面执行，用 FastCGI 传入的
 * DOCUMENT_ROOT 推导站点根，核验 SCRIPT_FILENAME 确实位于该站点，再用
 * ini_set('open_basedir', "<站点根>:/tmp") 收紧。主脚本边界必须显式校验：
 * FPM 可在 prepend 前选定主脚本，单靠 open_basedir 不足以阻止站外主脚本执行。
 * PHP 允许运行时收紧 open_basedir，放宽会被拒绝（已实测）。
 *
 * 只有在容器环境变量 NP_PHP_BASEDIR_ISOLATE 显式为假（0/false/no/off）时才跳过；
 * 默认开启（与内置 php74 站点长期生效的 open_basedir 对齐）。若站点依赖 include
 * 站点根之外的共享文件，请在 .env 设 0 关闭后再重建容器。
 */

/**
 * 从 DOCUMENT_ROOT 推导站点根。
 * 默认托管目录为 <doc_root>/wwwroot（见 cert.ctl 的 doc_root + subdir 约定），
 * 这里向上还原一级站点根，与内置 php74 的 doc_root:/tmp 口径一致；
 * 异常输入一律返回空串；请求入口必须据此失败关闭，不能在无隔离状态继续执行。
 */
function np_isolate_site_root($docRoot)
{
	// 数组/对象直接 (string) 会触发 Array to string conversion 告警；
	// 这类输入只可能来自异常 FastCGI 参数，拒绝即可。
	if (!is_scalar($docRoot)) {
		return '';
	}

	$raw = (string) $docRoot;

	if ($raw === '' || $raw[0] !== '/') {
		return '';
	}

	// 控制字符 / 换行 / 冒号（ini 多值分隔符）与路径穿越一律拒绝。
	// 必须在 trim 之前检查：trim 的默认字符表包含 NUL，结尾 NUL 会被
	// 静默去掉，导致校验看到的是「干净」路径。
	if (strpos($raw, "\0") !== false || preg_match('/[\x00-\x1F\x7F:]/', $raw)) {
		return '';
	}

	$doc = trim($raw);

	if ($doc === '') {
		return '';
	}

	if (preg_match('#(^|/)\.\.(/|$)#', $doc)) {
		return '';
	}

	$root = rtrim($doc, '/');

	if ($root === '') {
		return '';
	}

	/* 站点根 = /home/ftp/<首字母>/<站点名>（vhostProduct::getDocRoot 规则），
	 * 与内置 php74 强制的 doc_root:/tmp 完全一致；不依赖 subdir 是否叫 wwwroot。 */
	if (preg_match('#^(/home/ftp/[^/]+/[^/]+)(/|$)#', $root, $m)) {
		return $m[1];
	}

	/* 非默认前缀时退回：去掉默认子目录 wwwroot 后即为站点根。 */
	$suffix = '/wwwroot';

	if (strlen($root) > strlen($suffix) && substr($root, -strlen($suffix)) === $suffix) {
		$root = substr($root, 0, -strlen($suffix));
	}

	/* 退化到 FTP 根或仅一级目录时不做限制：避免把整个宿主站点目录当成单站点放行。 */
	if ($root === '' || preg_match('#^/home/ftp(/[^/]+)?$#', $root)) {
		return '';
	}

	return ($root[0] === '/') ? $root : '';
}

$np_flag = getenv('NP_PHP_BASEDIR_ISOLATE');
$np_disabled = ($np_flag !== false && in_array(strtolower(trim($np_flag)), array('0', 'false', 'no', 'off'), true));

if (PHP_SAPI === 'fpm-fcgi' || PHP_SAPI === 'cgi-fcgi') {
	if (!$np_disabled && (string) ini_get('open_basedir') === '') {
		$site = np_isolate_site_root(isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '');
		$site_real = $site === '' ? false : realpath($site);
		$script = isset($_SERVER['SCRIPT_FILENAME']) ? $_SERVER['SCRIPT_FILENAME'] : '';
		$script_real = is_scalar($script) ? realpath((string) $script) : false;
		$script_ok = $site_real !== false && $script_real !== false
			&& strpos($script_real, rtrim($site_real, '/') . '/') === 0;

		/* 站点根无法安全推导、主脚本越界或收紧失败时，继续执行就是 fail-open。
		 * realpath 同时消除穿越与符号链接歧义；含冒号的合法子目录也在此拒绝。 */
		if (!$script_ok || @ini_set('open_basedir', $site . ':/tmp') === false) {
			http_response_code(403);
			exit('Forbidden');
		}
	}
}
