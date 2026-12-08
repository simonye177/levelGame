<?php
/**
 * @desc 用户信息相关控制器
 * @author jasonyu
 * @date 2013-12-16
 */
 class User_Controller extends Personal_Controller{
     /**
      * H5扫码登录的创建和查询不依赖当前登录会话，避免Personal_Controller拦截匿名轮询。
      */
     public function __construct() {
         global $_INPUT;
         $action = isset($_INPUT['action']) ? $_INPUT['action'] : '';
         if ($action === 'user.h5CreateQrCode' || $action === 'user.h5CheckQrLogin') {
             return;
         }
         parent::__construct();
     }

     /**
      * 创建H5扫码登录授权码。授权码仅保存30秒，并且只允许绑定一次。
      */
     public function h5CreateQrCode() {
         $code = bin2hex(function_exists('random_bytes') ? random_bytes(16) : openssl_random_pseudo_bytes(16));
         $expireTime = time() + 30;
         $payload = array('status' => 0, 'expireTime' => $expireTime);
         REDIS('usercache')->set('H5_QR_LOGIN_' . $code, json_encode($payload), 30);
         return $this->ret(array('code' => $code, 'expireTime' => $expireTime));
     }

     /**
      * 查询扫码登录结果。成功时复用core.login的api_ver=2返回结构，前端可以直接按普通登录处理。
      */
     public function h5CheckQrLogin() {
         global $_INPUT;
         $code = isset($_INPUT['code']) ? trim($_INPUT['code']) : '';
         if ($code === '') {
             return $this->ret('', 1000, '授权码无效');
         }

         $redis = REDIS('usercache');
         $key = 'H5_QR_LOGIN_' . $code;
         $raw = $redis->get($key);
         $payload = $raw ? json_decode($raw, true) : array();
         if (empty($payload) || empty($payload['expireTime']) || intval($payload['expireTime']) <= time()) {
             $redis->del($key);
             return $this->ret('', 1001, '授权码已过期');
         }

         if (empty($payload['mid'])) {
             return $this->ret(array('status' => 0, 'expireTime' => intval($payload['expireTime'])));
         }

         // 首次查询时刷新H5 token，后续轮询直接返回同一份登录结果，避免重复刷新token。
         if (!empty($payload['result'])) {
             return json_decode($payload['result'], true);
         }

         $lockKey = $key . '_LOCK';
         if (!$redis->setnxex($lockKey, 1, 3)) {
             return $this->ret(array('status' => 0, 'expireTime' => intval($payload['expireTime'])));
         }
         $mid = intval($payload['mid']);
         $user = Model::getInstance('users.users')->get($mid);
         if (empty($user)) {
             $redis->del($lockKey);
             return $this->ret('', 1002, '用户信息不存在');
         }
         $token = substr(md5($mid . '@' . microtime(true) . '@h5qr'), 0, 20);
         Model::getInstance('users.users')->setuinfo(array('idcard' => $token), $mid);
         Model::getInstance('usercache.usercache', 'redis')->newSet($mid, array('idcard' => $token));

         $oldInput = $_INPUT;
         $_INPUT = array(
             'action' => 'core.login',
             'api_ver' => 2,
             'login_type' => 23,
             'utype' => 19,
             'in_h5' => 1,
             'app' => intval($payload['app']) ?: 6601002,
             'appid' => intval($payload['app']) ?: 6601002,
             'version' => '1.0.0.0',
             'regionid' => intval($payload['regionid']) ?: get_region_id(intval($payload['app']) ?: 6601002),
             'cid' => intval($payload['cid']),
             'userToken' => $token,
             'param' => json_encode(array('timestamp' => time())),
             'ip' => getip(),
         );
         try {
             $loginResult = (new Core_Controller())->login();
         } finally {
             $_INPUT = $oldInput;
         }
         if (!is_array($loginResult) || intval($loginResult['code']) !== 200) {
             $redis->del($lockKey);
             return $loginResult;
         }

         $payload['result'] = json_encode($loginResult);
         $redis->set($key, json_encode($payload), max(1, intval($payload['expireTime']) - time()));
         $redis->del($lockKey);
         return $loginResult;
     }

     /**
      * APP已登录用户绑定H5授权码。用户身份取自Personal_Controller验证后的在线会话。
      */
     public function bindQrLogin() {
         global $_INPUT;
         $code = isset($_INPUT['code']) ? trim($_INPUT['code']) : '';
         if ($code === '' || empty($this->_online['mid'])) {
             return $this->ret('', 1000, '参数无效');
         }
         $redis = REDIS('usercache');
         $key = 'H5_QR_LOGIN_' . $code;
         $raw = $redis->get($key);
         $payload = $raw ? json_decode($raw, true) : array();
         if (empty($payload) || empty($payload['expireTime']) || intval($payload['expireTime']) <= time()) {
             $redis->del($key);
             return $this->ret('', 1001, '授权码已过期');
         }
         if (!empty($payload['mid'])) {
             return $this->ret('', 1002, '授权码已使用');
         }
         $lockKey = $key . '_BIND_LOCK';
         if (!$redis->setnxex($lockKey, 1, 3)) {
             return $this->ret('', 1003, '授权码正在处理中');
         }
         $latest = $redis->get($key);
         $payload = $latest ? json_decode($latest, true) : array();
         if (empty($payload) || empty($payload['expireTime']) || intval($payload['expireTime']) <= time()) {
             $redis->del($lockKey);
             $redis->del($key);
             return $this->ret('', 1001, '授权码已过期');
         }
         if (!empty($payload['mid'])) {
             $redis->del($lockKey);
             return $this->ret('', 1002, '授权码已使用');
         }
         $mid = intval($this->_online['mid']);
         $cid = Model::getInstance('common.cidmap')->getCidByMid($mid);
         $payload['mid'] = $mid;
         $payload['cid'] = intval($cid);
         $payload['app'] = intval($this->_online['app_id']);
         $payload['regionid'] = get_region_id($payload['app']);
         $redis->set($key, json_encode($payload), max(1, intval($payload['expireTime']) - time()));
         $redis->del($lockKey);
         return $this->ret(array('status' => 1));
     }
     public static  $h5SuperSendTimeCfg = [
//         'startTime' => '2025-06-30 00:00:00',
//         'endTime' => '2028-08-30 12:00:00',
         'startTime' => '2025-07-31 00:00:00',
         'endTime' => '2025-08-31 12:00:00',
     ];

    public static $COLLECT_PHONE_AWARD_NOBLE =  [
         0=>20,
         1=>40,
         2=>60,
         3=>80,
         4=>100,
         5=>120,
         6=>140,
         7=>160,
         8=>180,
         9=>200,
         10=>220,
         11=>240,
         12=>260,
         13=>280,
         14=>300,
         15=>320,
         16=>340,
         17=>360,
     ];

     public static $COLLECT_PHONE_AWARD_2 = ['type'=>1977,'num'=>1];
     const COLLECT_PHONE_BIND_MAX = 10;//最多綁定到10個mid
     const COLLECT_PHONE_BIND_TIPS = 'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/4wxyevjx.png';

     public static $allowedFileExt = array( 'gif', 'jpeg', 'jpg', 'png' );
 	 public static $allowedMaxSize = 1048576;
     /**
      * 设置用户资料奖励金币
      */
     const SET_INFO_AWARD = 500;

     const LOBBY_THEME_NO_CHANGE_TIMES = 1;//选择不更换的累计次数
     const LOBBY_THEME_NEW_COMEER_REG_DAYS = 7;//新注册x天内推荐他用新手模式
     const LOBBY_THEME_FIRST_CHANGE_MONEY = 4000;//首次切换获得4000银币
     const LOBBY_THEME_FIRST_CHANGE_MONEY_STOP_REG_TIME = 1785945600;//2026-08-06 00:00:00（北京时间）起注册的用户不再发放
     const LOBBY_THEME_PLAY_SUM = 5;//某个玩法点击后客户端上报累计次数最大值，必须>=n次，才符合推荐条件
     const LOBBY_THEME_COUNT_DOWN = 15;//banner上 不切换按钮的倒计时秒数


     private $iconareas = array(
         1=>'經典',
         //5=>'星享',
     );
     // 1.只能新增，如果某个头像要换，则只能下架它！ 2./data/wwwroot/dfqp/data/systemicon下要同步上传你新加的图片！
 	private $iconlist = array(
 	    ['type'=>1,'levelNeed'=>0,'index'=>1,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/3vl6mef9.png'],
        ['type'=>1,'levelNeed'=>0,'index'=>2,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/z9uwo28z.png'],
        ['type'=>1,'levelNeed'=>0,'index'=>3,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/l4rq391z.png'],
        ['type'=>1,'levelNeed'=>0,'index'=>4,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/za8bo5zx.png'],
        ['type'=>1,'levelNeed'=>10,'index'=>5,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/noxdoxov.png'],
        ['type'=>1,'levelNeed'=>10,'index'=>6,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/lxnl2sq8.png'],
        ['type'=>1,'levelNeed'=>10,'index'=>7,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/uhx3bcx9.png'],
        ['type'=>1,'levelNeed'=>20,'index'=>8,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/co84vk6w.png'],
        ['type'=>1,'levelNeed'=>20,'index'=>9,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/qcmn6dlb.png'],
        ['type'=>1,'levelNeed'=>20,'index'=>10,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/vhsv86w3.png'],
        ['type'=>1,'levelNeed'=>30,'index'=>11,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/bvc18ppx.png'],
        ['type'=>1,'levelNeed'=>30,'index'=>12,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/8rqyzl6x.png'],
        ['type'=>1,'levelNeed'=>30,'index'=>13,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/ln82znsq.png'],
        ['type'=>1,'levelNeed'=>40,'index'=>14,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/2vxw2c11.png'],


        //分割線-----------------
//        ['type'=>5,'levelNeed'=>2,'index'=>1,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/roomlevelicon/swux86kv.png'],
//        ['type'=>5,'levelNeed'=>2,'index'=>2,'url'=>'http://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/roomlevelicon/58tu0ntx.png'],
    );
 	 const  urlHeadPart = 'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/icon/';
 	 const  USER_SYSTEMICON_HASH = 'user_systemicon_hash';
     const  USER_SYSTEMICON_HISTORY_HASH = 'user_systemicon_history_hash';
     const  USER_SYSTEMICON_CACHEHEAD_TIME_HASH = 'user_systemicon_cachehead_time_hash';//存储备份头像的时间戳
     const  USER_SYSTEMICON_SUBKEY_HASH = 'user_systemicon_subkey_hash';//subkey
     const  USER_ANONYMOUS_INFO_HASH = 'user_anonymous_info_hash';//匿名信息






     // 查询反馈状态     * http://192.168.204.13/dfqp/index.php?action=user.getFeedbackInfo&mid=54
     public function getFeedbackInfo(){
         global $_INPUT;
         $mid 			= isset($_INPUT['mid']) ? $_INPUT['mid'] : '';
         $aRet = array();
         // 取得用户信息
         $userData = Model::getInstance('games.feedbacklist')->getBy($mid);
         if ($userData) {
             $expireTime = $userData['fabidTime'];
             $reasonUser = $userData['reasonUser'];
             $reason = $userData['reason'];
             if ($expireTime == -1) {//永久封禁
                 $aRet['status'] = 1;
                 $aRet['expireTime'] = -1;
                 $aRet['reason'] = $reasonUser;
             } elseif ($expireTime > time()) {//临时封禁
                 $aRet['status'] = 2;
                 $aRet['expireTime'] = $expireTime;
                 $aRet['reason'] = $reasonUser;
             } else {
                 $aRet['status'] = 0;
                 $aRet['expireTime'] = 0;
                 $aRet['reason'] = '';
                 Model::getInstance('games.feedbacklist')->delBy($mid);
             }
         }else{
             $aRet['status'] = 0;
             $aRet['expireTime'] = 0;
             $aRet['reason'] = '';
         }
         $aRet['email'] = 'springthunder2017@gmail.com';
         $aRet['title'] = '#s26#cc8d2fa您的賬戶已經進入反饋黑名單，暫時無法進行反饋哦；您可以通過fb開心鬥一番主頁咨詢或郵件到#cf9d896springthunder2017@gmail.com#cc8d2fa進行申訴。';
         $aRet['err'] = 0;
         return $this->ret($aRet);
     }
     //// http://192.168.204.13/dfqp/index.php?action=user.moneyInfo&mid=5992
     public function moneyInfo(){
         global $_INPUT;
         $mid 			= isset($_INPUT['mid']) ? $_INPUT['mid'] : '';
         $in_h5 			= isset($_INPUT['in_h5']) ? $_INPUT['in_h5'] : 0;

//         App::$log->add(Log::DEBUG, "moneyInfo | _INPUT=> ".json_encode($_INPUT));
         if ($mid == 0){
             $mid = $this->_online['mid'];
         }
         $aRet = array();
         if($userInfo = Model::getInstance('games.gameinfo')->getone($mid)){
             $aRet['money']	= $userInfo['money'];//当前银币数
             $aRet['crystal']= $userInfo['crystal'];//当前金条数
         }
         if ($in_h5 == 1){
             $willExpireScoreInfo = Model::getInstance("games.benefitscore")->getWillExpireScoreInfo($mid);//即将过期积分
             $totalScore = Model::getInstance("games.benefitscore")->getTotalScore($mid);//未过期的总积分
             $scoreThisMonth = Model::getInstance("games.benefitscore")->getScore($mid);//本月积分

             $aRet['scoreTicketNum'] = intval($totalScore);
             $aRet['scoreTicketWillExpireNum'] = intval($willExpireScoreInfo['score']);
             $aRet['scoreTicketWillExpireTime'] = intval($willExpireScoreInfo['expireTime']);
             $aRet['scoreThisMonth'] = intval($scoreThisMonth);
         }

         $aRet['err'] = 0;
         return $this->ret($aRet);
     }
     //处理香港、台湾用户默认头像
     private function disUserAvatar($region, &$user){
         App::$log->add(Log::DEBUG, "disUserAvatar | x  1");

         if($user['icon']){
             return true;
         }
         $url = CFG('@core', 'cdn.url');
         //性别女
         if($user['sex'] == 2){
             $user['icon'] = $url . 'images/avatar/' . $region . '_2.png';
             $user['icon_big'] = $url . 'images/avatar/' . $region . '_2.png';
         }else{
             App::$log->add(Log::DEBUG, "disUserAvatar | x  2");

             $user['icon'] = $url . 'images/avatar/' . $region . '_1.png';
             $user['icon_big'] = $url . 'images/avatar/' . $region . '_1.png';
         }
         return true;
     }
     public function h5Report()
     {
         global $_INPUT;
         $cid = isset($_INPUT['cid']) ? $_INPUT['cid'] : 0;
         $regionid = $_INPUT['regionid'];
         $reportKey = isset($_INPUT['reportKey']) ? $_INPUT['reportKey'] : 0;

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
         );
         if (!strlen($reportKey)) {
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         if ($reportKey === 'h5_act_visit'){
             //打开一次就统计一次
             Model::getInstance('main.payment')->h5VisitStatic($_INPUT['regionid']);
         }

         $ret['err'] = 0;
         $ret['errMsg'] = 'success';
         return $this->ret($ret);
     }
 	/**
 	 * @desc 获取用户信息
     * http://192.168.204.13/dfqp/index.php?action=user.getuinfo&cid=33&mid=5992
 	 */
 	public function getuinfo(){
 		global $_INPUT;
		$cid			= isset($_INPUT['cid']) ? $_INPUT['cid'] : 0;
 		$mid 			= isset($_INPUT['mid']) ? $_INPUT['mid'] : 0;
		$region			= get_region_id($_INPUT['app']);
 		$flag_users 	= false;
 		$flag_gameinfo 	= false;
 		$flag_friend 	= false;
 		$flag_maxRank 	= false;
 		$flag_isVip 	= false;  //判断是否需要是否是vip字段
 		$fields 		= isset($_INPUT['fields']) && !empty($_INPUT['fields'])?explode(",",$_INPUT['fields']):array();
 		$fields_users 	= array('reg_time','login_time','status','vip_time','vip_level','platform_id','platform_type',
 								'nick','sex','icon','icon_big','hometown','city','email','phone','realname',
 								'idcard','org_app','org_channel','channel_id');
 		$fields_gameinfo = array('money','safebox','totalmoney','exp','level','silver');
		$disabledIcon = in_array((int)$_INPUT['app'], (array)CFG('misc', 'sarft_examining_apps'));

		//针对官网特殊处理下
        if ($_INPUT['in_h5'] == 1){
            $region = $_INPUT['regionid'];
        }

		if($cid) {
			$mid = Model::getInstance('common.cidmap')->getMidByCid($cid, $region);
		}
 		if(empty($mid) || $mid <= 0){
 			$mid = $this->_online['mid'];
 		}
 		if (!empty($fields)){
 			foreach ($fields as $field){
 				if (in_array($field, $fields_users)){
 					$flag_users = true;
 				} else if (in_array($field, $fields_gameinfo)){
 					$flag_gameinfo = true;
 				}
 			}
 		} else {
 			$flag_users = true;
 			$flag_gameinfo = true;
 		}
 		/*附加参数*/
 		$flag_friend 	= in_array('is_friend', $fields);
 		$flag_maxRank 	= in_array('max_rank', $fields);
 		$flag_isVip 	= in_array('is_vip', $fields);
        $flag_isRankPos 	= in_array('is_rank', $fields);

 		////////////
 		$objuser 		= Model::getInstance('usercache', 'redis');  //factory('数据库名.Model名[表名]')
 		$objgame 		= Model::getInstance('games.gameinfo');
 		$baseinfo 		= $flag_users ? $objuser->get($mid) : array();
 		$gameinfo 		= $flag_gameinfo ? $objgame->getone($mid) : array();
 		empty($baseinfo) ? $baseinfo = array():NULL;
 		empty($gameinfo) ? $gameinfo = array():NULL;

        $this->disUserAvatar($region, $baseinfo);

        isset($baseinfo['icon']) && $disabledIcon ? ($baseinfo['icon'] = ''):NULL;
 		isset($baseinfo['icon_big']) && $disabledIcon ? ($baseinfo['icon_big'] = ''):NULL;
 		$baseinfo = array_merge($baseinfo,$gameinfo);
 		if (!empty($fields)) {
 			$temp = array('mid'=>$mid);
 			foreach ($fields as $field){
 				$temp[$field] = isset($baseinfo[$field]) ? $baseinfo[$field]:'';
 			}
 			$baseinfo = $temp;
 		}

        //填充CID
		if($flag_users) {
			$baseinfo['cid'] = (int)Model::getInstance('common.cidmap')->getCidByMid($mid);
        }
 		//获取是否是好友关系
 		if($flag_friend) {
 			$objfriends = Model::getInstance('friends.friends');
 			$isFriend = $objfriends->isFriend($mid,$this->_online['mid']);
 			$baseinfo['is_friend'] = $isFriend ? 1 : 0;

 			//新增 好友亲密度查询
            if($mid != $this->_online['mid']){
                $modelUsers = Model::getInstance('users.users');
                $user = $modelUsers->get($this->_online['mid']);
                $extData = isset($user['extdata'])?json_decode($user['extdata'],true):array();
                $friends = isset($extData['friends'])?$extData['friends']:array();
                $friendship = isset($friends[$mid])?$friends[$mid]:0;
                $baseinfo['friendship'] = intval($friendship);
            }else{
                $baseinfo['friendship'] = 0;
            }
        }
 		//获取（钻石、富豪、今日金币、今日经验、）四排行榜中最高排行 没用，先注释掉
// 		if($flag_maxRank) {
// 			$rankobj = Model::getInstance('ranknew.rank','redis');
//			$myFh = $region == 2 ? array() : (App::$area == "hkqp")?$rankobj->getUrankNew('fhrank',$mid):$rankobj->getUrank('fhrank',$mid);
// 			$myJb = (App::$area == "hkqp")?$rankobj->getUrankNew('jbrank',$mid):$rankobj->getUrank('jbrank',$mid);
// 			$myJy = (App::$area == "hkqp")?$rankobj->getUrankNew('jyrank',$mid):$rankobj->getUrank('jyrank',$mid);
// 			$myFh['account'] = '富豪榜 第%d名';
// 			$myJy['account'] = '经验榜 第%d名';
// 			if( in_array(get_region_id($_INPUT['app']), array(2,3)) ) {
// 				$myJb['account'] = '赚金榜 第%d名';
// 				$myRank = array_merge_recursive($region == 2 ? array() : $myFh,$myJb,$myJy);
// 			} else {
// 				$myJb['account'] = '资产榜 第%d名';
// 				$myRank = array_merge_recursive($myFh,$myJb,$myJy);
// 			}
// 			$Ranks = $myRank['curpos'];
// 			$rankDesc = $myRank['account'];
// 			unset($myRank);
// 			$none_rank = true;
// 			foreach ($Ranks as $key => $value) {
// 				if($value > 0) {
// 					if(isset($temp_high) && $temp_high > $value) {
// 						$temp_high = $value;
// 						$baseinfo['max_rank'] = sprintf($rankDesc[$key],$value);
// 					}elseif($none_rank){
// 						$temp_high = $value;
// 						$baseinfo['max_rank'] = sprintf($rankDesc[$key],$value);
// 					}
// 					$none_rank = false;
// 				}
// 			}
// 			unset($temp_high);
// 			if($none_rank) {
// 				$baseinfo['max_rank'] = '未进榜';
// 			}
// 		}

        $baseinfo['max_rank'] = '';

        //获取是否是vip的信息
 		if($flag_isVip) {
 			$propscache = Model::getInstance('props.propscache','redis');
 			if($propscache->isVip($mid)) {
 				$baseinfo['is_vip'] = 1;
 			}else{
 				$baseinfo['is_vip'] = 0;
 			}
 		}

 		if($flag_isRankPos){
            $userobj = Model::getInstance('usercache.usercache','redis');
            $uinfo   = $userobj->get( $mid );

            //返回mid在财富榜里的排名
            $type = 'FH';
            $flag = 1;
            $rankobj = Model::getInstance('ranknew.rank','redis');
            $type = $rankobj->getRankType( $type );
            $urank = $rankobj->getUrankNew( $type, $mid, $flag );
            if ( !empty( $uinfo ) && $urank ){
                $baseinfo['is_rank'] = $urank['curpos'];//实时排名;
            }
        }

 		//如果居住地为空返回默认值
 		if( $_INPUT['app'] && (empty($fields) || in_array('city', $fields)) && empty($baseinfo['city']) ) {
 			$baseinfo['city'] = getDefaultCity($_INPUT['app']);
 		}

 		//新增星享等级查询
        $nobleLevel = Model::getInstance('users.usersnoble')->getNobleLevel($mid);
        $baseinfo['nobleLevel'] = intval($nobleLevel);

        $letterInfo = Model::getInstance("games.niceaccount")->getLetterInfoByCid($cid);
        $baseinfo['letterId'] = ($letterInfo['letterId']);

        return $this->ret($baseinfo);
 	}

     /**
      * 好友昵称设置备注名
      * http://192.168.204.13/dfqp/index.php?action=user.remarkFriendNick&mid=5992&friendMid=5993&markNick=tom
      * 空也可以保存，表示删除备注名
      */
     public function remarkFriendNick()
     {
         global $_INPUT;
         $friendMid = isset($_INPUT['friendMid']) ? intval($_INPUT['friendMid']) : -1;//
         $markNick = isset($_INPUT['markNick']) ? ($_INPUT['markNick']) : -1;//
         $mid = $this->_online['mid'];
         $appid= $this->_online['app_id'];
         $regionid = get_region_id($appid);

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '你們不是好友關係',
             '3' => '請輸入備註名',
             '4' => '你不能備註自己哦',
         );
         if ($friendMid == -1 || $friendMid == -1) {
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         if ($mid == $friendMid){
             $ret['err'] = 4;
             $ret['errMsg'] = $switchErr[$ret['err']];
             return $this->ret($ret);
         }

         //判断是否是好友关系
         $friends_mid =Model::getInstance('users.users')->getFriends($mid);
         App::$log->add(Log::DEBUG,"remarkFriendNick | mid={$mid} friends_mid=>".json_encode($friends_mid));
         if(in_array($friendMid,$friends_mid) == false){
             App::$log->add(Log::DEBUG,"remarkFriendNick | mid={$mid} err 1");

             $ret['err'] = 2;
             $ret['errMsg'] = $switchErr[$ret['err']];
             return $this->ret($ret);
         }

         $info = Model::getInstance('games.friendmarknick')->getNickBy($mid,$friendMid);
         App::$log->add(Log::DEBUG,"remarkFriendNick | mid={$mid} xx 1");

         if (empty($info)){
            if (strlen($markNick) == 0){
                $ret['err'] = 3;
                $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                return $this->ret($ret);
            }
            $insertId = Model::getInstance('games.friendmarknick')->insert($mid,$friendMid,$markNick);
             App::$log->add(Log::DEBUG,"remarkFriendNick | mid={$mid} xx 2");

         }else{
            if (strlen($markNick) == 0){
                //刪除
                Model::getInstance('games.friendmarknick')->deleteNickBy($mid,$friendMid);
            }else{
                //修改
                $ups = [];
                $ups['markNick'] = $markNick;
                $ups['time'] = time();
                Model::getInstance('games.friendmarknick')->setuinfo($ups, $mid,$friendMid);
                App::$log->add(Log::DEBUG,"remarkFriendNick | mid={$mid} xx 3");

            }
        }
         App::$log->add(Log::DEBUG,"remarkFriendNick | mid={$mid} seccess");
         $ret['friendMid'] = $friendMid;
         $ret['markNick'] = $markNick;

         $ret['err'] = 0;
         $ret['errMsg'] = 'success';
         return $this->ret($ret);
     }

     /**
      * @desc 使用改名卡(昵称唯一实名)
      * 已实名的，后续只能通过改名卡改名字
      * http://192.168.204.13/dfqp/index.php?action=user.onlyName&mid=54&boxItemID=643&itemNum=1&nick=tom
      */
     public function onlyName()
     {
         global $_INPUT;
         $propType = isset($_INPUT['boxItemID']) ? intval($_INPUT['boxItemID']) : -1;//
         $propNum = isset($_INPUT['itemNum']) ? intval($_INPUT['itemNum']) : -1;//
         $nick = isset($_INPUT['nick']) ? esc($_INPUT['nick']) : '';//
         $mid = $this->_online['mid'];
         $appid= $this->_online['app_id'];
         $regionid = get_region_id($appid);
         require_once App::$path . 'lib/filters/word.php';

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '改名卡不足',
             '3' => '該昵稱已被佔用',
             '4' => '昵稱不能帶特殊符號',
             '5' => '昵稱不能帶特殊表情',
             '6' => '昵稱不能帶敏感詞',
             '7' => '3天内只能改名一次',
             '8' => '改名卡扣除失敗，請聯繫客服',
             '9' => '您的暱稱涉嫌違規，無法更改',
         );
         if ($propType == -1 || $propNum == -1 || $nick == '') {
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

        $bNoChange = Model::getInstance('games.resetnickrecord')->getNoChangeLimit($mid);
        if ($bNoChange == 1) {
            $ret['err'] = 9;
            $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
            return $this->ret($ret);
        }

         //先检测改名卡个数
         $propsInfo = Model::getInstance("props.propscache", "redis")->propsRawInfo($mid);
         $hasCardsNum = 0;
         foreach ($propsInfo as $k=>$v){
             if($propType == $v['propsType']){
                 $hasCardsNum = $v['allowTimes'];
             }
         }
         if($hasCardsNum < $propNum){
             $ret['err'] = 2;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         if ($regionid == 445){
             $nameLen = 36;
         }else{
             $nameLen = 20;
         }
         $nick1 = mb_substr(str_replace(array("/", "\\"), '', $_INPUT['nick']), 0, $nameLen, 'utf-8');
         if($nick1 !== $nick){
             $ret['err'] = 4;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $nick2 = $this->replaceSpecialChar($nick1);
         if($nick1 != $nick2){
             $ret['err'] = 4;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $whiteList = [2187143,2187260,4670050];

         $nickName = Filters_Word::filterContent($nick2);
         if($nickName != $nick2){
             $ret['err'] = 6;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         $redis_goodspmode = REDIS('goodspmode');//迁移到goodspmode

         $key_setnick = 'ONLYNICK_COOLDOWN_';
         $key_nicktomid = 'ONLYNICK_NICK_TO_MID';
         $key_midtonick = 'ONLYNICK_MID_TO_NICK';

         //检测3天内是否改名过
         $info_setnick = $redis_goodspmode->get($key_setnick.$mid);
         if(!empty($info_setnick) && !in_array($mid,$whiteList)){//白名单里没有3天的限制
             $ret['err'] = 7;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $info_onlynick = $redis_goodspmode->hGet($key_nicktomid,$nickName);
         //检测昵称是否已存在
         if(!empty($info_onlynick)){
             $ret['err'] = 3;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         //消耗掉改名卡
         $ret1 = Model::getInstance("main.userprops")->consumeProps($mid, $appid, $propNum, $propType);
         if($ret1){//消耗成功再改名
             $oldNick = $redis_goodspmode->hGet($key_midtonick,$mid);
             if(empty($oldNick)){
                 $oldNick = '';
             }
             //如果mid之前有实名，那么先删掉旧的，再写入新的
             if($oldNick != ''){
                 $redis_goodspmode->hDel($key_nicktomid,$oldNick);
             }
             //修改1
             $redis_goodspmode->hSet($key_midtonick,$mid,$nickName);
             //修改2
             $redis_goodspmode->hSet($key_nicktomid,$nickName,$mid);
             //冷却时间
             $redis_goodspmode->setex($key_setnick.$mid,1,3*86400);
         }else{
             $ret['err'] = 8;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
        //users表里同步昵称
         $cid = Model::getInstance('common.cidmap')->getCidByMid($mid);
         $upsuinfo = array();//更新用户基础信息
         $upsuinfo['nick'] = $nickName;
         Model::factory('users.users')->setuinfo($upsuinfo,$mid,$cid);

         $ret['err'] = 0;
         $ret['errMsg'] = 'success';
         return $this->ret($ret);
     }
     private function replaceSpecialChar($nickName){//　
         $regex = "/\/|\～|\ꦿ|\ེ|\ིྀ|\๑|\҉|\‰|\≠|\　|\≈|\←|\↑|\→|\↓|\¡|\¿|\«|\»|\„|\§|\€|\₩|\₽|\¢|\–|\＊|\＃|\＠|\％|\＆|\＿|\／|\＼|\＝|\°|\－|\＋|\￡|\¥|\×|\÷|\−|\｛|\｝|\［|\］|\〔|\〕|\「|\」|\〈|\〉|\•|\—|\（|\）|\、|\，|\…|\。|\！|\？|\“|\”|\【|\】|\『|\』|\：|\；|\《|\》|\’|\‘|\ |\·|\~|\!|\@|\#|\\$|\%|\^|\&|\*|\(|\)|\_|\+|\{|\}|\:|\<|\>|\?|\[|\]|\,|\.|\/|\;|\'|\`|\-|\=|\\\|\|/";
         return preg_replace($regex,"",$nickName);
     }
     private function replaceEmoji($nickName){//　
         $regex = '([*#0-9](?>\\xEF\\xB8\\x8F)?\\xE2\\x83\\xA3|\\xC2[\\xA9\\xAE]|\\xE2..(\\xF0\\x9F\\x8F[\\xBB-\\xBF])?(?>\\xEF\\xB8\\x8F)?|\\xE3(?>\\x80[\\xB0\\xBD]|\\x8A[\\x97\\x99])(?>\\xEF\\xB8\\x8F)?|\\xF0\\x9F(?>[\\x80-\\x86].(?>\\xEF\\xB8\\x8F)?|\\x87.\\xF0\\x9F\\x87.|..(\\xF0\\x9F\\x8F[\\xBB-\\xBF])?|(((?<zwj>\\xE2\\x80\\x8D)\\xE2\\x9D\\xA4\\xEF\\xB8\\x8F\k<zwj>\\xF0\\x9F..(\k<zwj>\\xF0\\x9F\\x91.)?|(\\xE2\\x80\\x8D\\xF0\\x9F\\x91.){2,3}))?))';
         return preg_replace($regex,"",$nickName);
     }
     //移除特殊表情
     private function removeEmoji($clean_text) {

         // Match Emoticons
         $regexEmoticons = '/[\x{1F600}-\x{1F64F}]/u';
         $clean_text = preg_replace($regexEmoticons, '', $clean_text);

         // Match Miscellaneous Symbols and Pictographs
         $regexSymbols = '/[\x{1F300}-\x{1F5FF}]/u';
         $clean_text = preg_replace($regexSymbols, '', $clean_text);

         // Match Transport And Map Symbols
         $regexTransport = '/[\x{1F680}-\x{1F6FF}]/u';
         $clean_text = preg_replace($regexTransport, '', $clean_text);

         // Match Miscellaneous Symbols
         $regexMisc = '/[\x{2600}-\x{26FF}]/u';
         $clean_text = preg_replace($regexMisc, '', $clean_text);

         // Match Dingbats
         $regexDingbats = '/[\x{2700}-\x{27BF}]/u';
         $clean_text = preg_replace($regexDingbats, '', $clean_text);

         return $clean_text;
     }
 	/**
 	 * @desc 更新用户信息包含游戏信息(昵称、性别、头像......)
 	 */
 	public function setuinfo(){
 		global $_INPUT;
        $version = $this->_online['version'];
        $version = hallver2long($version);
        $appid= $this->_online['app_id'];
        $regionid = get_region_id($appid);
        require_once App::$path . 'lib/filters/word.php';
 		$mid = $this->_online['mid'];
		$cid = Model::getInstance('common.cidmap')->getCidByMid($mid);
 		$upsuinfo = array();//更新用户基础信息
        $userobj = Model::getInstance('usercache.usercache','redis');
        $uinfo = $userobj->get( intval( $mid ) );
        $nickOld = isset($uinfo['nick'])?$uinfo['nick']:'';
        if(isset($_INPUT['nick'])){
            if ($nickOld !== $_INPUT['nick']){
                if ($_INPUT['nick'] == ''
                    || strpos($_INPUT['nick'],' ')!==false
                    || strpos($_INPUT['nick'],'　')!==false){
                    $ret = array();
                    $ret['err'] = 2;
                    $ret['errMsg'] = '不能包含空白符';
                    return $this->ret($ret);
                }
                $userobj = Model::getInstance('usercache.usercache','redis');

                $redis_goodspmode = REDIS('goodspmode');//迁移到goodspmode
                $key_midtonick = 'ONLYNICK_MID_TO_NICK';
                $info_midtonick = $redis_goodspmode->hGet($key_midtonick,$mid);
                if (!empty($info_midtonick) && $info_midtonick !== $nickOld){
                    $ret = array();
                    $ret['err'] = 1;
                    $ret['errMsg'] = '已實名玩家請通過改名卡修改昵稱';
                    return $this->ret($ret);
                }
                if ($regionid == 445){
                    $nameLen = 36;
                }else{
                    $nameLen = 20;
                }
                $nick = mb_substr(str_replace(array("/", "\\"), '', $_INPUT['nick']), 0, $nameLen, 'utf-8');
                $upsuinfo['nick'] = Filters_Word::filterContent($nick);
            }
        }else{
            $ret = array();
            $ret['err'] = 3;
            $ret['errMsg'] = '昵稱不能為空';
            return $this->ret($ret);
        }

        if(isset($_INPUT['sex']))//性别
 			$upsuinfo['sex'] = intval($_INPUT['sex']);
 		if(isset($_INPUT['email']))//邮箱
 			$upsuinfo['email'] = $_INPUT['email'];
 		if(isset($_INPUT['phone']))//电话
 			$upsuinfo['phone'] = strval($_INPUT['phone']);
 		if(isset($_INPUT['hometown']))
 			$upsuinfo['hometown'] = $_INPUT['hometown'];
 		if(isset($_INPUT['city']))//状态
 			$upsuinfo['city'] = $_INPUT['city'];
 		if(isset($_INPUT['realname']))//真实姓名
 			$upsuinfo['realname'] = $_INPUT['realname'];
 		if(isset($_INPUT['idcard']))//身份证
 			$upsuinfo['idcard'] = $_INPUT['idcard'];
 		if(!empty($upsuinfo)){
 			$obj = Model::factory('users.users');
 			$flag = $obj->setuinfo($upsuinfo,$mid,$cid);
 		}
        $ret = array();
        $ret['err'] = 0;
        $ret['errMsg'] = '成功';
        return $this->ret($ret);
 		//return ($flag?$this->ret(SUCC):$this->ret(FAIL));
 	}
 	/**
 	 * 设置资料奖励内容
 	 */
 	public function awardSetUinfoCfg(){
 		$mid 	= $this->_online['mid'];
 		$uModel	= Model::factory('users.users');
 		$uinfo	= $uModel->get($mid);
 		if( $uinfo && $uinfo['is_set'] == 1 ){#已设置过奖励
 			return $this->ret(array('flag'=>-1));
 		}
 		$info	= array(
 				'award'=>App::$area=='ddfqp'?self::SET_INFO_AWARD:(App::$area=='dfqp'?100:0),
 				'flag'=>1,
 				'prefix_url'=>CFG("@core","cdn.url")."icon/default/",
 				'size'=>8,
 				'file_suffix'=>'.png',
 				);
 		return $this->ret($info);
 	}
 	/**
 	 * 奖励设置用户信息
 	 */
 	public function awardSetUinfo(){
 		global $_INPUT;
 		$nick	= isset($_INPUT['nick'])?trim($_INPUT['nick']):'';
 		$icon	= isset($_INPUT['icon'])?trim($_INPUT['icon']):1;#默认头像
 		$mid 	= $this->_online['mid'];
        $appid= $this->_online['app_id'];
        $regionid = get_region_id($appid);
		$cid	= Model::getInstance('common.cidmap')->getCidByMid($mid);
 		if( $nick == ''){
 			return $this->ret(array('flag'=>FAIL));
 		}
 		$uModel	= Model::factory('users.users');
 		$uinfo	= $uModel->get($mid);
 		if( $uinfo && $uinfo['is_set'] == 1 ){#已设置过奖励
 			return $this->ret(array('flag'=>-1));
 		}
 		require_once App::$path . 'lib/filters/word.php';
        if ($regionid == 445){
            $nameLen = 36;
        }else{
            $nameLen = 20;
        }
 		$nick = mb_substr(str_replace(array("/", "\\"), '', $_INPUT['nick']), 0, $nameLen, 'utf-8');
 		$upsuinfo['nick'] 	= Filters_Word::filterContent($nick);
 		$upsuinfo['icon'] 	= CFG("@core","cdn.url")."icon/default/{$icon}.png";
 		$upsuinfo['icon_big']= CFG("@core","cdn.url")."icon/default/{$icon}.png";
 		$upsuinfo['is_set'] = 1;
 		$flag 	= $uModel->setuinfo($upsuinfo,$mid,$cid);
 		$awardMoney = App::$area=='ddfqp'?self::SET_INFO_AWARD:(App::$area=='dfqp'?100:0);
 		if( $flag ){
 			if( $awardMoney == 0 ){
 				return $this->ret(array('flag'=>SUCC));
 			}
 			$status	= Model::getInstance("games.gameinfo")->addMoney($mid,$this->_online['app_id'],136,$awardMoney);
 			if( $status ){
 				return $this->ret(array('flag'=>SUCC,'money'=>$status['money'],'award'=>$awardMoney));
 			}else{
 				return $this->ret(array('flag'=>-2));
 			}
 		}
 		return $this->ret(array('flag'=>FAIL));
 	}
 	// http://192.168.204.13/dfqp/index.php?action=user.upSystemIcon&iconName=1_1&mid=142
     public function upSystemIcon(){
         global $_INPUT;
         $iconName	= isset($_INPUT['iconName'] )?(string)$_INPUT['iconName'] :''; //icon索引
         $iconUrl	= isset($_INPUT['iconUrl'] )?$_INPUT['iconUrl'] :''; //使用玩家自己上传的之前的头像，iconName传0且传url

         $iconUrl_s = isset($_INPUT['iconUrl_s'] )?$_INPUT['iconUrl_s'] :'';
         $iconUrl_s = empty($iconUrl_s)?$iconUrl:$iconUrl_s;

         $mid = $this->_online['mid'];
         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $cid = Model::getInstance('common.cidmap')->getCidByMid($mid);
         $ret = [];
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '頭像不存在',
             '3' => '頭像移動失敗',
             '4' => '頭像上傳cdn出錯',
             '5' => 'cdn接收頭像出錯',
             '6' => '頭像從服務器post到cdn出錯',
             '7' => '等級不足以解鎖當前頭像',
             '8' => '您當前僅能使用系統預設頭像',
         );

         if ($iconName == '') {
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         // 封禁自定义头像时，仍允许玩家切换系统预设头像。
         if ($iconName === '0') {
             $bNoChange = Model::getInstance('games.resetheadrecord')->getNoChangeHeadLimit($mid);
             if ($bNoChange == 1) {
                 $ret['err'] = 8;
                 $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                 return $this->ret($ret);
             }
         }
         //特殊情况，玩家用回自己上传的头像
         if ($iconName === '0' && $iconUrl != ''){
             $obj = Model::getInstance('users.users');
             $ups = array(
                 'icon' => $iconUrl_s,
                 'icon_big' => $iconUrl,
             );
             $flag = $obj->setuinfo($ups,$mid,$cid);
             $redis = REDIS('gambparser');
             if ($flag){
                 $key = self::USER_SYSTEMICON_HASH;
                 $redis->hDel($key,$mid);
             }

             //调换过顺序，则干掉
             $redis->hDel(self::USER_SYSTEMICON_CACHEHEAD_TIME_HASH,$mid);

             //更新记录
             $this->updateHistory($mid, $iconName, $iconUrl_s, $iconUrl, null);

             //数据回传给客户端
             $ret['icon'] = $ups['icon'];
             $ret['icon_big'] = $ups['icon_big'];
             $ret['iconName'] = 0;
             $list = $this->getSub($mid);
             $ret['areas'] = $this->iconareas;
             foreach ($ret['areas'] as $k=>&$v){
                 $v = langMsg($regionid,$v);
             }
             $ret['list'] = $list;
             $history = $this->getHistory($mid);
             $ret['history'] = $history;
             $ret['err'] = 0;
             $ret['errMsg'] = langMsg($regionid,'穿戴成功');
             return $this->ret($ret);
         }
         //图片重命名
         $oldname = App::$path . "data/systemicons/{$iconName}.png";
         if (!file_exists($oldname)) {
             $ret['err'] = 2;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         $localPath	= App::$path . "data/icon/{$mid}.png"; //临时文件路径

         $res = copy($oldname,$localPath);
//         $res = rename($oldname,$localPath);
         if ($res === false) {
             $ret['err'] = 3;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         $modelGi = Model::getInstance('games.gameinfo');
         $gi = $modelGi->getone($mid);
         $userLevel = $this->getUserLevel(intval($gi['exp']));//用户等级
         $iconNameAry = explode('_',$iconName);
         $iconType = $iconNameAry[0];
         $iconIndex = $iconNameAry[1];
         $iconListAll  = $this->iconlist;
         $needLevel = 0;
         foreach ($iconListAll as $item){
             if ($item['type'] == $iconType && $item['index'] == $iconIndex){
                 $needLevel = isset($item['levelNeed'])?$item['levelNeed']:0;
                 break;
             }
         }
         if ($userLevel < $needLevel){
             $ret['err'] = 7;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         //上传至CDN
         $fields		= array('icon' => "@{$localPath}", 'mid' => '6666'.$mid, 'area' => App::$area);
         $upload		= CFG('@core', 'cdn.upload');//替换成线上CDN地址
         $url		= CFG('@core', 'cdn.url');
         $retjson	= curl_post($upload, $fields, $options=array(), $error=false, $errno=false, $httpCode=false, $isupload=true);//将图片发送到CDN图片服务器
         @unlink($localPath);
         if(!empty($retjson)){
             $ret1 = json_decode($retjson,true);
             if(!empty($ret1) && isset($ret1['flag'])){
                 if($ret1['flag']){
                     $obj = Model::getInstance('users.users');
                     $ups = array(
                         'icon' => "{$url}{$ret1['icon']}?v={$_SERVER['REQUEST_TIME']}",
                         'icon_big' => "{$url}{$ret1['iconbig']}?v={$_SERVER['REQUEST_TIME']}",
                     );
                     $flag = $obj->setuinfo($ups,$mid,$cid);
                     $redis = REDIS('gambparser');
                     if ($flag){
                         $key = self::USER_SYSTEMICON_HASH;
                         $redis->hSet($key,$mid,$iconName);
                     }

                     //调换过顺序，则干掉
                     $redis->hDel(self::USER_SYSTEMICON_CACHEHEAD_TIME_HASH,$mid);

                     //更新记录
                     $this->updateHistory($mid, $iconName, $iconUrl_s, $iconUrl);

                     $ret['icon'] = $ups['icon_big'];
                     $ret['icon_big'] = $ups['icon_big'];
                     $ret['iconName'] = $iconName;
                     $list = $this->getSub($mid);
                     $ret['areas'] = $this->iconareas;
                     foreach ($ret['areas'] as $k=>&$v){
                         $v = langMsg($regionid,$v);
                     }
                     $ret['list'] = $list;
                     $history = $this->getHistory($mid);
                     $ret['history'] = $history;
                     $ret['err'] = 0;
                     $ret['errMsg'] = langMsg($regionid,'穿戴成功');
                     return $this->ret($ret);
                 }else{
                     $ret['err'] = 4;
                     $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                     return $this->ret($ret);
                 }
             }else{
                 $ret['err'] = 5;
                 $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                 return $this->ret($ret);
             }
         }else{
             $ret['err'] = 6;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
     }
     /**
      * @desc 根据经验值获取等级
      * @param $exp
      * @return array
      */
     private  function getUserLevel($exp){
         $exp	= ($exp>0)?intval($exp):0;
         $levelInfo	= CFG('level');
         foreach($levelInfo as $level=>$row){
             if($exp < $row['exp']){
                 $lev = $level-1;
                 break;
             }
         }
         return $lev;
     }
     private function getSub($mid){
         $iconlist = $this->iconlist;

         $list = [];

         $redis = REDIS('gambparser');
         $key = self::USER_SYSTEMICON_HASH;
         $iconGet = $redis->hGet($key,$mid);
         $iconGet = empty($iconGet)?'':$iconGet;

         foreach ($iconlist as &$item){
             $index = $item['type'].'_'.$item['index'];
             if ($iconGet === $index){
                 $item['getFlag'] = 1;
             }else{
                 $item['getFlag'] = 0;
             }
             if ($item['type'] == 1){
                 $list['1'][] = $item;
             }elseif($item['type'] == 5){
                 $list['5'][] = $item;
             }
         }

         return $list;
     }
     public function cleanAllRedisData(){
         $redis = REDIS('gambparser');
         $redis->delete('user_systemicon_hash');
         $redis->delete('user_systemicon_history_hash');
         $redis->delete('user_systemicon_cachehead_time_hash');
         $redis->delete('user_systemicon_subkey_hash');
     }
     //自己上传的可以重复，系统的不能重复，最新的放最前面
     private function updateHistory($mid, $index, $url, $urlBig, $preStr=null){
         $redis = REDIS('gambparser');
         $key = self::USER_SYSTEMICON_HISTORY_HASH;
         $history = $redis->hGet($key,$mid);
         $history = empty($history)?[]:json_decode($history,true);

         $sub = [];
         if ($index === '0'){//自己的頭像每个连接
             $pos = strpos($url,self::urlHeadPart);
             $len = strlen(self::urlHeadPart);
             $subStr = substr($url,$pos+$len);

             $sub['url_s'] = $subStr;//只存 https://activity01-static.boyaagame.com/facebook/mobile/hkqp 后面的

             $urlBig = empty($urlBig)?$url:$urlBig;
             $posBig = strpos($urlBig, self::urlHeadPart);
             $subStrBig = substr($urlBig, $posBig+$len);
             $sub['url'] = $subStrBig;

             $sub['index'] = $index;
             $count = 0;
             //App::$log->add(Log::DEBUG,"TTT weapon_cfg=> Xx 1 mid={$mid} history=>".json_encode($history));


             foreach ($history as $k=>$v){
                 if ($v['index'] == '0'){
                     $count+=1;
                     if ($count >= 2){
                        unset($history[$k]);
                     }
                 }
             }
             $history = array_merge($history);//重置索引
             //App::$log->add(Log::DEBUG,"TTT weapon_cfg=> Xx 2 mid={$mid} history=>".json_encode($history));

             if ($preStr != null){//如果通过客户端传url这种，不需要更改
                 foreach ($history as $k=>$v){
                     if ($v['index'] == '0'){
                         $cacheTime = $redis->hGet(self::USER_SYSTEMICON_CACHEHEAD_TIME_HASH,$mid);
                         $cacheTime = empty($cacheTime)?0:$cacheTime;
                         if ($cacheTime > 0){
                             //替换成备份头像地址 https://activity01-static.boyaagame.com/facebook/mobile/hkqp/icon/30/4330.jpg?v=1629200485

                             $urlCache_s = ($mid%100).'/'.$preStr .$mid.'.jpg?v='.$cacheTime;
                             $v['url_s'] = $urlCache_s;


                             $urlCache = ($mid%100).'/'.$preStr .$mid.'-B.jpg?v='.$cacheTime;

                             $v['url'] = $urlCache;
                             $history[$k] = $v;

                             break;
                         }
//                         else{
//                             unset($history[$k]);
//                         }

                     }
                 }
             }

             //App::$log->add(Log::DEBUG,"TTT weapon_cfg=> Xx 3 mid={$mid} history=>".json_encode($history));

             array_unshift($history,$sub);
             //App::$log->add(Log::DEBUG,"TTT weapon_cfg=> Xx 4 mid={$mid} history=>".json_encode($history));

         }else{

             //判断下原来有没有相同index的，有则删除，没有则加入
             foreach ($history as $k=>$v){
                 if ($v['index'] == $index){
                     unset($history[$k]);
                     break;
                 }
             }

             $sub['index'] = $index;
             array_unshift($history,$sub);
         }

         if (count($history) > 4){
             $history = array_slice($history,0,4);
         }

         return $redis->hSet($key,$mid,json_encode($history));
     }
     private function getHistory($mid){
         $iconlist = $this->iconlist;

         $list = [];

         $redis = REDIS('gambparser');
         $key = self::USER_SYSTEMICON_HISTORY_HASH;
         $history = $redis->hGet($key,$mid);
         $history = empty($history)?[]:json_decode($history,true);
         foreach ($history as $item){
             if (isset($item['url'])){
                 $item['url'] = self::urlHeadPart .$item['url'];
                 if(isset($item['url_s'])){
                    $item['url_s'] = self::urlHeadPart .$item['url_s'];
                 }
                 $list[] = $item;//url='xx' index=0
             }else{
                 $iconGet = isset($item['index'])?$item['index']:'';
                 foreach ($iconlist as $item2){
                     $index = $item2['type'].'_'.$item2['index'];
                     if ($iconGet === $index){
                         $list[] = $item2;
                         break;
                     }
                 }
             }
         }

         return $list;
     }
     // http://192.168.204.13/dfqp/index.php?action=user.getSystemIcons&mid=4330
    public function getSystemIcons(){
        $mid = $this->_online['mid'];
        $appid= $this->_online['app_id'];
        $regionid = get_region_id($appid);
        $list = $this->getSub($mid);
        $historyList = $this->getHistory($mid);
        //给玩家预缓存一下之前的头像
        if (empty($historyList)){
            $uinfo = Model::getInstance("usercache", "redis")->get($mid);
            $sub = [];
            $url = $uinfo['icon'];
            //缓存到redis
            $pos = strpos($url, self::urlHeadPart);
            $len = strlen(self::urlHeadPart);
            $subStr = substr($url, $pos + $len);
            $sub['url_s'] = $subStr;

            $urlBig = $uinfo['icon_big'];
            $posBig = strpos($urlBig, self::urlHeadPart);
            $subStrBig = substr($urlBig, $posBig + $len);
            $sub['url'] = $subStrBig;

            $sub['index'] = '0';

            $redis = REDIS('gambparser');
            $key = self::USER_SYSTEMICON_HISTORY_HASH;
            $history = $redis->hGet($key,$mid);
            $history = empty($history)?[]:json_decode($history,true);
            $history[] = $sub;
            $redis->hSet($key,$mid,json_encode($history));

        }else{//對於沒有url_s的記錄應該都是舊記錄，這種裏面的icon保存的是小圖，統一更換一下
            $curItem = $historyList[0];
            if (isset($curItem) && $curItem['index'] === '0' && empty($curItem['url_s'])){
                $redis = REDIS('gambparser');
                $key = self::USER_SYSTEMICON_HISTORY_HASH;
                $history = $redis->hGet($key, $mid);
                $history = empty($history)?[]:json_decode($history, true);

                if(isset($history[0])){
                    $uinfo = Model::getInstance("usercache", "redis")->get($mid);

                    $url = $uinfo['icon_big'];
                    $pos = strpos($url, self::urlHeadPart);
                    $len = strlen(self::urlHeadPart);
                    $subStr = substr($url, $pos + $len);

                    $history[0]['url_s'] = $history[0]['url'];
                    $history[0]['url'] = $subStr;

                    $redis->hSet($key, $mid, json_encode($history));
                    $ret['curItem'] = 'update url';
                }

            }
        }
        $ret['list'] = $list;
        $ret['history'] = $historyList;
        $ret['areas'] = $this->iconareas;
        foreach ($ret['areas'] as $k=>&$v){
            $v = langMsg($regionid,$v);
        }
        $ret['err'] = 0;
        $ret['errMsg'] = '成功';
        return $this->ret($ret);
     }
	 /**
	  * 更换头像
	  * @return array
	  */
 	public function upicon(){
 		global $_INPUT;
        $mid		= $this->_online['mid']; //用户ID
        $appid =  $this->_online['app_id']; //appid
        $regionid = get_region_id($appid);

        $bNoChange = Model::getInstance('games.resetheadrecord')->getNoChangeHeadLimit($mid);
        if ($bNoChange == 1) {
            App::$log->add(Log::DEBUG,"upicon xx | 用户mid:{$mid}  bNoChange:{$bNoChange} 無法更改頭像");
            // $ret = array();
            // $ret['err'] = 9;
            // $ret['errMsg'] = langMsg($regionid,"無法更改頭像，請聯繫客服");
            // return $this->ret($ret);
            // return $this->ret('',207,'',$regionid);//图片尺寸超过1M
            return $this->ret(FAIL,206,'您的頭像涉嫌違規，無法更改',$regionid);
        }

        $cid = Model::getInstance('common.cidmap')->getCidByMid($mid);
 		$rawPost	= !isset($_FILES["icon"]) && ($_SERVER['CONTENT_TYPE'] == 'application/octet-stream'); //POST内容为文件原始二进制内容
 		// 调整策略，玩牌超过十局才能修改头像
 		$userInfo = Model::getInstance('usercache', 'redis')->get($mid);
 		$userType = isset($userInfo['platform_type']) ? intval($userInfo['platform_type']) : 0;
 		$playInfo = Model::getInstance('playinfo.playinfo')->getPlayCounts($mid);
 		$playCount = isset($playInfo['playtimes']) ? intval($playInfo['playtimes']) : 0;
// 		if ($userType == 1 && $playCount <= 10) {
//			App::$log->add(Log::DEBUG,"游客玩牌小于10局上传头像,用户类型{$userType},玩牌拘束{$playCount},用户mid:{$mid}");
//            return $this->ret('', 210);
// 		}
        //检查参数完整性
 		if( !$rawPost && (!isset($_FILES["icon"]["tmp_name"]) || $_FILES["icon"]["error"]) ){
			isset($_FILES["icon"]["tmp_name"]) ? @unlink($_FILES['icon']['tmp_name']) : 0;
 			App::$log->add(Log::DEBUG,"upicon xx | 未发现图片文件,用户mid:{$mid}");
 			return $this->ret('',202,'',$regionid); //头像上传错误
 		}
 		//文件属性
 		$uploadFile	= $rawPost ? $_INPUT['icon'] : $_FILES['icon']['name']; //上传文件名
 		$uploadExt	= strtolower(pathinfo($uploadFile, PATHINFO_EXTENSION)); //上传文件扩展名
 		$localPath	= App::$path . "data/icon/{$mid}.{$uploadExt}"; //临时文件路径

        //文件类型检查
 		if(empty($uploadExt) || !in_array($uploadExt,self::$allowedFileExt)){
 			$rawPost ? 0 : @unlink($_FILES['icon']['tmp_name']);
 			App::$log->add(Log::DEBUG,"upicon xx | 文件扩展名为{$uploadExt},用户mid:{$mid}");
 			return $this->ret('',202,'',$regionid);//图片上传失败
 		}

        //移动检查文件大小
 		if(!$rawPost && $_FILES['icon']['size'] > self::$allowedMaxSize){
 			@unlink($_FILES['icon']['tmp_name']);
 			App::$log->add(Log::DEBUG,"upicon xx | 文件大小为{$_FILES['icon']['size']},用户mid:{$mid}");
 			return $this->ret('',207,'',$regionid);//图片尺寸超过1M
 		}
		//移动保存文件
		if(!$rawPost && !@move_uploaded_file($_FILES['icon']['tmp_name'], $localPath)){
			@unlink($_FILES['icon']['tmp_name']);
			App::$log->add(Log::DEBUG, "upicon xx | 图片移动失败,用户mid:".$mid);
			return $this->ret('',203,'',$regionid);
		}
		//PC保存文件
		if($rawPost && !@file_put_contents($localPath, file_get_contents('php://input'))){
			@unlink($localPath);
			App::$log->add(Log::DEBUG, "upicon xx | 图片移动失败,用户mid:".$mid);
			return $this->ret('',203,'',$regionid);
		}
		//PC检查文件大小
		$size = filesize($localPath);
		if($rawPost && $size > self::$allowedMaxSize){
			@unlink($localPath);
 			App::$log->add(Log::DEBUG,"upicon xx | 文件大小为{$size},用户mid:{$mid}");
			return $this->ret('',207,'',$regionid);//图片尺寸超过1M
		}
        //上传至CDN
		$upload		= CFG('@core', 'cdn.upload');//替换成线上CDN地址
		$url		= CFG('@core', 'cdn.url');

        $fields		= array('icon' => "@{$localPath}", 'mid' => $mid, 'area' => App::$area);
        $retjson	= curl_post($upload, $fields, $options=array(), $error=false, $errno=false, $httpCode=false, $isupload=true);//将图片发送到CDN图片服务器

		if(!empty($retjson)){
            $ret = json_decode($retjson,true);
            if(!empty($ret) && isset($ret['flag'])){
                if($ret['flag']){
                    $obj = Model::getInstance('users.users');
					$ups = array(
							'icon' => "{$url}{$ret['icon']}?v={$_SERVER['REQUEST_TIME']}",
							'icon_big' => "{$url}{$ret['iconbig']}?v={$_SERVER['REQUEST_TIME']}",
					);
                    $flag = $obj->setuinfo($ups,$mid,$cid);
                    if ($flag){
                        $redis = REDIS('gambparser');
                        $key = self::USER_SYSTEMICON_HASH;
                        $redis->hDel($key,$mid);

                        $key2 = self::USER_SYSTEMICON_SUBKEY_HASH;
                        $preStr = $redis->hGet($key2,$mid);
                        $preStr = empty($preStr)?'1111':$preStr;

                        //更新记录
                        $flag2 = $this->updateHistory($mid, '0', esc($ups['icon']), esc($ups['icon_big']), $preStr);
                        if ($flag2){
                            //cdn备份头像
                            $preStr2 = $preStr=='1111'?'9999':'1111';
                            $fields2		= array('icon' => "@{$localPath}", 'mid' => $preStr2.$mid, 'area' => App::$area);
                            $retjson2	= curl_post($upload, $fields2, $options=array(), $error=false, $errno=false, $httpCode=false, $isupload=true);//将图片发送到CDN图片服务器

                            if(!empty($retjson2)) {
                                $ret2 = json_decode($retjson2, true);
                                if (!empty($ret2) && isset($ret2['flag'])) {
                                    if ($ret2['flag']) {
                                        $redis = REDIS('gambparser');
                                        $redis->hSet(self::USER_SYSTEMICON_CACHEHEAD_TIME_HASH,$mid,$_SERVER['REQUEST_TIME']);

                                        $redis->hSet($key2,$mid,$preStr2);
                                    }
                                }
                            }
                        }
                        @unlink($localPath);
                    }
					//注：这里App::$env是test by 艳秋
//                    if($flag && App::$env == 'product') {
//                        $upload_url = CFG('remarkmsg', 'identificationBatchUrl');
//						$baseCidInfo =  Model::getInstance('common.cidmap')->getAllRecordByCid($cid);
//						$midsFind =  Model::getInstance('users.idmap')->getMidsByPlatformId($baseCidInfo['platform_id'], $baseCidInfo['platform_type']);
//						if (!empty($midsFind)) {
//                            foreach($midsFind as $val) {
//							   $dealEndMidArr['mids'][] = "{$val}";
//							}
//							$options=array(CURLOPT_HTTPHEADER => array('Content-type: application/json'));
//							$result = curl_post($upload_url, json_encode($dealEndMidArr), $options);
//							$resultArr = json_decode($result,true);
//							if(!isset($resultArr['code']) || $resultArr['code'] != 1) {
//								App::$log->add(Log::DEBUG, "upicon xx | OCR:{$mid}上报头像识别中心错误,用户mid:".$mid."|出错信息:[".$result."]");
//							}
//                            $identificationM = Model::getInstance("activity.identification");
//							$resi = $identificationM->updateNowispass($mid);
//							$rankexecM = Model::getInstance("activity.rankexec");
//							$rese = $rankexecM->updateNewStatus($mid);
//						}
//					}
                    return ($flag ? $this->ret($ups) : $this->ret(FAIL));
				}else{
					App::$log->add(Log::DEBUG, "upicon xx | 图片上传cdn出错,用户mid:".$mid."|出错信息:[".$retjson."]");
					return $this->ret($ret['flag'],205,'',$regionid);
				}
			}else{
				App::$log->add(Log::DEBUG,"upicon xx | cdn接收图片出错,用户mid:".$mid);
				return $this->ret(FAIL,205,'',$regionid);
			}
		}else{
			App::$log->add(Log::DEBUG,"upicon xx | 图片从服务器post到cdn出错,用户mid:".$mid);
			return $this->ret(FAIL,206,'',$regionid);
		}
    }

 	/**
 	 * 保持用户登录状态
 	 */
 	public function keepalive() {
 		global $_INPUT;
 		$life = CFG('@core', 'session_life');
 		$life = $life ? intval($life) : 900;
 		if (!empty($this->_online)) {
 			$ret = array(
	 			'expire_at'	=> $this->_online['active_time'] + $life,
	 			'ssid'		=> $this->_online['sess_id'],
	 		);
	 		return $this->ret($ret);
 		} else {
 			$ssid = isset($_INPUT['ssid']) ? trim($_INPUT['ssid']) : '';
	 		if (!empty($ssid)) {
	 			$ret = array(
		 			'expire_at'	=> time() + $life,
		 			'ssid'		=> $ssid,
		 		);
				return $this->ret($ret);
	 		} else {
	 			return $this->ret(array(), self::CODE_NEED_LOGIN);
	 		}
 		}
 	}
     /**
      * 获取用户的玩牌数据2 客户端方便 重新搞一个指向playinfo
      */
     public function playinfo2() {
         return $this->playinfo();
     }
 	/**
 	 * 获取用户的玩牌数据
 	 */
 	public function playinfo() {
        global $_INPUT;
 		$gid = intval($_INPUT['game_id']);
 		$mid = $_INPUT['mid'] ? intval($_INPUT['mid']) : $this->_online['mid'];
 		$ret = array();
 		if($gid) {
 			$data				= Model::getInstance('playinfo.playinfo')->get($mid, $gid);
 			if(empty($data)){
 				return $this->ret();
 			}
 			$cache				= Model::getInstance('gambcache.gambcache', 'redis')->get($mid, $gid,null,null);
 			$equipConfig 		= Model::getInstance('admin.equip')->get('laddergrade',0,$gid,0,-1,0);
 			$ret['mid']			= $mid;
 			$ret['game_id']		= $gid;
 			$ret['wintimes']	= intval($data['wintimes']) + intval($cache['winTimes']);
 			$ret['losetimes']	= intval($data['losetimes']) + intval($cache['loseTimes']);
 			$ret['drawtimes']	= intval($data['drawtimes']) + intval($cache['drawTimes']);
 			$ret['winmax']		= max(intval($data['winmax']), intval($cache['maxWinScore']));
 			$ret['points']		= intval($data['points']);
 		    $dataInfo = mserver()->getGameExtInfo($mid, $gid);
 			$SegmentInfo = array(
 				'Segment' => 0,
 				'WinPoint' => 20,
 				'Record' => 0,
 			);
 			if(!isset($dataInfo['SegmentInfo']) || empty($dataInfo['SegmentInfo'])){
 				$segmentcfg = CFG('segment');
 				foreach ($segmentcfg as $key => $value){
 					if($dataInfo['eloscore'] > $value['min_socre'] && $dataInfo['eloscore'] < $value['max_score']){
 						$SegmentInfo['Segment'] = $value['Segment'];
 						$SegmentInfo['WinPoint'] = $value['WinPoint'];
 					}
 				}
 			}
 			$SegmentInfo = isset($dataInfo['SegmentInfo']) ? json_decode($dataInfo['SegmentInfo'],true) : $SegmentInfo;
 			//求总胜点
 			$Segment = $SegmentInfo['Segment'];
 			$allWinPoint = $equipConfig['data'][$Segment]['startRange'] + $SegmentInfo['WinPoint'];
 			$ret['group'] = $equipConfig['data'][$Segment]['group'];
 			$ret['eloscore'] = isset($allWinPoint) ? $allWinPoint : 0;
 		}
 		return $this->ret($ret);
 	}

 	/**
 	 * 保存用户推送标识
 	 */

 	public function setPushToken() {
 		global $_INPUT;
 		if(empty($_INPUT['app']) || empty($_INPUT['push_token'])) {
 			return $this->ret('');
 		}
 		$flags = empty($_INPUT['push_flags']) ? 1 : intval($_INPUT['push_flags']);
		$modelJobs = Model::getInstance('jobs.jobs', 'redis');
		$modelJobs->push('SETPUSHTOKEN', $this->_online['mid'], $_INPUT['app'], $_INPUT['push_token'], $flags, $_INPUT['push_platform']);
		//---- 以下为新推送平台的数据上报 ----
		$apps	= Model::getInstance('admin.deploy')->C('apps',array('appid'=>$_INPUT['app']));
		$userInfo	= Model::getInstance('usercache', 'redis')->get($this->_online['mid']);
		$recharge	= Model::getInstance("main.payment")->getUserAmountCache($this->_online['mid']);
		$gameInfo	= Model::getInstance('games.gameinfo')->getone($this->_online['mid']);
		//新推送后台数据上报
		$dataNew = array(
			'appid'				=> isset($apps[1]) ? $apps[1] : 0, //bpid
			'uid'				=> $this->_online['mid'],
			'token'				=> $_INPUT['push_token'],
			'lts_at'			=> time(),
			'login_at'			=> $userInfo['login_time'],
			'signup_at'			=> $userInfo['reg_time'],
			'is_open'			=> $flags > 0 ? 1 : 0,
			'version_info'		=> $userInfo['version'],
			'user_gamecoins'	=> $gameInfo['money'],
			//'m_dtype'			=> '',
			'entrance_id'		=> $userInfo['platform_type'] == 1 ? 1 : 0,
			'is_paid'			=> $userInfo['ispay'],
			//'vip_level'			=> 0,
			'gender'			=> $userInfo['sex'] == 0 ? 2 : $userInfo['sex'] - 1,
			'channel_code'		=> $userInfo['channel_id'],
			//'party_num'		=> 0,
			'pay_num_total'		=> (float)$recharge['total'],
			'push_platform'		=> getPushType($_INPUT['app'],$_INPUT['push_platform']),
		);
		dcenter()->sendData($_INPUT['app'], 108, $dataNew);
		//---- 以上为新推送平台的数据上报 ----
 		return $this->ret('');
 	}

 	/**
 	 * 更新用户保险箱(存入或者取出)
 	 */
 	public function updatesafebox() {
 		global $_INPUT;
 		$mid = $this->_online['mid'];
 		$appid = $this->_online['app_id'];
 		$type = $_INPUT['type'];  //1存入 2取出
		$money_type = isset($_INPUT['money_type']) ? intval($_INPUT['money_type']) : 0;  //710 保险箱类型 0金币 1金条
        $ssid      = $this->_online['sess_id'];
        $inputSsid = $_INPUT['ssid'];
        $regionid = get_region_id($appid);
        App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} _INPUT=>".json_encode($_INPUT));

		if (empty($type) || !isset($_INPUT['money'])){
            App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 1");
            return $this->ret(FAIL, 215);
 		}

        if ($inputSsid != $ssid) {
            App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 2");
            return $this->ret('', -1, '會話已過期,請重新登錄');
        }

		if ($type == 1){
            if (Model::getInstance('users.users')->getTidBy($mid) > 0){
                App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 3");
                $ret['err'] = 1;
                $ret['errMsg'] = langMsg($regionid,'牌局進行中，請稍後再試');
                return $this->ret($ret);
            }
        }

		$upmoney = intval($_INPUT['money']);
		$gameInfo = Model::getInstance('games.gameinfo');

		if( (($appid == 6601000 || $appid == 7501000) && $_INPUT['hall_version'] > 1001) || (($appid == 6603000 || $appid == 7503000 || $appid == 6603002 || $appid == 7503002) && $_INPUT['hall_version'] > 1003)){
			$userGameInfo = $gameInfo->getOne($mid);
			$cfg  = CFG("safebox");
			$crystalcfg  = CFG("crystalsafebox");
			//金条
			$total_crystal = $userGameInfo['silver'] + $userGameInfo['crystalsafebox'];
			if($money_type == 1 && $type == 1){
				//存金条
				if($userGameInfo['silver'] - $upmoney < $crystalcfg['min']){
                    App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 4");
                    return $this->ret('', -1, '金條最少要保留'.$crystalcfg['min']);
				}

				$maxcrystal = ceil($total_crystal * ($crystalcfg['rate']/100));
				$maxupcrystal = $upmoney + $userGameInfo['crystalsafebox'];
				if($maxupcrystal > $maxcrystal){
                    App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 5");
                    return $this->ret('', -1, '金條保險箱最多可以存'.$maxcrystal);
				}

			}elseif($money_type == 0 && $type == 1){
				//存银币
				if($userGameInfo['money'] - $upmoney < $cfg['min']){
                    App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 6");
                    return $this->ret('', -1, '銀幣最少要保留'.$cfg['min']);
				}

				$maxcoin = ceil($userGameInfo['totalmoney'] * ($cfg['rate']/100));
				$maxupcoin = $upmoney +$userGameInfo['safebox'];
				if($maxupcoin > $maxcoin){
                    App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 7");
                    return $this->ret('', -1, '銀幣保險箱最多可以存'.$maxcoin);
				}
			}elseif($money_type == 1 && $type == 2){
				//取金条
				//如果用户所有金条少于最低限制，则必须全部取出
				if( $total_crystal < $crystalcfg['min'] && $upmoney < $userGameInfo['crystalsafebox']){
                    App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 8");
                    return $this->ret('', -1, '身上攜帶金條量不足，此次取款至少要取出'.$userGameInfo['crystalsafebox'].'金條' );
				}

				$maxcrystal = floor($total_crystal * ( 1 - ($crystalcfg['rate']/100)));
				if( $total_crystal >= $crystalcfg['min'] && $userGameInfo['silver'] + $upmoney < $maxcrystal){
                    App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 9");
                    return $this->ret('', -1, '身上攜帶金條幣量不足，此次取款至少要取出'.floor($maxcrystal - $userGameInfo['silver']).'金條' );
				}

			}elseif($money_type == 0 && $type == 2){
				//取银币
				//如果用户所有银币少于最低限制，则必须全部取出
				if($userGameInfo['totalmoney'] < $cfg['min'] && $upmoney < $userGameInfo['safebox']){
                    App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 10");
                    return $this->ret('', -1, '身上攜帶銀幣量不足，此次取款至少要取出'.$userGameInfo['safebox'].'銀幣' );
				}

				$maxcoin = floor($userGameInfo['totalmoney'] - ($userGameInfo['totalmoney'] * ($cfg['rate']/100)));

				if($userGameInfo['totalmoney'] >= $cfg['min'] && $userGameInfo['money'] + $upmoney < $maxcoin){
                    App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} er 11");//updatesafebox | mid=11538415
                    return $this->ret('', -1, '身上攜帶銀幣量不足，此次取款至少要取出'.floor($maxcoin - $userGameInfo['money']).'銀幣' );
				}

			}
		}

 		$money = ($type==1) ? intval($_INPUT['money']) : -intval($_INPUT['money']);
// 		$gameInfo = Model::getInstance('games.gameinfo');
		$desc = $money_type == 1 ? "金条保险箱". ($type == 1 ? "存入" : "取出") : "";
		if( $money_type ){
			$ret = $gameInfo->updateSafebox($mid, $appid, $money, $desc, '', $money_type);
		}else{
			$ret = $gameInfo->updateSafebox($mid, $appid, $money, $desc, '');
		}
        App::$log->add(Log::DEBUG,"updatesafebox | mid={$mid} ret=>".json_encode($ret));

        return $this->ret($ret);
 	}

 	/**
 	 * 领取奖励(私信)
 	 */
 	public function getawards() {
 		global $_INPUT;
 		$id 	 = isset($_INPUT['msgid']) ? $_INPUT['msgid'] : 0;
 		$appid 	 = $this->_online['app_id'];
 		$model 	 = Model::getInstance("main.message");
 		$message = $model->getMessage($id);
 		$tips	 = array();
 		if (!empty($message)) {
 			$flag = true;
 			$mid = $message['mid_to'];
 			$desc = !empty($message['title']) ? $message['title'] : '';
 			$awards = isset($message['awards']) && !empty($message['awards']) ? json_decode($message['awards'], true) : array();
 			if (!empty($awards)) {
 				$gameinfo = Model::getInstance("games.gameinfo");
 				//能否领取赠送道具
 				if($this->isHave($mid,$awards)){
 					return $this->ret(array('id'=>$id, 'result'=>false, 'awards'=>$awards , 'errmsg'=>'背包已满，领取失败'));
 				}
 				foreach($awards as &$item){
 					if ($item['havegot'] >= 1) {
 						$flag = $flag && true; //已领过
 						$item['havegot'] = 2;
 						continue;
 					}

 					if ($item['type']==0) { //金币
 						$money = $item['num'];
 						$ret = $gameinfo->addMoney($mid, $appid , 131 , $money, $desc);
 					} else if ($item['type']==2) { //钻石
 						$diamond = $item['num'];
 						$ret = $gameinfo->addDiamond($mid, $appid, 12, $diamond, $desc);
 					} else if ($item['type'] == 26){//补签卡,这里的是补签卡的props_id，goods_base中的item_type
 						$num = $item['num'];
 						$ret = Model::getInstance("main.props")->batEmploy( $mid , $appid , 50003 , $num , $item['type'] , $this->_online['version'] , 0 );
 					} else if ($item['type'] == 25){//参赛券
 						$num = $item['num'];
 						$ret = Model::getInstance("main.props")->batEmploy( $mid , $appid , 50003 , $num , $item['type'] , $this->_online['version'] , 0 );
 					} else if( $item['type'] > 6 ){#除VIP之外的道具获取
 						$num = $item['num'];
 						$ret = Model::getInstance("main.props")->batEmploy( $mid , $appid , 50003 , $num , $item['type'] , $this->_online['version'] , 0 );
 					}else { //其他
 						$ret = false;
 					}
 					$item['havegot'] = $ret ? 1:0; //更新领取标识
 					$flag = $flag && $ret;
 				}
 				if ($flag){ //全部领取成功
 					$model->delMessageById($id);
 				} else {
 					$model->updateMessage($id, array('awards'=>json_encode($awards)));
 				}

 				return $this->ret(array('id'=>$id, 'result'=>$flag, 'awards'=>$awards));
 			}
 		}
 	}

 	/**
 	 * 新大厅领取奖励(私信)
 	 * @author 刘紫华 2015-04-23
 	 */
 	public function getnewawards() {
 		global $_INPUT;
		$aRet = Model::getInstance("main.newmessage")->dealOne($_INPUT['msgid'], $this->_online);

		if($aRet['code'] == 200){
		    Model::getInstance('main.feedbackreward')->updateStatus($_INPUT['msgid'], FeedbackReward_Model::STATUS_GET);
        }

        return $aRet;
 	}

 	/**
 	 * 检测奖励是否可以领取-背包判断
 	 * @param int $mid
 	 * @param array $awards
 	 * @return boolean
 	 */
 	private function isHave($mid,$awards){
		if(!CFG('supported', 'bag')) {
			return false;
		}
 		$bagModel	= Model::getInstance("main.bag");
 		$awardIdNum	= array();
 		foreach ( $awards as $award ){
 			if( $award["type"]>6){#备注：物品类型大于6的才会有背包存放的概念.临时添加以后寻找更优的方案
 				$awardIdNum[$award["type"]] +=$award["num"];
 			}
 		}
 		if( empty($awardIdNum) ){#非背包存放
 			return false;
 		}
 		$online = Model::getInstance("main.online")->get($mid);
		$online = isset($online['hall_version']) && !empty($online['hall_version']) ? $online['hall_version'] : 0;
		if($online >= 640) { //新老版本兼容
            $isfull = $bagModel->batAddGatherIsFull( $mid , $awardIdNum );
	        if( $isfull!=3 ) {
	 			return true;
	 		}
		} else {
			if( $bagModel->batAddPropsBagIsFull( $mid , $awardIdNum ) ){
	 			return true;
	 		}
		}
 		return false;
 	}

	/**
	 * 转换CID为MID
	 */
	public function getMidByCid() {
		global $_INPUT;
		$mid = 0;
		if($_INPUT['cid'] && $_INPUT['app']) {
			$mid = Model::getInstance('common.cidmap')->getMidByCid($_INPUT['cid'], get_region_id($_INPUT['app']));
		}
		return $this->ret(array('cid' => $_INPUT['cid'], 'mid' => $mid));
	}

	/**
	 * 上报推送返回
	 */
	public function setPushFeedback() {
		global $_INPUT;
		$app	= intval($_INPUT['app']);
		$rule	= intval($_INPUT['rule']);
		$msgid	= intval($_INPUT['msgid']);
		if($rule) {
			$supported	= CFG('push', 'supported');
			$key		= CFG('push', 'report.key');
			$udpCfg		= CFG('@core', 'server.push');
			$data = array(
				'act'		=> 4,
				'app'		=> $supported[$app],
				'mid'		=> $this->_online['mid'],
				'ruleId'	=> $rule,
				'pushId'	=> $msgid,
			);
			ksort($data);
			$data['sig'] = md5(http_build_query($data) . $key);
			CMCC::getInstance($udpCfg[0], $udpCfg[1])->customReport(json_encode($data));
		}
		return $this->ret('');
	}

 	/*获取用户比赛战绩信息*/
     //http://192.168.204.13/dfqp/index.php?action=user.matchstats&mid=6004&hall_version=3990&app=6603000
	public function matchstats(){
		global $_INPUT;

		$ret = array('awards_total'=>0, 'finals_total'=>0, 'champion_total'=>0, 'favorite_match'=>'', 'second_place_total'=>0, 'third_place_total'=>0, 'games_total'=>0, 'games_data'=>array(), 'games_awards'=>array());
		$mid = isset($_INPUT['mid']) ? intval($_INPUT['mid']):0;
		if (!$mid) {
			$mid = intval($this->_online['mid']);
		}

		if ($mid) {
			$info = Model::getInstance('users.matchstats')->get($mid);
			if (!empty($info)) {
				$ret = $info;
				$gamesData = array();
				$ret['games_total'] = 0;
				unset($ret['beat_total']);
				$ret['awards_total'] = 0;
				$gamesAwards = isset($info['games_awards']) && !empty($info['games_awards']) ? json_decode($info['games_awards'], true) : array();
				$beatTotal = isset($info['beat_total']) && !empty($info['beat_total']) ? json_decode($info['beat_total'], true) : array();
				if (isset($info['games_total']) && !empty($info['games_total'])) {
					$totalData = json_decode($info['games_total'], true);
					if (!empty($totalData)) {
						foreach ($totalData as $k => $v) {
							$temp['gameid'] = $k;
							$temp['play_total'] = $v;
							$ret['games_total'] += $v;
							$temp['beat_total'] = isset($beatTotal[$k]) ? $beatTotal[$k]:0;
							$temp['awards_total'] = isset($gamesAwards[$k]) ? $gamesAwards[$k]:0;
							$ret['awards_total'] += isset($gamesAwards[$k]) ? $gamesAwards[$k]:0;
							array_push($gamesData, $temp);
						}
					}
				}

				$item = array();
				$awardsList = array();
				//金条奖励
				$item['cate_name'] = App::$area == 'hkqp' ? '金條':'金条';
				$item['cate_num'] = 0;
				$item['cate_type'] = 1;
				array_push($awardsList, $item);
				//银币奖励
				$item['cate_name'] = App::$area == 'hkqp' ? '銀幣':'银币';
				$item['cate_num'] = 0;
				$item['cate_type'] = 0;
				array_push($awardsList, $item);
				//话费奖励
				if(App::$area != 'hkqp'){
					$item['cate_name'] = '话费';
					$item['cate_num'] += 0;
					$item['cate_type'] = 2;
					array_push($awardsList, $item);
				}
				//实物奖励
				$item['cate_name'] = '其他';
				$item['cate_type'] = 3;
				$item['cate_list'] = array();
				array_push($awardsList, $item);
				if (isset($info['awards_data']) && !empty($info['awards_data'])) {
					$awardsData = json_decode($info['awards_data'], true);
					if (!empty($awardsData)) {
						$others = array();
						$ret['awards_cate_data'] = array();
						foreach ($awardsData as $k => $v) {
							if ($k == 0) {
								$awardsList[1]['cate_num'] = $v;
							} else if ($k == 1) {
								$awardsList[0]['cate_num'] = $v;
							}  else { //其他奖励数据  if(in_array($k, array(400001,400005,400006,400007)))
								$awardsList[2]['cate_num'] += $v;
								array_push($others, array('type'=>$k, 'num'=>$v));
							}
						}

						if (!empty($others)) {
							$awardsList[2]['cate_list'] = $others;
						}
					}
				}

				$ret['awards_cate_data'] = $awardsList;
				$ret['games_data'] = !empty($gamesData) ? $gamesData:'';
			}
			$time = date("Y-m-d H:i:s", time()-30*86400); //最近30天
			$favorite = Model::getInstance('logs.matchrecord')->getmostfavorite($mid, $time);
			$ret['favorite_match'] = isset($favorite['matchname']) ? $favorite['matchname']:'';
			 //大师分等级
		 	$gameinfo = Model::getInstance('games.gameinfo');
		 	$info = $gameinfo->getone($mid);
	 		if (isset($info['masterpoints'])) {
	 			$levelData = $gameinfo->getMasterLevelData(intval($info['masterpoints']));
	 			$ret['masterpoints'] = $info['masterpoints'];
	 			$ret['masterlevel'] = $levelData[0];
	 			$ret['nextlevelpoints'] = $levelData[1];
	 		}
		}

		return $this->ret($ret);
	}
	/*获取用户奖励累计信息*/
 	public function awardsstat(){
		global $_INPUT;

		$ret = array();
		$mid = isset($_INPUT['mid']) ? intval($_INPUT['mid']):0;
		if (!$mid) {
			$mid = intval($this->_online['mid']);
		}

		if ($mid) {
			$info = Model::getInstance('users.matchstats')->get($mid);
			if (isset($info['awards_data']) && !empty($info['awards_data'])) {
				$data = json_decode($info['awards_data'], true);
				foreach($data as $type => $num){
					$item = array();
					$item['type'] = $type;
					$item['num'] = $num;
					$ret[] = $item;
				}
			}
		}

		return $this->ret($ret);
	}

	/*获取比赛记录信息*/
 	public function matchrecord(){
		global $_INPUT;

		$list = array();
		$result = array('list'=>array(), 'havemore'=>0);
		$mid = isset($_INPUT['mid']) ? intval($_INPUT['mid']):0;
		$mid = $mid>0 ? $mid : $this->_online['mid'];
		$hallversion = isset($this->_online['hall_version']) ? $this->_online['hall_version']:0;
		$lasttime = isset($_INPUT['lasttime']) ? $_INPUT['lasttime']:0; //最近一次玩牌时间
		$page = isset($_INPUT['page']) && intval($_INPUT['page'])>0 ? intval($_INPUT['page']):1;
		$pagesize = 20;
		$start = ($page-1)*$pagesize;
		if ($mid) {
			$i = 1;
			$championAwardsType = array();
			$cdnurl = CFG("@core","cdn.url");

            $listData = Model::getInstance("logs.matchrecord")->getlist($mid, $start, $pagesize+1);

            foreach ($listData as $item){
				$item['playtime'] = strtotime($item['playtime']);
				$item['outtime'] = (isset($item['outtime']) && $item['outtime']!='0000-00-00 00:00:00') ? strtotime($item['outtime']):0;
				if ($item['outtime'] - $item['playtime'] < 60) { //最少玩牌时间不低于1分钟
					$item['outtime'] = $item['playtime'] + 60;
				}
				$item['eliminate'] = intval($item['inmatchcount']-$item['rank']) > 0 ? intval($item['inmatchcount']-$item['rank']):0;
				if ($page == 1 && $i++ == 1) {
					$lasttime = $item['playtime'];
				}
				if ($hallversion >= 1200 && isset($item['rewards']) && !empty($item['rewards'])) {
					$temp = json_decode($item['rewards'], true);
					if (!empty($temp)) {
						$item['rewards'] = array();
						foreach($temp as $t) {
							$item['rewards'][] = $t;
						}
					} else {
						$item['rewards'] = '';
					}
				} else {
					$item['rewards'] = '';
				}

				if (isset($item['championawards']) && !empty($item['championawards'])) {
					$temp = json_decode($item['championawards'], true);
					if (!empty($temp) && !empty($temp['awardicon'])) {
						$item['championawards'] = $temp;
					} else {
						$temp = array();
						if (strstr($item['matchname'], '银币') == true) {
							$temp['awardicon'] = $cdnurl . 'images/goods/ef5b62f3.png';
						} else if (strstr($item['matchname'], '金条') == true) {
							$temp['awardicon'] = $cdnurl . 'images/goods/1e26960f.png';
						}
						$item['championawards'] = $temp;
					}
				}

				if ($lasttime && ($lasttime - $item['playtime']) > 30*86400) {
					continue;
				}
                $extdata = isset($item['extdata'])?json_decode($item['extdata'],true):[];
				if (!empty($extdata)){
                    $item['sponsorId'] = isset($extdata['sponsorId'])?intval($extdata['sponsorId']):0;
                    //分享数据
                    $item['shareData'] = isset($extdata['shareData'])?($extdata['shareData']):[];
                    //比赛类型
                    $item['unitMatch'] = isset($extdata['unitMatch'])?intval($extdata['unitMatch']):0;//0：单日赛 海选和正赛都有的比赛 1:2日赛的海选赛 2:2日赛的正赛
                    $item['promotion'] = isset($extdata['promotion'])?intval($extdata['promotion']):0;//海选赛是否晋级：0 没晋级 1晋级

                    //如果是2日赛，修正下matchname
                    $matchIdList = isset($extdata['matchIdList'])?($extdata['matchIdList']):[];
                    if (count($matchIdList) > 0){
                        $matchNameList = isset($extdata['matchNameList'])?($extdata['matchNameList']):[];
                        if ($item['matchid'] == $matchIdList[0]){
                            $item['matchname'] = $matchNameList[0];
                        }elseif ($item['matchid'] == $matchIdList[1]){
                            $item['matchname'] = $matchNameList[1];
                        }
                    }
                }
				$list[] = $item;
			}

			if (count($list)>=$pagesize+1) {
				array_pop($list);
				$result['havemore'] = 1;
			}

			if ($page == 1) {
				$result['lasttime'] = $lasttime;
			}

			$result['list'] = $list;
		}

		return $this->ret($result);
	}
	//线下赛参赛证更改头像
	 /**
	  * 更换头像
	  * @return array
	  */
 	public function offlineUpIcon(){
 		global $_INPUT;
 		$mid		= $this->_online['mid']; //用户ID
		$cid = Model::getInstance('common.cidmap')->getCidByMid($mid);
 		$rawPost	= !isset($_FILES["icon"]) && ($_SERVER['CONTENT_TYPE'] == 'application/octet-stream'); //POST内容为文件原始二进制内容
 		// 调整策略，玩牌超过十局才能修改头像
 		$userInfo = Model::getInstance('usercache', 'redis')->get($mid);
 		$userType = isset($userInfo['platform_type']) ? intval($userInfo['platform_type']) : 0;
 		$playInfo = Model::getInstance('playinfo.playinfo')->getPlayCounts($mid);
 		$playCount = isset($playInfo['playtimes']) ? intval($playInfo['playtimes']) : 0;
 		/*if ($userType == 1 && $playCount <= 10) {
			App::$log->add(Log::DEBUG,"游客玩牌小于10局上传头像,用户类型{$userType},玩牌拘束{$playCount},用户mid:{$mid}");
 			return $this->ret('', 210);
 		}*/
 		//检查参数完整性
 		if( !$rawPost && (!isset($_FILES["icon"]["tmp_name"]) || $_FILES["icon"]["error"]) ){
			isset($_FILES["icon"]["tmp_name"]) ? @unlink($_FILES['icon']['tmp_name']) : 0;
 			App::$log->add(Log::DEBUG,"未发现图片文件,用户mid:{$mid}");
 			return $this->ret('',202); //头像上传错误
 		}
 		//文件属性
 		$uploadFile	= $rawPost ? $_INPUT['icon'] : $_FILES['icon']['name']; //上传文件名
 		$uploadExt	= strtolower(pathinfo($uploadFile, PATHINFO_EXTENSION)); //上传文件扩展名
 		$localPath	= App::$path . "data/icon/{$mid}.{$uploadExt}"; //临时文件路径
 		//文件类型检查
 		if(empty($uploadExt) || !in_array($uploadExt,self::$allowedFileExt)){
 			$rawPost ? 0 : @unlink($_FILES['icon']['tmp_name']);
 			App::$log->add(Log::DEBUG,"文件扩展名为{$uploadExt},用户mid:{$mid}");
 			return $this->ret('',202);//图片上传失败
 		}
 		//移动检查文件大小
 		if(!$rawPost && $_FILES['icon']['size'] > self::$allowedMaxSize){
 			@unlink($_FILES['icon']['tmp_name']);
 			App::$log->add(Log::NOTICE,"文件大小为{$_FILES['icon']['size']},用户mid:{$mid}");
 			return $this->ret('',207);//图片尺寸超过1M
 		}
		//移动保存文件
		if(!$rawPost && !@move_uploaded_file($_FILES['icon']['tmp_name'], $localPath)){
			@unlink($_FILES['icon']['tmp_name']);
			App::$log->add(Log::NOTICE, "图片移动失败,用户mid:".$mid);
			return $this->ret('',203);
		}
		//PC保存文件
		if($rawPost && !@file_put_contents($localPath, file_get_contents('php://input'))){
			@unlink($localPath);
			App::$log->add(Log::NOTICE, "图片移动失败,用户mid:".$mid);
			return $this->ret('',203);
		}
		//PC检查文件大小
		$size = filesize($localPath);
		if($rawPost && $size > self::$allowedMaxSize){
			@unlink($localPath);
 			App::$log->add(Log::NOTICE,"文件大小为{$size},用户mid:{$mid}");
			return $this->ret('',207);//图片尺寸超过1M
		}
		//上传至CDN
		$fields		= array('icon' => "@{$localPath}", 'mid' => $mid, 'area' => 'offline');
		$upload		= CFG('@core', 'cdn.upload');//替换成线上CDN地址
		$url		= CFG('@core', 'cdn.url');
		$retjson	= curl_post($upload, $fields, $options=array(), $error=false, $errno=false, $httpCode=false, $isupload=true);//将图片发送到CDN图片服务器
		@unlink($localPath);
		if(!empty($retjson)){
			$ret = json_decode($retjson,true);
			$ret['flag'] = 1;
			if(!empty($ret) && isset($ret['flag'])){
				if($ret['flag']){
					$obj = Model::getInstance('users.users');
					$ups = array(
							'icon' => "{$url}{$ret['icon']}?v={$_SERVER['REQUEST_TIME']}",
							'icon_big' => "{$url}{$ret['iconbig']}?v={$_SERVER['REQUEST_TIME']}",
					);
					$flag = 1;
					return ($flag ? $this->ret($ups) : $this->ret(FAIL));
				}else{
					App::$log->add(Log::NOTICE, "图片上传cdn出错,用户mid:".$mid."|出错信息:[".$retjson."]");
					return $this->ret($ret['flag'],205);
				}
			}else{
				App::$log->add(Log::NOTICE,"cdn接收图片出错,用户mid:".$mid);
				return $this->ret(FAIL,205);
			}
		}else{
			App::$log->add(Log::NOTICE,"图片从服务器post到cdn出错,用户mid:".$mid);
			return $this->ret(FAIL,206);
		}
 	}

     public function checkDayPay()
     {
         $mid = $this->_online['mid'];
         //$appid= $this->_online['app_id'];

         $ret = array();
         $equipM= Model::getInstance('admin.equip');
         $info = (array)$equipM->getRow('paytipscfg','', 0, 0,0,0,0,0);
         $config = isset($info['value'])?json_decode($info['value'],true):array();
         $item_ex_switch = isset($config['item_ex_switch'])?$config['item_ex_switch']:0;
         $pay_limit = isset($config['pay_limit'])?$config['pay_limit']:0;
         $pay_title = isset($config['pay_title'])?$config['pay_title']:'';
         $pay_content = isset($config['pay_content'])?$config['pay_content']:'';

         $needShow = 0;
         if ($item_ex_switch == 1){
             $end		= time();
             $start = strtotime('today'); //今天0点
             $amount		= Model::getInstance('main.payment')->getUserPayAmountByTimeNew($mid, $start, $end);//getUserPayAmountByTimeNew 不取整
             if ($amount > $pay_limit && $pay_limit > 0){
                 $needShow = 1;
             }
         }
         $ret['needShow'] = $needShow;
         $ret['title'] = $pay_title;
         $ret['content'] = $pay_content;

         $ret['err'] = 0;
         $ret['errMsg'] = 'success';
         return $this->ret($ret);
     }
     //http://192.168.204.13/dfqp/index.php?action=user.getOtherInfo&mid=5992&app=6603000&hall_version=4000
     public function getOtherInfo(){
//        global $_INPUT;
//        $ownerId = isset($_INPUT['ownerId'])?intval($_INPUT['ownerId']):0;
         $mid 	= $this->_online['mid'];
         $version 	= $this->_online['version'];
         $version = hallver2long($version);
         $appid 	= $this->_online['app_id'];
         $regionid = get_region_id($appid);

         $ret 	= array();
         $switchErr   = array(
             '1'      => langMsg($regionid, '參數錯誤'),//phpnew_arg_err
         );

         $certifyFlagsList = Model::getInstance("games.certifyflags")->getList();
         $list2= [];
         foreach ($certifyFlagsList as $item){
             $list2[$item['id']] = [
                 'name'=>$item['name'],
                 'certifyColor'=>$item['certifyColor'],
                 'certifyIcon'=>$item['certifyIcon'],
                 'certifyIconHead'=>$item['certifyIconHead'],
             ];
         }

         $ret['flags'] = $list2;

         $ret['certifyIconVip'] = 'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/v3yaq7lt.png';
         $ret['certifyIconSvip'] = 'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/m2bkdehz.png';

         $ret['err'] = 0;
         $ret['errMsg'] = '';
         return $this->ret($ret);
     }
     // http://192.168.204.13/dfqp/index.php?action=user.getCertifyList&mid=5992
     public function getCertifyList()
     {
         $mid = $this->_online['mid'];
         //$appid= $this->_online['app_id'];

         $ret = array();
         $certifyUsersList = Model::getInstance("games.certifyusers")->getList();
         $certifyFlagsList = Model::getInstance("games.certifyflags")->getList();

         $list2= [];
         foreach ($certifyFlagsList as $item){
             $list2[$item['name']] = $item['id'];
         }

         $list = [];
         foreach ($certifyUsersList as $item){
             $uid = $item['mid'];
             $certifyDesc = $item['certifyDesc'];

             $list[] = $uid.'|'.$list2[$certifyDesc];
         }// 5992|1|2


         $ret['users'] = $list;

         $ret['err'] = 0;
         $ret['errMsg'] = 'success';
         return $this->ret($ret);
     }
     public function getBaseInfo(){
         global $_INPUT;
         $mids = isset($_INPUT['midList']) ? ($_INPUT['midList']) : array();//10个mid的数值

         $allinfo = array();

         foreach ($mids as $uid){
             $uinfo = Model::getInstance("usercache", "redis")->get($uid);
             $sub = array();
             $sub['mid'] = intval($uid);
//             $sub['nick'] = isset($uinfo['nick'])?$uinfo['nick']:'';
             $sub['icon'] = isset($uinfo['icon'])?$uinfo['icon']:'';
             $sub['sex'] = isset($uinfo['sex'])?$uinfo['sex']:0;

             $allinfo[] = $sub;
         }

         $ret['list'] = $allinfo;

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';
         return $this->ret($ret);
     }

     //切換主題接口 首次切換會有獎勵3000銀幣
     private function getLobbyThemeFirstChangeMoney($regTime){
         $regTime = intval($regTime);
         if ($regTime > 0 && $regTime >= self::LOBBY_THEME_FIRST_CHANGE_MONEY_STOP_REG_TIME){
             return 0;
         }
         return self::LOBBY_THEME_FIRST_CHANGE_MONEY;
     }

     public function lobbyThemeChange(){
         global $_INPUT;
         $themeType = isset($_INPUT['themeType']) ? ($_INPUT['themeType']) :0;//玩法统计 0点击普通场 1点击娱乐城 2点击约局 3点击赛事 4新手按注册时间来定

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid 	= $this->_online['mid'];

         $ret = array();
         $switchErr   = array(
             '1'      => '參數錯誤',
             '2'      => '選定主題後，無需上報統計',
         );
         App::$log->add(Log::DEBUG, "lobbyThemeChange: | mid={$mid} _INPUT=>".json_encode($_INPUT));


         //---------------加个接口幂等处理 start-----------------
         $redis = REDIS('ranknew');
         $key_count = 'lobbyThemeChange_api_count_'.$mid;
         $redis->incr($key_count);
         $redis->expire($key_count,1);
         $count = $redis->get($key_count);
         if($count >= 2){
             App::$log->add(Log::DEBUG,"lobbyThemeChange ttt 2 mid={$mid}");
             $ret['err'] = 1;
             $ret['errMsg'] = '請求過於頻繁';
             return $this->ret($ret);
         }
         //---------------加个接口幂等处理 end-----------------

         $myInfo = Model::getInstance('games.lobbythemechoose')->getByMid($mid);
         $award = [];

         if (!empty($myInfo)){

             $firstChanged = $myInfo['firstChanged'];
             if ($firstChanged == 0){
                 $userInfo = Model::getInstance('usercache.usercache', 'redis')->get($mid);
                 $regTime = isset($userInfo['reg_time']) ? intval($userInfo['reg_time']) : 0;
                 $sendmoney = $this->getLobbyThemeFirstChangeMoney($regTime);

                 if ($sendmoney > 0){
                     //發放銀幣
                     $_ret = Model::getInstance('games.gameinfo')->addMoney($mid, $appid, 2675, $sendmoney, '大厅主题模式首次切换获得银币');
                     if($_ret){
                         array_push($award,array('type'=>0,'num'=>$sendmoney));

                         $ret['needShowTips'] = 0;//
                         $ret['changeTips'] = "";//
                     }
                 }
             }

             Model::getInstance('games.lobbythemechoose')->setuinfo(['themeType'=> $themeType,'firstChanged'=> 1],$myInfo['id'],$mid);
         }


         $ret['award'] = $award;

         $ret['themeType'] = $themeType;

         $ret['err'] = 0;
         $ret['errMsg'] = '切換成功';

         return $this->ret($ret);
     }

     public function lobbyThemeStatic(){
         global $_INPUT;
         $playType = isset($_INPUT['playType']) ? ($_INPUT['playType']) :0;//玩法统计 0点击普通场 1点击娱乐城 2点击约局 3点击赛事 4新手按注册时间来定

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid 	= $this->_online['mid'];

         $ret = array();
         $switchErr   = array(
             '1'      => '參數錯誤',
             '2'      => '選定主題後，無需上報統計',
             '3'      => '已累計3次不切換，無需上報統計',
         );

         $myInfo = Model::getInstance('games.lobbythemechoose')->getByMid($mid);
         if (!empty($myInfo)){
             $themeType = $myInfo['themeType'];
             $noChangeCount = $myInfo['noChangeCount'];
             if ($themeType > 0){
                 $ret['err'] = 2;
                 $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                 return $this->ret($ret);
             }

             if ($noChangeCount >= 3){
                 $ret['err'] = 3;
                 $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                 return $this->ret($ret);
             }

             $extdata = isset($myInfo['extdata'])?json_decode($myInfo['extdata'],true):[];
             if ($extdata == null){
                 $extdata = [];
             }
             $playCollect = isset($extdata['playCollect'])?$extdata['playCollect']:[];
             $playCollect[$playType] += 1;
             $extdata['playCollect'] = $playCollect;

             Model::getInstance('games.lobbythemechoose')->setuinfo(['extdata'=> json_encode($extdata)],$myInfo['id'],$mid);
         }

         $ret['err'] = 0;
         $ret['errMsg'] = '上报成功';

         return $this->ret($ret);
     }
     //大厅主题列表 http://192.168.204.13/dfqp/index.php?action=user.getLobbyThemeList&mid=5992&app=6603000&hall_version=4180
     public function getLobbyThemeList(){
         global $_INPUT;
//         $mids = isset($_INPUT['midList']) ? ($_INPUT['midList']) : array();//10个mid的数值
        $appid = $this->_online['app_id'];
        $regionid = get_region_id($appid);
         $mid 	= $this->_online['mid'];
         $version = $this->_online['version'];
         $version = hallver2long($version);

         $lobbyThemeLevelsCfg = Model::getInstance('games.lobbytheme')->getLobbyThemeLevelsCfg();

         $userInfo = Model::getInstance('usercache.usercache', 'redis')->get($mid);
         $regTime = $userInfo['reg_time'];

        $myInfo = Model::getInstance('games.lobbythemechoose')->getByMid($mid);

        $regDays = self::LOBBY_THEME_NEW_COMEER_REG_DAYS;
        $firstChangedMoney = $this->getLobbyThemeFirstChangeMoney($regTime);
        $mostSumCount = self::LOBBY_THEME_PLAY_SUM;

         $ret['needShowTips'] = $firstChangedMoney>0?1:0;//

         //以下是主题的配置
         $themeList = Model::getInstance('games.lobbytheme')->getAll();

         $retBase = Model::getInstance('users.users')->getThemeInfoBase($userInfo,$mid,$myInfo,$themeList);

         $ret = array_merge($ret,$retBase);

        if ($firstChangedMoney > 0){
            $ret['changeTips'] = "限時獎勵！首次切換可獲得{{$firstChangedMoney}}銀幣";//
        }else{
            $ret['changeTips'] = "";//
        }
        $ret['notChangeBtnCountDown'] = self::LOBBY_THEME_COUNT_DOWN;

         $list = [];

         //加缓存
         $key_stattotal = 'lobby_theme_stattotal_cache';
         $redis = REDIS('ranknew');
         $statTotal = $redis->get($key_stattotal);
         if ($statTotal != null){
             $statTotal = json_decode($statTotal,true);
         }else{
             $statTotal  = [];

             for ($i=0;$i<10;$i++){
                 $stat = Model::getInstance('games.lobbythemechoose')->statByIndex($i);
                 foreach ($stat as $item){
                     $statTotal[$item['themeType']] += $item['total'];
                 }
             }

             $redis->setex($key_stattotal,json_encode($statTotal),12*3600);//缓存12小时
         }


         foreach ($themeList as $item){
             $sub = [];
             $sub['themeType'] = intval($item['themeType']);
             $sub['themeName'] = isset($lobbyThemeLevelsCfg[$sub['themeType']])?$lobbyThemeLevelsCfg[$sub['themeType']]:'';
             $extdatanew = json_decode($item['extdatanew'],true);
             $sub['enterImgNormal'] = isset($extdatanew['enterimg'])?$extdatanew['enterimg']:'';//左侧入口未选择
             $sub['enterImgChoose'] = isset($extdatanew['enterimgChoose'])?$extdatanew['enterimgChoose']:'';//左侧入口选中
             $sub['previewImg'] = isset($extdatanew['previewimg'])?$extdatanew['previewimg']:'';//预览图
             $sub['sort'] = isset($extdatanew['sort'])?intval($extdatanew['sort']):0;//排序
             $sub['minversion'] = isset($extdatanew['minversion'])?intval($extdatanew['minversion']):0;//最小版本
             $sub['maxversion'] = isset($extdatanew['maxversion'])?intval($extdatanew['maxversion']):0;//最大版本

             //当前模式统计 7天内活跃用户
            $sub['themePeople'] = intval($statTotal[$sub['themeType']] * 1.5);//浮动50%


             $sub['baseCfg'] = json_decode($item['baseCfg'],true);
             if (empty($sub['baseCfg'])){
                 $sub['baseCfg'] = [];
             }
             $sub['middleCfg'] = json_decode($item['middleCfg'],true);
             if (empty($sub['middleCfg'])){
                 $sub['middleCfg'] = [];
             }
             $sub['swfCfg'] = json_decode($item['swfCfg'],true);
             $sub['extdata'] = json_decode($item['extdata'],true);

             $sub['openAreas'] = json_decode($item['openAreas'],true);
             if (!empty($sub['openAreas']) && !in_array($regionid,$sub['openAreas'])){//地區
                 continue;
             }
             if (empty($sub['openAreas'])){//地區
                 continue;
             }

             //新增版本号控制
             if ($sub['minversion'] > 0 && $sub['maxversion'] > 0 && !($version >= $sub['minversion'] && $version <= $sub['maxversion'])){
                 continue;
             }

             //如果是娛樂城模式，新增榮耀殿堂的進度字段 gloryProgress
             if ($sub['themeType'] == 1 ){
                 if ($version >= 4300){
                     $gloryInfo = $this->calGloryProgress($mid);
                     $sub['gloryCur'] = intval($gloryInfo['cur']);
                     $sub['gloryTotal'] = intval($gloryInfo['total']);
                 }else{
                     //不要给glory
                     unset($sub['extdata'][4]);
                 }

             }
             $list[] = $sub;
         }

         array_multisort(array_column($list, 'sort'),SORT_ASC , array_column($list, 'themeType'), SORT_ASC, $list);

         $ret['list'] = $list;

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }

      /**
       * 子游戏列表动画配置。
       * 客户端请求：user.getSubGameListAnimation
       * 按当前地区和大厅版本过滤，空开放地区表示全部地区。
       */
      public function getSubGameListAnimation(){
          $appid = $this->_online['app_id'];
          $regionid = get_region_id($appid);
          $version = hallver2long($this->_online['version']);
          $rows = Model::getInstance('games.subgamelistanimation')->getAll();
          $list = array();

          foreach ((array)$rows as $item) {
              $openAreas = json_decode(isset($item['openAreas']) ? $item['openAreas'] : '[]', true);
              if (!is_array($openAreas)) $openAreas = array();
              if (!empty($openAreas) && !in_array($regionid, $openAreas)) continue;

              $minversion = isset($item['minversion']) ? intval($item['minversion']) : 0;
              $maxversion = isset($item['maxversion']) ? intval($item['maxversion']) : 0;
              if ($minversion > 0 && $version < $minversion) continue;
              if ($maxversion > 0 && $version > $maxversion) continue;

              $staticCfg = json_decode(isset($item['staticCfg']) ? $item['staticCfg'] : '', true);
              $swfCfg = json_decode(isset($item['swfCfg']) ? $item['swfCfg'] : '[]', true);
              $list[] = array(
                  'staticCfg' => is_array($staticCfg) ? $staticCfg : array(),
                  'swfCfg' => is_array($swfCfg) ? $swfCfg : array(),
              );
          }

          return $this->ret(array('list' => $list, 'err' => 0, 'errMsg' => '成功'));
      }

     private function calGloryProgress($mid){
        $threekingdomH = $this->threeKingdomHonorList($mid);

        $gameList = Model::getInstance('honor.sgamehonor', 'redis')->gameList($mid);
         $cur = 0;
         $total = 0;
        foreach ($gameList as $k=>$v){
            if ($v != 1){
                $levelList = $v['levelList'];
                foreach ($levelList as $item){
                    if ($item['isCompleted'] == true){
                        $cur += 1;
                    }
                    $total += 1;
                }
            }
        }

         return [
             'cur'=>$cur + $threekingdomH['cur'],
             'total'=>$total + $threekingdomH['total'],
         ];
     }

     private function threeKingdomHonorList($mid){
         $ret = [];

         $redis = REDIS('tiger');
         $list = array();

         $combToVal_1 = ThreeKingdoms_Controller::$combToVal1;
         $combToVal_2 = ThreeKingdoms_Controller::$combToVal2;
         $combToVal_3 = ThreeKingdoms_Controller::$combToVal3;
         $count1 = count($combToVal_1);
         $count2 = count($combToVal_2);
         $count3 = count($combToVal_3);

         $vals_1 = array_values($combToVal_1);
         $vals_2 = array_values($combToVal_2);
         $vals_3 = array_values($combToVal_3);

         $countryList = array();

         $list1 = array();
         $key_honorlist1 = ThreeKingdoms_Controller::KEY_HONOR_LIST_HASH_SHUHAN;
         $honorlist1 = $redis->hGet($key_honorlist1,$mid);
         $honorlist1 = empty($honorlist1)?array():json_decode($honorlist1,true);
         $progressList1 = array();

         $finishCount = 0;
         foreach ($vals_1 as $item){
             $sub = array();
             $sub['combinationType'] = intval($item);
             if(isset($honorlist1[$item])){
                 $v = $honorlist1[$item];
                 $sub['combinationList'] = isset($v['combinationList'])?($v['combinationList']):array();
                 $sub['completeInfo'] = isset($v['completeInfo'])?($v['completeInfo']):array();//completeInfo包含字段=> mid:获得者id  name:获得者名字 注：此处名字应该是获得后就固定下来 timestamp:获得时间

                 if(isset($v['completeInfo'])){
                     $finishCount += 1;
                 }
             }
             $progressList1[] = $sub;
         }

         $list1['country'] = 1;
         $list1['isCompleted'] = ($count1==$finishCount)?true:false;
         $list1['progressList'] = $progressList1;
         if($list1['isCompleted']) {
             $countryList[] = $list1['country'];
         }

         //----------------
         $list2 = array();
         $key_honorlist2 = ThreeKingdoms_Controller::KEY_HONOR_LIST_HASH_DONGWU;
         $honorlist2 = $redis->hGet($key_honorlist2,$mid);
         $honorlist2 = json_decode($honorlist2,true);
         $progressList2 = array();

         $finishCount = 0;
         foreach ($vals_2 as $item){
             $sub = array();
             $sub['combinationType'] = intval($item);
             if(isset($honorlist2[$item])){
                 $v = $honorlist2[$item];
                 $sub['combinationList'] = isset($v['combinationList'])?($v['combinationList']):array();
                 $sub['completeInfo'] = isset($v['completeInfo'])?($v['completeInfo']):array();//completeInfo包含字段=> mid:获得者id  name:获得者名字 注：此处名字应该是获得后就固定下来 timestamp:获得时间
                 if(isset($v['completeInfo'])){
                     $finishCount += 1;
                 }
             }
             $progressList2[] = $sub;
         }

         $list2['country'] = 2;
         $list2['isCompleted'] = ($count2==$finishCount)?true:false;
         $list2['progressList'] = $progressList2;
         if($list2['isCompleted']) {
             $countryList[] = $list2['country'];
         }

         //----------------
         $list3 = array();
         $key_honorlist3 = ThreeKingdoms_Controller::KEY_HONOR_LIST_HASH_CAOWEI;
         $honorlist3 = $redis->hGet($key_honorlist3,$mid);
         $honorlist3 = json_decode($honorlist3,true);
         $progressList3 = array();

         $finishCount = 0;
         foreach ($vals_3 as $item){
             $sub = array();
             $sub['combinationType'] = intval($item);
             if(isset($honorlist3[$item])){
                 $v = $honorlist3[$item];
                 $sub['combinationList'] = isset($v['combinationList'])?($v['combinationList']):array();
                 $sub['completeInfo'] = isset($v['completeInfo'])?($v['completeInfo']):array();//completeInfo包含字段=> mid:获得者id  name:获得者名字 注：此处名字应该是获得后就固定下来 timestamp:获得时间

                 if(isset($v['completeInfo'])){
                     $finishCount += 1;
                 }
             }
             $progressList3[] = $sub;
         }
         $list3['country'] = 3;
         $list3['isCompleted'] = ($count3==$finishCount)?true:false;
         $list3['progressList'] = $progressList3;
         if($list3['isCompleted']) {
             $countryList[] = $list3['country'];
         }

         $list[] = $list1;
         $list[] = $list2;
         $list[] = $list3;

         $ret['isCompleted'] = ($list1['isCompleted'] == true && $list2['isCompleted'] == true && $list3['isCompleted'] == true)?true:false;
         $ret['list'] = $list;
         $ret['chapter'] = array();
         $ret['chapter']['list'] = array();

         $ret['chapter']['list'][] = array(
             'countryList' => $countryList,
             'isCompleted' => (count($countryList) == 3),
         );

         $isOpen = (count($countryList) == 3);
         if($isOpen) {
             Model::getInstance("games.threekingdomshonorchapter")->open($mid);
         }

         $info = Model::getInstance("games.threekingdomshonorchapter")->getCacheInfo($mid);
         $ret['chapter']['list'][] = array(
             'isOpen'      => Model::getInstance("games.threekingdomshonorchapter")->isOpen($mid),
             'masterList'  => $info['masterList'],
             'progress'    => $info['progress'],
             'isCompleted' => $info['isCompleted'],
         );

         //天下一统荣誉的数据
         $key_juqingtask = 'TIGER_JUQING_TASK_HASH_'.$mid;
         $jqIndex = $redis->hGet($key_juqingtask,'freeNum');
         $jqIndex = empty($jqIndex)?1:$jqIndex;

         $taskInfo = $redis->hGet($key_juqingtask,'chapter'.$jqIndex);
         $taskInfo = empty($taskInfo)?[]:json_decode($taskInfo,true);

         $threekingdomsjuqing = CFG('threekingdomsjuqing');
         $taskList = $threekingdomsjuqing[$jqIndex]['task']['achieve'];

         $total = count($taskList);
         $done = 0;

         if (!empty($taskList)) {
             foreach ($taskList as $item) {
                 $group = $item['group'];
                 $totalNeed = $item['total'];
                 if ($totalNeed == $taskInfo[$group]){
                     $done += 1;
                 }
             }
         }

         $ret['chapter']['list'][] = array(
             'isOpen'      => $info['isCompleted'],//篇2完成所有，则篇3荣誉解锁
             'chatperIndex'=> intval($jqIndex),
             'progress'    => ['total'=>$total,'cur'=>$done],
             'isCompleted' => ($jqIndex==9 && $total == $done),
         );
         $cur = 0;
         $total = 0;
         foreach ($ret['chapter']['list'] as $item){
             if ($item['isCompleted'] == true){
                 $cur += 1;
             }
             $total += 1;
         }

         return [
             'cur'=>$cur,
             'total'=>$total,
         ];
     }

     //设置星享是否外显，星享必须》=1 才能选择是否外显
     public function setNobleOutShow(){
         global $_INPUT;
         $outShow = isset($_INPUT['outShow']) ? ($_INPUT['outShow']) :0;//0否 1是

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid 	= $this->_online['mid'];

         $ret = array();
         $switchErr   = array(
             '1'      => '參數錯誤',
             '2'      => '選定主題後，無需上報統計',
         );
         $noble1 = Model::getInstance('users.usersnoble')->get($mid);
         if (!empty($noble1)){
             Model::getInstance('users.usersnoble')->setuinfo(['outShow'=> $outShow], $mid);//写操作1
         }

         //操作就删除缓存
         $redis2 = REDIS('nobleoutshow');
         $cachekey2 = 'USERNOBLE_OUTSHOW_USERS_HASH';
         $redis2->hDel($cachekey2,$mid);

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }

     /**
      * 个人信息那对CID进行外观升级，需5w金条
      * http://192.168.204.13/dfqp/index.php?action=user.upCidToLetter&mid=5992
      */
     public function upCidToLetter(){
         global $_INPUT;
//         global $_INPUT;
//         $outShow = isset($_INPUT['outShow']) ? ($_INPUT['outShow']) :0;//0否 1是

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid 	= $this->_online['mid'];
         $customType = isset($_INPUT['type']) ? intval($_INPUT['type']) : 0;
         App::$log->add(Log::DEBUG, "upCidToLetter: | mid:{$mid} 1");

         $ret = array();
         $switchErr   = array(
             '1'      => '參數錯誤',
             '2'      => '您已擁有ID特效，無需升級',
             '3'      => '您的金條不足，可以儲值或者參加比賽獲得金條',
             '4'      => '金條扣除失敗，請稍後再試',
         );

         $cid = Model::getInstance('common.cidmap')->getCidByMid($mid);

         $info = Model::getInstance("games.niceaccount")->getByLetter(strval($cid));
         // 旧的 type=0 外观升级不允许已有靓号；type=1 金条定制允许更新当前 CID 的靓号记录
         if ($customType !== 1 && !empty($info)){
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         $customLetter = '';
         if ($customType === 1) {
             $customLetter = isset($_INPUT['letter']) ? trim(strval($_INPUT['letter'])) : '';
             if ($customLetter === '' || strlen($customLetter) > 8 || !preg_match('/^[A-Za-z0-9]+$/', $customLetter)) {
                 $ret['err'] = 1;
                 $ret['errMsg'] = '靚號格式或長度不符合要求';
                 return $this->ret($ret);
             }
             if (ctype_digit($customLetter) && !empty(Model::getInstance('common.cidmap')->get(intval($customLetter)))) {
                 $ret['err'] = 1;
                 $ret['errMsg'] = '靚號已被佔用';
                 return $this->ret($ret);
             }
             $letterInfo = Model::getInstance("games.niceaccount")->getByLetter($customLetter);
             if (!empty($letterInfo) && intval($letterInfo['cid']) !== intval($cid)) {
                 $ret['err'] = 1;
                 $ret['errMsg'] = '靚號已被佔用';
                 return $this->ret($ret);
             }
         }
         App::$log->add(Log::DEBUG, "upCidToLetter: | mid:{$mid} 2");

         $crystalNeed = ($customType === 1) ? niceaccount_Model::NICEACCOUNT_CUSTOM_PRICE : niceaccount_Model::NICEACCOUNT_UP_PRICE;

         $gi = Model::getInstance('games.gameinfo')->getone($mid);
         $crystal = $gi['crystal'];
         App::$log->add(Log::DEBUG, "upCidToLetter: | mid:{$mid} 2");

         if($crystalNeed > $crystal){
             App::$log->add(Log::DEBUG, "upCidToLetter: | mid:{$mid} 2 0");

             $ret['err'] = 3;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         App::$log->add(Log::DEBUG, "upCidToLetter: | mid:{$mid} 2 1");

         $typeid = ($customType === 1) ? 11124 : 11095;
         //扣金条
         $gFlag	= Model::getInstance("games.gameinfo")->addCrystal($mid,$appid,$typeid,-$crystalNeed,0,0);
         App::$log->add(Log::DEBUG, "upCidToLetter: | mid:{$mid} 2 2");

         if(!$gFlag){
             $ret['err'] = 4;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         App::$log->add(Log::DEBUG, "upCidToLetter: | mid:{$mid} 3");

         //0等待竞拍 1正在竞拍 2拍下但未激活 3已激活 4流拍
         //要判断下原来当前cid是否是老的靓号，决定是更新操作还是插入操作
         $ret = ($customType === 1)
             ? Model::getInstance("games.niceaccount")->customCidToLetter($mid, $cid, $customLetter)
             : Model::getInstance("games.niceaccount")->upCidToLetter($mid,$cid);
         if ($customType === 1) {
             $this->sendCustomLetterBroadcast($mid, $customLetter);
         }
         App::$log->add(Log::DEBUG, "upCidToLetter: | mid:{$mid} 3 success");

         //当前资产  不开启自费抽奖，这个就不需要了
         if($userInfo = Model::getInstance('games.gameinfo')->getone($mid)){
             $ret['money']	= $userInfo['money'];//当前银币数
             $ret['crystal']= $userInfo['crystal'];//当前金条数
         }

         $ret['err'] = 0;
         $ret['errMsg'] = ($customType === 1) ? '定製靚號成功' : '外觀升級成功';

         return $this->ret($ret);
     }

     private function sendCustomLetterBroadcast($mid, $niceId){
         $user = Model::factory('usercache.usercache', 'redis')->get($mid);
         $nick = isset($user['nick']) ? $user['nick'] : '';
         $content = (rand(1, 2) == 1)
             ? "榮耀時刻！玩家#cffe987 {$nick} #cffffff定製超稀有靚號，鎖定專屬ID#cffe987 {$niceId} #cffffff！🎉#u#cffe987去定製！"
             : "勁！🔥玩家#cffe987 {$nick} #cffffff成功定製專屬靚號#cffe987 {$niceId} #cffffff！#u#cffe987去定製！";
         $damntype = 4;
         $extra = [
             'letterId' => $niceId,
             'jumpInfo' => ['cmd' => 1005, 'subType' => 1],
         ];
         $msgId = Model::getInstance('games.worldchatrecord')->insert(2, -1, $content, $damntype, 0, 0, 0, json_encode($extra));
         $info = [
             'send_time' => time(), 'nick' => '', 'area_id' => 66,
             'content' => $content, 'type' => 0, 'flag' => 1,
             'danmType' => $damntype, 'msgType' => 2, 'msgId' => intval($msgId),
             'isIgnoreAreaId' => true, 'bothShow' => 1,'extra' => $extra,
         ];
         mserver(CFG('@core', 'server.broadcast'))->broadcastPlus($info, 66);
     }
     private  function generatePrettyStrings($input) {
         $result = [];
         $length = strlen($input);
         $chars = str_split($input);

         // 校验输入长度
         if ($length > 8) {
             return ["错误：输入长度不能超过8个字符"];
         }

         // 规则1：末尾重复模式（最后2-3个字符重复）
         $lastChar = substr($input, -1);
         $variant1 = substr($input, 0, $length - 2) . str_repeat($lastChar, 2);
         array_push($result, $variant1);
         App::$log->add(Log::DEBUG, "letterDetect | mid:  result 1=>".json_encode($result));

         // 规则2：AABB模式（中间部分替换）
         if ($length >= 4) {
             $mid = floor($length/2)-1;
             $variant2 = substr_replace($input,
                 str_repeat($chars[$mid], 2).str_repeat($chars[$mid+1], 2),
                 $mid-1, 4);
             array_push($result, $variant2);
         }
         App::$log->add(Log::DEBUG, "letterDetect | mid:  result 2=>".json_encode($result));

         // 规则3：递增序列（字母和数字分别处理）
         $incVariant = '';
         foreach ($chars as $c) {
             if (is_numeric($c)) {
                 $incVariant .= ($c == 9) ? 0 : $c + 1;
             } else {
                 $incVariant .= ($c == 'z') ? 'a' : chr(ord($c) + 1);
             }
         }
         array_push($result, $incVariant);
         App::$log->add(Log::DEBUG, "letterDetect | mid:  result 3=>".json_encode($result));

         // 规则4：幸运组合（包含VIP/888等）
         if ($length >= 3){
             $lucky = substr_replace($input, 'VIP', max(0, $length-3), 3);
             array_push($result, $lucky);
             $luckyNum = substr_replace($input, '888', max(0, $length-3), 3);
             array_push($result, $luckyNum);
             $luckyNum2 = substr_replace($input, '666', max(0, $length-3), 3);
             array_push($result, $luckyNum2);
             $luckyNum3 = substr_replace($input, '333', max(0, $length-3), 3);
             array_push($result, $luckyNum3);
             $luckyNum4 = substr_replace($input, '999', max(0, $length-3), 3);
             array_push($result, $luckyNum4);
             $luckyNum5 = substr_replace($input, '111', max(0, $length-3), 3);
             array_push($result, $luckyNum5);

             if ($length == 3){
                 $lucky = substr_replace($input, 'MAX', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'ACE', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'LUX', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'NEO', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'AIX', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'GPU', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'BOT', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'NEX', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'AAA', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'OXO', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'XOX', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'HOH', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'KAI', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'TAO', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'NPC', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'EXP', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'KDA', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'LOL', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'WOW', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'BFF', max(0, $length-3), 3);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'BAE', max(0, $length-3), 3);
                 array_push($result, $lucky);
             }elseif ($length == 4){
                 $lucky = substr_replace($input, 'KING', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'ZOOM', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'NOVA', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'LUXE', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'BETA', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'GEEK', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'NANO', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'ZION', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'XOXO', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'WOWO', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'AXIS', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'LOOP', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'VIVA', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'ZEUS', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'PHNX', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'LYRA', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'CRIT', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'LOOT', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'GGWP', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'PEAK', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'CORE', max(0, $length-4), 4);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'HIVE', max(0, $length-4), 4);
                 array_push($result, $lucky);
             }elseif ($length == 5){
                 $lucky = substr_replace($input, 'LEVEL', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'ALPHA', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'BIONX', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'ATLAS', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'DELTA', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'GHOST', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'QUEST', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'CHAMP', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'VOID', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'TITAN', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'STORM', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'BRAVE', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'PEACE', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'FREED', max(0, $length-5), 5);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'GLORY', max(0, $length-5), 5);
                 array_push($result, $lucky);
             }elseif ($length == 6){
                 $lucky = substr_replace($input, 'PHOENX', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'HYBRID', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'ORACLE', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'DRAGON', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'NINJAX', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'AURORA', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'CRYSTA', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'LUMENS', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'HIKARI', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'STELLA', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'THORXX', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'APOLLO', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'VOIDXX', max(0, $length-6), 6);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'CHROMA', max(0, $length-6), 6);
                 array_push($result, $lucky);
             }elseif ($length == 7){
                 $lucky = substr_replace($input, 'PHOENIX', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'INFINIX', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'HYDROX', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'KAYAKKA', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'AURORAX', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'CRYSTAL', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'VOLCANO', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'GALAXIA', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'STELLAR', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'VORTEX', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'DYNAMITE', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'QUANTUM', max(0, $length-7), 7);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'SYNERGY', max(0, $length-7), 7);
                 array_push($result, $lucky);
             }elseif ($length == 8){
                 $lucky = substr_replace($input, 'PHOENIXR', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'VOYAGERX', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'INFINITIX', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'NEURALINK', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'GALAXIONE', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'VORTEXIS', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'STELLARIX', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'LUMINARIX', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'HIKARIXE', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'VOIDSTORM', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'NINJATSUX', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'CHROMATIC', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'BERSERKER', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'TERRANOVA', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'CRYSTALIX', max(0, $length-8), 8);
                 array_push($result, $lucky);
                 $lucky = substr_replace($input, 'TEMPESTAR', max(0, $length-8), 8);
                 array_push($result, $lucky);
             }

         }elseif ($length == 2){
             $luckyNum = substr_replace($input, '88', max(0, $length-2), 2);
             array_push($result, $luckyNum);
             $luckyNum2 = substr_replace($input, '66', max(0, $length-2), 2);
             array_push($result, $luckyNum2);
             $luckyNum3 = substr_replace($input, '33', max(0, $length-2), 2);
             array_push($result, $luckyNum3);
             $luckyNum4 = substr_replace($input, '99', max(0, $length-2), 2);
             array_push($result, $luckyNum4);
             $luckyNum4 = substr_replace($input, '11', max(0, $length-2), 2);
             array_push($result, $luckyNum4);
             $lucky = substr_replace($input, 'SS', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'XP', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'LY', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'ZO', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'AX', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'QT', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'XI', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'KO', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'PI', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'NO', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'YO', max(0, $length-2), 2);
             array_push($result, $lucky);
             $lucky = substr_replace($input, 'KI', max(0, $length-2), 2);
             array_push($result, $lucky);
         }elseif ($length == 1){
             $allLetters = range(1, 9);
             $result = array_merge($result,$allLetters);

             $allLetters = range('A', 'Z');
             $result = array_merge($result,$allLetters);
         }


         App::$log->add(Log::DEBUG, "letterDetect | mid:  result 4=>".json_encode($result));

         // 规则5：键盘相邻字符替换（QWERTY布局）
         $keyboardMap = [
             '1'=>'2', '2'=>'3', '3'=>'4', '4'=>'5', '5'=>'6', '6'=>'7', '7'=>'8', '8'=>'9', '9'=>'0',
             'q'=>'w', 'w'=>'e', 'e'=>'r', 'r'=>'t', 't'=>'y', 'y'=>'u', 'u'=>'i', 'i'=>'o', 'o'=>'p',
             'a'=>'s', 's'=>'d', 'd'=>'f', 'f'=>'g', 'g'=>'h', 'h'=>'j', 'j'=>'k', 'k'=>'l',
             'z'=>'x', 'x'=>'c', 'c'=>'v', 'v'=>'b', 'b'=>'n', 'n'=>'m'
         ];
         $keyboardVariant = $input;
         $pos = max(0, $length-3);
         $keyboardVariant[$pos] = $keyboardMap[strtolower($chars[$pos])] ?$keyboardMap[strtolower($chars[$pos])]: $chars[$pos];
         array_push($result, $keyboardVariant);
         App::$log->add(Log::DEBUG, "letterDetect | mid:  result 5=>".json_encode($result));

         // 规则6：镜像对称（创建回文结构）
         $mirror = substr($input, 0, $length-2) . strrev(substr($input, $length-2));
         array_push($result, $mirror);
         App::$log->add(Log::DEBUG, "letterDetect | mid:  result 6=>".json_encode($result));

         //打乱
         shuffle($result);

         // 去重并返回有效结果
         $final = array_unique(array_filter($result, function($v) use ($length) {
             return strlen($v) === $length;
         }));



         App::$log->add(Log::DEBUG, "letterDetect | mid:  final =>".json_encode($final));

         $final = array_merge($final);

         $len = count($final);
         $getCount = 0;
         $last = [];
         for ($i=0;$i<$len;$i++){
             $letter = strval($final[$i]);
             if (ctype_digit((string)$letter) && $letter === strval(intval($letter))){
                 $oldCidInfo = Model::getInstance('common.cidmap')->get(intval($letter));
                 if (!empty($oldCidInfo) ){//已經生成的cid，不能用純數字來定制，要給他們預留升級特效
                    continue;
                 }
             }

             //普通的情况
             $info = Model::getInstance("games.niceaccount")->getByLetter($letter);
             if (!empty($info)){
                 continue;
             }

             $last[] = $letter;
             $getCount += 1;
             if ($getCount >= 6){
                 break;
             }
         }
         App::$log->add(Log::DEBUG, "letterDetect | mid:  last6>".json_encode($last));

         return $last;
     }

     /**
      * 使用靚號卡禮盒時，檢測靚號操作
      * http://192.168.204.13/dfqp/index.php?action=user.letterDetect&mid=5992&letter=888
      *
      */
     public function letterDetect(){
         global $_INPUT;
         $letter = isset($_INPUT['letter']) ? ($_INPUT['letter']) :'';//支持1-8位大寫字母或數字組合

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid 	= $this->_online['mid'];
         App::$log->add(Log::DEBUG, "letterDetect | mid:{$mid} _INPUT=>".json_encode($_INPUT));

         $ret = array();
         $switchErr   = array(
             '1'      => '參數錯誤',
             '2'      => '此ID已被佔用，為你推薦以下ID',
             '3'      => '靚號長度不符合要求',
             '4'      => '金條扣除失敗，請稍後再試',
             '5'      => '靚號不符合規則',
         );
         $len = strlen($letter);
         App::$log->add(Log::DEBUG, "letterDetect | mid:{$mid} len=>".json_encode($len));

         if ($len > 8 || $len < 1){
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

//         $cid = Model::getInstance('common.cidmap')->getCidByMid($mid);

         //如果letter是數字，則不能定制已經生成的cid
         //新增条件：不能是000333这种前缀是0的。这种要当成普通的字符串来处理
         if (ctype_digit((string)$letter) && $letter === strval(intval($letter))){
             if ($letter === '0'){
                 App::$log->add(Log::DEBUG, "letterDetect | mid:{$mid} X 0");
                 $ret['recommendIDs'] = $this->generatePrettyStrings($letter);//推荐的也必须是没用过的!!

                 $ret['err'] = 5;
                 $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                 return $this->ret($ret);
             }
             $oldCidInfo = Model::getInstance('common.cidmap')->get(intval($letter));
             if (!empty($oldCidInfo) ){
                 App::$log->add(Log::DEBUG, "letterDetect | mid:{$mid} X 1");
                 $ret['recommendIDs'] = $this->generatePrettyStrings($letter);//推荐的也必须是没用过的!!

                 $ret['err'] = 2;
                 $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                 return $this->ret($ret);
             }
         }

         //普通的情况
         $info = Model::getInstance("games.niceaccount")->getByLetter(strval($letter));

         if (!empty($info)){
             App::$log->add(Log::DEBUG, "letterDetect | mid:{$mid} X 2");

             $ret['recommendIDs'] = $this->generatePrettyStrings($letter);//推荐的也必须是没用过的!!

             $ret['err'] = 2;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $ret['letter'] = $letter;
         App::$log->add(Log::DEBUG, "letterDetect | mid:{$mid} X END");

         $ret['err'] = 0;
         $ret['errMsg'] = '恭喜您！此ID可以使用';

         return $this->ret($ret);
     }
     //采集手机号配置查詢 http://192.168.204.13/dfqp/index.php?action=user.cpConfig&mid=5992
     public function cpConfig()
     {
//         global $_INPUT;
//         $outShow = isset($_INPUT['outShow']) ? ($_INPUT['outShow']) :0;//0否 1是

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];
         App::$log->add(Log::DEBUG, "upCidToLetter: | mid:{$mid} 1");

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '您已擁有ID特效，無需升級',
         );

         $ret = $this->subCollectPhoneInfo($mid);

         $ret['err'] = 0;
         $ret['errMsg'] = 'success';

         return $this->ret($ret);
     }

     private function getAward1($mid){
         $nobleCfg = self::$COLLECT_PHONE_AWARD_NOBLE;
         $nobleLevel = Model::getInstance('users.usersnoble')->getNobleLevel($mid);

         $num = isset($nobleCfg[$nobleLevel])?$nobleCfg[$nobleLevel]:20;
         return ['type'=>1,'num'=>$num];
     }

     private function subCollectPhoneInfo($mid){
         $ret = [];

         $award1 = $this->getAward1($mid);
         $award2 = self::$COLLECT_PHONE_AWARD_2;

         $collectInfo = Model::getInstance('games.collectphone')->getOneBy($mid);
         if (empty($collectInfo)){
             $status = 0;//从未綁定

             $bindPhone = 0;
             $bindZone = 0;
             $awardList = [$award1,$award2];
         }else{
             $bindCount = $collectInfo['bindCount'];
             $time = $collectInfo['time'];//绑定时间
             $phone = $collectInfo['phone'];
             $zone = $collectInfo['zone'];

             $dateBind = date('m',$time);
             $dateNow = date('m',time());

             if ($dateNow != $dateBind){
                 $status = 2;//可重新绑定状态
                 $awardList = [$award1];
                 $bindPhone = $phone;
                 $bindZone = $zone;
             }else{
                 if ($bindCount == 1){
                     $status = 1;//首次绑定状态
                     $awardList = [$award1,$award2];
                     $bindPhone = $phone;
                     $bindZone = $zone;
                 }else{
                     $status = 3;//非首次绑定状态
                     $awardList = [$award1,$award2];
                     $bindPhone = $phone;
                     $bindZone = $zone;
                 }
             }
         }

         $ret['status'] = $status;
         $ret['bindPhone'] = $bindPhone;
         $ret['bindZone'] = $bindZone;
         $ret['awardList'] = $awardList;
         $ret['FAQ'] = self::COLLECT_PHONE_BIND_TIPS;

         return $ret;
     }

     //采集手机号 http://192.168.204.13/dfqp/index.php?action=user.cpBindPhone&mid=5992&letter=888
     public function cpBindPhone()
     {
         global $_INPUT;
         $phone = isset($_INPUT['phone']) ? ($_INPUT['phone']) :0;
         $zone = isset($_INPUT['zone']) ? ($_INPUT['zone']) :0;
         $code = isset($_INPUT['code']) ? ($_INPUT['code']) :0;


         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];
         App::$log->add(Log::DEBUG, "cpBindPhone: | mid:{$mid} _INPUT=>".json_encode($_INPUT));

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '此手機號綁定過多賬號，綁定失敗！',
             '3' => '驗證碼錯誤',
             '4' => '綁定系統維護中',
         );

         if (!$phone ||!$zone || !$code){
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $curBindTotal = 0;
         for ($i=0;$i<10;$i++){
             $num = Model::getInstance('games.collectphone')->getInfosCount($mid,$i,$phone,$zone);
             $curBindTotal += $num;
         }
         App::$log->add(Log::DEBUG, "cpBindPhone: | mid:{$mid} curBindTotal={$curBindTotal}");

         if ($curBindTotal >= self::COLLECT_PHONE_BIND_MAX - 1){
             $ret['err'] = 2;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }


         //檢測驗證碼
         $objuserbind = Model::getInstance("userbind.userlogincache","redis");
         $recordcode = $objuserbind->getuserbindcode($phone);
         if($recordcode!=$code){
             $ret['err'] = 3;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $award1 = $this->getAward1($mid);
         $award2 = self::$COLLECT_PHONE_AWARD_2;

         $collectInfo = Model::getInstance('games.collectphone')->getOneBy($mid);
         if (empty($collectInfo)){
             $status = 0;//从未綁定
             App::$log->add(Log::DEBUG, "cpBindPhone: | mid:{$mid} x 1");

             $awardList = [$award1,$award2];

             $nobleLevel = Model::getInstance('users.usersnoble')->getNobleLevel($mid);
             $userinfo = Model::getInstance("usercache.usercache", "redis")->get($mid);

             Model::getInstance('games.collectphone')->insert($mid,$appid,1,$phone,$zone,$nobleLevel,$userinfo['login_time']);
         }else{
             $bindCount = $collectInfo['bindCount'];
             $time = $collectInfo['time'];//绑定时

             $dateBind = date('m',$time);
             $dateNow = date('m',time());
             App::$log->add(Log::DEBUG, "cpBindPhone: | mid:{$mid} x dateBind={$dateBind} dateNow={$dateNow}");

             if ($dateNow != $dateBind){
                 $status = 2;//可重新绑定状态
                 $awardList = [$award1];
                 App::$log->add(Log::DEBUG, "cpBindPhone: | mid:{$mid} x 2");

                 //更新
                 $ups = [];
                 $ups['phone'] = $phone;
                 $ups['zone'] = $zone;
                 $ups['time'] = time();
                 $ups['bindCount'] = $bindCount + 1;//累计1次

                 Model::getInstance('games.collectphone')->setuinfo($ups, $collectInfo['id'], $mid);

             }else{
                 if ($bindCount == 1){
                     $status = 1;//首次绑定状态
                     App::$log->add(Log::DEBUG, "cpBindPhone: | mid:{$mid} x 3");

                     //更新
                     $ups = [];
                     $ups['phone'] = $phone;
                     $ups['zone'] = $zone;
                     $ups['time'] = time();
                     $ups['bindCount'] = $bindCount + 1;//累计1次

                     Model::getInstance('games.collectphone')->setuinfo($ups, $collectInfo['id'], $mid);
                 }else{
                     $status = 3;//非首次绑定状态
                     App::$log->add(Log::DEBUG, "cpBindPhone: | mid:{$mid} x 4");

                     //更新
                     $ups = [];
                     $ups['phone'] = $phone;
                     $ups['zone'] = $zone;
                     $ups['time'] = time();
                     $ups['bindCount'] = $bindCount + 1;//累计1次

                     Model::getInstance('games.collectphone')->setuinfo($ups, $collectInfo['id'], $mid);
                 }
             }
         }
         App::$log->add(Log::DEBUG, "cpBindPhone: | mid:{$mid} x 5 awardList=>".json_encode($awardList));

         $award = [];
         if (!empty($awardList)){
             //有奖励 ，则发奖
             foreach ($awardList as $item){
                 $num = intval($item['num']);
                 $type = intval($item['type']);

                 if ($type == 1){
                     $typeid = 11101;
                     //扣金条
                     $gFlag	= Model::getInstance("games.gameinfo")->addCrystal($mid,$appid,$typeid,$num,0,0,'采集手机号获赠金条');
                    if ($gFlag){
                        $award[] = ['type'=>$type,'num'=>$num];
                    }
                 }else{
                     $_ret = Model::getInstance("main.props")->batEmploy($mid, $appid, 50215, $num, $type, $this->_online['version']);
                     if($_ret){
                         $award[] = ['type'=>$type,'num'=>$num];
                     }
                 }
             }
         }

         //重新拉取信息
         $ret = $this->subCollectPhoneInfo($mid);

         $ret['award'] = $award;

         $ret['err'] = 0;
         $ret['errMsg'] = '綁定成功';
         App::$log->add(Log::DEBUG, "cpBindPhone: | mid:{$mid} x 5 ret=>".json_encode($ret));

         //用完要清掉 做一次性
         $objuserbind->clearuserbindcode($phone);

         return $this->ret($ret);
     }

     //驗證老的手机号 http://192.168.204.13/dfqp/index.php?action=user.cpCheckOldPhone&mid=5992&phone=888
     public function cpCheckOldPhone()
     {
         global $_INPUT;
         $phone = isset($_INPUT['phone']) ? ($_INPUT['phone']) : 0;


         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];
         App::$log->add(Log::DEBUG, "cpCheckOldPhone: | mid:{$mid} _INPUT=>" . json_encode($_INPUT));

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '驗證原手機號失敗！',
         );

         if (!$phone) {
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid, $switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $collectInfo = Model::getInstance('games.collectphone')->getOneBy($mid);
         if (!empty($collectInfo) && $collectInfo['phone'] == $phone){

         }else{
             $ret['err'] = 2;
             $ret['errMsg'] = langMsg($regionid, $switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         $ret['err'] = 0;
         $ret['errMsg'] = '驗證成功';

         return $this->ret($ret);
     }

     //加成卡信息 http://192.168.204.13/dfqp/index.php?action=user.getAddCardInfo&mid=6757
     public function getAddCardInfo(){
         global $_INPUT;
//         $phone = isset($_INPUT['phone']) ? ($_INPUT['phone']) : 0;

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];
         App::$log->add(Log::DEBUG, "getAddCardInfo | mid={$mid} _INPUT=>".json_encode($_INPUT));

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '驗證原手機號失敗！',
         );

         $imgUrl = array(
             '612'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/2/612.png?var=1591257593',
             '613'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/3/613.png?var=1591257627',
             '614'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/4/614.png?var=1592452324',
             '615'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/5/615.png?var=1591257692',
             '616'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/6/616.png?var=1591257714',
             '1152'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/2/1152.png',
             '1153'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/3/1153.png',
             '1154'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/4/1154.png',
             '1155'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/5/1155.png',
             '1156'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/6/1156.png',
             '1157'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/7/1157.png',
             '1158'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/8/1158.png',
             '1159'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/9/1159.png',
             '1160'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/0/1160.png',
             '2086'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/6/2086.png?var=1756795544',
             '2087'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/7/2087.png?var=1756795572',
             '2088'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/8/2088.png?var=1756795597',
             '2089'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/images/goods/test/9/2089.png?var=1756795619',
         );

         //20201211 新增个人的加成卡信息
         $propsInfo = Model::getInstance("props.propscache", "redis")->propsRawInfo($mid);
         $addCardsInfo = array();
         $addMoneyProps = Model::getInstance("main.props")->getAddMoneyProps();
         $webUseProps = CFG("props", "webUseProps");

         App::$log->add(Log::DEBUG, "getAddCardInfo | mid={$mid} propsInfo=>".json_encode($propsInfo));
         App::$log->add(Log::DEBUG, "getAddCardInfo | mid={$mid} addMoneyProps=>".json_encode($addMoneyProps));

         foreach ($propsInfo as $p1=>$v1){
             if(in_array($p1,$addMoneyProps) || in_array($p1,$webUseProps)){
                 $allowTimes = $v1['allowTimes'];
                 App::$log->add(Log::DEBUG, "getAddCardInfo | mid={$mid} p1={$p1} allowTimes={$allowTimes} v1=>".json_encode($v1));

                 if($allowTimes > 0){
                     $propsInfo1  		= Model::getInstance('main.goodsbase')->get($p1);
                     $addMoneyConfig = Model::getInstance("main.props")->getAddMoneyConfig();
                     $sub = array();
                     $sub['type'] = $p1;
                     $sub['num'] = $allowTimes;
                     $sub['name'] = isset($propsInfo1['item_name'])?$propsInfo1['item_name']:'';
                     $sub['desc'] = isset($propsInfo1['item_desc'])?$propsInfo1['item_desc']:'';
                     $sub['addPercent'] = intval($addMoneyConfig[$p1]);
                     $sub['img'] = isset($imgUrl[$p1])?$imgUrl[$p1]:'';
                     $oldInfo = Model::getInstance('main.propsinfoadd')->getBy($mid,$p1);
                     $lastExpireTime = $oldInfo['lastExpireTime'];
                     $sub['lastExpireTime'] = $lastExpireTime;
                     $addCardsInfo[] = $sub;
                 }
             }
         }

         $ret['addCardsInfo'] = $addCardsInfo;

         $ret['err'] = 0;
         $ret['errMsg'] = '驗證成功';

         return $this->ret($ret);
     }
     //新官网7.7倍卡超级赠送 http://192.168.204.13/dfqp/index.php?action=user.getSuperSendInfo&mid=5157&in_h5
     public function getSuperSendInfo(){
         global $_INPUT;
         $in_h5 = isset($_INPUT['in_h5']) ? ($_INPUT['in_h5']) : 0;

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];
         App::$log->add(Log::DEBUG, "getSuperSendInfo | mid={$mid} _INPUT=>".json_encode($_INPUT));

         $h5SuperSendTimeCfg = self::$h5SuperSendTimeCfg;

         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '僅限官網參與！',
             '3' => '活動已經結束！',
         );
         if ($in_h5 != 1){
             $ret['err'] = 2;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         $extraType = 2051;

         $expireTime = Model::getInstance('users.users')->getSuperSendInfo($mid,$appid,$this->_online['version']);

         $ret = [
             'type'=>$extraType,//固定
             'num'=>1,//固定
             'expireTime'=>$expireTime,//用这个判定
             'status'=>$expireTime>0?1:0,//用这个判定
             'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/id9j5s1r.png',//7.7倍卡道具图
             'startTime' => $h5SuperSendTimeCfg['startTime'],
             'endTime' => $h5SuperSendTimeCfg['endTime'],
         ];
         App::$log->add(Log::DEBUG, "getSuperSendInfo | mid={$mid} x end ret=>".json_encode($ret));

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }

     //新手礼包(开运礼包) 仅用于显示，实际是注册就直接给了
     // http://192.168.204.13/dfqp/index.php?action=user.newbeeGift&mid=5992&app=6603000&hall_version=4180
     public function newbeeGift(){
         global $_INPUT;
//         $mids = isset($_INPUT['midList']) ? ($_INPUT['midList']) : array();//10个mid的数值
         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid 	= $this->_online['mid'];
         $version = $this->_online['version'];
         $version = hallver2long($version);

         $cfg = [
             ['type'=>1513,'num'=>10],
             ['type'=>5,'num'=>2],
             ['type'=>0,'num'=>10000],
         ];

         $ret['awards'] = $cfg;

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }

     //神秘人配置
     public function anonymousConfig(){
         global $_INPUT;
//         $mids = isset($_INPUT['midList']) ? ($_INPUT['midList']) : array();//10个mid的数值
         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid 	= $this->_online['mid'];
         $version = $this->_online['version'];
         $version = hallver2long($version);

         $cfg = [
             ['sex'=>1,'idx'=>1,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/hc178arh.png'],
             ['sex'=>1,'idx'=>2,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/aza5p2ut.png'],
             ['sex'=>1,'idx'=>3,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/u3wpsqtw.png'],
             ['sex'=>1,'idx'=>4,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/ue0yx4wb.png'],
             ['sex'=>1,'idx'=>5,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/rxqlage6.png'],
             ['sex'=>1,'idx'=>6,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/hc0dapp4.png'],

             ['sex'=>2,'idx'=>1,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/cpak45c2.png'],
             ['sex'=>2,'idx'=>2,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/akf93khd.png'],
             ['sex'=>2,'idx'=>3,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/i7dcjs73.png'],
             ['sex'=>2,'idx'=>4,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/mhoubksz.png'],
             ['sex'=>2,'idx'=>5,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/5z50e63p.png'],
             ['sex'=>2,'idx'=>6,'img'=>'https://activity01-static.boyaagame.com/facebook/mobile/hkqp/pic/rulecfg/76eo5xnc.png'],
         ];

         $ret['list'] = $cfg;
         $ret['anonymousLimit'] = 7; //星享7可以操作

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }

     private function getAnonymousCacheKey($moduleId){
         return self::USER_ANONYMOUS_INFO_HASH . '_' . intval($moduleId);
     }

     //神秘人-设置是否神秘
     //（如果用户勾选取消再切换勾选，神秘人的头像当日不变）
    //http://192.168.204.13/dfqp/index.php?action=user.setAnonymous&mid=5992&app=6603000&hall_version=4180&anonymous=1&moduleId=1
     public function setAnonymous(){
         global $_INPUT;
         $anonymous = isset($_INPUT['anonymous']) ? intval($_INPUT['anonymous']) : 0;//0 不匿名 1匿名
         $moduleId = isset($_INPUT['moduleId']) ? intval($_INPUT['moduleId']) : 0; //模块ID，由前后端约定好 1是世界频道发红包 2以及后面还没定义

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid  = $this->_online['mid'];
         $version = $this->_online['version'];
         $version = hallver2long($version);

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '星享%d級及以上才可以匿名',
         );
         $anonymousLimit = 7;

         if ($anonymous != 0 && $anonymous != 1){
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $redis = REDIS('ranknew');
         $key = $this->getAnonymousCacheKey($moduleId);
         $today = date('Ymd');
         $cacheInfo = $redis->hGet($key,$mid);
         $cacheInfo = empty($cacheInfo) ? array() : json_decode($cacheInfo, true);
         if (!is_array($cacheInfo)){
             $cacheInfo = array();
         }
         $hadCache = !empty($cacheInfo);
         unset($cacheInfo['sex']);
         $cacheEmptyAfterStrip = empty($cacheInfo);
         $hasTodayInfo = isset($cacheInfo['day']) && $cacheInfo['day'] == $today && isset($cacheInfo['idx']) && intval($cacheInfo['idx']) > 0;

         if ($anonymous == 1){
             $nobleLevel = Model::getInstance('users.usersnoble')->getNobleLevel($mid);
             if ($nobleLevel < $anonymousLimit){
                 $ret['err'] = 2;
                 $ret['errMsg'] = sprintf(langMsg($regionid,$switchErr[$ret['err']]), $anonymousLimit);
                 return $this->ret($ret);
             }

             if (!$hasTodayInfo){
                 $cacheInfo = array(
                     'day' => $today,
                     'idx' => mt_rand(1, 6),
                     'anonymous' => 1,
                     'updateTime' => time(),
                 );
             }else{
                 $cacheInfo['anonymous'] = 1;
                 $cacheInfo['updateTime'] = time();
             }
             $redis->hSet($key,$mid,json_encode($cacheInfo));
             $ret['anonymousIndex'] = intval($cacheInfo['idx']); //返回anonymousIndex 范围是1-6
             $ret['anonymous'] = 1; //返回$anonymous
         }else{
             if ($hadCache){
                 if ($cacheEmptyAfterStrip){
                     $redis->hDel($key,$mid);
                 }else{
                     $cacheInfo['anonymous'] = 0;
                     $cacheInfo['updateTime'] = time();
                     $redis->hSet($key,$mid,json_encode($cacheInfo));
                 }
             }
             $ret['anonymousIndex'] = 0;
             $ret['anonymous'] = 0;
         }

         $ret['anonymousCode'] = Model::getInstance('users.users')->getAnonymousCode($mid);

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }

     //http://192.168.204.13/dfqp/index.php?action=user.getAnonymous&mid=5992&app=6603000&hall_version=4180&moduleId=1
     public function getAnonymous(){
         global $_INPUT;
         $moduleId = isset($_INPUT['moduleId']) ? intval($_INPUT['moduleId']) : 0;

         $mid = $this->_online['mid'];

         $anonymousInfo = Model::getInstance('users.users')->getAnonymous($moduleId,$mid);

         $ret = array();
         $ret['anonymousIndex'] = $anonymousInfo['anonymousIndex'];
         $ret['anonymous'] = $anonymousInfo['anonymous'];
         $ret['anonymousCode'] = $anonymousInfo['anonymousCode'];

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }

     //子游戏结算界面的点赞
     //http://192.168.204.13/dfqp/index.php?action=user.gameLike&mid=5992&app=6603000&hall_version=4180&anonymous=1&moduleId=1
     public function gameLike()
     {
         global $_INPUT;
         $likeUid = isset($_INPUT['targetUid']) ? intval($_INPUT['targetUid']) : 0;//被点赞的人的mid
         $gameId = isset($_INPUT['gameId']) ? intval($_INPUT['gameId']) : 0; //模块ID，由前后端约定好 1是世界频道发红包 2以及后面还没定义
         $others = isset($_INPUT['others']) ? ($_INPUT['others']) : [];//房间里其他人
         $index = isset($_INPUT['index']) ? intval($_INPUT['index']) : 0; //点赞的类型 1 2 3 4

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];
         $version = $this->_online['version'];
         $version = hallver2long($version);

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '不能给自己點讚',
         );

         if (!$likeUid || $index <= 0 || !$gameId ){
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid, $switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         if (in_array($likeUid,$others) ) {
             $ret['err'] = 2;
             $ret['errMsg'] = langMsg($regionid, $switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         if ($likeUid == $mid) {
             $ret['err'] = 2;
             $ret['errMsg'] = langMsg($regionid, $switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $userFrom	= Model::factory('usercache.usercache', 'redis')->get($mid);
         $userTo	= Model::factory('usercache.usercache', 'redis')->get($likeUid);


         $all = array_merge($others,[$mid,$likeUid]);
         foreach ($all as $uid){
             //點讚處理
             $r=array();
             $r['subType'] = 31;//1是客户端弹个提示 2是更新摇钱树信息
             $r['fromUid'] = $mid;
             $r['toUid']   = $likeUid;
             $r['fromNick'] = $userFrom['nick'];
             $r['toNick'] = $userTo['nick'];
             $r['index'] = $index;

//             $r['others']  = $others;
             $r['gameId'] = $gameId;
             //通知客户端展示UI
             mserver(CFG('@core', 'server.broadcast'))->push2Client(0, $uid, 9527, $r);
         }

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }

     //今日待办清单 http://192.168.204.13/dfqp/index.php?action=user.toDoList&mid=5992&app=6603000&hall_version=4180
     //协议文档：https://boyaagame.feishu.cn/wiki/IvSEwTVKIiRgRSkJThdch4senAc
     public function toDoList()
     {
         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];
         $version = $this->_online['version'];
         $version = hallver2long($version);

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '不能给自己點讚',
         );

         $equipM= Model::getInstance('admin.equip');
         $info = (array)$equipM->getRow('todolistcfg','', 0, 0,0,0,0,0);
         $value = isset($info['value'])?json_decode($info['value'],true):array();
         $taskList = isset($value['taskList']) && is_array($value['taskList'])
             ? $value['taskList']
             : array();

         $cfg = Model::getInstance('users.users')->getTodoListConfig();

         $nobleUser = Model::getInstance('users.usersnoble')->get($mid);
         $user = Model::getInstance('users.users')->get($mid);
         $unionInfo = Model::getInstance('games.unionmember')->getByMid($mid);

         $unionController = new Union_Controller();//防止反反复复被创建

         $toDoGetLeftNum = 0;

         $list = [];
         foreach ($taskList as $task){
             $sub = [];
             $key = $task['tasktype'];
             $btntype = intval($task['btntype']);//1是直领 2是非直领
             $sub['key'] = $key;
             $sub['priority'] = intval($task['priority']);
             $sub['desc'] = ($task['desc']);
             $sub['bg'] = ($task['bg']);
             $sub['jumpLink'] = $task['jumpLink']; //array
             $sub['name'] = isset($cfg[$key])?$cfg[$key]:'';

             //1是领取 2是前往 3是已领取 4是未激活 5是去攻击 6去领取 7去采摘 8去查看
             if ($key == 'TO_DO_KEY_1'){ //星享周礼包和免费转盘
                 $weeklyAward = Model::getInstance('users.users')->getWeekGift($nobleUser);
                 App::$log->add(Log::DEBUG,"toDoList | mid={$mid} key={$key} weeklyAward=>".json_encode($weeklyAward));
                 $weeklyAwardFlag = isset($weeklyAward['flag'])?$weeklyAward['flag']:-1;
                 $shopController = new Shop_Controller();
                 $freeCount = $shopController->getNobleTurntableFreeCount($nobleUser);
                 if ($weeklyAwardFlag == 0 || $freeCount > 0){
                     $sub['status'] = 1;
                 }elseif ($weeklyAwardFlag == -1){
                     $sub['status'] = 4;
                 }else{
                     $sub['status'] = 3;
                 }
                 if ($sub['status'] == 1){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_2'){ //签到 ##
                 $signinAwardController = new Signinaward_Controller();
                 $today = intval(date('j', get_time_zone($appid)));
                 $isSigninToday = $signinAwardController->getUserDaySigninInfo($mid, $today, false, false, $appid);
                 $sub['status'] = $isSigninToday==1?3:$btntype;//1是领取 3是已领取
                 if ($sub['status'] == $btntype){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_3'){ //世界BOSS戰 -前往
                 $diceTimesInfo = $this->calUnionWarLeftTimes($mid);
                 $diceTimesTotal = $diceTimesInfo['all'];
                 $diceTimesCur = $diceTimesInfo['cur'];
                 $sub['status'] = $diceTimesCur==0?2:5; //5去攻击 （有次数）| 2前往  （没次数）
                 if ($sub['status'] == 5){
                     $sub['desc'] = sprintf($sub['desc'],$diceTimesCur,$diceTimesTotal);
                 }else{
                     $sub['desc'] = "參與世界BOSS戰活動";
                 }
                 if ($sub['status'] == 5){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_4'){ //破產補助
                 $brokenStatus = REDIS('baseconfig')->hGet($mid,'status');
                 $sub['status'] = $brokenStatus!=1?4:6;// 6去领取 4未激活
                 if ($sub['status'] == 6){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_5'){ //搖錢樹
                 $treeController = new Tree_Controller();
                 $isAllowPick = $treeController->check_pick($mid,$mid,$user);
                 $sub['status'] = !$isAllowPick?2:7;// 7去采摘 2是前往
                 if ($sub['status'] == 7){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_6'){ //大富翁
                 if (!empty($unionInfo)){
                     $mapName = '';
                     $auctionTotalTimes = 0;
                     $auctionUseTimes = 0;
                     $auctionFlag = $this->auctionInfo($unionController,$mid,$mapName,$auctionTotalTimes,$auctionUseTimes,$unionInfo); //處於试炼或者远征的非结算阶段
                     if ($auctionFlag == 1){ //有地图可以参加
                         $sub['desc'] = sprintf($sub['desc'] ,$mapName,($auctionTotalTimes-$auctionUseTimes),$auctionTotalTimes);
                         $sub['status'] = 6;
                     }else{
                         $sub['desc'] = '參與公會大富翁活動';
                         $sub['status'] = 2; //6去领取 2是前往
                     }
                 }else{
                     $sub['desc'] = '參與公會大富翁活動';
                     $sub['status'] = 2; //6去领取 2是前往
                 }

                 if ($sub['status'] == 6){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_7'){ //公会大转盘 去领取 / 前往
                 if (!empty($unionInfo)){
                     $turnLeftTimes = 0;
                     $turnFlag = $this->turnInfo($unionController,$mid,$turnLeftTimes); //还有剩余次数
                     if ($turnFlag == 1){
                         $sub['desc'] = sprintf($sub['desc'] ,$turnLeftTimes);
                         $sub['status'] = 6;
                     }else{
                         $sub['desc'] = '參與公會轉盤抽獎活動';
                         $sub['status'] = 2; //6去领取  2前往
                     }
                 }else{
                     $sub['desc'] = '參與公會轉盤抽獎活動';
                     $sub['status'] = 2; //6去领取  2前往
                 }

                 if ($sub['status'] == 6){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_8'){ //公会聚寶盆
                 if (!empty($unionInfo)){
                     $awardTypeAry = [];
                     $cornucopiaFlag = $this->cornucopiaInfo($unionController,$mid,$unionInfo,$awardTypeAry); //是否可以領獎
                     if ($cornucopiaFlag == 1){
                         $sub['status'] = 1;
                     }else{
                         $sub['status'] = 2;//1是领取  2是前往
                     }
                 }else{
                     $sub['status'] = 2;//1是领取  2是前往
                 }

                 if ($sub['status'] == 1){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_9'){ //公会挑戰
                 if (!empty($unionInfo)){
                     $challengeFlag = $this->challengeInfo($unionController,$mid,$unionInfo);
                     if ($challengeFlag == 1){
                         $sub['status'] = 6;
                     }else{
                         $sub['status'] = 2;//6去领取 2前往
                     }
                 }else{
                     $sub['status'] = 2;//6去领取 2前往
                 }

                 if ($sub['status'] == 6){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_10'){ //开心银行
                 $myBankInfo = Model::getInstance("games.happybankusers")->subHappyBankInfo($mid);
                 if (!empty($myBankInfo) && $myBankInfo['myStatus'] == 1){
                     $sub['status'] = 6;//6去领取 8去查看
                     $sub['desc'] = "領取金條收益";
                 }else{
                     $sub['status'] = 8;
                 }

                 if (!empty($myBankInfo) && $myBankInfo['myStatus'] == 0 && $myBankInfo['endTime'] - time() > 0){
                     $sub['bankEndTime'] = intval($myBankInfo['endTime']);
                 }else{
                     $sub['bankEndTime'] = 0;
                 }

                 if ($sub['status'] == 6){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_11'){ //其他，比如活動
                 $sub['status'] = 2;

                 if ($sub['status'] == 6){
                     $toDoGetLeftNum += 1;
                 }
             }elseif ($key == 'TO_DO_KEY_12'){ //每日累儲禮包
                 $sub['status'] = 8; // 去查看
                 $sub['status'] = $this->getDaySumGiftTodoStatus(new Paygift_Controller());

                 if ($sub['status'] == 1){
                     $toDoGetLeftNum += 1;
                 }
             }
             $list[] = $sub;
         }

         $ret['list'] = $list;
//         $ret['toDoGetLeftNum'] = $toDoGetLeftNum;

         $ret['switch'] = 1; //开关

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }

     //公會大挑戰是否可領獎
     private function challengeInfo($unionController=null,$mid,$unionInfo){
         if (empty($unionInfo)){
             return 0;
         }
         $response = $unionController->taskChallengeListForTodo(
             $this->getOnline(),
             1
         );
         App::$log->add(Log::DEBUG,"challengeInfo | response=>".json_encode($response));

         if ($response['err'] == 0){
             $list = $response['list'];
             foreach ($list as $item){
                 if ($item['status'] == 0 && $item['taskNumLeft'] > 0){
                     return 1;
                 }
             }
         }
         return 0;
     }

     //聚寶盆是否可領獎
     private function cornucopiaInfo($unionController=null,$mid,$unionInfo,&$awardTypeAry=[]){
         if (empty($unionInfo)){
             return 0;
         }
//         $unionId = $unionInfo['unionid'];
//         $timeTailStr = $unionController->getTimePreStr();
//
//         $redis = REDIS('union');
//         $key = 'cornucopia_info_hash_base_'.$unionId.'_'.$timeTailStr;
//         $info = $redis->hGet($key,$mid);
//         $info = empty($info)?[]:json_decode($info,true);
//         $baseStatus = intval($info['baseStatus']);
//         if ($baseStatus == 0){
//             return 1; //可以領獎
//         }
//
//         //再判定下挑戰的
//         $key2 = 'cornucopia_info_hash_more_'.$unionId.'_'.$timeTailStr;
//         $info2 = $redis->hGet($key2,$mid);
//         $info2 = empty($info2)?[]:json_decode($info2,true);
//         $moreStatus = intval($info2['moreStatus']);

         $unionId = isset($unionInfo['unionid']) ? intval($unionInfo['unionid']) : 0;
         if ($unionId <= 0) {
             return 0;
         }

         $response = $unionController->getCornucopiaInfoForTodo(
             $this->getOnline(),
             $unionId
         );
         App::$log->add(Log::DEBUG,"cornucopiaInfo | response=>".json_encode($response));

         if ($response['err'] == 0){
             //$awardType 1基础奖励领奖 2挑战奖励领奖
             if ($response['base']['baseStatus'] == 0){
                 $awardTypeAry[] = 1;
             }
             if ($response['more']['moreStatus'] == 0){
                 $awardTypeAry[] = 2;
             }
             if (!empty($awardTypeAry)){
                 return 1;
             }
         }
         return 0;
     }

     //大转盘信息
     private function turnInfo($unionController=null,$mid,&$turnLeftTimes=0){
         $response = $unionController->getUnionTurnInfoForTodo(
             $this->getOnline()
         );
         App::$log->add(Log::DEBUG,"turnInfo | response=>".json_encode($response));

         if ($response['err'] == 0 && ($response['leftTimes1'] + $response['leftTimes2']) > 0){
             $turnLeftTimes = $response['leftTimes1'] + $response['leftTimes2'];
             App::$log->add(Log::DEBUG,"turnInfo | response=> turnLeftTimes=".json_encode($turnLeftTimes));

             return 1;
         }
         return 0;
     }
     private function auctionInfo($unionController=null,$mid,&$mapName,&$auctionTotalTimes,&$auctionUseTimes,$unionInfo){
         if (empty($unionInfo)){
            return 0; //没加入公会，也显示前往
         }
         $unionId = $unionInfo['unionid'];

         $redis = REDIS('gambparser');
         $key_bigRicher_info = "UNION_BIGRICHER_INFO";
         $bigRicherInfo = $redis->hMget($key_bigRicher_info, array('status','auctionStatus'));
         $auctionStatus = intval($bigRicherInfo['status']);
         $flag =  isset($bigRicherInfo['auctionStatus'])?intval($bigRicherInfo['auctionStatus']):0;
         if (in_array($auctionStatus,[2,3]) && $flag == 0){

             if (empty($unionController)){
                 $unionController = new Union_Controller();
             }

             if ($auctionStatus == 2){
                 for ($mapId=1;$mapId<=4;$mapId++){
                     $response = $unionController->mapDiceInfoForTodo(
                         $this->getOnline(),
                         $mapId,
                         $unionId
                     );

                     if ($response['err'] == 0 && ($response['totalTimes'] - $response['usedTimes']) > 0){
                         $map = Model::getInstance('games.bigrichermap')->getByMapId($mapId);
                         $mapName = $map['name'];
                         $auctionTotalTimes = $response['totalTimes'];
                         $auctionUseTimes = $response['usedTimes'];
                         return 1;
                     }
                 }
             }else{
                 $response = $unionController->mapDiceInfoForTodo(
                     $this->getOnline(),
                     5,
                     $unionId
                 );

                 if ($response['err'] == 0 && ($response['totalTimes'] - $response['usedTimes']) > 0){
                     $map = Model::getInstance('games.bigrichermap')->getByMapId(5);
                     $mapName = $map['name'];

                     return 1;
                 }
             }

             App::$log->add(Log::DEBUG,"auctionInfo | response=>".json_encode($response));
         }

         return 0;
     }
     //今日待办清单-一鍵領取
     // http://192.168.204.13/dfqp/index.php?action=user.toDoOneKeyGet&mid=5992&app=6603000&hall_version=4180&keys[]=TO_DO_KEY_2
     public function toDoOneKeyGet()
     {
         global $_INPUT;
         $keys = isset($_INPUT['keys']) ? ($_INPUT['keys']) : [];//keys

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];
         $version = $this->_online['version'];
         $version = hallver2long($version);

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '不能给自己點讚',
         );
         App::$log->add(Log::DEBUG,"toDoOneKeyGet | mid={$mid} keys=>".json_encode($keys));

         $equipM= Model::getInstance('admin.equip');
         $info = (array)$equipM->getRow('todolistcfg','', 0, 0,0,0,0,0);
         $value = isset($info['value'])?json_decode($info['value'],true):array();
         $taskList = $value['taskList'];

         // 只有配置为可领取的任务才进入一键领取白名单。
         $handlers = [];
         foreach ($taskList as $item){
             if (isset($item['tasktype']) && intval($item['btntype']) == 1){
                 $handlers[] = $item['tasktype'];
             }
         }
         App::$log->add(Log::DEBUG,"toDoOneKeyGet | mid={$mid} handlers=>".json_encode($handlers));

         // 某些客户端会把 keys 作为 JSON 字符串传递，兼容两种格式。
         if (is_string($keys)) {
             $decodedKeys = json_decode($keys, true);
             if (is_array($decodedKeys)) {
                 $keys = $decodedKeys;
             }
         }

         $keys = is_array($keys) ? $keys : array($keys); //二次处理
         $keys = array_values(array_unique(array_filter($keys, function ($key) {
             return is_string($key) && $key !== '';
         }))); //去重并过滤空 key

         // 防止客户端构造超大请求拖垮接口。
         if (count($keys) > 50) {
             $ret['successKeys'] = array();
             $ret['failedKeys'] = array();
             $ret['skippedKeys'] = $keys;
             $ret['awards'] = array();
             $ret['err'] = 1;
             $ret['errMsg'] = '一次最多领取50个任务';
             return $this->ret($ret);
         }

         $successKeys = [];
         $failedKeys = [];
         $skippedKeys = [];
         $allAwards = [];

         foreach ($keys as $key) {
             if (!in_array($key, $handlers, true)) {
                 $skippedKeys[] = $key;
                 continue;
             }

             try {
                 $result = $this->callTodoHandler(
                     $key,
                     array(
                         'appid' => $appid,
                         'mid' => $mid,
                         'version' => $version,
                     )
                 );
                 App::$log->add(Log::DEBUG,"toDoOneKeyGet | mid={$mid} key={$key} result=>".json_encode($result));

                 // 合并已发放奖励，包括同一任务后续步骤失败时的部分成功。
                 if (isset($result['awards']) && is_array($result['awards'])) {
                     foreach ($result['awards'] as $award) {
                         $allAwards[] = $award;
                     }
                 }

                 if (!is_array($result) || empty($result['success'])) {
                     // 已经领取过的签到，按幂等请求处理为跳过，避免客户端误以为发奖失败。
                     if (is_array($result) && !empty($result['skipped'])) {
                         $skippedKeys[] = $key;
                     } else {
                         $failedKeys[] = array(
                             'key' => $key,
                             'error' => is_array($result) && isset($result['error'])
                                 ? $result['error']
                                 : '领取失败',
                         );
                     }
                     continue;
                 }

                 $successKeys[] = $key;

             } catch (Exception $e) {
                 // 单个任务失败不能影响其他任务；详细异常写日志，客户端只返回通用错误。
                 App::$log->add(
                     Log::DEBUG,
                     'toDoOneKeyGet claim error | mid=' . $mid
                     . ' key=' . $key
                     . ' error=' . $e->getMessage()
                 );

                 $failedKeys[] = array(
                     'key' => $key,
                     'error' => '领取异常',
                 );
             }
         }

         App::$log->add(Log::DEBUG,"toDoOneKeyGet | mid={$mid}  successKeys=>".json_encode($successKeys));
         App::$log->add(Log::DEBUG,"toDoOneKeyGet | mid={$mid}  failedKeys=>".json_encode($failedKeys));
         App::$log->add(Log::DEBUG,"toDoOneKeyGet | mid={$mid}  skippedKeys=>".json_encode($skippedKeys));

         $ret['successKeys'] = $successKeys;
         $ret['failedKeys'] = $failedKeys;
         $ret['skippedKeys'] = $skippedKeys;
         $ret['awards'] = $this->mergeTodoAwards($allAwards);
         App::$log->add(Log::DEBUG,"toDoOneKeyGet | mid={$mid}  allAwards=>".json_encode($allAwards));
         App::$log->add(Log::DEBUG,"toDoOneKeyGet | mid={$mid}  awards=>".json_encode($ret['awards']));

         $ret['err'] = 0;
         $ret['errMsg'] = '成功';

         return $this->ret($ret);
     }


     //计算公会战剩余攻击次数
     private function calUnionWarLeftTimes($mid){
         $redis = REDIS('bigrichermap');
         //只缓存公共配置，玩家次数仍实时读取。过期时间错开，避免固定在零点刷新。
         $configRedis = REDIS('ranknew');
         $configKey = 'TODO_UNIONWAR_CONFIG_V1';
         $cachedConfig = $configRedis->get($configKey);
         $config = $cachedConfig ? json_decode($cachedConfig,true) : null;
         if (!is_array($config) || !isset($config['freeDiceNum']) || !is_numeric($config['freeDiceNum'])){
             $equipM = Model::getInstance('admin.equip');
             $info = (array)$equipM->getRow('unionwarcfg','', 0, 0,0,0,0,0);
             $config = isset($info['value']) ? json_decode($info['value'],true) : array();
             if (is_array($config) && isset($config['freeDiceNum']) && is_numeric($config['freeDiceNum'])){
                 $configRedis->setex($configKey,json_encode(array('freeDiceNum'=>$config['freeDiceNum'])),60 + mt_rand(0,15));
             }
         }
         $freeTotalTimes = max(0,isset($config['freeDiceNum']) ? intval($config['freeDiceNum']) : 0);

         //总次数key => 已使用次数key，保持礼包、活跃、银币、金条、视频碎片的顺序。
         $timesKeys = array(
             'UNION_AUCTION_BUYTIMES_HASH_1518_6' => 'UNION_AUCTION_BUYUSETIMES_HASH_1518_6',
             'UNION_AUCTION_ACTIVE_LAST_HASH_6' => 'UNION_AUCTION_ACTIVETIMES_HASH_6',
             'UNION_AUCTION_BUYTIMES_HASH_0_6' => 'UNION_AUCTION_BUYUSETIMES_HASH_0_6',
             'UNION_AUCTION_BUYTIMES_HASH_1_6' => 'UNION_AUCTION_BUYUSETIMES_HASH_1_6',
             'UNION_AUCTION_BUYTIMES_HASH_1290_6' => 'UNION_AUCTION_BUYUSETIMES_HASH_1290_6',
         );

         //第一批：免费已用次数和五类总次数。
         $pipe = $redis->multi(2);
         $pipe->hGet('UNION_AUCTION_FREETIMES_HASH_6',$mid);
         foreach ($timesKeys as $totalKey=>$usedKey){
             $pipe->hGet($totalKey,$mid);
         }
         $totals = $pipe->exec();
         if (!is_array($totals) || count($totals) !== count($timesKeys) + 1){
             return ['all'=>0,'cur'=>0];
         }

         $totalAll = $freeTotalTimes;
         $totalLeft = max(0,$freeTotalTimes - intval($totals[0]));
         $pending = array();
         $index = 1;
         foreach ($timesKeys as $totalKey=>$usedKey){
             $total = intval($totals[$index++]);
             if ($total > 0){
                 $totalAll += $total;
                 $pending[$usedKey] = $total;
             }
         }

         //第二批：只查询总次数大于0的来源，避免增加无效读取。
         if (!empty($pending)){
             $pipe = $redis->multi(2);
             foreach ($pending as $usedKey=>$total){
                 $pipe->hGet($usedKey,$mid);
             }
             $usedTimes = $pipe->exec();
             if (!is_array($usedTimes) || count($usedTimes) !== count($pending)){
                 return ['all'=>0,'cur'=>0];
             }
             $index = 0;
             foreach ($pending as $total){
                 $totalLeft += max(0,$total - intval($usedTimes[$index++]));
             }
         }

         return ['all'=>$totalAll,'cur'=>$totalLeft];
     }

     // 每日累儲只區分領取和去查看，任意一項獎勵可領即可。
     private function getDaySumGiftTodoStatus($paygiftController)
     {
         $data = $paygiftController->getDaySumInfoForTodo($this->getOnline());
         if (!isset($data['err']) || intval($data['err']) !== 0
             || empty($data['daysumgift']) || !is_array($data['daysumgift'])) {
             return 8;
         }

         $gift = $data['daysumgift'];
         $calList = isset($gift['calList']) && is_array($gift['calList'])
             ? $gift['calList'] : array();
         foreach ($calList as $item) {
             if (isset($item['status']) && intval($item['status']) === 1) {
                 return 1;
             }
         }

         $loopList = isset($gift['loopList']) && is_array($gift['loopList'])
             ? $gift['loopList'] : array();
         foreach ($loopList as $item) {
             if (!isset($item['loopValue'], $item['curForLoop'],
                 $item['claimCount'], $item['winCountForLoop'])) {
                 continue;
             }
             $loopValue = intval($item['loopValue']);
             $claimCount = intval($item['claimCount']);
             if ($loopValue > 0 && intval($item['curForLoop']) >= $loopValue
                 && ($claimCount === -1 || intval($item['winCountForLoop']) < $claimCount)) {
                 return 1;
             }
         }

         return 8;
     }

     private function callTodoHandler($key, $params = array())
     {
         $mid=$params['mid'];

         switch ($key) {
             case 'TO_DO_KEY_1':
                 $shopController = new Shop_Controller();
                 return $shopController->nobleBenefitsForTodo($this->getOnline());
             case 'TO_DO_KEY_2':
                 $signinAwardController = new Signinaward_Controller();
                 $today = intval(date('j', get_time_zone($params['appid'])));

                 $response = $signinAwardController->signinForTodo(
                     $this->getOnline(),
                     $today
                 );

                 $signinData = isset($response['result']) && is_array($response['result'])
                     ? $response['result']
                     : array();

                 $success = !empty($response['todoSuccess']);
                 $status = isset($signinData['status'])
                     ? intval($signinData['status'])
                     : -1;

                 // status=1 通常表示已經簽到，屬於冪等跳過，不算異常失敗。
                 if (!$success && $status === 1) {
                     return array(
                         'success' => false,
                         'skipped' => true,
                         'error' => isset($signinData['errMsg'])
                             ? $signinData['errMsg']
                             : '任務已領取',
                         'response' => $response,
                     );
                 }

                 return array(
                     'success' => $success,
                     'error' => isset($signinData['errMsg'])
                         ? $signinData['errMsg']
                         : '簽到領取失敗',
                     'awards' => isset($response['todoAwards'])
                         && is_array($response['todoAwards'])
                         ? $response['todoAwards']
                         : array(),
                     'response' => $response,
                 );
                 break;
             case 'TO_DO_KEY_8':
                 $unionController = new Union_Controller();
                 $unionInfo = Model::getInstance('games.unionmember')->getByMid($mid);

                 $awardTypeAry = [];
                 $cornucopiaFlag = $this->cornucopiaInfo($unionController,$mid,$unionInfo,$awardTypeAry); //是否可以領獎

                 // 只處理合法的領獎類型：1基礎獎勵、2挑戰獎勵。
                 $awardTypeAry = array_values(array_unique(array_map('intval', $awardTypeAry)));
                 $awardTypeAry = array_values(array_intersect($awardTypeAry, array(1, 2)));

                 // 沒有可領取獎勵時不調用領獎接口，避免把非法 awardType 傳進去。
                 if (!$cornucopiaFlag || empty($awardTypeAry)) {
                     return array(
                         'success' => false,
                         'skipped' => true,
                         'error' => '聚寶盆暫無可領取獎勵',
                     );
                 }

                 $unionId = isset($unionInfo['unionid'])
                     ? intval($unionInfo['unionid'])
                     : 0;
                 $success = false;
                 $skippedCount = 0;
                 $allAwards = array();
                 $errors = array();
                 $responses = array();

                 foreach ($awardTypeAry as $awardType) {
                     try {
                         $response = $unionController->getCornucopiaAwardForTodo(
                             $this->getOnline(),
                             $awardType,
                             $unionId
                         );
                         $responses[$awardType] = $response;

                         $cornucopiaData = isset($response['result'])
                             && is_array($response['result'])
                             ? $response['result']
                             : array();

                         if (!empty($response['todoSuccess'])) {
                             $success = true;

                             if (isset($response['todoAwards'])
                                 && is_array($response['todoAwards'])) {
                                 foreach ($response['todoAwards'] as $award) {
                                     $allAwards[] = $award;
                                 }
                             }
                             continue;
                         }

                         $err = isset($cornucopiaData['err'])
                             ? intval($cornucopiaData['err'])
                             : -1;

                         // err=2 表示該類型獎勵已經領取，按冪等跳過處理。
                         if ($err === 2) {
                             $skippedCount++;
                         } else {
                             $errors[] = isset($response['todoError'])
                                 ? $response['todoError']
                                 : (isset($cornucopiaData['errMsg'])
                                     ? $cornucopiaData['errMsg']
                                     : '聚寶盆獎勵領取失敗');
                         }
                     } catch (Exception $e) {
                         App::$log->add(
                             Log::DEBUG,
                             'toDoOneKeyGet cornucopia claim error | mid=' . $mid
                             . ' awardType=' . $awardType
                             . ' error=' . $e->getMessage()
                         );
                         $errors[] = '聚寶盆獎勵領取異常';
                     }
                 }

                 if (!$success && $skippedCount === count($awardTypeAry)) {
                     return array(
                         'success' => false,
                         'skipped' => true,
                         'error' => '聚寶盆獎勵已領取',
                         'responses' => $responses,
                     );
                 }

                 return array(
                     'success' => $success,
                     'error' => !empty($errors) ? implode('；', $errors) : '',
                     'awards' => $allAwards,
                     'responses' => $responses,
                 );
                 break;
             case 'TO_DO_KEY_12':
                 $paygiftController = new Paygift_Controller();
                 if ($this->getDaySumGiftTodoStatus($paygiftController) !== 1) {
                     return array(
                         'success' => false,
                         'skipped' => true,
                         'error' => '每日累儲暫無可領取獎勵',
                     );
                 }

                 $data = $paygiftController->getDaySumAwardForTodo($this->getOnline());
                 $err = isset($data['err']) ? intval($data['err']) : -1;
                 $awards = array();
                 // 僅合併領獎接口實際發放的獎勵，不使用配置獎勵推算。
                 $awardList = isset($data['award']) && is_array($data['award'])
                     ? $data['award'] : array();
                 foreach ($awardList as $item) {
                     if (!is_array($item) || !isset($item['type'], $item['num'])
                         || intval($item['num']) <= 0) {
                         continue;
                     }
                     $award = array('type' => intval($item['type']), 'num' => intval($item['num']));
                     if (isset($item['qualityLevel'])) {
                         $award['level'] = intval($item['qualityLevel']);
                     }
                     $awards[] = $award;
                 }

                 return array(
                     'success' => $err === 0 && !empty($awards),
                     'skipped' => $err === 4 && empty($awards),
                     'error' => $err === 0 && !empty($awards) ? ''
                         : (!empty($data['errMsg']) && $err !== 0 ? $data['errMsg'] : '每日累儲領取失敗'),
                     'awards' => $awards,
                     'response' => $data,
                 );
             default:
                 return array(
                     'success' => false,
                     'error' => '不支援的待辦類型',
                 );
         }
     }

     private function mergeTodoAwards($awards)
     {
         $merged = array();

         foreach ($awards as $award) {
             if (!is_array($award) || !isset($award['type'], $award['num'])) {
                 continue;
             }

             $type = intval($award['type']);
             $num = intval($award['num']);

             if ($num <= 0) {
                 continue;
             }

             $level = isset($award['level'])
                 ? intval($award['level'])
                 : 0;

             $mergeKey = $type . '_' . $level;

             if (!isset($merged[$mergeKey])) {
                 $merged[$mergeKey] = array(
                     'type' => $type,
                     'num' => 0,
                 );

                 if (isset($award['level'])) {
                     $merged[$mergeKey]['level'] = $level;
                 }

                 if (isset($award['desc'])) {
                     $merged[$mergeKey]['desc'] = $award['desc'];
                 }
             }

             $merged[$mergeKey]['num'] += $num;
         }

         return array_values($merged);
     }

     //协议地址： https://boyaagame.feishu.cn/wiki/KwR4wjYbhihiRXkrRWHceVDKn7e
     //开心银行 http://192.168.204.13/dfqp/index.php?action=user.happyBankConfig&mid=5992&app=6603000&hall_version=4180
     public function happyBankConfig()
     {
         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '您已擁有ID特效，無需升級',
         );

         $equipM= Model::getInstance('admin.equip');
         $info = (array)$equipM->getRow('happybankconfig','', 0, 0,0,0,0,0);
         $config = isset($info['value'])?json_decode($info['value'],true):array();
         $isOpen = intval($config['isOpen']);
         $ruleTips = $config['ruleTips'];
         $starLimits = $config['starLimits'];
         $interestRates = $config['interestRates'];
         $configTime = intval($config['configTime']);

         $nobleList = [];
         foreach ($starLimits as $item){
             $sub = [];
             $sub['level'] = intval($item['level']);
             $sub['amount'] = intval($item['amount']);
             $nobleList[] = $sub;
         }

         $other = Model::getInstance("games.happybankusers")->subHappyBankInfo($mid);
         $storedRate = isset($other['rate']) ? $other['rate'] : 0;
         $useStoredRate = is_numeric($storedRate) && $storedRate > 0 && $storedRate <= 999.9999 && $other['myStatus']!=2;

         $interestList = [];
         foreach ($interestRates as $item){
             $sub = [];
             $sub['days'] = intval($item['days']);
             $sub['rate'] = $item['rate'];
             // 对应存款天数优先展示存款时保存的有效利率
             if ($useStoredRate && $sub['days'] === $other['days']) {
                 $sub['rate'] = $storedRate;
             }
             // 仅去掉小数部分末尾的零，保留整数部分的零
             if (is_string($sub['rate']) && strpos($sub['rate'], '.') !== false) {
                 $sub['rate'] = rtrim(rtrim($sub['rate'], '0'), '.');
             }
             $sub['isStarExclusive'] = intval($item['isStarExclusive']);
             $interestList[] = $sub;
         }

         $ret = array_merge($ret,$other);

         $ret['nobleList'] = $nobleList;
         $ret['interestList'] = $interestList;
         $ret['isOpen'] = $isOpen;
         $ret['rules'] = $ruleTips;
         $ret['configTime'] = $configTime;

         $ret['err'] = 0;
         $ret['errMsg'] = 'success';

         return $this->ret($ret);
     }


     //开心银行-存钱
     //http://192.168.204.13/dfqp/index.php?action=user.happyBankDeposit&mid=5992&app=6603000&hall_version=4180&days=1&num=2000
     public function happyBankDeposit()
     {
         global $_INPUT;
         $days = isset($_INPUT['days']) ? ($_INPUT['days']) : 0;//days
         $num = isset($_INPUT['num']) ? ($_INPUT['num']) : 0;//num

         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];
         App::$log->add(Log::DEBUG, "happyBankDeposit: | mid:{$mid} _INPUT=>".json_encode($_INPUT));

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '失敗！超出額度上線',
             '3' => '您還有一筆存款生效中，無法進行下一筆存款操作',
             '4' => '您還有一筆存款未領出，無法進行下一筆存款操作',
             '5' => '開心銀行維護中，請稍後再試',
             '6' => '操作過於頻繁',
             '7' => '金條不足',
             '8' => '金條扣除失敗，請聯繫客服',
             '9' => '最少存入%s金條',
             '10' => '配置異常，請聯繫客服',
             '11' => '存入失敗！該利率為星享專屬',
         );
         if (!$days || !$num){
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         //---------------加个接口幂等处理 start-----------------
         $redis = REDIS('ranknew');
         $key_count = 'happyBankDeposit_api_count_'.$mid;
         $redis->incr($key_count);
         $redis->expire($key_count,1);
         $count = $redis->get($key_count);
         if($count >= 2){
             App::$log->add(Log::DEBUG,"happyBankDeposit mid={$mid}");
             $ret['status'] = 6;
             $ret['errMsg'] = '請求過於頻繁';
             return $this->ret($ret);
         }
         //---------------加个接口幂等处理 end-----------------

         $other = Model::getInstance("games.happybankusers")->subHappyBankInfo($mid);
         if ($other['myStatus'] == 0){//-1未存入 0生效中 1待領取 2已領取
             $ret['err'] = 3;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         if ($other['myStatus'] == 1){//-1未存入 0生效中 1待領取 2已領取
             $ret['err'] = 4;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $equipM= Model::getInstance('admin.equip');
         $info = (array)$equipM->getRow('happybankconfig','', 0, 0,0,0,0,0);
         $config = isset($info['value'])?json_decode($info['value'],true):array();
         $isOpen = intval($config['isOpen']);
         $starLimits = $config['starLimits'];
         $interestRates = $config['interestRates'];
         $minDeposit = $config['minDeposit'];
         if ($isOpen == 0){//-1未存入 0生效中 1待領取 2已領取
             $ret['err'] = 5;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         if ($minDeposit > 0 && $num < $minDeposit){//-1未存入 0生效中 1待領取 2已領取
             $ret['err'] = 9;
             $ret['errMsg'] = sprintf(langMsg($regionid,$switchErr[$ret['err']]),$minDeposit);
             return $this->ret($ret);
         }
         $nobleLevel = Model::getInstance('users.usersnoble')->getNobleLevel($mid);

         //判定num的合法行
         $numMax = 0;
         foreach ($starLimits as $item){
             if ($item['level'] == $nobleLevel){
                 $numMax = $item['amount'];
                 if ($numMax > 0 && $num > $numMax){
                     $ret['err'] = 2;
                     $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                     return $this->ret($ret);
                 }
             }
         }

         //有更高的星享14，但是沒配後台
         if ($numMax == 0){
             $ret['err'] = 10;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $rate = 0;
         $isStarExclusive = 0;
         foreach ($interestRates as $item){
             if ($item['days'] == $days){
                 $rate = $item['rate'];
                 $isStarExclusive = intval($item['isStarExclusive']);
                 break;
             }
         }
         App::$log->add(Log::DEBUG, "happyBankDeposit: | mid:{$mid} days={$days} interestRates=>".json_encode($interestRates));

         App::$log->add(Log::DEBUG, "happyBankDeposit: | mid:{$mid} isStarExclusive={$isStarExclusive} nobleLevel={$nobleLevel}");

         if ($isStarExclusive == 1 && $nobleLevel == 0){
             $ret['err'] = 11;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         // DECIMAL(7,4)：非负，最大999.9999，最多四位小数；扣款前校验配置
         if (is_int($rate) || is_float($rate)) {
             $rate = (string) $rate;
         }
         if (!is_string($rate) || !preg_match('/\A[0-9]{1,3}(?:\.[0-9]{1,4})?\z/', $rate)) {
             $ret['err'] = 10;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         if ($rate == 0){
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         //扣除
         $gi = Model::getInstance('games.gameinfo')->getone($mid);
         $crystal = $gi['crystal'];
         if($num > $crystal){
             $ret['err'] = 7;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         $flag2 = Model::getInstance('games.gameinfo')->addCrystal($mid, $appid, 11130, -$num, 0,"","开心银行存钱扣除金条，存入{$days}天");
         if (!$flag2){
             $ret['err'] = 8;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }


         //插入數據
         $startTime = time();
         $endTime = $startTime + 86400 * $days;
         $status = 0;
         $flag = Model::getInstance("games.happybankusers")->insert($mid,$days,$startTime,$endTime,$num,$status,$rate) ;

         $other = Model::getInstance("games.happybankusers")->subHappyBankInfo($mid);
         $ret = array_merge($ret,$other);

         $ret['crystal'] = $crystal - $num;

         $ret['err'] = 0;
         $ret['errMsg'] = 'success';

         return $this->ret($ret);
     }
     //开心银行-取钱
     //http://192.168.204.13/dfqp/index.php?action=user.happyBankOut&mid=5992&app=6603000&hall_version=4180
     public function happyBankOut()
     {
         $appid = $this->_online['app_id'];
         $regionid = get_region_id($appid);
         $mid = $this->_online['mid'];

         $ret = array();
         $switchErr = array(
             '1' => '參數錯誤',
             '2' => '您尚未存入銀行',
             '3' => '請勿反復領取',
             '5' => '開心銀行維護中，請稍後再試',
             '6' => '操作過於頻繁',
             '7' => '資產添加失敗，請聯繫客服',
         );

         //---------------加个接口幂等处理 start-----------------
         $redis = REDIS('ranknew');
         $key_count = 'happyBankOut_api_count_'.$mid;
         $redis->incr($key_count);
         $redis->expire($key_count,1);
         $count = $redis->get($key_count);
         if($count >= 2){
             App::$log->add(Log::DEBUG,"happyBankOut mid={$mid}");
             $ret['status'] = 6;
             $ret['errMsg'] = '請求過於頻繁';
             return $this->ret($ret);
         }
         //---------------加个接口幂等处理 end-----------------

         $other = Model::getInstance("games.happybankusers")->subHappyBankInfo($mid);
         if ($other['myStatus'] == -1){//-1未存入 0生效中 1待領取 2已領取
             $ret['err'] = 2;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }
         if ($other['myStatus'] == 2){//-1未存入 0生效中 1待領取 2已領取
             $ret['err'] = 3;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $equipM= Model::getInstance('admin.equip');
         $info = (array)$equipM->getRow('happybankconfig','', 0, 0,0,0,0,0);
         $config = isset($info['value'])?json_decode($info['value'],true):array();
         $isOpen = intval($config['isOpen']);
         $starLimits = $config['starLimits'];
         $interestRates = $config['interestRates'];
         $configTime = intval($config['configTime']);

         if ($isOpen == 0){//-1未存入 0生效中 1待領取 2已領取
             $ret['err'] = 5;
             $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         $days = $other['days'];
         $rateOld = $other['rate'];

         // 老数据没有保存利率，使用当前配置
         if (is_numeric($rateOld) && (float) $rateOld === 0.0) {
             foreach ($interestRates as $item) {
                 if ($item['days'] == $days) {
                     $rateOld = $item['rate'];
                     break;
                 }
             }
         }

         // 检查最终实际使用的利率
         if (!is_numeric($rateOld) || (float) $rateOld <= 0) {
             $ret['err'] = 1;
             $ret['errMsg'] = langMsg($regionid, $switchErr[$ret['err']]);
             return $this->ret($ret);
         }

         //更新happybankusers
         $flag = Model::getInstance("games.happybankusers")->updateStatusBy($mid,$days);
         if ($flag > 0){
             $base = 0;
             $more = 0;
             //取款
             if ($other['myStatus'] == 0){ //提前取出
                 $base = $other['num'];
             }elseif ($other['myStatus'] == 1){ //到點取出
                 $base = $other['num'];
                 $more = intval($days * $rateOld * $base / 100);
             }
             $total = $more + $base;
             $flag2 = Model::getInstance('games.gameinfo')->addCrystal($mid, $appid, 11131, $total, 0,"", "开心银行取钱获得金条，本金{$base}利息{$more},存了{$days}天");
             if (!$flag2){
                 $ret['err'] = 7;
                 $ret['errMsg'] = langMsg($regionid,$switchErr[$ret['err']]);
                 return $this->ret($ret);
             }
             App::$log->add(Log::DEBUG,"happyBankOut mid={$mid} 2");
         }

         $other = Model::getInstance("games.happybankusers")->subHappyBankInfo($mid);
         $ret = array_merge($ret,$other);
         $ret['award'] = [['type'=>1,'num'=>$total]];
         $ret['base'] = $base;
         $ret['more'] = $more;

         $gi = Model::getInstance('games.gameinfo')->getone($mid);
         $crystal = $gi['crystal'];
         $ret['crystal'] = $crystal;
         App::$log->add(Log::DEBUG,"happyBankOut mid={$mid} done");

         $ret['err'] = 0;
         $ret['errMsg'] = 'success';
         $ret['configTime'] = $configTime;

         return $this->ret($ret);
     }
 }
