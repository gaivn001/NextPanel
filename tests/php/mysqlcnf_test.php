<?php
/**
 * tests/php/mysqlcnf_test.php —— MySQL option file 与 WHM 命令行门禁。
 * 零框架依赖；运行：php tests/php/mysqlcnf_test.php
 */
$root = dirname(__DIR__, 2);
require_once $root . '/data/kangle/nodewww/webftp/framework/lib/mysqlcnf.php';

$pass = 0;
$fail = 0;

function cnf_check($label, $actual, $expected)
{
	global $pass, $fail;

	if ($actual === $expected) {
		$pass++;
		printf("[PASS] %s\n", $label);
	}
	else {
		$fail++;
		printf("[FAIL] %s\n  expected: %s\n  actual:   %s\n",
			$label, var_export($expected, true), var_export($actual, true));
	}
}

$base = sys_get_temp_dir() . '/ep_mysqlcnf_' . bin2hex(random_bytes(6));
mkdir($base, 0700, true);
$dir = $base . '/dbcnf';
$uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
$password = 'p@ss "quoted" \\slash # ; = ok';
$file = ep_mysql_write_client_cnf($dir, 'site-local.cnf', $password, $uid);

cnf_check('合法口令生成绝对路径', $file, $dir . '/site-local.cnf');
cnf_check('双引号、反斜杠与注释字符正确转义', @file_get_contents($file),
	"[client]\npassword=\"p@ss \\\"quoted\\\" \\\\slash # ; = ok\"\n");
clearstatcache(true, $file);
cnf_check('凭据文件权限严格为 0600', fileperms($file) & 0777, 0600);
cnf_check('专用目录为 0711（可穿越不可列出）', fileperms($dir) & 0777, 0711);

if ($uid !== null) {
	cnf_check('站点凭据文件授权给指定 uid', fileowner($file), $uid);
}

/* 同名重写采用临时文件 + rename，不能留下临时凭据或半截内容。 */
$file2 = ep_mysql_write_client_cnf($dir, 'site-local.cnf', 'new-password', $uid);
cnf_check('同名重写成功', $file2, $file);
cnf_check('同名重写内容完整', file_get_contents($file), "[client]\npassword=\"new-password\"\n");
cnf_check('重写不遗留临时凭据', count(glob($dir . '/.*.tmp')), 0);

/* 目标被预置成软链时，rename 只替换链接本身，绝不能覆写链接指向的文件。 */
$victim = $base . '/victim.txt';
file_put_contents($victim, 'unchanged');
symlink($victim, $dir . '/linked.cnf');
$linked = ep_mysql_write_client_cnf($dir, 'linked.cnf', 'safe', $uid);
cnf_check('预置软链被安全替换', is_link($dir . '/linked.cnf'), false);
cnf_check('软链指向的文件不被覆写', file_get_contents($victim), 'unchanged');
cnf_check('替换后内容来自本次写入', file_get_contents($linked), "[client]\npassword=\"safe\"\n");

foreach (array("bad\npassword", "bad\rpassword", "bad\0password", '', array('x')) as $bad_password) {
	cnf_check('空值/数组/控制字符口令被拒绝: ' . rawurlencode(serialize($bad_password)),
		ep_mysql_write_client_cnf($dir, 'rejected.cnf', $bad_password, $uid), false);
}
cnf_check('被拒绝的口令不生成配置', file_exists($dir . '/rejected.cnf'), false);

foreach (array('../escape', '/absolute', 'a/b', 'a..b', '', 'bad name') as $bad_name) {
	cnf_check('非法单段文件名被拒绝: ' . rawurlencode($bad_name),
		ep_mysql_write_client_cnf($dir, $bad_name, 'safe', $uid), false);
}

/* 目录软链与可写目录都不能作为 root 写凭据的落点。 */
mkdir($base . '/real', 0700);
symlink($base . '/real', $base . '/linked-dir');
cnf_check('目录软链被拒绝', ep_mysql_write_client_cnf($base . '/linked-dir', 'x.cnf', 'safe', $uid), false);
cnf_check('目录软链目标未写入', file_exists($base . '/real/x.cnf'), false);
mkdir($base . '/parent-real', 0700);
symlink($base . '/parent-real', $base . '/parent-link');
cnf_check('经软链父目录创建子目录被拒绝',
	ep_mysql_write_client_cnf($base . '/parent-link/new-child', 'x.cnf', 'safe', $uid), false);
