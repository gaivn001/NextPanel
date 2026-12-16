<?php
/**
 * ACME 失败节流计数并发丢更新回归（高并发 + 安全）。
 *
 * AcmethrottleAPI::recordFail() 旧实现是「SELECT 当前计数 → PHP 计算 +1 →
 * UPDATE 写回」的自动提交序列，没有任何事务/写锁：两个并发失败请求读到同一
 * fail_count 后各自写回 +1，最终只增加 1，连续失败 3 次触发节流的语义被并发
 * 绕过。现改为 BEGIN IMMEDIATE 事务内读改写，等待写锁期间保持 busy_timeout。
 *
 * 本测试用确定性交错复现丢更新：
 *   1. 父进程用独立连接 BEGIN IMMEDIATE 持有写锁；
 *   2. 子进程调用 recordFail()（旧实现会先 SELECT 读到 count=1，然后阻塞在
 *      UPDATE；新实现在 BEGIN IMMEDIATE 处阻塞）；
 *   3. 父进程等子进程就绪后更新 count 为 2 并提交；
 *   4. 旧实现子进程用陈旧快照写回 2（最终 2 = 丢更新）；新实现子进程在提交后
 *      才读取，写回 3。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

if (isset($argv[1]) && $argv[1] === '--child') {
	$dir = $argv[2];
	function audit($module, $action, $target, $result, $detail = array())
	{
		return true;
	}
	require_once $web . '/framework/api.php';
	require_once $web . '/framework/api/acmethrottle.api.php';
	$GLOBALS['safe_dir'] = $dir;
	@touch($dir . '/child_ready');
	$api = new AcmethrottleApi();
	$ok = $api->recordFail('race.example.com', 'boom', 'xinnet', 'letsencrypt');
	exit($ok ? 0 : 1);
}

$pass = 0;
$fail = 0;
function acme_race_check($label, $actual, $expected = true)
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

$dir = sys_get_temp_dir() . '/np-acmerace-' . getmypid() . '-' . substr(md5(uniqid('', true)), 0, 8);
@mkdir($dir, 0700, true);
$db = $dir . '/vhs.db';
$seed = new PDO('sqlite:' . $db);
$seed->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$seed->exec('CREATE TABLE acme_order_guard (domain TEXT NOT NULL PRIMARY KEY, fail_count INTEGER NOT NULL DEFAULT 0, last_error TEXT NULL, provider TEXT NULL, ca TEXT NULL, first_fail INTEGER NOT NULL DEFAULT 0, last_fail INTEGER NOT NULL DEFAULT 0, blocked_until INTEGER NOT NULL DEFAULT 0)');
$now = time();
$st = $seed->prepare('INSERT INTO acme_order_guard (domain,fail_count,last_error,provider,ca,first_fail,last_fail,blocked_until) VALUES (?,?,?,?,?,?,?,?)');
$st->execute(array('race.example.com', 1, '', '', '', $now, $now, 0));
$st = null;

$locker = new PDO('sqlite:' . $db, null, null, array(PDO::ATTR_TIMEOUT => 5));
$locker->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$locker->exec('BEGIN IMMEDIATE');

$cmd = array(PHP_BINARY, __FILE__, '--child', $dir);
$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
$proc = proc_open($cmd, $spec, $pipes);
$clean = is_resource($proc);
$child_out = '';
$child_err = '';
$child_rc = -1;
$final = -1;

if ($clean) {
	fclose($pipes[0]);
	$deadline = microtime(true) + 5;
	while (!is_file($dir . '/child_ready') && microtime(true) < $deadline) {
		usleep(10000);
	}
	acme_race_check('子进程已启动并进入 recordFail', is_file($dir . '/child_ready'));
	// 留出时间让子进程完成 SELECT 并阻塞在 UPDATE（旧实现）或 BEGIN IMMEDIATE（新实现）。
	usleep(300000);

	$locker->exec("UPDATE acme_order_guard SET fail_count = fail_count + 1 WHERE domain = 'race.example.com'");
	$locker->exec('COMMIT');

	$child_out = stream_get_contents($pipes[1]);
	$child_err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$child_rc = proc_close($proc);

	$q = $locker->query("SELECT fail_count FROM acme_order_guard WHERE domain = 'race.example.com'");
	$row = $q->fetch(PDO::FETCH_ASSOC);
	$final = is_array($row) ? intval($row['fail_count']) : -1;
}
else {
	$locker->exec('ROLLBACK');
}

acme_race_check('子进程 recordFail 正常返回', $clean && $child_rc === 0);
acme_race_check('并发失败计数不丢更新（1 + 并发 1 + 子进程 1 = 3）', $final, 3);
if (!$clean || $child_rc !== 0 || $final !== 3) {
	echo '  child_rc=' . $child_rc . ' err=' . str_replace("\n", '\\n', $child_err) . "\n";
}

$locker = null;
$seed = null;
foreach (array($db, $db . '-wal', $db . '-shm', $dir . '/child_ready') as $f) {
	if (is_file($f)) {
		@unlink($f);
	}
}
@rmdir($dir);

printf("\nPHP acmethrottle_race_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
