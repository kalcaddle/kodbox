<?php

class oauthPlugin extends PluginBase{
	function __construct(){
		parent::__construct();
	}
	public function regist(){
		$this->hookRegist(array(
			'user.commonJs.insert'			=> 'oauthPlugin.echoJs',
			'user.view.options.after'		=> 'oauthPlugin.updateOption',
			'admin.setting.set.before'		=> 'oauthPlugin.adminSetBefore',

			'user.bind.withApp'				=> 'oauthPlugin.bindHook',	// app登录绑定
			'user.bind.bind.before'			=> 'oauthPlugin.bindHook',
			'user.bind.unbind.before'		=> 'oauthPlugin.bindHook',
			'user.bind.bindmetainfo.before'	=> 'oauthPlugin.bindHook',

			'user.bind.log'					=> 'oauthPlugin.logAdd',
			'admin.log.typelist.after'		=> 'oauthPlugin.logType',
			'admin.log.get.after'			=> 'oauthPlugin.logList',
		));
	}
	public function echoJs(){
		$this->echoFile('static/main.js');
	}

	/**
	 * 当前启用的第三方登录渠道；插件 config 是唯一真值。
	 * 渠道（INSTALL_CHANNEL）强制为空，由渠道自身负责登录，避免和渠道配置双写。
	 * @return array 形如 ['qq','weixin']
	 */
	public function loginWithList() {
		if (defined('INSTALL_CHANNEL') && INSTALL_CHANNEL) {
			return array();
		}
		$config = $this->getConfig();
		if (!is_array($config)) {$config = array();}
		// 键不存在才回落默认；null/''/[] 都按“未启用”处理
		$loginWith = array_key_exists('loginWith', $config) ? $config['loginWith'] : 'qq,weixin';
		return $this->formatLoginWith($loginWith);
	}
	private function formatLoginWith($loginWith) {
		$loginWith = is_array($loginWith) ? $loginWith : explode(',', $loginWith.'');
		$loginWith = array_map(function ($value) {
			return trim($value.'');
		}, $loginWith);
		$loginWith = array_filter($loginWith, function ($value) {
			return $value !== '';
		});
		// array_filter 会保留断号 key，json_encode 会变成对象，前端 join 得到空串 => 必须重排
		return array_values($loginWith);
	}

	/**
	 * 指定渠道是否启用；后端入口必须用它做强制校验（勾选只控制入口展示）
	 */
	public function loginWithEnabled($type) {
		return in_array($type.'', $this->loginWithList(), true);
	}

	/**
	 * 第三方登录项重置
	 * @param [type] $options
	 * @return void
	 */
	public function updateOption($options) {
		// $options['system']['options']['loginWith'] = $loginWith;	// admin/set/get均已删除
		$options['system']['options']['loginConfig']['loginWith'] = $this->loginWithList();
		return $options;
	}

	/**
	 * 后台第三方登录设置：只写插件 config，不再写系统 regist.loginWith。
	 * 部分保存不带 loginWith 时直接跳过，避免把已有勾选冲成空。
	 * @return void
	 */
	public function adminSetBefore(){
		if(!Action('user.authRole')->authCan('admin.setting.set')){
			show_json(LNG('explorer.noPermissionAction'),false);
		}
		$data = json_decode(_get($this->in, 'data', ''), true);
		if (!is_array($data) || !array_key_exists('loginWith', $data)) {return;}

		$loginWith = implode(',', $this->formatLoginWith($data['loginWith']));
		unset($data['loginWith']);
		// 从系统设置提交数据中移除，防止内核把它当普通 system_option 落库
		$this->in['data'] = json_encode($data);

		// 渠道强制为空：不保存任何第三方登录项，读取也统一返回空
		if (defined('INSTALL_CHANNEL') && INSTALL_CHANNEL) {
			$loginWith = '';
		}
		$this->setConfig(array('loginWith' => $loginWith));
	}

	public function action($act = 'bind'){
		return Action($this->pluginName . 'Plugin.'.$act.'.index');
	}
	/**
	 * 绑定相关操作请求
	 * @return void
	 */
	public function bind($web=true) {
		$this->checkRequest('POST');
		$method = Input::get('method', 'require');	// oauth/bind/unbind/bindInfo/bindApi
		$action = $this->action();
		// bind/bindWithApp/bindDisplay 仅供 App/服务端内部调用，web 路由不允许直接调，否则可绕过 bindHook 的 App 校验。
		$internal = array('bind', 'bindwithapp', 'binddisplay');
		if (!method_exists($action, $method) || ($web && in_array(strtolower($method), $internal))) {
			show_json(LNG('common.invalidParam').'[method]', false);
		}
		if ($method == 'bindInfo') {
			$type = '';
		} else {
			$type = Input::get('type','require');
		}
		return $action->$method($type);
	}
	/**
	 * 兼容app相关调用
	 * @param array $data
	 * @return void
	 */
	public function bindHook($data){
		$this->checkRequest();
		$act = strtolower(ACT);
		$actions = array(
			'bind' 			=> 'bind',
			'unbind' 		=> 'unbind',
			'bindmetainfo'	=> 'bindInfo',
		);
		if (isset($actions[$act])) {
			$this->in['method'] = $actions[$act];
			return $this->bind(false);
		}
		// app绑定第三方账号：third 只能来自 App 请求，避免网页端用匿名 third 直接登录/绑定。
		// 注意 checkRequest('APP') 依赖 UA/X-Platform，可被伪造，只能作为纵深防御。
		if (isset($this->in['third']) && !empty($data)) {
			$this->checkRequest('APP');
			$this->in['method'] = 'bindWithApp';
			return $this->action()->bindWithApp($data);
		}
		show_json(LNG('common.illegalRequest'), false);
	}
	/**
	 * 认证回调地址
	 * @return void
	 */
	public function callback(){
		$this->display($this->pluginPath.'/static/oauth/index.html');
	}

	// 日志相关
	public function logAdd($action, $data = array()) {
		return $this->action('log')->logAdd($action, $data);
	}
	public function logType($data = array()){
		return $this->action('log')->logType($data);
	}
	public function logList($data = array()){
		return $this->action('log')->logList($data);
	}

	// 限定post请求
	private function checkRequest($type='POST') {
		if ($_SERVER['REQUEST_METHOD'] != 'POST') {
			show_json(LNG('common.illegalRequest'), false);
		}
		if ($type == 'POST') return;
		$device = Action('filter.userCheck')->getDevice();
		if (!$device || $device['type'] != 'app') {
			show_json(LNG('common.illegalRequest'), false);
		}
	}
}