<?php
/**
 * FTP 端口归一化与恢复连接复用回归（可靠性 / PHP 8 兼容）。
 *
 * 背景：
 *   1. setting 表读出的 ftp_port 是字符串（可为空串/非法值），直接传给
 *      ftp_connect() 的 int 形参在 PHP 8 会抛 TypeError；备份/恢复/连通测试
 *      入口必须先经 ep_ftp_normalize_port() 收敛到 1..65535，缺省回落 21。
 *   2. restore.api::getFtpCon() 原先缓存连接，但各处 ftp_close() 后未清空
 *      属性，下一轮 getFtpCon() 会把已关闭资源当成有效连接返回，PHP 8 下
 *      ftp_chdir()/ftp_get() 直接报「supplied resource is not a valid FTP Stream」；
 *      分卷下载循环第一次关闭后第二次必崩，远程恢复实际不可用。
 *   3. 备份/恢复端 ftp_connect() 未传超时，默认可达 90s 阻塞 FPM worker。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';
$runtime = (string) @file_get_contents($web . '/framework/runtime.php');
$backupApi = (string) @file_get_contents($web . '/framework/api/backup.api.php');
$restoreApi = (string) @file_get_contents($web . '/framework/api/restore.api.php');
$backupCtl = (string) @file_get_contents($web . '/admin/control/backup.ctl.php');

$pass = 0;
$fail = 0;
function ftp_port_check($label, $actual, $expected = true)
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

/* 从 runtime.php 提取真实函数体执行，避免测试复制一份实现造成失真。 */
$fn = '';
$start = strpos($runtime, 'function ep_ftp_normalize_port(');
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

ftp_port_check('runtime 定义 ep_ftp_normalize_port()', $fn !== '');
if ($fn !== '') {
	eval($fn);
	ftp_port_check('空端口回落 21', ep_ftp_normalize_port(''), 21);
	ftp_port_check('非数字端口回落 21', ep_ftp_normalize_port('abc'), 21);
	ftp_port_check('0 端口回落 21', ep_ftp_normalize_port('0'), 21);
	ftp_port_check('负端口回落 21', ep_ftp_normalize_port('-5'), 21);
	ftp_port_check('超上界回落 21', ep_ftp_normalize_port('65536'), 21);
	ftp_port_check('合法端口原样返回 int', ep_ftp_normalize_port('2121'), 2121);
	ftp_port_check('前后空白可接受', ep_ftp_normalize_port(' 21 '), 21);
	ftp_port_check('边界 65535 保留', ep_ftp_normalize_port(65535), 65535);
	ftp_port_check('自定义缺省端口 22', ep_ftp_normalize_port('', 22), 22);
	ftp_port_check('非标量输入回落缺省', ep_ftp_normalize_port(array('21')), 21);
}

/* FTP 连接句柄在 PHP 7.4 是 resource、PHP 8.1+ 是 FTP\Connection 对象；
 * 只写 is_resource() 会在 PHP 8 上把成功连接误判为无效（每次重连、关闭时漏关）。 */
$conn_fn = '';
$cstart = strpos($runtime, 'function ep_ftp_connection_valid(');
if ($cstart !== false) {
	$copen = strpos($runtime, '{', $cstart);
	if ($copen !== false) {
		$cdepth = 0;
		$clen = strlen($runtime);
		for ($i = $copen; $i < $clen; ++$i) {
			if ($runtime[$i] === '{') {
				++$cdepth;
			}
			else if ($runtime[$i] === '}') {
				--$cdepth;
				if ($cdepth === 0) {
					$conn_fn = substr($runtime, $cstart, $i - $cstart + 1);
					break;
				}
			}
		}
	}
}
ftp_port_check('runtime 定义 ep_ftp_connection_valid()', $conn_fn !== '');
if ($conn_fn !== '') {
	eval($conn_fn);
	$fp = fopen('php://memory', 'r');
	ftp_port_check('有效 resource 句柄判定有效', ep_ftp_connection_valid($fp), true);
	fclose($fp);
	ftp_port_check('已关闭 resource 判定无效', ep_ftp_connection_valid($fp), false);
	ftp_port_check('非连接值判定无效',
		ep_ftp_connection_valid(new stdClass()) === false
		&& ep_ftp_connection_valid(null) === false
		&& ep_ftp_connection_valid(false) === false
		&& ep_ftp_connection_valid('x') === false, true);
	ftp_port_check('helper 兼容 PHP 8.1+ FTP\\Connection 对象',
		strpos($conn_fn, 'FTP\\Connection') !== false);
}

ftp_port_check('backup.api FTP 端口经归一化',
	strpos($backupApi, "ep_ftp_normalize_port(\$this->setting['ftp_port'])") !== false);
ftp_port_check('restore.api FTP 端口经归一化',
	strpos($restoreApi, "ep_ftp_normalize_port(\$this->setting['ftp_port'])") !== false);
ftp_port_check('backup.ctl testFtp 端口经归一化',
	strpos($backupCtl, "ep_ftp_normalize_port(ep_request_str('port'))") !== false);

ftp_port_check('backup.api ftp_connect 带 15s 超时',
	preg_match('/ftp_connect\([^;]*,\s*15\s*\)/', $backupApi) === 1);
ftp_port_check('restore.api ftp_connect 带 15s 超时',
	preg_match('/ftp_connect\([^;]*,\s*15\s*\)/', $restoreApi) === 1);

ftp_port_check('restore.api getFtpCon 仅在句柄仍有效时复用',
	strpos($restoreApi, 'ep_ftp_connection_valid($this->ftpconnect)') !== false);
ftp_port_check('restore.api 统一经 closeFtp 关闭并清空缓存',
	strpos($restoreApi, 'private function closeFtp(') !== false
	&& strpos($restoreApi, 'ep_ftp_connection_valid($ftpcon)') !== false
	&& substr_count($restoreApi, '$this->closeFtp(') >= 3
	&& substr_count($restoreApi, 'ftp_close(') === 1);
ftp_port_check('restore.api getFtpCon 校验 FTP 凭据非空',
	strpos($restoreApi, 'not ftp connect parameter') !== false);
ftp_port_check('restore.api getFtpCon 启用被动模式',
	strpos($restoreApi, 'ftp_pasv($ftpcon, true)') !== false);

printf("\nPHP ftp_port_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
