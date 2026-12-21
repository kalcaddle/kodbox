<?php

class adminAnalysis extends Controller{
    public $model;
	function __construct() {
        parent::__construct();
        $this->model = Model('Analysis');
    }

    // 卡片信息
    public function option(){
        $list   = array('user', 'file', 'access', 'server');
        $type   = Input::get('type','in',null,$list);
        $data = $this->applyCache();
        if (!$data) {
            $data = $this->model->option($type);
            $this->applyCache($data);
        }
        show_json($data);
    }

    // 文件使用列表：用户空间、部门空间
    public function table(){
		$type = Input::get('type','in',null,array('user', 'group'));
        $data = $this->applyCache();
        if (!$data) {
            $data = $this->model->listTable($type);
            $this->applyCache($data);
        }
        show_json($data);
    }

    // 文件使用占比
    public function chart(){
        $param = Input::getArray(array(
            'userID'    => array("check"=>"int","default"=>null),
            'groupID'   => array("check"=>"int","default"=>null),
        ));
        $data = $this->applyCache();
        if (!$data) {
            $data = $this->model->fileChart($param);
            $this->applyCache($data);
        }
        show_json($data);
    }

    /**
     * 趋势：userTrend、storeTrend
     * userTrend: 每日增长（regist,写计划任务）、每日登录（log）
     * storeTrend: 使用空间、时间使用——计划任务
     * @return void
     */
    public function trend(){
        $param = Input::getArray(array(
            'type' => array('check' => 'require', 'default' => 'user'), // user/store
            'time' => array('check' => 'require', 'default' => 'day'),  // day/week/month/year
        ));
        $data = $this->applyCache();
        if (!$data) {
            $data = $this->model->trend($param['type'], $param['time']);
            $this->applyCache($data, 3600*2);
        }
        show_json($data);
    }

    // 概览数据存缓存
    private function applyCache($data=false, $timeout=600){
        $in = $this->in; // 以参数为key，避免列表分页失效
        unset($in['URLrouter'],$in['URLremote'],$in['HTTP_DEBUG_URL'],$in['CSRF_TOKEN'],$in['viewToken'],$in['accessToken']);
        $cckey = 'analysis-data-'.md5(json_encode($in));
        if ($data === false) return Cache::get($cckey);
        Cache::set($cckey, $data, $timeout);
    }


    /* --------------------------------- 在线账号管理 --------------------------------- */

    /**
     * 在线用户列表
     * 返回：total/sessionType/userNum/users[ {userID,name,status,local,sessionCount,lastView,sessions[]} ]
     * 说明：local=0 表示该会话的 userID+name 对不上本库 user 表（多为同一 Redis 下的另一套安装）
     * @return bool|array
     */
    public function online(){
        if (!KodUser::isRoot()) return false;

        $sessions = $this->sessionScan();
        $users    = array();
        foreach($sessions as $sid => $it){
            $uid = $it['userID'];
            $key = $uid . '|' . $it['name'];
            if(!isset($users[$key])){
                $user  = Model('User')->getInfo($uid);
                $local = ($user && $user['name'] === $it['name']) ? 1 : 0;
                $users[$key] = array(
                    'userID'  => $uid,
                    'name'    => $local ? $user['name'] : $it['name'],
                    'status'  => $local ? $user['status'] : null,
                    'local'   => $local,
                    'sessionCount' => 0,
                    'lastView' => 0,
                    'sessions' => array(),
                );
            }
            $mm = $it['meta'];
            $users[$key]['sessionCount']++;
            $users[$key]['lastView'] = max($users[$key]['lastView'], (int)$it['lastView']);
            $users[$key]['sessions'][] = array(
                'sid'      => $sid,
                'lastView' => (int)$it['lastView'],
                'expire'   => (int)$it['expire'],
                'inList'   => $mm ? 1 : 0,
                'ip'       => isset($mm['ip']) ? $mm['ip'] : '',
                'ua'       => isset($mm['ua']) ? rtrim($mm['ua'],';') : '',
                'device'   => isset($mm['device']['type']) ? $mm['device']['type'] : '',
            );
        }
        $list = array_values($users);
        usort($list, function($a,$b){ return $b['lastView'] - $a['lastView']; });
        return array(
            'total'       => count($sessions),
            'userNum'     => count($list),
            'sessionType' => $this->sessionType(),
            'users'       => $list,
        );
    }

    /**
     * 踢用户下线
     * 如果要让“记住密码”的旧 token 一起失效，可配置：$config['settings']['remLoginToken']='新值';
     * userID=3：踢某人全部在线会话；all=1：踢所有人（保留自己当前会话）
     * @param integer $userID   指定用户
     * @param integer $all      全部用户
     * @return bool|string|array
     */
    public function offline($userID=0,$all=0){
        if (!KodUser::isRoot()) return false;

        $userID = intval($userID);
        $all    = intval($all);
        if(!$userID && !$all){
            return 'userID 或 all 参数错误';
        }
        $self = (string)KodUser::id();
        if($userID && (string)$userID === $self){
            return '不能踢出自己';
        }
        $killed = 0; $users = array();
        foreach($this->sessionScan() as $sid => $it){
            if($all){
                if((string)$sid === (string)Session::sign()) continue;  // 保留当前请求会话
            }else if((string)$it['userID'] !== (string)$userID){
                continue;
            }
            $this->sessionDel($sid); $killed++;
            $users[$it['userID']] = 1;
        }
        if($userID){
            Cache::remove('userLoginList_'.$userID);
        } else { 
            foreach($users as $uid => $v){ 
                Cache::remove('userLoginList_'.$uid); 
            } 
        }
        return array(
            'userID' => $userID ? $userID : 'all',
            'killed' => $killed,
        );
    }