cnf_check('拒绝后软链目标连空目录也不生成', file_exists($base . '/parent-real/new-child'), false);
mkdir($base . '/writable', 0777);
chmod($base . '/writable', 0777);
cnf_check('其它用户可写目录被拒绝', ep_mysql_write_client_cnf($base . '/writable', 'x.cnf', 'safe', $uid), false);
cnf_check('穿越目录被拒绝', ep_mysql_write_client_cnf($base . '/../' . basename($base), 'x.cnf', 'safe', $uid), false);

/* WHM 中所有 mysql/mysqldump 命令必须第一选项就是 defaults-extra-file，
 * 不允许任何 -p${url:...} 把口令带回 sh/客户端 argv。 */
$xml = simplexml_load_file($root . '/data/kangle/webadmin/shell.whm');
$mysql_commands = array();
$download_commands = array();

foreach ($xml->extend as $extend) {
	foreach ($extend->commands as $commands) {
		foreach ($commands->command as $command) {
			$text = strval($command);

			if (preg_match('#/bin/(?:mysql|mysqldump)#', $text)) {
				$mysql_commands[] = $text;
			}

			if (strpos($text, '/bin/curl') !== false) {
				$download_commands[] = $text;
			}
		}
	}
}

cnf_check('七条 MySQL/Mysqldump 命令全部纳管', count($mysql_commands), 7);

foreach ($mysql_commands as $i => $command) {
	cnf_check('MySQL 命令 ' . ($i + 1) . ' 不再把口令放进 argv',
		strpos($command, '${url:passwd}') === false && strpos($command, '${url:repasswd}') === false, true);
	cnf_check('MySQL 命令 ' . ($i + 1) . ' 的 defaults-extra-file 是第一选项',
		strpos($command, '${exe} --defaults-extra-file=') !== false, true);
}

cnf_check('站点下载与迁移两条命令均使用 curl', count($download_commands), 2);

foreach ($download_commands as $i => $command) {
	cnf_check('下载命令 ' . ($i + 1) . ' 钉住已解析 IP', strpos($command, "--resolve '\${url:resolve}'") !== false, true);
	cnf_check('下载命令 ' . ($i + 1) . ' 禁止协议切换、代理接管与重定向',
		strpos($command, "--proto '=http,https'") !== false
		&& strpos($command, "--noproxy '*'") !== false && strpos($command, '--max-redirs 0') !== false, true);
}

/* 面板侧备份/恢复的 Windows 分支也不能把数据库口令写回 -p argv。
 * MYSQL_PWD 是 MySQL 客户端跨平台支持的入口，PHP putenv 同样支持 Windows。 */
foreach (array('backup.api.php', 'restore.api.php') as $api_name) {
	$api_src = file_get_contents($root . '/data/kangle/nodewww/webftp/framework/api/' . $api_name);
	cnf_check($api_name . ' 不再拼接口令到 -p argv',
		strpos($api_src, "escapeshellarg(\$this->db_passwd)") === false
		&& strpos($api_src, "'-p' . \$this->db_passwd") === false, true);
	cnf_check($api_name . ' 全平台通过 MYSQL_PWD 传递口令',
		preg_match('/private function mysqlEnv\(\)\s*\{\s*(?:(?!if \(\$this->os).)*@putenv\(\'MYSQL_PWD=\' \. \$this->db_passwd\);/s', $api_src) === 1, true);
	cnf_check($api_name . ' 析构时全平台清理 MYSQL_PWD',
		preg_match('/if \(\$this->os != \'win\'\)\s*\{\s*@putenv\(\'MYSQL_PWD\'\);/s', $api_src) === 0
		&& strpos($api_src, "@putenv('MYSQL_PWD');") !== false, true);
}

$files = array_merge(glob($dir . '/*'), glob($dir . '/.*.tmp'));

foreach ($files as $item) {
	if (is_file($item) || is_link($item)) {
		@unlink($item);
	}
}
@rmdir($dir);
@unlink($victim);
@rmdir($base . '/real');
@unlink($base . '/linked-dir');
@unlink($base . '/parent-link');
@rmdir($base . '/parent-real');
@rmdir($base . '/writable');
@rmdir($base);

printf("\n----------------------------------------------\n");
printf("PHP mysqlcnf_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
