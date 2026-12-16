<?php
needRole('vhost');
class CronControl extends Control
{
	private function lastError()
	{
		return !empty($GLOBALS['last_error']) ? strval($GLOBALS['last_error']) : '';
	}

	public function index()
	{
		$crons = daocall('cron', 'get', array(getRole('vhost')));
		// DAO 失败返回 false，模板 foreach(false) 在 PHP 8 告警；统一兜底为空数组。
		$this->_tpl->assign('crons', is_array($crons) ? $crons : array());
		return $this->_tpl->fetch('cron/index.html');
	}

	public function add()
	{
		$this->require_post();
		// 校验公网 URL 会同步解析 DNS，写 cron XML 也需要磁盘 IO：只读会话，先释放锁。
		ep_session_release_lock();
		$GLOBALS['last_error'] = '';
		$ok = apicall('cron', 'add', array(getRole('vhost'), $_REQUEST));

		if (!$ok) {
			$err = $this->lastError();
			$this->_tpl->assign('msg', '添加计划任务失败：' . ($err !== '' ? $err : '请检查时间格式、命令网址（仅支持公网 http/https）或任务数量上限'));
		}

		return $this->index();
	}

	public function del()
	{
		$this->require_post();
		// 删除后需重写/删除站点 cron XML（可能复检 URL 解析 DNS）：只读会话，先释放锁。
		ep_session_release_lock();
		$GLOBALS['last_error'] = '';
		$ok = apicall('cron', 'del', array(getRole('vhost'), intval(ep_request_str('id'))));

		if (!$ok) {
			$err = $this->lastError();
			$this->_tpl->assign('msg', '删除计划任务失败：' . ($err !== '' ? $err : '记录不存在或计划任务文件写入异常'));
		}

		return $this->index();
	}

	public function sync()
	{
		$this->require_post();
		// 重建会逐条复检 URL（含 DNS 解析）并原子写 cron XML：只读会话，先释放锁。
		ep_session_release_lock();
		$GLOBALS['last_error'] = '';
		$ok = apicall('cron', 'sync', array(getRole('vhost')));

		if (!$ok) {
			$err = $this->lastError();
			$this->_tpl->assign('msg', '重建计划任务失败：' . ($err !== '' ? $err : '计划任务文件写入异常'));
		}

		return $this->index();
	}
}

?>