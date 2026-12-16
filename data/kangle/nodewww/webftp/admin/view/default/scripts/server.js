var appendcount=0;
/* 后台录入的服务器名/NS/从服务器地址可能含引号或尖括号；拼进弹层 HTML 前
 * 必须做 HTML 转义，避免存储型 XSS（旧实现直接字符串拼接，点击「修改」即执行）。 */
function ep_esc_html(v)
{
	return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function(c) {
		switch (c) {
		case '&': return '&amp;';
		case '<': return '&lt;';
		case '>': return '&gt;';
		case '"': return '&quot;';
		default: return '&#39;';
		}
	});
}
function ep_server_add()
{
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%',background:'#FF6347'});
	dlog.content('');
	var msg = "<form name='server' action='?' method='post' class='ep-form'>";
	msg += "<div class='form-group'><label>服务器名称</label><div class='controls'><input id='server' name='server'></div></div>";
	//msg += "<div class='form-group'><label>服务器IP</label><div class='controls'><input id='ip' name='ip'></div></div>";
	msg += "<div class='form-group'><label>NS</label><div class='controls'><input id='ns' name='ns'></div></div>";
	msg += "<div class='ep-flex ep-gap-2 ep-mt-4'><button type='button' class='btn btn-primary' data-ep-call='server_add'>提交</button></div>";
	msg += "</form>";
	
	$(".epdlg-content").append(msg);
}
function server_add()
{
	var s = $("#server").val();
	var n = $("#ns").val();
	if (n == '') {
		return alert('名称，NS不能为空');
	}
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type:'post',
		url:'?c=servers&a=serverAdd',
		data: {server: s, ns: n},
		success:function(msg) {
			if (msg != '成功') {
				dlog.content(msg);
				return ;
			}
			dlog.content("添加成功,请解析"+ n.slice(0,-1)+ "记录");
		}
	});
	setTimeout(function(){
		window.location = window.location;
	},2000);
}
function ep_server_update(server,ns)
{
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type:'get',
		url : '?c=slave&a=slaveGet',
		data: {server: server},
		dataType:'json',
		success:function(msg){
			var count = msg['count'];
		 	var msg = "<form name='server' action='?' method='post' class='ep-form'>";
		 	if (count <= 0) {
				msg += "<div class='form-group'><label>服务器名称</label><div class='controls'><input id='server' name='server' value='" + ep_esc_html(server) + "'></div></div>";
		 	}
			msg += "<div class='form-group'><label>NS</label><div class='controls'><input id='ns' name='ns' value='" + ep_esc_html(ns) + "'></div></div>";
			msg += "<div class='ep-flex ep-gap-2 ep-mt-4'><button type='button' class='btn btn-primary' data-ep-call='server_update' data-ep-arg0='" + ep_esc_html(server) + "' data-ep-arg1='" + ep_esc_html(ns) + "'>提交</button></div>";
			msg += "</form>";
			$(".epdlg-content").append(msg);
		}	
	});
}
function server_update(oldserver,oldns)
{
	var newserver;
	if (document.getElementById("server") != null && document.getElementById("server") != undefined) {
		newserver = $("#server").val();
	}
	var ns = $("#ns").val();
	if (oldns == ns) {
		return ;
	}
	var data = {ns: ns, oldserver: oldserver};
	if (newserver != 'undefined' && newserver != null) {
		if (newserver != oldserver) {
			data.newserver = newserver;
		}
	}
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
			type: 'post',
			url : '?c=servers&a=serverUpdate',
			data: data,
			success:function(msg){
				if (msg != "成功") {
					return dlog.content(msg);
				}
				window.location.reload();
		}
	});
}

function server_del(s)
{
	if (confirm("这将导致删除该服务器下的所有辅助服务器，确定要删除吗?") === false) {
		return;
	}
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type:'post',
		url: '?c=servers&a=serverDel',
		data: {server: s},
		success:function(msg) {
			if (msg != "成功") {
				dlog.content(msg);
				return ;
			}
			window.location.reload();
		}
	});
}
var busy = "<span class='ep-loader ep-loader-sm'></span>";

