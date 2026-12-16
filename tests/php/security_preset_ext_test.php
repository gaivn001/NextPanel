<?php
/**
 * CDN / DNS 预设安全保护 API 与 BIND 渲染回归。
 *
 * 覆盖：
 *   - BindAPI::renderNamedConf() 按 strict/balanced/off 输出递归关闭、AXFR
 *     禁止、version 隐藏、minimal-responses 与 RRL 限速（strict）；
 *   - DnspresetAPI::apply() 汇聚结果、skipped/pending、失败透传、非法模式拒绝；
 *   - CdnpresetAPI::apply() 对 CDN 同步站点套用 Web 预设 + 本机边缘防护表
 *     （方法/扫描器/敏感路径）+ 触发节点全量同步，幂等与部分失败如实汇报；
 *   - CdnpresetAPI::applyForNewVhost() 按 cdn_preset_mode 自动套用；
 *   - VhostDAO::listCdnSyncSiteNames() 单列查询；
 *   - 控制器/模板/建站钩子接线。
 */
$root = dirname(__DIR__, 2);
$web = $root . '/data/kangle/nodewww/webftp';

require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/api.php';

if (!function_exists('load_lib')) {
	function load_lib($module)
	{
	}
}
if (!defined('DBPRE')) {
	define('DBPRE', '');
}

$GLOBALS['ext_api_calls'] = array();
$GLOBALS['ext_handlers'] = array();
$GLOBALS['ext_sites'] = array();
$GLOBALS['ext_setting_mode'] = '';
$GLOBALS['ext_dao_calls'] = array();

if (!function_exists('apicall')) {
	function apicall($module, $method, $args = null)
	{
		$GLOBALS['ext_api_calls'][] = array($module, $method, $args);
		$key = $module . '::' . $method;

		if (array_key_exists($key, $GLOBALS['ext_handlers'])) {
			$h = $GLOBALS['ext_handlers'][$key];
			return is_callable($h) ? call_user_func($h, $args) : $h;
		}

		if ($module === 'cdnPrimary' && $method === 'sync_all') {
			return array('success' => true, 'ok' => 1, 'total' => 1);
		}

		if ($module === 'bind' && $method === 'applySecurityPreset') {
			return array('ok' => true, 'changed' => true, 'skipped' => false, 'message' => 'ok');
		}

		return true;
	}
}
if (!function_exists('daocall')) {
	function daocall($module, $method, $args = null)
	{
		$GLOBALS['ext_dao_calls'][] = array($module, $method, $args);

		if ($module === 'vhost' && $method === 'listCdnSyncSiteNames') {
			return $GLOBALS['ext_sites'];
		}

		if ($module === 'setting' && $method === 'get') {
			return $GLOBALS['ext_setting_mode'];
		}

		return true;
	}
}

require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/dao.php';
require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/dao/vhost.dao.php';
require_once __DIR__ . '/../../data/kangle/nodewww/webftp/framework/api/bind.api.php';

class ExtEdgeFakeAccess
{
	private $key;

	public function __construct($vh = null, $access = 'request')
	{
		$GLOBALS['ext_access_ctor'][] = array($vh, $access);
		$this->key = ($access === 'response') ? 'ext_edge_resp_state' : 'ext_edge_state';

		if (!isset($GLOBALS[$this->key])) {
			$GLOBALS[$this->key] = array('tables' => array(), 'chains' => array());
		}
	}

	public function listTable()
	{
		return array_keys($GLOBALS[$this->key]['tables']);
	}

	public function addTable($table)
	{
		$GLOBALS['ext_edge_calls'][] = array('addTable', $table);
		$GLOBALS[$this->key]['tables'][$table] = true;
		return true;
	}

	public function findChain($table, $name)
	{
		return !empty($GLOBALS[$this->key]['chains'][$table][$name]);
	}

	public function addChain($table, $arr, $models = null)
	{
		$GLOBALS['ext_edge_calls'][] = array('addChain', $table, $arr, $models);
		$name = isset($arr['name']) ? strval($arr['name']) : '';
		$GLOBALS[$this->key]['chains'][$table][$name] = array('arr' => $arr, 'models' => $models);
		return true;
	}

