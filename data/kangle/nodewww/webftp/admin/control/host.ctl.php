<?php
needRole('admin');
class HostControl extends Control
{
	/**
	 * 主机安全页（SSH 端口 / 服务状态 / root 密码）
	 */
	public function index()
	{
		// SSH 端口/服务状态需查询宿主，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$ssh = apicall('host', 'getSshPort', array());
		$status = apicall('host', 'getSshStatus', array());

		$this->_tpl->assign('ssh_port', isset($ssh['port']) ? $ssh['port'] : '');
		$this->_tpl->assign('ssh_running', !empty($status['running']));
		$this->_tpl->assign('breadcrumb', '主机安全');
		return $this->_tpl->fetch('host/index.html');
	}

	/**
	 * 修改 SSH 端口（ajax）
	 */
	public function setSshPort()
	{
		$this->require_post();
		// 宿主命令可能包含 busybox 镜像拉取（最长 15 分钟）、重启 sshd 等慢动作，
		// 只读会话：先释放文件会话锁，避免阻塞管理员其它标签页/请求。
		ep_session_release_lock();
		$port = intval(ep_request_str('port'));
		$r = apicall('host', 'setSshPort', array($port));
		exit(json_encode($r));
	}

	/**
	 * 一键开启 / 关闭 SSH（ajax）
	 */
	public function toggleSsh()
	{
		$this->require_post();
		// 关闭/开启 SSH 需执行多条宿主 systemctl 命令（慢动作），先释放会话锁。
		ep_session_release_lock();
		$enabled = !empty($_REQUEST['enabled']) ? true : false;
		$r = apicall('host', 'setSshEnabled', array($enabled));
		exit(json_encode($r));
	}

	/**
	 * 修改宿主机 root 密码（ajax）
	 */
	public function changeRootPassword()
	{
		$this->require_post();
		// 改密需经辅助容器进入宿主命名空间执行 chpasswd（慢动作），先释放会话锁。
		ep_session_release_lock();
		$pass = isset($_REQUEST['password']) ? $_REQUEST['password'] : '';
		$r = apicall('host', 'changeRootPassword', array($pass));
		exit(json_encode($r));
	}
}
?>
