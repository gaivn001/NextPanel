<?php
/**
 * phpMyAdmin 单点登录令牌工具（签发 / 校验）
 * 被 vhost 面板 dbadmin() 与 phpMyAdmin SignonScript 共同包含。
 * 令牌格式： base64url(dbName) . base64url(exp) . base64url(ip) . HMAC_SHA256(payload, SECRET)
 * 令牌仅携带 db 名、过期时间与客户端 IP，绝不携带任何密码。
 *
 * 为什么绑定 IP：令牌本身就是一次性凭据（浏览器凭它换到数据库登录）。只带
 * db + exp 时，任何拿到令牌的一方（访问日志、浏览历史、Referer 外泄）在 TTL
 * 内都能在别的主机上完成登录。绑定签发时的 REMOTE_ADDR 后，换主机即失效；
 * 同一浏览器刷新/重放仍可用，不影响 phpMyAdmin 内部 reload。
 */

if (!function_exists('pma_sso_base64url_encode')) {
    /**
     * base64url 编码（URL 安全，去填充）
     *
     * @param string $data 原始数据
     * @return string
     */
    function pma_sso_base64url_encode($data)
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

if (!function_exists('pma_sso_base64url_decode')) {
    /**
     * base64url 解码
     *
     * @param string $data base64url 字符串
     * @return string|false
     */
    function pma_sso_base64url_decode($data)
    {
        $pad = strlen($data) % 4;
        if ($pad) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}

if (!function_exists('pma_sso_secret_ready')) {
    /**
     * NP-02 纵深防御：SECRET 仍为占位符（entrypoint 轮换未执行/失败）时，
     * 签名与派生都必须 fail-closed——占位符是公开值，继续使用等于裸奔，
     * 宁可 SSO 暂不可用也不能用公开密钥签发/派生。
     */
    function pma_sso_secret_ready()
    {
        return defined('PMA_SSO_SECRET')
            && PMA_SSO_SECRET !== ''
            && strpos(PMA_SSO_SECRET, '__PMA_SSO_SECRET') !== 0;
    }
}

if (!function_exists('pma_sso_client_ip')) {
    /**
     * 当前请求的客户端地址（签发与校验两侧同源）
     *
     * 只用 REMOTE_ADDR：X-Forwarded-For 可被客户端随意伪造，拿它绑定等于没绑。
     *
     * @return string
     */
    function pma_sso_client_ip()
    {
        return isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
            ? trim($_SERVER['REMOTE_ADDR']) : '';
    }
}

if (!function_exists('pma_sso_sign')) {
    /**
     * 签发单点登录令牌
     *
     * @param string $dbName 目标 vhost 数据库名
     * @return string
     */
    function pma_sso_sign($dbName)
    {
        if (!pma_sso_secret_ready()) {
            return '';
        }
        $payload = pma_sso_base64url_encode($dbName) . '.'
            . pma_sso_base64url_encode((string) (time() + PMA_SSO_TOKEN_TTL)) . '.'
            . pma_sso_base64url_encode(pma_sso_client_ip());
        $sig = hash_hmac('sha256', $payload, PMA_SSO_SECRET);
        return $payload . '.' . $sig;
    }
}

if (!function_exists('pma_sso_db_user')) {
    /**
     * NP-03：每库派生独立 MySQL 账号名（替代原共享账号 easypanel_pma）。
     *
     * 共享账号下 GRANT 会跨 vhost 累积，任一站点登录 phpMyAdmin 后可 USE 其他
     * 站点库（跨租户越权）。派生账号仅被授予本库权限，MySQL 层即硬隔离。
     * 账号名由 dbName 确定性派生（签发授权与 signon 两侧计算结果一致），
     * 无需额外存储；MySQL 用户名上限 32 字符，超长时截断并附 hash 防碰撞。
     *
     * @param string $dbName vhost 数据库名
     * @return string
     */
    function pma_sso_db_user($dbName)
    {
        $name = 'pma_' . $dbName;
        if (strlen($name) > 32) {
            $name = 'pma_' . substr($dbName, 0, 20) . '_' . substr(md5($dbName), 0, 7);
        }
        return $name;
    }
}

if (!function_exists('pma_sso_db_pass')) {
    /**
     * NP-03：每库派生账号密码（HMAC 派生，不落盘、不出现在令牌/浏览器）。
     * 与 NP-02 联动：PMA_SSO_SECRET 由 entrypoint 首次启动随机生成并持久化，
     * 不再使用仓库公开值，因此派生密码对外不可预测。
     *
     * @param string $dbName vhost 数据库名
     * @return string
     */
    function pma_sso_db_pass($dbName)
    {
        if (!pma_sso_secret_ready()) {
            return '';
        }
        return hash_hmac('sha256', 'pma_db_pass:' . $dbName, PMA_SSO_SECRET);
    }
}

if (!function_exists('pma_sso_verify')) {
    /**
     * 校验单点登录令牌
     *
     * @param string $token     令牌
     * @param string $expectDb  期望的数据库名（可选，用于防越权）
     * @return string|false     校验通过返回 dbName，否则返回 false
     */
    function pma_sso_verify($token, $expectDb = '')
    {
        if (!pma_sso_secret_ready()) {
            return false;
        }
        if (!is_string($token) || substr_count($token, '.') !== 3) {
            return false;
        }
        list($b64Db, $b64Exp, $b64Ip, $sig) = explode('.', $token);
        $payload = $b64Db . '.' . $b64Exp . '.' . $b64Ip;
        $expected = hash_hmac('sha256', $payload, PMA_SSO_SECRET);
        if (!hash_equals($expected, $sig)) {
            return false;
        }
        $dbName = pma_sso_base64url_decode($b64Db);
        $exp = (int) pma_sso_base64url_decode($b64Exp);
        $tokenIp = pma_sso_base64url_decode($b64Ip);
        if ($exp < time()) {
            return false;
        }
        /* 令牌只能由签发它的那台客户端使用：换主机即失效，挡住日志 / 历史
         * 记录 / Referer 拿到令牌后的异地重放。 */
        if ($tokenIp === false || $tokenIp !== pma_sso_client_ip()) {
            return false;
        }
        if ($expectDb !== '' && $expectDb !== $dbName) {
            return false;
        }
        return $dbName;
    }
}