	public function editChain($table, $arr, $models = null)
	{
		$GLOBALS['ext_edge_calls'][] = array('editChain', $table, $arr, $models);
		$name = isset($arr['name']) ? strval($arr['name']) : '';
		$GLOBALS[$this->key]['chains'][$table][$name] = array('arr' => $arr, 'models' => $models);
		return true;
	}
}

if (!class_exists('Access')) {
	class Access extends ExtEdgeFakeAccess
	{
	}
}

$dnspresetFile = $web . '/framework/api/dnspreset.api.php';
$cdnpresetFile = $web . '/framework/api/cdnpreset.api.php';
if (is_file($dnspresetFile)) {
	require_once $dnspresetFile;
}
if (is_file($cdnpresetFile)) {
	require_once $cdnpresetFile;
}

class ExtVhostProbeDAO extends VhostDAO
{
	public $queries = array();
	public $rows = array();

	protected function executex($sql, $type = 'result')
	{
		$this->queries[] = $sql;
		return $this->rows;
	}
}

$pass = 0;
$fail = 0;
function ext_check($label, $actual, $expected = true)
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

/* ── 1. BindAPI named.conf 渲染 ── */
$bind = new BindAPI();
$key = 'secret "dGVzdGtleQ==";';
$strictConf = $bind->renderNamedConf($key, 'strict');
$balancedConf = $bind->renderNamedConf($key, 'balanced');
$offConf = $bind->renderNamedConf($key, '');
ext_check('严格 BIND 配置包含递归/查询/AXFR/版本/最小响应加固',
	strpos($strictConf, 'recursion no;') !== false
	&& strpos($strictConf, 'allow-recursion { none; };') !== false
	&& strpos($strictConf, 'allow-query { any; };') !== false
	&& strpos($strictConf, 'allow-transfer { none; };') !== false
	&& strpos($strictConf, 'version none;') !== false
	&& strpos($strictConf, 'minimal-responses yes;') !== false);
ext_check('严格/均衡 BIND 配置显式禁止动态更新防记录污染',
	strpos($strictConf, 'allow-update { none; };') !== false
	&& strpos($balancedConf, 'allow-update { none; };') !== false
	&& strpos($offConf, 'allow-update') === false);
ext_check('严格 BIND 配置禁用查询缓存与附加段缓存数据防 DNS 缓存污染',
	strpos($strictConf, 'allow-query-cache { none; };') !== false
	&& strpos($strictConf, 'additional-from-auth no;') !== false
	&& strpos($strictConf, 'additional-from-cache no;') !== false
	&& strpos($strictConf, 'max-cache-ttl 3600;') !== false
	&& strpos($strictConf, 'max-ncache-ttl 3600;') !== false);
ext_check('严格 BIND 配置压缩 ANY 响应与 UDP 报文，降低 DNS 放大风险',
	strpos($strictConf, 'minimal-any yes;') !== false
	&& strpos($strictConf, 'max-udp-size 1232;') !== false);
ext_check('严格 BIND 配置启用 RRL 响应限速',
	strpos($strictConf, 'rate-limit {') !== false
	&& strpos($strictConf, 'responses-per-second 5;') !== false
	&& strpos($strictConf, 'nxdomains-per-second 5;') !== false
	&& strpos($strictConf, 'slip 2;') !== false);
ext_check('严格 BIND 配置保留 rndc key/controls/include',
	strpos($strictConf, $key) !== false
	&& strpos($strictConf, 'controls {') !== false
	&& strpos($strictConf, 'include "/vhs/bind/etc/ip.conf";') !== false
	&& strpos($strictConf, 'record.conf') !== false);
ext_check('均衡配置有基础加固与防缓存污染但无 RRL/TTL 限制',
	strpos($balancedConf, 'recursion no;') !== false
	&& strpos($balancedConf, 'version none;') !== false
	&& strpos($balancedConf, 'minimal-responses yes;') !== false
	&& strpos($balancedConf, 'allow-query-cache { none; };') !== false
	&& strpos($balancedConf, 'additional-from-auth no;') !== false
	&& strpos($balancedConf, 'additional-from-cache no;') !== false
	&& strpos($balancedConf, 'max-cache-ttl') === false
	&& strpos($balancedConf, 'rate-limit {') === false);
