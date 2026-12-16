<?php
needRole('admin');
class SecurityControl extends Control
{
	/** @var string|null applyPreset() 传入的页面提示（避免释放会话锁后再写 $_SESSION） */
	private $panelMsg = null;

	/**
	 *2013-5-21
	 */
	public function addFrom()
	{
		$msg = '';

		if (ep_request_str('success') === '1') {
			$msg = '更新设置成功';
		}
		else if (!empty($_REQUEST['error'])) {
			$msg = '保存安全设置失败：' . htmlspecialchars(ep_request_str('error')) . '（数据库写入异常）';
		}

		if ($this->panelMsg !== null) {
			$msg = $this->panelMsg;
		}

		if (!function_exists('imageCreate') && $msg === '') {
			$msg = 'php的gd扩展未打开,不能使用图片码验证功能';
		}

		$this->_tpl->assign('msg', $msg);

		$setting = daocall('setting', 'getAll', array());

		if (!is_array($setting)) {
			$setting = array();
		}

		$this->_tpl->assign('setting', $setting);

		$mode = isset($setting['security_preset_mode']) ? strtolower(trim(strval($setting['security_preset_mode']))) : '';

		if (!in_array($mode, array('strict', 'balanced', 'off'), true)) {
			$mode = '';
		}

		$presetTime = isset($setting['security_preset_time']) ? intval($setting['security_preset_time']) : 0;
		$this->_tpl->assign('preset_mode', $mode);
		$this->_tpl->assign('preset_label', $mode === 'strict' ? '严格防御（默认）' : ($mode === 'balanced' ? '均衡防护' : ''));
		$this->_tpl->assign('preset_recommended', 'strict');
		$this->_tpl->assign('preset_applied', ($mode === 'strict' || $mode === 'balanced') ? 1 : 0);
		$this->_tpl->assign('preset_time', $presetTime);
		$this->_tpl->assign('preset_time_text', $presetTime > 0 ? date('Y-m-d H:i:s', $presetTime) : '');

		return $this->_tpl->fetch('security/add.html');
	}

	/**
	 * 一键预设安全保护（默认严格防御 DDoS/CC/注入/上传/敏感路径）。
	 *
	 * 应用严格/均衡档时逐个非 CDN 站点写入访问控制链，并将档位保存到
	 * setting 表让后续新建站点自动套用；off 仅关闭“新站点自动套用”，
	 * 不破坏已有站点规则（避免误删管理员手工调过的防护链）。
	 */
	public function applyPreset()
	{
		$this->require_post();
		// 逐站点调用 WHM 写入访问链可能较慢，只读会话：先释放文件会话锁。
		ep_session_release_lock();

		$mode = strtolower(ep_request_str('mode', 'strict'));

		if (!in_array($mode, array('strict', 'balanced', 'off'), true)) {
			$mode = 'strict';
		}

		$now = time();

		if ($mode === 'off') {
			$failed = daocall('setting', 'addMany', array(array(
				'security_preset_mode' => 'off',
				'security_preset_time' => $now,
			)));

			audit('security', 'preset', 'off', $failed === true ? 'success' : 'error', array());

			if ($failed !== true) {
				$this->panelMsg = '关闭预设安全保护失败：数据库写入异常';
				return $this->addFrom();
			}

			$this->panelMsg = '已关闭预设安全保护：新站点不再自动应用预设，既有站点规则保持不变。';
			return $this->addFrom();
		}

		@set_time_limit(0);
		$res = apicall('secpreset', 'applyAll', array($mode));

		if (!is_array($res) || !array_key_exists('success', $res)) {
			audit('security', 'preset', $mode, 'error', array('reason' => 'api_unavailable'));
			$this->panelMsg = '应用安全预设失败：预设服务不可用或站点列表读取失败';
			return $this->addFrom();
		}

		$failed = daocall('setting', 'addMany', array(array(
			'security_preset_mode' => $mode,
			'security_preset_time' => $now,
		)));

		$sitesOk = isset($res['sites_ok']) ? intval($res['sites_ok']) : 0;
		$sitesFailed = isset($res['sites_failed']) ? intval($res['sites_failed']) : 0;
		$applied = isset($res['features_applied']) ? intval($res['features_applied']) : 0;
		$skipped = isset($res['features_skipped']) ? intval($res['features_skipped']) : 0;
		$errors = isset($res['errors']) && is_array($res['errors']) ? $res['errors'] : array();
		$success = !empty($res['success']) && $failed === true;

		audit('security', 'preset', $mode, $success ? 'success' : 'error', array(
			'sites_ok' => $sitesOk,
			'sites_failed' => $sitesFailed,
			'features_applied' => $applied,
			'features_skipped' => $skipped,
		));

		if ($failed !== true) {
			$this->panelMsg = '预设规则已下发，但策略保存失败（数据库写入异常），新站点不会自动套用。';
			return $this->addFrom();
		}

		$label = $mode === 'strict' ? '严格防御' : '均衡防护';
		$msg = '已应用“' . $label . '”安全预设：' . $sitesOk . ' 个站点成功';

		if ($sitesFailed > 0) {
			$msg .= $sitesOk === 0 ? '，' . $sitesFailed . ' 个站点全部失败' : '，' . $sitesFailed . ' 个站点部分失败';
		}

		$msg .= '（新增防护链 ' . $applied . ' 项，已存在跳过 ' . $skipped . ' 项），后续新建站点自动套用。';

		if (!empty($errors)) {
			$msg .= ' 失败详情：' . implode('；', array_slice($errors, 0, 5));
		}

		$this->panelMsg = $msg;
		return $this->addFrom();
	}

