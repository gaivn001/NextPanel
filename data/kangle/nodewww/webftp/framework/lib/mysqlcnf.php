<?php
/**
 * MySQL 客户端凭据文件（无框架依赖，便于离线单测）。
 *
 * mysql/mysqldump 的 -p 会进入 sh -c 与客户端 argv，同机其它租户可经
 * /proc/<pid>/cmdline 读取。这里改为面板预写最小权限 option file，命令行只传
 * --defaults-extra-file=<路径>。目录由面板账号持有且其它用户不可写，文件 0600；
 * 站点任务再把文件 chown 到该站点 uid，root 任务保持面板账号所有。
 */

/**
 * 将口令编码为 MySQL option file 的双引号值。
 * 控制字符（尤其 CR/LF）可注入新的配置段或选项，直接拒绝而不是静默改写口令。
 *
 * @param mixed $password
 * @return string|false
 */
function ep_mysql_cnf_quote($password)
{
	if (!is_scalar($password)) {
		return false;
	}

	$password = strval($password);

	if ($password === '' || preg_match('/[\x00-\x1f\x7f]/', $password)) {
		return false;
	}

	return '"' . str_replace(array('\\', '"'), array('\\\\', '\\"'), $password) . '"';
}

/**
 * 原子写入一个 0600 的 MySQL client option file，返回其绝对路径。
 *
 * @param mixed    $dir      专用目录；必须绝对、规范化、无软链且其它用户不可写
 * @param mixed    $name     单段文件名（调用方通常用站点名哈希）
 * @param mixed    $password 数据库口令
 * @param int|null $uid      需要读取文件的站点 uid；root/system 任务传 null
 * @return string|false
 */
function ep_mysql_write_client_cnf($dir, $name, $password, $uid = null)
{
	$quoted = ep_mysql_cnf_quote($password);

	if ($quoted === false || !is_string($dir) || !is_string($name)) {
		return false;
	}

	$dir = rtrim($dir, '/');

	if ($dir === '' || $dir[0] !== '/' || strpos($dir, "\0") !== false
		|| preg_match('#(^|/)\.\.(/|$)#', $dir)
		|| !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,80}$/', $name)
		|| strpos($name, '..') !== false) {
		return false;
	}

	if (!is_dir($dir)) {
		/* 先验证父路径，再创建末级目录；否则父路径软链会让 root 在拒绝前
		 * 就向其它位置写入一个空目录。专用目录只创建一层，不递归建父目录。 */
		$parent = dirname($dir);
		$real_parent = realpath($parent);
		$parent_mode = $real_parent === false ? false : @fileperms($real_parent);

		if ($real_parent === false || $real_parent !== $parent || !is_dir($real_parent)
			|| $parent_mode === false || ($parent_mode & 0022) !== 0) {
			return false;
		}

		if (!@mkdir($dir, 0711)) {
			return false;
		}
	}

	clearstatcache(true, $dir);
	$real_dir = realpath($dir);

	// 路径里任何一级软链都会改变 realpath；专用目录不允许经软链重定向。
	if ($real_dir === false || $real_dir !== $dir || !is_dir($real_dir)) {
		return false;
	}

	$dir_mode = @fileperms($real_dir);

	if ($dir_mode === false || ($dir_mode & 0022) !== 0) {
		return false;
	}

	if (function_exists('posix_geteuid')) {
		$euid = posix_geteuid();
		$owner = @fileowner($real_dir);

		if ($owner === false || $owner !== $euid) {
			return false;
		}
	}

	// 0711：站点进程可按已知路径读取自己的 0600 文件，但不能列出或改写目录。
	if (!@chmod($real_dir, 0711)) {
		return false;
	}

	if ($uid !== null) {
		$uid = is_numeric($uid) ? intval($uid) : 0;

		if ($uid < 0 || !function_exists('chown')) {
			return false;
		}
	}

	try {
		$random = bin2hex(random_bytes(8));
	}
	catch (Exception $e) {
		$random = str_replace('.', '', uniqid('', true));
	}

	$tmp = $real_dir . '/.' . $name . '.' . $random . '.tmp';
	$old_umask = umask(0077);
	$fp = @fopen($tmp, 'xb');
	umask($old_umask);

	if ($fp === false) {
		return false;
	}

	$content = "[client]\npassword=" . $quoted . "\n";
	$length = strlen($content);
	$written = 0;
	$ok = true;

	while ($written < $length) {
		$n = @fwrite($fp, substr($content, $written));

		if ($n === false || $n === 0) {
			$ok = false;
			break;
		}

		$written += $n;
	}

	if (!@fflush($fp)) {
		$ok = false;
	}

	if (!@fclose($fp)) {
		$ok = false;
	}

	if ($ok && !@chmod($tmp, 0600)) {
		$ok = false;
	}

	if ($ok && $uid !== null && !@chown($tmp, $uid)) {
		$ok = false;
	}

	// rename 不跟随目标软链；目标若被预置成链接，只会被替换而不会写到链接外。
	if ($ok && !@rename($tmp, $real_dir . '/' . $name)) {
		$ok = false;
	}

	if (!$ok) {
		@unlink($tmp);
		return false;
	}

	$file = $real_dir . '/' . $name;
	clearstatcache(true, $file);
	$mode = @fileperms($file);

	if (is_link($file) || !is_file($file) || $mode === false || ($mode & 0777) !== 0600) {
		@unlink($file);
		return false;
	}

	if ($uid !== null && function_exists('fileowner') && @fileowner($file) !== $uid) {
		@unlink($file);
		return false;
	}

	return $file;
}