ext_check('off/基线保持原有 allow-transfer 127.0.0.1 行为',
	strpos($offConf, 'allow-transfer  { 127.0.0.1; };') !== false
	&& strpos($offConf, 'allow-query { any; };') === false
	&& strpos($offConf, 'allow-query-cache') === false
	&& strpos($offConf, 'additional-from-auth') === false
	&& strpos($offConf, 'rate-limit {') === false);

/* ── 2. DnspresetAPI ── */
ext_check('dnspreset.api.php 存在', is_file($dnspresetFile));
ext_check('cdnpreset.api.php 存在', is_file($cdnpresetFile));

if (class_exists('DnspresetAPI')) {
	$dns = new DnspresetAPI();
	$dp = $dns->presets();
	ext_check('DNS 预设包含 strict/balanced', isset($dp['strict'], $dp['balanced']));
	ext_check('DNS 严格预设功能列表含 RRL/防递归/隐藏版本/防缓存污染/TTL 限制',
		isset($dp['strict']['features'])
		&& in_array('rate_limit', $dp['strict']['features'], true)
		&& in_array('recursion_off', $dp['strict']['features'], true)
		&& in_array('hide_version', $dp['strict']['features'], true)
		&& in_array('cache_pollution_guard', $dp['strict']['features'], true)
		&& in_array('cache_ttl_cap', $dp['strict']['features'], true)
		&& in_array('update_restrict', $dp['strict']['features'], true));
	ext_check('DNS 均衡预设不含 RRL/TTL 限制但含防缓存污染与禁更新',
		isset($dp['balanced']['features'])
		&& !in_array('rate_limit', $dp['balanced']['features'], true)
		&& !in_array('cache_ttl_cap', $dp['balanced']['features'], true)
		&& in_array('cache_pollution_guard', $dp['balanced']['features'], true)
		&& in_array('update_restrict', $dp['balanced']['features'], true)
		&& in_array('transfer_restrict', $dp['balanced']['features'], true));

	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['bind::applySecurityPreset'] = array(
		'ok' => true, 'changed' => true, 'skipped' => false, 'message' => 'DNS 预设已应用',
	);
	$r = $dns->apply('strict');
	ext_check('DNS 严格应用成功透传结果',
		is_array($r) && !empty($r['ok']) && !empty($r['changed']) && $r['mode'] === 'strict');
	ext_check('DNS 应用调用 bind.applySecurityPreset(strict)',
		count($GLOBALS['ext_api_calls']) === 1
		&& $GLOBALS['ext_api_calls'][0][0] === 'bind'
		&& $GLOBALS['ext_api_calls'][0][1] === 'applySecurityPreset'
		&& $GLOBALS['ext_api_calls'][0][2] === array('strict'));

	$GLOBALS['ext_handlers']['bind::applySecurityPreset'] = array(
		'ok' => true, 'changed' => false, 'skipped' => true, 'message' => 'BIND 尚未初始化，预设策略将在初始化时生效',
	);
	$r = $dns->apply('balanced');
	ext_check('BIND 未安装/未初始化时返回 skipped/pending 成功',
		is_array($r) && !empty($r['ok']) && !empty($r['skipped']) && empty($r['changed'])
		&& strpos($r['message'], '尚未初始化') !== false);

	$GLOBALS['ext_handlers']['bind::applySecurityPreset'] = array(
		'ok' => false, 'changed' => false, 'skipped' => false, 'errors' => array('named-checkconf 校验失败'),
	);
	$r = $dns->apply('strict');
	ext_check('BIND 校验失败时 DNS 预设返回失败与错误详情',
		is_array($r) && empty($r['ok']) && !empty($r['errors'])
		&& strpos(implode(' ', $r['errors']), 'named-checkconf') !== false);

	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['bind::applySecurityPreset'] = false;
	$r = $dns->apply('strict');
	ext_check('BIND 服务不可用时返回失败', is_array($r) && empty($r['ok']) && !empty($r['errors']));
	$GLOBALS['ext_api_calls'] = array();
	$r = $dns->apply('turbo');
	ext_check('未知 DNS 预设模式被拒绝且不调用 BIND',
		is_array($r) && empty($r['ok']) && count($GLOBALS['ext_api_calls']) === 0);
}