	/**
	 *2013-5-21
	 */
	public function add()
	{
		$this->require_post();
		$settings = array(
			// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
			'allow_login_ip' => ep_request_str('allow_login_ip'),
			'allow_login_time' => ep_request_str('allow_login_time'),
			'admin_login_img' => ep_request_str('admin_login_img'),
			'admin_login_img_sum' => ep_request_str('admin_login_img_sum'),
			'vhost_login_img' => ep_request_str('vhost_login_img'),
			'vhost_login_img_sum' => ep_request_str('vhost_login_img_sum'),
		);

		// 单事务写入全部安全设置：任一项失败整批回滚，避免只生效部分登录白名单
		// / 验证码开关；数据库不支持事务时 addMany 自动退回逐项写入。
		$failed = daocall('setting', 'addMany', array($settings));

		if ($failed !== true) {
			$name = is_string($failed) && $failed !== '__commit__' ? $failed : '事务提交失败';
			header('Location:?c=security&a=addFrom&error=' . rawurlencode($name));
			exit();
		}

		header('Location:?c=security&a=addFrom&success=1');
		exit();
	}

	public function sslForm()
	{
		$crtfile = $GLOBALS['safe_dir'] . 'server.crt';
		$keyfile = $GLOBALS['safe_dir'] . 'server.key';
		$crt = file_exists($crtfile) ? file_get_contents($crtfile) : '';
		$key = file_exists($keyfile) ? file_get_contents($keyfile) : '';

		$ssl = 0;
		if($crt && $key) {
			$ssl = 1;
		}
		$this->_tpl->assign('ssl', $ssl);
		$this->_tpl->assign('crt', $crt);
		$this->_tpl->assign('key', $key);
		// 模板末尾的已签发证书列表与提示区无条件读取 $list / $msg，
		// 未赋值会在 PHP 8 产生空属性/数组下标告警。
		$this->_tpl->assign('list', array());
		$this->_tpl->assign('msg', '');

		return $this->_tpl->fetch('security/ssl.html');
	}

	public function ssl()
	{
		$this->require_post();
		// 保存后需调用 nodes::reboot 重启面板容器（慢动作），只读会话：先释放会话锁。
		ep_session_release_lock();
		// 证书/私钥为 PEM 原文，保持不 trim，避免破坏首尾换行。
		$crt = ep_request_str('crt', '', null, false);
		$key = ep_request_str('key', '', null, false);

		if(empty($crt) || empty($key)){
			exit("<script language='javascript'>alert('SSL证书不能为空');history.go(-1);</script>");
		}

		$check = $this->check_cert($crt, $key);
		if($check !== true){
			exit("<script language='javascript'>alert('{$check}');history.go(-1);</script>");
		}

		$crtfile = $GLOBALS['safe_dir'] . 'server.crt';
		$keyfile = $GLOBALS['safe_dir'] . 'server.key';
		/* 先写同目录临时文件再 rename：直接覆盖会先截断旧证书，写入中途
		 * 失败会让面板 TLS 失效；rename 在 POSIX 上是原子替换。 */
		$crt_tmp = $crtfile . '.tmp.' . getmypid();
		$key_tmp = $keyfile . '.tmp.' . getmypid();

		// 磁盘满时 file_put_contents 返回已写字节数而非 false，必须比对长度。
		$crt_ok = (file_put_contents($crt_tmp, $crt) === strlen($crt));
		$key_ok = (file_put_contents($key_tmp, $key) === strlen($key));

		if (!$crt_ok || !$key_ok) {
			@unlink($crt_tmp);
			@unlink($key_tmp);
			exit("<script language='javascript'>alert('证书写入失败，请检查目录权限或磁盘空间');history.go(-1);</script>");
		}
		/* 面板级私钥收紧为 0600：safe_dir 默认 755，0644 会被同机站点用户读取。 */
		@chmod($crt_tmp, 0644);
		@chmod($key_tmp, 0600);

		if (!@rename($crt_tmp, $crtfile) || !@rename($key_tmp, $keyfile)) {
			@unlink($crt_tmp);
			@unlink($key_tmp);
			exit("<script language='javascript'>alert('证书替换失败，请检查目录权限');history.go(-1);</script>");
		}

		// 证书已落盘但 kangle 没重启时，新证书不会生效；原实现无条件提示保存成功。
		$reboot_ok = apicall('nodes', 'reboot', array('localhost'));

		if ($reboot_ok === false) {
			exit("<script language='javascript'>alert('证书已保存，但面板重启失败，请手动重启容器使新证书生效');history.go(-1);</script>");
		}

		exit("<script language='javascript'>alert('保存成功');history.go(-1);</script>");
	}

	private function check_cert($cert, $key){
		if(!openssl_x509_read($cert)) return 'SSL证书填写错误，请检查！';
		if(!openssl_get_privatekey($key)) return 'SSL证书密钥填写错误，请检查！';
		if(!openssl_x509_check_private_key($cert, $key)) return 'SSL证书与密钥不匹配！';
		return true;
	}
}

?>