<?php
// pure-authd extauth 协议：认证失败也必须完整返回 auth_ok:0 与 end。
function pureftp_auth_deny()
{
    echo "auth_ok:0\nend\n";
    exit(0);
}

$account = getenv('AUTHD_ACCOUNT');
$password = getenv('AUTHD_PASSWORD');
if ($account === false || $password === false) {
    pureftp_auth_deny();
}

// 测试与隔离部署可显式改库路径；生产默认仍是面板唯一的 vhs.db。
$db_path = getenv('NEXPANEL_VHS_DB');
if ($db_path === false || $db_path === '') {
    $db_path = '/vhs/kangle/etc/vhs.db';
}

try {
    $pdo = new PDO('sqlite:' . $db_path, null, null, array(
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ));
    $stmt = $pdo->prepare('SELECT passwd, doc_root, uid, gid, ftp_connect, ftp_usl, ftp_dsl, ftp_subdir FROM vhost WHERE name = ? AND ftp = 1 LIMIT 1');
    $stmt->execute(array($account));
    $row = $stmt->fetch(PDO::FETCH_NUM);
} catch (Throwable $e) {
    pureftp_auth_deny();
}

if (!is_array($row) || !is_scalar($row[0])) {
    pureftp_auth_deny();
}

$stored = strtolower((string) $row[0]);
if (strlen($stored) !== 32 || !hash_equals($stored, md5($password))) {
    pureftp_auth_deny();
}

$doc_root = (string) $row[1];
$ftp_subdir = (string) $row[7];
$dir = $doc_root . ($ftp_subdir !== '' ? '/' . $ftp_subdir : '') . '/./';
printf(
    "auth_ok:1\ndir:%s\nuid:%d\ngid:%d\nper_user_max:%d\nthrottling_bandwidth_ul:%d\nthrottling_bandwidth_dl:%d\nend\n",
    $dir,
    intval($row[2]),
    intval($row[3]),
    intval($row[4]),
    intval($row[5]) * 1024,
    intval($row[6]) * 1024
);