/* ── 3. VhostDAO::listCdnSyncSiteNames ── */
ext_check('VhostDAO 提供 listCdnSyncSiteNames()', method_exists('VhostDAO', 'listCdnSyncSiteNames'));
if (method_exists('VhostDAO', 'listCdnSyncSiteNames')) {
	$dao = new ExtVhostProbeDAO();
	$dao->rows = array(array('name' => 's1'), array('name' => 's2'), array('name' => ''), array('x' => 1), 'bad');
	$names = $dao->listCdnSyncSiteNames();
	ext_check('CDN 同步站点名列表去空并跳过畸形行', $names === array('s1', 's2'));
	$sql = count($dao->queries) === 1 ? $dao->queries[0] : '';
	ext_check('只查 name 列并排除 @ 内部主机',
		preg_match('/^\s*SELECT\s+`?name`?(?:\s+AS\s+`?name`?)?\s+FROM\s+/i', $sql) === 1
		&& stripos($sql, "substr(`name`,0,1)!='@'") !== false);
	$dao->rows = false;
	ext_check('查询失败返回空数组', $dao->listCdnSyncSiteNames() === array());
}

/* ── 4. CdnpresetAPI ── */
if (class_exists('CdnpresetAPI')) {
	$cdn = new CdnpresetAPI();
	$cp = $cdn->presets();
	ext_check('CDN 预设包含 strict/balanced 且映射到 Web 预设档位',
		isset($cp['strict'], $cp['balanced'])
		&& $cp['strict']['web_mode'] === 'strict'
		&& $cp['balanced']['web_mode'] === 'balanced');

	$GLOBALS['ext_sites'] = array('site1', 'site2');
	$GLOBALS['ext_edge_state'] = array('tables' => array(), 'chains' => array());
	$GLOBALS['ext_edge_calls'] = array();
	$GLOBALS['ext_access_ctor'] = array();
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = function ($args) {
		if ($args[0] === 'site1') {
			return array('ok' => true, 'changed' => true,
				'features' => array_fill_keys(array('anticc', 'sql', 'upload', 'vcs', 'env', 'backup', 'ip_rate', 'methods', 'scanners'), 'applied'));
		}
		return array('ok' => true, 'changed' => false,
			'features' => array_fill_keys(array('anticc', 'sql', 'upload', 'vcs', 'env', 'backup', 'ip_rate', 'methods', 'scanners'), 'skipped'));
	};
	$GLOBALS['ext_handlers']['cdnPrimary::sync_all'] = array('success' => true, 'ok' => 1, 'total' => 1);

	$r = $cdn->apply('strict');
	ext_check('CDN 严格应用汇总 2 站点成功并标记 changed',
		is_array($r) && !empty($r['ok']) && !empty($r['changed'])
		&& intval($r['sites_ok']) === 2 && intval($r['sites_failed']) === 0);
	ext_check('CDN 预设聚合站点 features + 边缘防护 features',
		intval($r['features_applied']) === 22 && intval($r['features_skipped']) === 9);
	$siteCalls = 0;
	foreach ($GLOBALS['ext_api_calls'] as $c) {
		if ($c[0] === 'secpreset' && $c[1] === 'applyToVhost' && is_array($c[2]) && count($c[2]) === 2 && $c[2][1] === 'strict') {
			++$siteCalls;
		}
	}
	ext_check('CDN 预设对每个同步站点调用 secpreset.applyToVhost(strict)', $siteCalls === 2);
	ext_check('CDN 预设触发一次 cdnPrimary.sync_all',
		count(array_filter($GLOBALS['ext_api_calls'], function ($c) {
			return $c[0] === 'cdnPrimary' && $c[1] === 'sync_all';
		})) === 1);

	$edgeTable = false;
	$mount = null;
	$edgeChains = array();
	foreach ($GLOBALS['ext_edge_calls'] as $call) {
		if ($call[0] === 'addTable' && $call[1] === '!sec_cdn_edge') {
			$edgeTable = true;
		}
		if ($call[0] === 'addChain') {
			$t = $call[1];
			$a = $call[2];
			$m = $call[3];
			if ($t === 'BEGIN' && isset($a['name']) && $a['name'] === '!sec_cdn_edge') {
				$mount = $a;
			}
			else {
				$key = isset($a['name']) ? $a['name'] : $t;
				$edgeChains[$key] = array('table' => $t, 'arr' => $a, 'models' => $m);
			}
		}
	}
	ext_check('CDN 边缘防护表创建并挂载 BEGIN',
		$edgeTable && is_array($mount) && $mount['action'] === 'table:!sec_cdn_edge');
	ext_check('CDN 边缘防护拒绝 TRACE/TRACK/CONNECT 方法',
		isset($edgeChains['secpreset_cdn_method_trace_v1'], $edgeChains['secpreset_cdn_method_track_v1'], $edgeChains['secpreset_cdn_method_connect_v1'])
		&& $edgeChains['secpreset_cdn_method_trace_v1']['models']['acl_meth']['meth'] === 'TRACE'
		&& $edgeChains['secpreset_cdn_method_track_v1']['models']['acl_meth']['meth'] === 'TRACK'
		&& $edgeChains['secpreset_cdn_method_connect_v1']['models']['acl_meth']['meth'] === 'CONNECT');
	ext_check('CDN 边缘防护拒绝扫描器 UA、敏感路径与编码路径穿越污染',
		isset($edgeChains['secpreset_cdn_scanner_v1'], $edgeChains['secpreset_cdn_paths_v1'])
		&& strpos($edgeChains['secpreset_cdn_scanner_v1']['models']['acl_header']['val'], 'sqlmap') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '.git') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '.env') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%2e%2e') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%252e') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%2e%2f') !== false
		&& strpos($edgeChains['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%00') !== false);
	ext_check('CDN 边缘防护拒绝污染型重写头 X-Original-URL / X-Rewrite-URL',
		isset($edgeChains['secpreset_cdn_poison_xorig_v1'], $edgeChains['secpreset_cdn_poison_xrewrite_v1'])
		&& $edgeChains['secpreset_cdn_poison_xorig_v1']['models']['acl_header']['header'] === 'X-Original-URL'
		&& $edgeChains['secpreset_cdn_poison_xrewrite_v1']['models']['acl_header']['header'] === 'X-Rewrite-URL');
	ext_check('CDN 边缘防护拒绝方法覆盖头与 Host 覆盖头',
		isset($edgeChains['secpreset_cdn_poison_xmethod_v1'], $edgeChains['secpreset_cdn_poison_xmethod2_v1'],
			$edgeChains['secpreset_cdn_poison_xhttpmethod_v1'], $edgeChains['secpreset_cdn_poison_xorighost_v1'])
		&& $edgeChains['secpreset_cdn_poison_xmethod_v1']['models']['acl_header']['header'] === 'X-HTTP-Method-Override'
		&& $edgeChains['secpreset_cdn_poison_xmethod2_v1']['models']['acl_header']['header'] === 'X-Method-Override'
		&& $edgeChains['secpreset_cdn_poison_xhttpmethod_v1']['models']['acl_header']['header'] === 'X-HTTP-Method'
		&& $edgeChains['secpreset_cdn_poison_xorighost_v1']['models']['acl_header']['header'] === 'X-Original-Host');
	$respMount = null;
	$respTable = false;
	foreach ($GLOBALS['ext_edge_calls'] as $call) {
		if ($call[0] === 'addTable' && $call[1] === '!sec_cdn_edge_resp') {
			$respTable = true;
		}
		if ($call[0] === 'addChain' && $call[1] === 'BEGIN'
			&& isset($call[2]['name']) && $call[2]['name'] === '!sec_cdn_edge_resp') {
			$respMount = $call[2];
		}
	}
	$edgeRespChain = isset($edgeChains['secpreset_cdn_resp_nocache_v1']) ? $edgeChains['secpreset_cdn_resp_nocache_v1'] : null;
	ext_check('CDN 全局响应防缓存污染链拒绝 Set-Cookie 缓存并挂载全局 response BEGIN',
		$respTable && is_array($respMount) && $respMount['action'] === 'table:!sec_cdn_edge_resp'
		&& is_array($edgeRespChain) && $edgeRespChain['table'] === '!sec_cdn_edge_resp'
		&& $edgeRespChain['arr']['action'] === 'continue'
		&& isset($edgeRespChain['models']['acl_header'], $edgeRespChain['models']['mark_response_flag'])
		&& $edgeRespChain['models']['acl_header']['header'] === 'Set-Cookie'
		&& intval($edgeRespChain['models']['acl_header']['regex']) === 1
		&& strpos($edgeRespChain['models']['mark_response_flag']['flagvalue'], 'nocache') !== false
		&& strpos($edgeRespChain['models']['mark_response_flag']['flagvalue'], 'nodiskcache') !== false);
	$respCtor = false;
	foreach ($GLOBALS['ext_access_ctor'] as $ctor) {
		if ($ctor[0] === null && $ctor[1] === 'response') {
			$respCtor = true;
		}
	}
	ext_check('CDN 边缘响应防护作用于全局 response access', $respCtor);
	$edgeHardChain = isset($edgeChains['secpreset_cdn_resp_hardening_v1']) ? $edgeChains['secpreset_cdn_resp_hardening_v1'] : null;
	ext_check('CDN 全局响应链隐藏 Server/X-Powered-By 等指纹并补充安全响应头',
		is_array($edgeHardChain) && $edgeHardChain['table'] === '!sec_cdn_edge_resp'
		&& $edgeHardChain['arr']['action'] === 'continue'
		&& isset($edgeHardChain['models']['mark_remove_header#server'], $edgeHardChain['models']['mark_remove_header#xpowered'])
		&& $edgeHardChain['models']['mark_remove_header#server']['attr'] === 'Server'
		&& $edgeHardChain['models']['mark_remove_header#server']['val'] === '.*'
		&& $edgeHardChain['models']['mark_remove_header#xpowered']['attr'] === 'X-Powered-By'
		&& isset($edgeHardChain['models']['mark_remove_header#aspnet'], $edgeHardChain['models']['mark_remove_header#aspnetmvc'],
			$edgeHardChain['models']['mark_remove_header#generator'], $edgeHardChain['models']['mark_remove_header#runtime'])
		&& $edgeHardChain['models']['mark_remove_header#aspnet']['attr'] === 'X-AspNet-Version'
		&& $edgeHardChain['models']['mark_remove_header#aspnetmvc']['attr'] === 'X-AspNetMvc-Version'
		&& $edgeHardChain['models']['mark_remove_header#generator']['attr'] === 'X-Generator'
		&& $edgeHardChain['models']['mark_remove_header#runtime']['attr'] === 'X-Runtime'
		&& isset($edgeHardChain['models']['mark_add_header#nosniff'], $edgeHardChain['models']['mark_add_header#referrer'])
		&& $edgeHardChain['models']['mark_add_header#nosniff']['attr'] === 'X-Content-Type-Options'
		&& $edgeHardChain['models']['mark_add_header#nosniff']['val'] === 'nosniff'
		&& $edgeHardChain['models']['mark_add_header#referrer']['attr'] === 'Referrer-Policy'
		&& strpos($edgeHardChain['models']['mark_add_header#referrer']['val'], 'strict-origin-when-cross-origin') !== false);
	ext_check('CDN 边缘预设写入版本标记用于后续升级迁移',
		isset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta']['secpreset_cdn_version_v3']));

	/* 模拟旧版边缘链（缺版本标记、旧规则内容）：再次应用应 editChain 刷新并触发同步 */
	unset($GLOBALS['ext_edge_state']['tables']['!sec_cdn_edge_meta']);
	unset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta']);
	$GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge']['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'] = '^/(\\.git)$';
	$GLOBALS['ext_edge_calls'] = array();
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = function ($args) {
		return array('ok' => true, 'changed' => false,
			'features' => array_fill_keys(array('anticc', 'sql', 'upload', 'vcs', 'env', 'backup', 'ip_rate', 'methods', 'scanners'), 'skipped'));
	};
	$rm = $cdn->apply('strict');
	$editSeen = array();
	foreach ($GLOBALS['ext_edge_calls'] as $call) {
		if ($call[0] === 'editChain') {
			$editSeen[] = $call[1] . ':' . (isset($call[2]['name']) ? $call[2]['name'] : '');
		}
	}
	$syncMig = 0;
	foreach ($GLOBALS['ext_api_calls'] as $c) {
		if ($c[0] === 'cdnPrimary' && $c[1] === 'sync_all') {
			++$syncMig;
		}
	}
	ext_check('CDN 边缘旧链缺少版本标记时 editChain 刷新并同步节点',
		is_array($rm) && !empty($rm['ok']) && !empty($rm['changed'])
		&& in_array('!sec_cdn_edge:secpreset_cdn_paths_v1', $editSeen, true)
		&& in_array('!sec_cdn_edge_resp:secpreset_cdn_resp_hardening_v1', $editSeen, true)
		&& strpos($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge']['secpreset_cdn_paths_v1']['models']['acl_reg_path']['path'], '%2e%2e') !== false
		&& isset($GLOBALS['ext_edge_state']['chains']['!sec_cdn_edge_meta']['secpreset_cdn_version_v3'])
		&& $syncMig === 1);

	/* 幂等重复：站点全 skipped、边缘链已存在、无新同步 */
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = function ($args) {
		return array('ok' => true, 'changed' => false,
			'features' => array_fill_keys(array('anticc', 'sql', 'upload', 'vcs', 'env', 'backup', 'ip_rate', 'methods', 'scanners'), 'skipped'));
	};
	$r2 = $cdn->apply('strict');
	$syncCalls2 = 0;
	foreach ($GLOBALS['ext_api_calls'] as $c) {
		if ($c[0] === 'cdnPrimary' && $c[1] === 'sync_all') {
			++$syncCalls2;
		}
	}
	ext_check('CDN 预设重复应用幂等且不重复触发同步',
		is_array($r2) && !empty($r2['ok']) && empty($r2['changed']) && $syncCalls2 === 0);

	/* 部分失败如实报告 */
	$GLOBALS['ext_edge_state'] = array('tables' => array(), 'chains' => array());
	$GLOBALS['ext_edge_calls'] = array();
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = function ($args) {
		if ($args[0] === 'site2') {
			return array('ok' => false, 'changed' => false, 'features' => array('sql' => 'failed'), 'errors' => array('addChain failed'));
		}
		return array('ok' => true, 'changed' => true, 'features' => array('anticc' => 'applied'));
	};
	$rb = $cdn->apply('balanced');
	ext_check('CDN 部分站点失败时 ok=false 并记录失败站点',
		is_array($rb) && empty($rb['ok']) && intval($rb['sites_ok']) === 1
		&& intval($rb['sites_failed']) === 1
		&& strpos(implode(' ', $rb['errors']), 'site2') !== false);

	/* 关闭预设：不调用站点/同步 */
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_access_ctor'] = array();
	$GLOBALS['ext_edge_calls'] = array();
	$ro = $cdn->apply('off');
	ext_check('CDN 预设关闭时不遍历站点也不触发同步',
		is_array($ro) && !empty($ro['ok']) && empty($ro['changed'])
		&& count($GLOBALS['ext_api_calls']) === 0
		&& count($GLOBALS['ext_access_ctor']) === 0);

	/* 新建站点自动套用 */
	$GLOBALS['ext_api_calls'] = array();
	$GLOBALS['ext_setting_mode'] = '';
	$GLOBALS['ext_handlers']['secpreset::applyToVhost'] = array('ok' => true, 'changed' => true, 'features' => array('anticc' => 'applied'));
	$rn = $cdn->applyForNewVhost('newsite');
	ext_check('未启用 CDN 预设时新站不套用',
		is_array($rn) && empty($rn['enabled']) && count($GLOBALS['ext_api_calls']) === 0);
	$GLOBALS['ext_setting_mode'] = 'strict';
	$rn = $cdn->applyForNewVhost('newsite');
	$called = false;
	foreach ($GLOBALS['ext_api_calls'] as $c) {
		if ($c[0] === 'secpreset' && $c[1] === 'applyToVhost' && $c[2] === array('newsite', 'strict')) {
			$called = true;
		}
	}
	ext_check('启用 CDN 预设时新站自动套用对应 Web 档位',
		is_array($rn) && !empty($rn['enabled']) && !empty($rn['ok']) && $called);
}

/* ── 5. 接线源码检查 ── */
$vhostApi = (string) @file_get_contents($web . '/framework/api/vhost.api.php');
ext_check('建站成功后按 CDN 预设自动套用（失败不阻断）',
	strpos($vhostApi, "'cdnpreset', 'applyForNewVhost'") !== false
	&& strpos($vhostApi, 'catch (Throwable') !== false);
$ctl = (string) @file_get_contents($web . '/admin/control/security.ctl.php');
ext_check('后台安全控制器提供 CDN/DNS/全套预设动作与单事务保存',
	strpos($ctl, 'public function applyCdnPreset(') !== false
	&& strpos($ctl, 'public function applyDnsPreset(') !== false
	&& strpos($ctl, 'public function applyFullPreset(') !== false
	&& strpos($ctl, 'cdn_preset_mode') !== false
	&& strpos($ctl, 'dns_preset_mode') !== false
	&& strpos($ctl, "'cdnpreset', 'apply'") !== false
	&& strpos($ctl, "'dnspreset', 'apply'") !== false);
$tpl = (string) @file_get_contents($web . '/admin/view/default/security/add.html');
ext_check('安全页提供 CDN/DNS/全套严格预设按钮',
	strpos($tpl, 'a=applyCdnPreset') !== false
	&& strpos($tpl, 'a=applyDnsPreset') !== false
	&& strpos($tpl, 'a=applyFullPreset') !== false
	&& strpos($tpl, 'CDN 预设安全保护') !== false
	&& strpos($tpl, 'DNS 预设安全保护') !== false
	&& strpos($tpl, '全套严格防御') !== false);
ext_check('安全页文案说明 DNS 缓存污染与 CDN 污染头/全局响应防缓存',
	strpos($tpl, '缓存污染') !== false
	&& strpos($tpl, 'X-HTTP-Method-Override') !== false
	&& strpos($tpl, 'Set-Cookie') !== false);
ext_check('安全页文案说明防屏蔽/抗劫持、HSTS 与 DNS 禁动态更新',
	strpos($tpl, '防屏蔽') !== false
	&& strpos($tpl, 'HSTS') !== false
	&& strpos($tpl, 'allow-update') !== false
	&& strpos($tpl, 'Server') !== false);
$bindApi = (string) @file_get_contents($web . '/framework/api/bind.api.php');
ext_check('BIND 生成器接入预设渲染与在线应用（含校验/重载）',
	strpos($bindApi, 'public function renderNamedConf') !== false
	&& strpos($bindApi, 'public function applySecurityPreset') !== false
	&& strpos($bindApi, 'dns_preset_mode') !== false
	&& strpos($bindApi, 'named-checkconf') !== false
	&& strpos($bindApi, 'reconfig') !== false
	&& strpos($bindApi, 'rate-limit') !== false);

$domainCtl = (string) @file_get_contents($web . '/vhost/control/domain.ctl.php');
ext_check('域名绑定/解绑后触发 Host 白名单刷新',
	substr_count($domainCtl, "'secpreset', 'refreshHostGuard'") >= 2);

$hostcdn = (string) @file_get_contents($web . '/admin/control/hostcdn.ctl.php');
ext_check('CDN 反向代理入口校验域名/目标/端口并清理 HTML 危险字符',
	strpos($hostcdn, 'ep_strip_html_chars') !== false
	&& strpos($hostcdn, 'FILTER_VALIDATE_IP') !== false
	&& strpos($hostcdn, '65535') !== false
	&& strpos($hostcdn, '目标地址格式不正确') !== false);

printf("\nPHP security_preset_ext_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