    private function sessionType(){
        $conf = $this->config['cache'];
        return empty($conf['sessionType']) ? 'file' : $conf['sessionType'];
    }
    // 会话后端对象：复用 Session 正在用的后端实例（CacheRedis / CacheFile / CacheMemcached / Model('Session')）
    private function sessionHandle(){
        if(!empty(Session::$handle)) return Session::$handle;
        $cache = $this->config['cache'];
        $type  = $this->sessionType();
        $conf  = isset($cache[$type]) ? $cache[$type] : array();
        if($type == 'redis'){
            return new CacheRedis($conf,$cache['cacheTime']);
        }
        if($type == 'file'){
            $conf['path'] = rtrim($conf['path'],'/').'/session/';
            return new CacheFile($conf,$cache['cacheTime']);
        }
        if($type == 'memcached'){
            return new CacheMemcached($conf,$cache['cacheTime']);
        }
        return Model('Session');
    }
    private function sessionParse($raw){
        if(!is_string($raw) || $raw === '') return null;
        $d = unserialize_safe($raw); // 与 Session::getBySign 同一套反序列化
        if(!is_array($d) || empty($d['kodUser']) || !is_array($d['kodUser'])) return null;
        if(empty($d['kodUser']['userID'])) return null;
        return $d;
    }
    private function sessionScan(){
        $h   = $this->sessionHandle();
        $out = array();
        $add = function($sid,$raw,$expire) use (&$out){
            $d = $this->sessionParse($raw);
            if(!$d) return;
            $out[$sid] = array(
                'userID'   => (string)$d['kodUser']['userID'],
                'name'     => isset($d['kodUser']['name']) ? $d['kodUser']['name'] : '',
                'lastView' => isset($d['lastViewTime']) ? (int)$d['lastViewTime'] : 0,  // 最后一次访问时间
                'expire'   => (int)$expire,
            );
        };
        if($h instanceof CacheRedis){
            // $h->handle 是已连好、已 auth/select 的原始 redis 客户端; 会话键=裸 sid
            $r = $h->handle;
            if($r && !$h->isCluster){
                $it = null;
                do{
                    $keys = $r->scan($it,null,500);
                    if($keys === false) break;
                    foreach($keys as $sid){
                        if(strlen($sid) != 32 || !ctype_xdigit($sid) || isset($out[$sid])) continue;
                        $add($sid,$h->get($sid),$r->ttl($sid));
                    }
                }while($it);
            }
        }elseif($h instanceof CacheFile){
            // $h->cachePath 已带 /session/ 后缀, 文件名是 cache_<sid>.php
            foreach((array)glob($h->cachePath.'cache_*.php') as $file){
                $mtime = (int)filemtime($file);
                if($mtime < time()) continue;   // 与 CacheFile::get 一致：过期文件视为不存在
                $sid = substr(basename($file,'.php'),strlen('cache_'));
                $add($sid,substr(file_get_contents($file),strlen($h->prefix)),$mtime - time());
            }
        }elseif($h instanceof CacheMemcached){
            // memcached 没有 SCAN/KEYS：只能靠 getAllKeys()（php-memcached>=3.0，且只对单机有意义）
            foreach($this->memcachedKeys($h->handle) as $sid){
                if(!is_string($sid) || strlen($sid) != 32 || !ctype_xdigit($sid) || isset($out[$sid])) continue;
                $raw = $h->get($sid);
                if($raw === false) continue;
                $d = $this->sessionParse($raw);
                if(!$d) continue;
                // 拿不到单键 TTL：按 lastViewTime + sessionTime 估算剩余时间
                $ttl = Session::$sessionTime ? Session::$sessionTime : 14400;
                $expire = max(0, $ttl - max(0, time() - (int)_get($d,'lastViewTime',time())));
                $add($sid,$raw,$expire);
            }
        }else{
            // database: Session::$handle 就是 Model('Session')
            $rows = $h->where(array('expires'=>array('gt',time())))->select();
            foreach((array)$rows as $row){
                $add($row['sign'],$row['content'],(int)$row['expires'] - time());
            }
        }
        // 设备列表缓存只读补充(ip/ua/device)；Cache::get 不会像 userListLoad 那样剪枝回写
        $listMap = array();
        foreach($out as $it){
            $uid = $it['userID'];
            if(!isset($listMap[$uid])){ $listMap[$uid] = Cache::get('userLoginList_'.$uid); }
        }
        foreach($out as $sid => $it){
            $mm = isset($listMap[$it['userID']]) && is_array($listMap[$it['userID']])
                ? $listMap[$it['userID']] : array();
            $out[$sid]['meta'] = isset($mm[$sid]) ? $mm[$sid] : array();
        }
        return $out;
    }
    // memcached 键枚举：Memcached::getAllKeys() 返回的是"正在使用的键"快照。
    // 仅对 php-memcached >= 3.0 的单台 memcached 有意义——多 server 时返回的是 [serverIndex => [keys]] 嵌套数组
    private function memcachedKeys($handle){
        if(!$handle || !method_exists($handle,'getAllKeys')) return array();
        $keys = $handle->getAllKeys();
        if(!is_array($keys)) return array();
        $out = array();
        foreach($keys as $k){
            if(is_array($k)){ foreach($k as $kk){ if(is_string($kk)) $out[] = $kk; } }
            else if(is_string($k)) $out[] = $k;
        }
        return $out;
    }
    private function sessionDel($sid){
        // 三种后端同一个入口: redis del / file unlink / database delete
        $this->sessionHandle()->remove($sid);
    }
}