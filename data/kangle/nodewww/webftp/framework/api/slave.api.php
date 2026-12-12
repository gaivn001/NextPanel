<?php
class SlaveAPI extends API
{
	public function slaveUpdate($server, $oldslave, $arr)
	{
		/* slavesGet() 只接受关联数组（server/slave 两个条件）；原实现传了
		 * 「字符串 + 字符串」两个位置参数，DAO 会忽略并返回全部行的列表，
		 * 随后 $slave['ns'] 读不到、比较恒为不等，每次保存都白跑一次 named 重建。
		 * 现按 DAO 契约取单条旧记录，记录不存在时降级为空数组。 */
		$slave = daocall('slaves', 'slavesGet', array(array('server' => $server, 'slave' => $oldslave)));

		if (!is_array($slave)) {
			$slave = array();
		}

		/* 编辑表单不再回显 skey；留空沿用旧记录，记录不存在或旧值为空时拒绝写入。 */
		if ($arr['skey'] === '') {
			if (!isset($slave['skey']) || $slave['skey'] === '') {
				return false;
			}
			$arr['skey'] = $slave['skey'];
		}

		if (!daocall('slaves', 'slaveUpdate', array($arr['server'], $oldslave, $arr))) {
			trigger_error('更新数据库失败');
			return false;
		}

		$old_ns = isset($slave['ns']) ? $slave['ns'] : '';
		$old_name = isset($slave['slave']) ? $slave['slave'] : $oldslave;

		if ($old_ns != $arr['ns'] || $old_name != $arr['slave']) {
			return apicall('bind', 'bindInit', array());
		}

		return true;
	}
}

?>