function server_init()
{
	if (confirm("确定要初始化吗") === false){
		return ;
	}
	$.ajax({
		type: 'get',
		url : '?c=bind&a=getInit',
		data: null,
		dataType:'json',
		success:function(msg) {
			if (msg['init'] == 1) {
				var c = confirm("检测系统已经初始化，再次初始化有可能导致不可预料的错误，是否需要重新初始化？");
				if (c === false) {
					return;
				}
			}
			var dlog = art.dialog({id:'id22',content:'正在执行请等待...<br>', icon: 'face-smile',left:'50%',top:'20%'});
			var i = 1;
			function next() {
				if (i > 7) {
					return;
				}
				show_msg(i);
				var current = i++;
				$.ajax({
					type: 'post',
					url : '?c=bind&a=init',
					data: {step: current}
				}).done(function(out) {
					$(".epdlg-content").append($('<span>').text(out)).append('<br>');
					if (out != "成功") {
						return;
					}
					next();
				}).fail(function() {
					$(".epdlg-content").append('<span style="color:var(--color-danger)">请求失败</span><br>');
				});
			}
			next();
		}
	});
}
function show_msg(setp)
{
	switch (setp) {
		case 1:
			$(".epdlg-content").append("正在生成线路安全码...");
			break;
		case 2:
			$(".epdlg-content").append("正在创建所需目录...");
			break;
		case 3:
			$(".epdlg-content").append("正在生成bind配置文件...");
			break;
		case 4:
			$(".epdlg-content").append("正在生成域名解析文件...");
			break;
		case 5:
			$(".epdlg-content").append("正在重启域名服务...");
			break;
		case 6:
			$(".epdlg-content").append("正在同步配置...");
			break;
		case 7:
			$(".epdlg-content").append("正在生成域名配置文件...");
			break;
		default :
			break;
	}
}
/**
 * @user server_init
 */
function slave_del(s,sl)
{
	if (confirm("确定要删除?") === false) {
		return;
	}
	var dlog = art.dialog({id:'id22',content:'域名服务器', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type:'post',
		url: '?c=slave&a=slaveDel',
		data: {server: s, slave: sl},
		success:function(msg) {
			if (msg != "成功") {
				dlog.content(msg);
				return;
			}
			window.location.reload();
		}
	});
}
function ep_slave_add(server)
{
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	var msg = "<form name='slave' action='?' method='post' class='ep-form'>";
		msg += "<div class='form-group'><label>服务器名称</label><div class='controls'><input id='server' name='server' value='" + ep_esc_html(server) + "'></div></div>";
		msg += "<div class='form-group'><label>服务器IP</label><div class='controls'><input name='slave' id='slave'></div></div>";
		msg += "<div class='form-group'><label>NS</label><div class='controls'><input id='ns' name='ns'></div></div>";
		msg += "<div class='form-group'><label>安全码</label><div class='controls'><input id='skey' name='skey'></div></div>";
		msg += "<div class='ep-flex ep-gap-2 ep-mt-4'><button type='button' class='btn btn-primary' data-ep-call='slave_add'>提交</button></div>";
		msg += "</form>";
	$(".epdlg-content").append(msg);
}
var slaveupdate = 0;
function ep_slave_update(server,slave,ns)
{
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	var msg = "<form name='slave' action='?' method='post' class='ep-form'>";
		msg += "<div class='form-group'><label>服务器IP</label><div class='controls'><input name='slave' id='slave' value='" + ep_esc_html(slave) + "'></div></div>";
		msg += "<div class='form-group'><label>NS</label><div class='controls'><input id='ns' name='ns' value='" + ep_esc_html(ns) + "'></div></div>";
		msg += "<div class='form-group'><label>安全码</label><div class='controls'><input id='skey' name='skey' type='password' value='' autocomplete='off' placeholder='已保存（留空表示不修改）'></div></div>";
		msg += "<div class='ep-flex ep-gap-2 ep-mt-4'><button type='button' class='btn btn-primary' data-ep-call='slave_update' data-ep-arg0='" + ep_esc_html(server) + "' data-ep-arg1='" + ep_esc_html(slave) + "'>提交</button></div>";
		msg += "</form>";
	$(".epdlg-content").append(msg);
}

function slave_update(server,oldslave)
{
	var newslave = $("#slave").val();
	var ns = $("#ns").val();
	var skey = $("#skey").val();
	if (server == "" || oldslave == ""){
		return alert('程序错误');
	}
	if (newslave == "" || ns == "") {
		return alert("输入各项参数不能为空");
	}
	var data = {server: server, slave: newslave, ns: ns, skey: skey, oldslave: oldslave};
	var url = '?c=slave&a=slaveUpdate';
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type: 'post',
		url : url,
		data: data,
		success:function(msg) {
			if (msg != '成功') {
				dlog.content(msg);
				return;
				//return alert(msg);
			}
			window.location.reload();
		}
	});
}
function slave_add()
{
	var	s= $("#server").val();
	var sk = $("#skey").val();
	var i = $("#slave").val();
	var n = $("#ns").val();
	if (s == "" || sk == "" || i == "" || n == "") {
		return alert("各项参数不能为空");
	}
	var url = '?c=slave&a=slaveAdd';
	var data = {server: s, slave: i, ns: n, skey: sk};
	var dlog = art.dialog({id:'id22',content:'', icon: 'face-smile',left:'50%',top:'20%'});
	dlog.content('');
	$.ajax({
		type: 'post',
		url : url,
		data: data,
		success:function(msg) {
			if (msg != '成功') {
				dlog.content(msg);
				return;
			}
		}
	});
	setTimeout(function(){
		window.location = window.location;
	},2000);
}