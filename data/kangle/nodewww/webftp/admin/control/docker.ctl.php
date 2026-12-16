<?php
needRole('admin');
class DockerControl extends Control
{
	/**
	 * 容器管理列表页
	 */
	public function pageList()
	{
		// 容器列表需等待 Docker 守护进程返回，只读会话：先释放文件会话锁。
		ep_session_release_lock();
		$data = apicall('docker', 'listContainers', array());
		$this->_tpl->assign('docker', $data);
		$this->_tpl->assign('breadcrumb', '容器管理');
		return $this->_tpl->fetch('docker/list.html');
	}

	/**
	 * 启动容器（ajax）
	 */
	public function start()
	{
		$this->require_post();
		// docker CLI 受 300s 超时约束（守护进程卡顿时会阻塞），只读会话：先释放会话锁。
		ep_session_release_lock();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$id = ep_request_str('id');
		$r = apicall('docker', 'startContainer', array($id));
		exit(json_encode($r));
	}

	/**
	 * 停止容器（ajax）
	 */
	public function stop()
	{
		$this->require_post();
		// 容器停止最多等待 300s，先释放文件会话锁避免阻塞同浏览器其它请求。
		ep_session_release_lock();
		$id = ep_request_str('id');
		$r = apicall('docker', 'stopContainer', array($id));
		exit(json_encode($r));
	}

	/**
	 * 重启容器（ajax，2-B）
	 *
	 * 与 start/stop 共用同一套参数与返回结构，前端无需区分；
	 * 安全能力（CSRF 守卫、二次密码确认）由 csrf_enforce_level 的
	 * docker.restart 条目自动覆盖，此处不重复实现。
	 */
	public function restart()
	{
		$this->require_post();
		// 容器重启同样受 300s 超时约束，先释放文件会话锁。
		ep_session_release_lock();
		$id = ep_request_str('id');
		$r = apicall('docker', 'restartContainer', array($id));
		exit(json_encode($r));
	}
}
?>
