<?php

namespace app\service\machine;

use app\model\GameType;
use app\model\Machine;
use app\model\MachineLotteryRecord;
use app\model\Notice;
use app\service\LotteryServices;
use app\service\PlayerPointsQueueService;
use app\support\MachineLogger;
use Exception;
use GatewayWorker\Lib\Gateway;
use Illuminate\Support\Str;
use support\Cache;
use support\Log;
use Webman\Push\PushException;
use Webman\RedisQueue\Client;
use Workerman\Timer;

/**
 * Class Jackpot
 * @property int $auto 自动状态
 * @property int $reward_status 开奖状态
 * @property int $rush_status rush状态
 * @property int $bb_status bb状态
 * @property int $play_start_time 开始游戏时间
 * @property int $gaming_user_id 游戏中玩家
 * @property int $gaming 是否游戏中
 * @property int $turn 当前转数
 * @property int $point 当前分数
 * @property int $score 当前珠数
 * @property int $last_play_time 最后游戏时间
 * @property int $open_point 开分次数
 * @property int $wash_point 洗分次数
 * @property int $keep_seconds 保留时长
 * @property int $keeping 保留状态
 * @property int $keeping_user_id 保留玩家
 * @property int $last_keep_at 最后保留时间
 * @property int $player_win_number 玩家使用转数
 * @property int $player_open_point 玩家开分
 * @property int $player_wash_point 玩家洗分
 * @property int $last_point_at 玩家最后上下分时间
 * @property int $handle_status 圖柄確認状态
 * @property int $win_number 讀取中洞對獎次數
 * @property int $action_time 操作时间
 * @property int $push_auto push auto状态
 * @property int $change_point_card_status 开分卡状态
 * @property int $gift_bet 玩家开分增点时押注
 * @property int $now_turn 当前转数
 * @property int $has_lock 机台锁
 * @property int $lottery_record_id 本次开奖记录ID（临时状态，存 Redis）
 *
 * @package app\service\machine
 */
class Jackpot extends MachineServices implements BaseMachine
{
    const PREFIX = 'A2'; //前缀

    const ALL = 'all'; //机台状态
    const OPEN_ONE = '41'; //开分一次
    const OPEN_TEN = '42'; //开分10次

    const WASH_ZERO = '43'; //洗分清零
    const WASH_ZERO_REMAINDER = '44'; //洗分清零留余数

    const AUTO_UP_TURN = '45'; //自动上转(开始游戏)
    const RESET_READY_TURN = '46'; //重設預備轉入的轉數
    const TURN_DOWN_ALL = '47'; //全部下转

    const TURN_TO_POINT = '48'; //转数转分数
    const POINT_TO_TURN = '49'; //分数转转数

    const OPEN_ANY_POINT = '4A'; //开任意分数
    const SCORE_TO_POINT = '4B'; //得分转分数
    const TURN_UP_ALL = '4C'; //全部上转
    const OP_3 = '4D'; //開 OP_3 個保轉
    const CLEAR_GIVE = '4E'; //清除開贈要求
    const CLEAR_LOG = '4F'; //清除历史记录
    const BB_RUSH = '2B'; //读取BB rush

    const TESTING = '20'; //测试连接
    const MACHINE_POINT = '21'; //读取机台当前分
    const MACHINE_SCORE = '22'; //读取机台当前得分
    const MACHINE_TURN = '23'; //读取机台当前转数
    const WIN_NUMBER = '24'; //讀取中洞對獎次數
    const READ_OPEN_POINT = '25'; //讀取总開分
    const READ_WASH_POINT = '26'; //讀取总下分
    const REWARD_SWITCH = '2D';// 大賞燈切換
    const REWARD_SWITCH_OPT = '64';
    const PUSH = '2E'; //PUSH 0000停止
    const PUSH_STOP = '00'; //PUSH 0000停止
    const PUSH_ONE = '01'; //PUSH 1下
    const PUSH_TWO = '02'; //PUSH 1秒2下
    const PUSH_THREE = '03'; //PUSH 1秒5下

    const KEEPING = '40'; //保留

    public $cacheData = [];

    public $expirationTime = 8000000; // 8秒内返回

    public function __construct(Machine $machine, $lang = 'zh_CN')
    {
        $this->machine = $machine;
        $this->cacheKey = self::CACHE_PREFIX . $this->machine->id;
        $this->cacheDataKey = self::MACHINE_DATA_PREFIX . $this->machine->id;
        $this->cacheDataKeyArr = [
            $this->cacheDataKey . '_auto',
            $this->cacheDataKey . '_move_point',
            $this->cacheDataKey . '_reward_status',
            $this->cacheDataKey . '_play_start_time',
            $this->cacheDataKey . '_gaming_user_id',
            $this->cacheDataKey . '_gaming',
            $this->cacheDataKey . '_turn',
            $this->cacheDataKey . '_point',
            $this->cacheDataKey . '_score',
            $this->cacheDataKey . '_last_play_time',
            $this->cacheDataKey . '_open_point',
            $this->cacheDataKey . '_wash_point',
            $this->cacheDataKey . '_keep_seconds',
            $this->cacheDataKey . '_keeping',
            $this->cacheDataKey . '_keeping_user_id',
            $this->cacheDataKey . '_last_keep_at',
            $this->cacheDataKey . '_player_win_number',
            $this->cacheDataKey . '_player_open_point',
            $this->cacheDataKey . '_player_wash_point',
            $this->cacheDataKey . '_last_point_at',
            $this->cacheDataKey . '_action_time',
            $this->cacheDataKey . '_win_number',
            $this->cacheDataKey . '_push_auto',
            $this->cacheDataKey . '_change_point_card_status',
            $this->cacheDataKey . '_gift_bet',
            $this->cacheDataKey . '_now_turn',
            $this->cacheDataKey . '_rush_status',
            $this->cacheDataKey . '_bb_status',
            $this->cacheDataKey . '_has_lock',
            $this->cacheDataKey . '_lottery_record_id',    // 本次开奖记录ID（防止中断后更新错记录）
        ];
        $this->machineInfo = [
            'auto',
            'move_point',
            'reward_status',
            'turn',
            'point',
            'score',
            'win_number',
            'push_auto',
            'rush_status',
            'bb_status',
            'has_lock',
        ];
        $this->lang = $lang;
        $this->cacheData = $this->getMachineCache();
    }

    /**
     * 获取属性
     * @param $name
     * @return mixed|null
     */
    public function __get($name)
    {
        $key = $this->cacheDataKey . '_' . $name;
        if (in_array($key, $this->cacheDataKeyArr)) {
            try {
                // 尝试从缓存获取
                $value = Cache::get($key, 0);
                return $value;
            } catch (\Exception $e) {
                // 获取失败时立即重试1次
                try {
                    $value = Cache::get($key, 0);
                    \support\Log::warning('Redis缓存读取失败后重试成功', [
                        'machine_id' => $this->machine->id,
                        'field' => $name,
                        'error' => $e->getMessage()
                    ]);
                    return $value;
                } catch (\Exception $e2) {
                    // 重试仍失败，记录错误日志并返回默认值
                    \support\Log::error('Redis缓存读取失败（重试1次后仍失败）', [
                        'machine_id' => $this->machine->id,
                        'machine_code' => $this->machine->code,
                        'field' => $name,
                        'key' => $key,
                        'error' => $e2->getMessage()
                    ]);
                    return 0;
                }
            }
        }
        return null;
    }

    /**
     * 设置属性
     * @param $name
     * @param $value
     * @return void
     * @throws PushException
     */
    public function __set($name, $value)
    {
        $key = $this->cacheDataKey . '_' . $name;
        if (in_array($key, $this->cacheDataKeyArr)) {
            // ⚠️ CRITICAL：上分成功时（gaming_user_id 从0变为非0），立即更新 last_play_time
            // 原因：玩家刚上分就开始游戏，必须记录活动时间，否则可能被立即踢出
            if ($name === 'gaming_user_id' && !empty($value) && empty($this->gaming_user_id)) {
                Cache::set($this->cacheDataKey . '_last_play_time', time());
            }
            if ($name === 'gaming_user_id' && empty($value) && !empty($this->gaming_user_id)) {
                $this->lottery_record_id = 0;
            }

            // 只有需要推送到前端的字段才读旧值（用于跳过无变化的推送），其余字段不读节省Redis GET
            $oldValue = in_array($name, $this->machineInfo) ? Cache::get($key) : null;
            try {
                // 保存到缓存，失败时立即重试1次
                $saveResult = Cache::set($this->cacheDataKey . '_' . $name, $value);
                if (!$saveResult) {
                    $saveResult = Cache::set($this->cacheDataKey . '_' . $name, $value);
                }
            } catch (\Exception $e) {
                // 捕获异常后再重试1次
                try {
                    $saveResult = Cache::set($this->cacheDataKey . '_' . $name, $value);
                    \support\Log::warning('Redis缓存保存异常后重试成功', [
                        'machine_id' => $this->machine->id,
                        'field' => $name,
                        'error' => $e->getMessage()
                    ]);
                } catch (\Exception $e2) {
                    $saveResult = false;
                    \support\Log::error('Redis缓存保存异常（重试1次后仍失败）', [
                        'machine_id' => $this->machine->id,
                        'machine_code' => $this->machine->code,
                        'field' => $name,
                        'value' => $value,
                        'error' => $e2->getMessage()
                    ]);
                }
            }

            // ✅ 关键字段保存失败时必须抛出异常（防止 DB/Redis 数据不一致）
            if (!$saveResult) {
                // 最关键的三个字段：has_lock, gaming, gaming_user_id
                // 这些字段的不一致会导致严重的业务逻辑错误
                $mustSuccessFields = ['has_lock', 'gaming', 'gaming_user_id'];
                if (in_array($name, $mustSuccessFields)) {
                    \support\Log::critical('关键字段Redis保存失败，抛出异常', [
                        'machine_id' => $this->machine->id,
                        'machine_code' => $this->machine->code,
                        'field' => $name,
                        'value' => $value
                    ]);
                    throw new \Exception("Redis关键字段保存失敗: {$name}，请立即檢查Redis服务");
                }

                // 其他重要字段只记录日志
                $criticalFields = ['last_play_time', 'point', 'turn', 'keeping', 'win_number'];
                if (in_array($name, $criticalFields)) {
                    \support\Log::error('重要字段Redis保存失败', [
                        'machine_id' => $this->machine->id,
                        'machine_code' => $this->machine->code,
                        'field' => $name,
                        'value' => $value
                    ]);
                }
            }

            $machineCacheInfo = $this->getAllData() ?? [];
            if (!empty($machineCacheInfo)) {
                $cateId = $this->machine->cate_id;
                $turnUsedPointCacheKey = "machine_category:{$cateId}:turn_used_point";
                $turnUsedPoint = \support\Cache::get($turnUsedPointCacheKey);
                if ($turnUsedPoint === null) {
                    $turnUsedPoint = \app\model\MachineCategory::query()->where('id', $cateId)->value('turn_used_point') ?? 0;
                    \support\Cache::set($turnUsedPointCacheKey, $turnUsedPoint, 3600);
                }
                $info = [
                    'id' => $this->machine->id,
                    'last_game_at' => $this->machine->last_game_at,
                    'odds_x' => $this->machine->odds_x,
                    'odds_y' => $this->machine->odds_y,
                    'type' => $this->machine->type,
                    'gaming_user_id' => $this->machine->gaming_user_id,
                    'gaming' => $this->machine->gaming,
                    'auto' => $machineCacheInfo[$this->cacheDataKey . '_auto'],
                    'move_point' => $machineCacheInfo[$this->cacheDataKey . '_move_point'],
                    'reward_status' => $machineCacheInfo[$this->cacheDataKey . '_reward_status'],
                    'play_start_time' => $machineCacheInfo[$this->cacheDataKey . '_play_start_time'],
                    'turn' => $machineCacheInfo[$this->cacheDataKey . '_turn'],
                    'point' => $machineCacheInfo[$this->cacheDataKey . '_point'],
                    'score' => $machineCacheInfo[$this->cacheDataKey . '_score'],
                    'last_play_time' => $machineCacheInfo[$this->cacheDataKey . '_last_play_time'],
                    'open_point' => $machineCacheInfo[$this->cacheDataKey . '_open_point'],
                    'wash_point' => $machineCacheInfo[$this->cacheDataKey . '_wash_point'],
                    'keep_seconds' => $machineCacheInfo[$this->cacheDataKey . '_keep_seconds'],
                    'keeping' => $machineCacheInfo[$this->cacheDataKey . '_keeping'],
                    'keeping_user_id' => $machineCacheInfo[$this->cacheDataKey . '_keeping_user_id'],
                    'last_keep_at' => $machineCacheInfo[$this->cacheDataKey . '_last_keep_at'],
                    'player_win_number' => $machineCacheInfo[$this->cacheDataKey . '_player_win_number'],
                    'player_open_point' => $machineCacheInfo[$this->cacheDataKey . '_player_open_point'],
                    'player_wash_point' => $machineCacheInfo[$this->cacheDataKey . '_player_wash_point'],
                    'last_point_at' => $machineCacheInfo[$this->cacheDataKey . '_last_point_at'],
                    'action_time' => $machineCacheInfo[$this->cacheDataKey . '_action_time'],
                    'win_number' => $machineCacheInfo[$this->cacheDataKey . '_win_number'],
                    'push_auto' => $machineCacheInfo[$this->cacheDataKey . '_push_auto'],
                    'change_point_card_status' => $machineCacheInfo[$this->cacheDataKey . '_change_point_card_status'],
                    'now_turn' => $machineCacheInfo[$this->cacheDataKey . '_now_turn'],
                    'rush_status' => $machineCacheInfo[$this->cacheDataKey . '_rush_status'],
                    'bb_status' => $machineCacheInfo[$this->cacheDataKey . '_bb_status'],
                    'has_lock' => $machineCacheInfo[$this->cacheDataKey . '_has_lock'],
                    'chip_amount' => bcmul(
                        (string) ($machineCacheInfo[$this->cacheDataKey . '_player_win_number'] ?? 0),
                        (string) $turnUsedPoint,
                        2
                    ),
                ];
                switch ($name) {
                    case 'gaming_user_id':
                        if (!empty($value)) {
                            $this->sendMachineRealTimeInformation($this->machine->gamingPlayer->department_id,
                                'game_start', $info);
                        }
                        break;
                    case 'auto':
                    case 'turn':
                    case 'win_number':
                    case 'push_auto':
                    case 'reward_status':
                    case 'last_point_at':
                    case 'wash_point':
                    case 'keep_seconds':
                    case 'score':
                    case 'rush_status':
                    case 'bb_status':
                        if (!empty($this->machine->gamingPlayer)) {
                            $this->sendMachineRealTimeInformation($this->machine->gamingPlayer->department_id,
                                'game_info_change', $info);
                        }
                        break;
                }
                if (in_array($name, $this->machineInfo) && !empty($this->machine->gaming_user_id)
                    && (string)$oldValue !== (string)$value) {
                    $this->sendMachineNowInfoMessage($this->machine->gaming_user_id, $this->machine->id, $name, $info);
                }
            }
        }
    }

    /**
     * 获取所有属性
     * @return iterable
     */
    public function getAllData(): iterable
    {
        return Cache::getMultiple($this->cacheDataKeyArr, 0);
    }

    /**
     * 钢珠消息处理
     * @param string $msg 消息
     * @return bool
     */
    public function jackPotCmd(string $msg): bool
    {
        try {
            jackPotCheckCRC8($msg); // 检查crc8
            $fun = substr($msg, 2, 2);
            $data = jackpotDecodeData($msg);
            checkJackpotXor55($msg, $data);
            $status1 = decodeStatus(substr($msg, 4, 2));
            $orgBbStatus = $this->bb_status;
            $orgRushStatus = $this->rush_status;
            $this->bb_status = substr($status1, 7, 1); // 开奖状态
            $this->rush_status = substr($status1, 6, 1); // rush确变状态
            $this->handle_status = substr($status1, 4, 1); // 圖柄確認
            $this->auto = substr($status1, 5, 1); // 自动状态
            $this->action_time = getMillisecond();
            // 开奖状态和rush确变状态只要一个为1进入开奖状态
            if ($this->bb_status == 1 || $this->rush_status == 1) {
                $this->reward_status = 1;
                $this->last_play_time = time();
            }
            // 开奖状态和rush确变状态都为0并且当前状态为开奖中
            if ($this->bb_status == 0 && $this->rush_status == 0) {
                $rewardStatus = $this->reward_status;
                $this->reward_status = 0;
                if ($rewardStatus == 1) {
                    // 彩金检查、积分通知等非核心操作隔离在独立 try-catch 中，
                    // 任何失败都不能阻止后续的下珠指令。
                    try {
                        if (!empty($this->machine->gamingPlayer)) {
                            // 防止 bb_status/rush_status 状态抖动导致同一局重复触发固定彩金。
                            // 闪烁时 lottery_record_id 会被更新为新值，不能用它做 key；
                            // 改用 machine_id + 5s NX：闪烁在毫秒级，5s 完全足够去重，
                            // 且只作用于心跳路径，不影响 functions.php 的洗分调用。
                            $dedupKey = 'fixed_lottery_reward_dedup:' . $this->machine->id;
                            $canRun = \support\Redis::connection()->client()->set($dedupKey, 1, ['NX', 'EX' => 5]);
                            if ($canRun) {
                                (new LotteryServices())->setMachine($this->machine)->setPlayer($this->machine->gamingPlayer)->fixedPotCheckLottery($this->score);
                            }
                        }
                        if ($this->score > 0 && !empty($this->machine->gaming_user_id)) {
                            Client::send('play-activity', [
                                'machine_id' => $this->machine->id,
                                'player_id' => $this->machine->gaming_user_id,
                                'point' => $this->score,
                            ]);
                            // 钢珠报喜：检测珠数是否达到阈值并广播
                            \app\service\SteelBallBroadcastService::checkAndBroadcast($this->machine, $this->score);

                            // 钢珠下珠赠送积分（由 gk_admin 消费者根据门店开关决定是否发放）
                            Client::send('steel-ball-points-gift', [
                                'player_id'      => $this->machine->gaming_user_id,
                                'machine_id'     => $this->machine->id,
                                'department_id'  => $this->machine->department_id,
                                'store_admin_id' => $this->machine->gamingPlayer?->store_admin_id ?? 0,
                                'score'          => $this->score,
                            ]);
                        }
                        // 记录开奖结果得分
                        MachineLotteryRecord::query()
                            ->where('id', $this->lottery_record_id)
                            ->whereNull('lottery_win')
                            ->first()
                            ?->update(['lottery_win' => $this->score]);
                        $this->lottery_record_id = 0;
                        // 开奖结束后需剔除其他观看中玩家
                        sendSocketMessage('group-' . $this->machine->id, [
                            'msg_type' => 'machine_reward_end',
                            'machine_id' => $this->machine->id,
                            'machine_code' => $this->machine->code,
                            'gaming_user_id' => $this->machine->gaming_user_id,
                        ]);
                        // 钢珠报喜：检测珠数是否达到阈值并广播
                        $broadcastResult = \app\service\SteelBallBroadcastService::checkAndBroadcast($this->machine, $this->score);
                        MachineLogger::log(
                            $this->machine->toArray(),
                            MachineLogger::SOURCE_SYSTEM,
                            $broadcastResult ? MachineLogger::STATUS_NORMAL : MachineLogger::STATUS_WARNING,
                            MachineLogger::DIR_EVENT,
                            '钢珠报喜',
                            $broadcastResult ? '已触发广播' : '未触发广播',
                            [
                                'score' => $this->score,
                                'gaming_user_id' => $this->machine->gaming_user_id,
                                'machine_data' => $this->getMachineCache(),
                            ]
                        );
                    } catch (\Throwable $e) {
                        // 记录错误但不中断流程，确保下珠指令必然执行
                        MachineLogger::error(
                            $this->machine->toArray(),
                            'reward_post_process',
                            '开奖后处理异常（下珠不受影响）: ' . $e->getMessage(),
                            $this->getMachineCache(),
                            MachineLogger::DIR_EVENT
                        );
                    }

                    // 下珠指令：独立执行，确保无论上方流程是否出错都能触发
                    $gamingUserId = (int)($this->machine->gaming_user_id ?? 0);
                    if ($gamingUserId > 0) {
                        $this->sendScoreToPointAsync($gamingUserId);
                    } else {
                        MachineLogger::warning(
                            $this->machine->toArray(),
                            'score_to_point',
                            '开奖结束时无在台玩家，跳过下珠指令',
                            $this->getMachineCache(),
                            MachineLogger::DIR_COMMAND
                        );
                    }
                }
            }
            if ($orgBbStatus == 0 && $orgRushStatus == 0 && $this->bb_status == 1 && $this->rush_status == 1 && $this->now_turn > 0) {
                $machineLotteryRecord = new MachineLotteryRecord();
                $machineLotteryRecord->machine_id = $this->machine->id;
                $machineLotteryRecord->player_id = $this->gaming_user_id ?? 0;
                $machineLotteryRecord->department_id = $this->machine->gamingPlayer->department_id ?? 0;
                $machineLotteryRecord->draw_bet = $this->win_number;
                $machineLotteryRecord->use_turn = $this->now_turn;
                $machineLotteryRecord->odds_x = $this->machine->odds_x ?? 1;
                $machineLotteryRecord->odds_y = $this->machine->odds_y ?? 1;
                $machineLotteryRecord->save();
                $this->lottery_record_id = $machineLotteryRecord->id;
                $this->now_turn = 0;
            }
            if (($orgBbStatus == 0 && $orgRushStatus == 1 && $this->bb_status == 0 && $this->rush_status == 0 && $this->now_turn > 0) || ($orgBbStatus == 1 && $this->bb_status == 0 && $this->rush_status == 1 && $this->now_turn > 0)) {
                $this->now_turn = 0;
            }

            switch ($fun) {
                case Jackpot::TURN_UP_ALL:
                case Jackpot::TURN_TO_POINT:
                case Jackpot::TURN_DOWN_ALL:
                case Jackpot::POINT_TO_TURN:
                case Jackpot::SCORE_TO_POINT:
                case Jackpot::OPEN_ONE:
                case Jackpot::OPEN_TEN:
                case Jackpot::OPEN_ANY_POINT:
                case Jackpot::WASH_ZERO:
                case Jackpot::WASH_ZERO_REMAINDER:
                case Jackpot::AUTO_UP_TURN:
                case Jackpot::BB_RUSH:
                    $this->setActionVersion($fun);
                    break;
                case Jackpot::MACHINE_POINT:
                    $this->point = $data;
                    $this->setActionVersion($fun);
                    break;
                case Jackpot::CLEAR_LOG:
                    $this->win_number = 0;
                    $this->setActionVersion($fun);
                    break;
                case Jackpot::MACHINE_SCORE:
                    $this->score = $data;
                    if ($data > 0) {
                        $this->reward_status = 1;
                    }
                    $this->setActionVersion($fun);
                    break;
                case Jackpot::MACHINE_TURN:
                    $prevTurn = (float)($this->turn ?? 0);
                    $this->turn = $data;
                    if ($data <= 0 && $prevTurn > 0) {
                        // 使用 Redis 属性（$this->gaming_user_id），而非可能过时的 DB 模型值
                        $giftUserId = (int)($this->gaming_user_id ?? 0);
                        if (!empty($giftUserId)) {
                            $giftCacheKey = 'gift_cache_' . $this->machine->id . '_' . $giftUserId;
                            $giftCacheData = Cache::get($giftCacheKey);
                            if (!empty($giftCacheData)) {
                                MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'gift_cache', '轉數打完，清理禮物快取 玩家ID=' . $giftUserId . ' gift_point=' . ($giftCacheData['gift_point'] ?? 0), ['machine_data' => $this->getMachineCache()]);
                                Cache::delete($giftCacheKey);
                            }
                        }
                    }
                    $this->setActionVersion($fun);
                    break;
                case Jackpot::WIN_NUMBER:
                    // ⚠️ CRITICAL：重新读取 gaming_user_id，防止使用已被踢出的玩家ID
                    // 场景：玩家在处理消息期间被踢出，$gamingUserId 变量还保留旧值
                    $currentGamingUserId = $this->gaming_user_id;

                    if ($this->win_number > 0 && $this->win_number > $data && $this->change_point_card_status == 0) {
                        sendMachineException($this->machine, Notice::TYPE_MACHINE_WIN_NUMBER);
                        if (!empty($currentGamingUserId)) {
                            if ($this->auto == 1) {
                                $this->sendCmd(self::AUTO_UP_TURN, 0, 'player', $currentGamingUserId, 1);
                            }
                        }
                        $this->win_number = $data;
                        return true;
                    }
                    if ($this->win_number > 0 && $this->win_number != $data && !empty($currentGamingUserId) && $this->change_point_card_status == 0) {
                        $this->last_play_time = time();

                        if ($this->reward_status == 0) {
                            $changeAmount = abs($data - $this->win_number);

                            Client::send('play-keep-machine', [
                                'change_amount' => $changeAmount,
                                'machine_id' => $this->machine->id,
                                'machine_cache_key' => sprintf('machine:domain:%s:port:%s:type:%s',
                                    $this->machine->domain, $this->machine->port, $this->machine->type
                                ),
                                'player_id' => $currentGamingUserId,
                                'gaming_user_id' => $currentGamingUserId,
                                'keep_seconds' => $this->keep_seconds,
                                'keeping' => $this->keeping,
                            ]);

                            // ✅ 同时投递打码量统计（change_amount = 转数增量）
                            if ($changeAmount > 0) {
                                // ⚠️ turn_used_point 存储在 MachineCategory，不是 Machine
                                $cateId = $this->machine->cate_id;
                                $turnUsedPointCacheKey = "machine_category:{$cateId}:turn_used_point";
                                $turnUsedPoint = \support\Cache::get($turnUsedPointCacheKey);

                                if ($turnUsedPoint === null) {
                                    $turnUsedPoint = \app\model\MachineCategory::query()
                                        ->where('id', $cateId)
                                        ->value('turn_used_point') ?? 0;
                                    \support\Cache::set($turnUsedPointCacheKey, $turnUsedPoint, 3600);
                                }

                                $betAmount = bcmul($changeAmount, $turnUsedPoint, 2);

                                if (bccomp($betAmount, '0', 2) > 0) {
                                    Log::channel('bet_statistics')->info('[雙美鋼珠-下注統計] Jackpot 保留时投递打码量', [
                                        'machine_id' => $this->machine->id,
                                        'player_id' => $currentGamingUserId,
                                        'change_amount' => $changeAmount,
                                        'turn_used_point' => $turnUsedPoint,
                                        'bet_amount' => floatval($betAmount),
                                        'source' => 'keep_machine',
                                    ]);

                                    Client::send('bet-statistics', [
                                        'player_id' => $currentGamingUserId,
                                        'stat_type' => 'machine',
                                        'bet_amount' => floatval($betAmount),
                                        'source' => 'jackpot',
                                        'machine_id' => $this->machine->id,
                                        'created_at' => date('Y-m-d H:i:s'),
                                    ]);
                                    PlayerPointsQueueService::send([
                                        'player_id'        => $currentGamingUserId,
                                        'platform_amounts' => [0 => floatval($betAmount)],
                                        'source'           => 'machine',
                                        'created_at'       => date('Y-m-d H:i:s'),
                                        'batch_id'         => 'machine_' . $this->machine->id . '_' . $currentGamingUserId . '_' . (int)(microtime(true) * 1000),
                                    ]);
                                } else {
                                    Log::channel('bet_statistics')->debug('[雙美鋼珠-下注統計] Jackpot 保留时打码量为0，跳过投递', [
                                        'machine_id' => $this->machine->id,
                                        'bet_amount' => $betAmount,
                                    ]);
                                }
                            }

                            Client::send('lottery-machine', [
                                'num' => $data,
                                'last_num' => $this->win_number,
                                'machine_id' => $this->machine->id,
                                'player_id' => $currentGamingUserId,
                            ]);
                        }
                    }
                    if (($this->rush_status == 0 && $this->bb_status == 0) || ($this->rush_status == 1 && $this->bb_status == 0)) {
                        $nowTurn = $this->now_turn;
                        $bet = $this->win_number;
                        $winNumberDelta = bcsub($data, $bet, 2);
                        // 只在 win_number 正向增加时累加（开奖后机台归零时 delta 为负，不累加以防止负数）
                        if (bccomp($winNumberDelta, '0', 2) > 0) {
                            $this->now_turn = bcadd($nowTurn, $winNumberDelta, 2);
                            if (!empty($currentGamingUserId)) {
                                $playerNumber = $this->player_win_number;
                                $this->player_win_number = bcadd($playerNumber, $winNumberDelta, 2);
                            }
                        }
                    }
                    $this->win_number = $data;
                    $this->change_point_card_status = 0;
                    $this->setActionVersion($fun);
                    break;
                case Jackpot::READ_OPEN_POINT:
                    $this->open_point = $data;
                    $this->setActionVersion($fun);
                    break;
                case Jackpot::READ_WASH_POINT:
                    $this->wash_point = $data;
                    $this->setActionVersion($fun);
                    break;
                case Jackpot::PUSH:
                    $pushStatus = substr($msg, 4, 2);
                    if ($pushStatus == Jackpot::PUSH_STOP) {
                        $this->push_auto = 0;
                    }
                    if ($pushStatus == Jackpot::PUSH_THREE) {
                        $this->push_auto = 1;
                    }
                    $this->setActionVersion($fun);
                    break;
                case Jackpot::TESTING:
                    $this->sendMachineNowStatusMessage($this->machine->id);
                    break;
                default:
                    return false;
            }
        } catch (\Exception $e) {
            MachineLogger::error($this->machine->toArray(), 'message_handle', '訊息處理錯誤: ' . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
            return false;
        }

        MachineLogger::heartbeat($this->machine->toArray(), $this->getMachineCache());
        return true;
    }

    /**
     * 异步发送 SCORE_TO_POINT 指令（Timer 确认回复，避免在 onMessage 中阻塞事件循环）
     */
    private function sendScoreToPointAsync(int $gamingUserId, int $attempts = 0): void
    {
        $maxRetries = 5;
        $uid = $this->machine->domain . ':' . $this->machine->port;

        if (!Gateway::isUidOnline($uid)) {
            MachineLogger::error($this->machine->toArray(), 'score_to_point', '機台離線，跳過', $this->getMachineCache(), MachineLogger::DIR_COMMAND);
            return;
        }

        $sentVersion = $this->setActionVersion(self::SCORE_TO_POINT);
        Gateway::sendToUid($uid, hex2bin($this->createCmd(self::PREFIX . self::SCORE_TO_POINT)));

        MachineLogger::sendCommand($this->machine->toArray(), 'score_to_point', '異步發送 第' . ($attempts + 1) . '次', $this->getMachineCache());

        $machineId = $this->machine->id;
        // 间隔递增：1s→2s→3s，第4次起固定3s，给机台更多响应时间
        $delay = min($attempts + 1, 3);

        Timer::add($delay, function () use ($machineId, $gamingUserId, $attempts, $maxRetries, $sentVersion) {
            $machine = Machine::find($machineId);
            if (!$machine) return;

            $svc = new static($machine);
            $currentVersion = $svc->getActionVersion(self::SCORE_TO_POINT);

            if ($currentVersion > $sentVersion) {
                MachineLogger::receiveResponse($svc->machine->toArray(), 'score_to_point', '確認成功 第' . ($attempts + 1) . '次', $svc->getMachineCache());
                return;
            }

            $newAttempts = $attempts + 1;
            if ($newAttempts >= $maxRetries) {
                MachineLogger::error($svc->machine->toArray(), 'score_to_point', '嘗試耗盡，放棄 嘗試次數=' . $newAttempts, $svc->getMachineCache(), MachineLogger::DIR_RESPONSE);
                return;
            }

            MachineLogger::warning($svc->machine->toArray(), 'score_to_point', '超時未回覆，重試 第' . $newAttempts . '次', $svc->getMachineCache(), MachineLogger::DIR_RESPONSE);
            $svc->sendScoreToPointAsync($gamingUserId, $newAttempts);
        }, null, false); // false = 只触发一次，不循环
    }

    /**
     * 开分赠点后自动全部上转，并轮询心跳确认转数增加。
     */
    public function giftPointTurnUpAll(int $giftScore, int $playerId): void
    {
        $turnBefore = $this->turn ?? 0;
        $this->sendCmd(self::TURN_UP_ALL, 0, 'player', $playerId);

        // 轮询等待心跳确认转数增加
        $confirmWaited = 0;
        $confirmed = false;
        while ($confirmWaited < 3000000) {
            usleep(300000);
            $confirmWaited += 300000;
            if (($this->turn ?? 0) > $turnBefore) {
                $confirmed = true;
                break;
            }
        }

        if ($confirmed) {
            MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'gift_turn_up_all', '[開分贈點] 自動全部上轉成功 gift_score=' . $giftScore . ' turn_before=' . $turnBefore . ' turn_after=' . ($this->turn ?? 0), ['player_id' => $playerId]);
        } else {
            MachineLogger::warning($this->machine->toArray(), 'gift_turn_up_all', '[開分贈點] 自動全部上轉未確認（心跳未更新轉數）gift_score=' . $giftScore . ' turn_before=' . $turnBefore, $this->getMachineCache(), MachineLogger::DIR_EVENT);
        }
    }

    /**
     * @param string $cmd
     * @param int $data
     * @param string $source
     * @param int $source_id
     * @param int $isSystem
     * @return true
     * @throws Exception
     * @throws PushException
     */
    public function sendCmd(
        string $cmd,
        int    $data = 0,
        string $source = 'player',
        int    $source_id = 0,
        int    $isSystem = 0
    ): bool
    {
        // 双美指令常量均为大写（'4C', '4A'等），sendRawCmdWithReply 传入小写时需统一
        $cmd = strtoupper($cmd);
        $uid = $this->machine->domain . ':' . $this->machine->port;
        try {
            if (!Gateway::isUidOnline($uid)) {
                throw new Exception(trans('machine_has_offline', ['{code}' => $this->machine->code], 'message'));
            }

            // ⚠️ CRITICAL：玩家操作时立即更新 last_play_time，不等硬件响应
            // 原因：硬件响应是异步的，可能在系统踢人检查之后才到达
            if ($source == 'player') {
                $currentGamingUserId = $this->gaming_user_id;
                if (!empty($currentGamingUserId)) {
                    $this->last_play_time = time();
                }
            }

            switch ($cmd) {
                case self::TESTING:
                default:
                    Gateway::sendToUid($uid, hex2bin($this->createCmd(self::PREFIX . $cmd, $data)));
                    if ($source == 'admin') {
                        sendSocketMessage('private-admin-1-' . $source_id, [
                            'msg_type' => 'machine_action_result',
                            'id' => $this->machine->id,
                            'description' => $this->getDescription($cmd),
                        ]);
                    }
                    break;
                case self::PUSH . self::PUSH_STOP:
                    Gateway::sendToUid($uid,
                        hex2bin($this->createCmd(self::PREFIX . self::PUSH, $data, self::PUSH_STOP)));
                    break;
                case self::PUSH . self::PUSH_ONE:
                    Gateway::sendToUid($uid,
                        hex2bin($this->createCmd(self::PREFIX . self::PUSH, $data, self::PUSH_ONE)));
                    break;
                case self::PUSH . self::PUSH_TWO:
                    Gateway::sendToUid($uid,
                        hex2bin($this->createCmd(self::PREFIX . self::PUSH, $data, self::PUSH_TWO)));
                    break;
                case self::PUSH . self::PUSH_THREE:
                    Gateway::sendToUid($uid,
                        hex2bin($this->createCmd(self::PREFIX . self::PUSH, $data, self::PUSH_THREE)));
                    break;
                case self::REWARD_SWITCH . self::REWARD_SWITCH_OPT:
                    Gateway::sendToUid($uid,
                        hex2bin($this->createCmd(self::PREFIX . self::REWARD_SWITCH, $data, self::REWARD_SWITCH_OPT)));
                    break;
                case self::OPEN_ANY_POINT:
                case self::OPEN_ONE:
                case self::OPEN_TEN:
                    $this->openPoint($uid, $cmd, $data, $source, $source_id);
                    break;
                case self::SCORE_TO_POINT:
                    if ($this->reward_status == 1) {
                        throw new Exception(trans('machine_reward_drawing', ['{code}' => $this->machine->code],
                            'message'));
                    }
                    $this->machineAction($uid, $cmd, $source, $source_id);
                    break;
                case self::WASH_ZERO_REMAINDER:
                case self::MACHINE_SCORE:
                case self::MACHINE_POINT:
                case self::MACHINE_TURN:
                case self::WIN_NUMBER:
                case self::TURN_DOWN_ALL:
                case self::TURN_UP_ALL:
                case self::POINT_TO_TURN:
                case self::TURN_TO_POINT:
                case self::CLEAR_LOG:
                    $this->machineAction($uid, $cmd, $source, $source_id);
                    break;
                case self::WASH_ZERO:
                    $beforeWashPoint = $this->point;
                    MachineLogger::sendCommand($this->machine->toArray(), MachineLogger::ACTION_WASH, '下分開始 前分數=' . $beforeWashPoint, $this->getMachineCache());
                    $this->machineAction($uid, $cmd, $source, $source_id);
                    MachineLogger::receiveResponse($this->machine->toArray(), MachineLogger::ACTION_WASH, '下分結束（機台已確認歸零指令，實際分數待心跳同步）', $this->getMachineCache());
                    break;
                case self::AUTO_UP_TURN:
                    if ($this->reward_status == 1) {
                        throw new Exception(trans('machine_reward_drawing', ['{code}' => $this->machine->code],
                            'message'));
                    }
                    if ($this->score > 0) {
                        throw new Exception(trans('machine_sore_exist',
                            ['{code}' => $this->machine->code, '{score}' => $this->score], 'message'));
                    }
                    Gateway::sendToUid($uid, hex2bin($this->createCmd(self::PREFIX . $cmd, $data)));
                    break;
            }
        } catch (Exception $e) {
            if (in_array($cmd, [
                self::OPEN_ANY_POINT,
                self::OPEN_ONE,
                self::OPEN_TEN,
                self::WASH_ZERO
            ])) {
                $this->has_lock = 1;
                MachineLogger::error($this->machine->toArray(), 'machine_lock', '指令執行異常-機台已鎖定 cmd=' . $cmd . ' reason=' . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_COMMAND);

                sendMachineException($this->machine, Notice::TYPE_MACHINE_LOCK, $this->machine->gaming_user_id);
            }
            throw new Exception($e->getMessage());
        }
        return true;
    }

    /** 将 hex 指令常量转换为语义化 action 名称，用于 MachineLogger */
    private function getCmdActionName(string $cmd): string
    {
        static $map = [
            self::OPEN_ONE           => 'open_one',
            self::OPEN_TEN           => 'open_ten',
            self::WASH_ZERO          => 'wash_zero',
            self::WASH_ZERO_REMAINDER => 'wash_zero_remainder',
            self::AUTO_UP_TURN       => 'auto_start',
            self::RESET_READY_TURN   => 'reset_ready',
            self::TURN_DOWN_ALL      => 'turn_down_all',
            self::TURN_TO_POINT      => 'turn_to_point',
            self::POINT_TO_TURN      => 'point_to_turn',
            self::OPEN_ANY_POINT     => 'open',
            self::SCORE_TO_POINT     => 'score_to_point',
            self::TURN_UP_ALL        => 'turn_up_all',
            self::OP_3               => 'op3',
            self::CLEAR_GIVE         => 'clear_give',
            self::CLEAR_LOG          => 'clear_log',
            self::BB_RUSH            => 'read_bb_rush',
            self::TESTING            => 'heartbeat',
            self::MACHINE_POINT      => 'read_point',
            self::MACHINE_SCORE      => 'read_score',
            self::MACHINE_TURN       => 'read_turn',
            self::WIN_NUMBER         => 'read_win_number',
            self::READ_OPEN_POINT    => 'read_open_point',
            self::READ_WASH_POINT    => 'read_wash_point',
            self::REWARD_SWITCH      => 'reward_switch',
            self::REWARD_SWITCH_OPT  => 'reward_switch_opt',
            self::PUSH               => 'push',
            self::KEEPING            => 'heartbeat_keep',
        ];
        return $map[$cmd] ?? 'send_cmd';
    }

    private static function isSilentAction(string $action): bool
    {
        static $silent = ['push', 'clear_log', 'read_score', 'read_turn', 'read_open_point', 'read_wash_point', 'read_bb_rush'];
        return in_array($action, $silent, true);
    }

    /**
     * 创建cmd
     * @param string $cmd 指令
     * @param int $data 数据
     * @param string $option 可选值
     * @return string
     * @throws Exception
     */
    private function createCmd(string $cmd, int $data = 0, string $option = '00'): string
    {
        $bareCmd = substr($cmd, strlen(self::PREFIX));
        $cmdAction = $this->getCmdActionName($bareCmd);
        static $descriptionMap = [
            self::OPEN_ANY_POINT        => '發送開分指令',
            self::OPEN_ONE              => '發送開分指令(1次)',
            self::OPEN_TEN              => '發送開分指令(10次)',
            self::WASH_ZERO             => '發送清零指令',
            self::WASH_ZERO_REMAINDER   => '發送清零留餘數指令',
            self::CLEAR_LOG             => '發送清除日誌指令',
            self::MACHINE_POINT         => '讀取機台當前分數',
            self::WIN_NUMBER            => '讀取中獎號碼（打碼轉數）',
            self::MACHINE_SCORE         => '發送讀取得分指令',
            self::MACHINE_TURN          => '發送讀取轉數指令',
            self::AUTO_UP_TURN          => '發送自動開始指令',
            self::SCORE_TO_POINT        => '發送得分轉分數指令',
            self::TURN_DOWN_ALL         => '發送全部下轉指令',
            self::TURN_UP_ALL           => '發送全部上轉指令',
            self::TURN_TO_POINT         => '發送轉數轉分數指令',
            self::BB_RUSH               => '發送讀取BB Rush指令',
        ];
        $description = $descriptionMap[$bareCmd] ?? '發送指令';
        $decodeData = jackpotEncodeData($data);
        $cmd .= "{$option}00" . $decodeData;
        $cmd .= jackpotEncodeDataXor55($data) . '000000000000'; // 异或位处理
        $cmd .= crc8(hex2bin($cmd), 0x31, 0x00, 0x00, true, true, false);
        $full = $cmd . 'DD';
        if (!self::isSilentAction($cmdAction)) {
            MachineLogger::sendCommand($this->machine->toArray(), $cmdAction, $description, $this->getMachineCache());
        }
        return $full;
    }

    /**
     * 获取机台信息描述
     * @param string $fun 操作指令
     * @return string
     */
    public function getDescription(string $fun = ''): string
    {
        locale(Str::replace('-', '_', $this->lang));
        $description = '';
        $autoStatus = $this->auto == 1 ? trans('machine_status_yes', [], 'machine_action') : trans('machine_status_no',
            [], 'machine_action');
        $lotteryStatus = $this->reward_status == 1 ? trans('machine_status_yes', [],
            'machine_action') : trans('machine_status_no', [], 'machine_action');
        $bbStatus = $this->bb_status == 1 ? trans('machine_status_yes', [],
            'machine_action') : trans('machine_status_no', [], 'machine_action');
        $rushStatus = $this->rush_status == 1 ? trans('machine_status_yes', [],
            'machine_action') : trans('machine_status_no', [], 'machine_action');
        if (empty($fun)) {
            $nowTurn = $this->now_turn;
            $description .= trans('machine_auto_status', [], 'machine_action') . $autoStatus . PHP_EOL;
            $description .= trans('machine_lottery_status', [], 'machine_action') . $lotteryStatus . PHP_EOL;
            $description .= trans('machine_bb_status', [], 'machine_action') . $bbStatus . PHP_EOL;
            $description .= trans('machine_rush_status', [], 'machine_action') . $rushStatus . PHP_EOL;
            $description .= trans('machine_point', [], 'machine_action') . ($this->point ?? 0) . PHP_EOL;
            $description .= trans('machine_score', [], 'machine_action') . ($this->score ?? 0) . PHP_EOL;
            $description .= trans('machine_turn', [], 'machine_action') . ($this->turn ?? 0) . PHP_EOL;
            $description .= trans('now_turn', [], 'machine_action') . ($nowTurn ?? 0) . PHP_EOL;
            $description .= trans('machine_open_point', [], 'machine_action') . ($this->open_point ?? 0) . PHP_EOL;
            $description .= trans('machine_wash_point', [], 'machine_action') . ($this->wash_point ?? 0);
        } else {
            $description .= trans('function.' . GameType::TYPE_STEEL_BALL . '_' . Machine::CONTROL_TYPE_MEI . '.' . $fun,
                [], 'machine_action');
            switch ($fun) {
                case Jackpot::MACHINE_POINT:
                    $description .= ': ' . $this->point;
                    break;
                case Jackpot::MACHINE_SCORE:
                    $description .= ': ' . $this->score;
                    break;
                case Jackpot::MACHINE_TURN:
                    $description .= ': ' . $this->turn;
                    break;
                case Jackpot::WIN_NUMBER:
                    $description .= ': ' . $this->win_number;
                    break;
                case Jackpot::READ_OPEN_POINT:
                    $description .= ': ' . $this->open_point;
                    break;
                case Jackpot::READ_WASH_POINT:
                    $description .= ': ' . $this->wash_point;
                    break;
            }
        }

        return $description;
    }

    /**
     * 开分
     * @param string $uid
     * @param string $cmd
     * @param int $data
     * @param string $source
     * @param int $source_id
     * @return void
     * @throws Exception
     * @throws PushException
     */
    private function openPoint(
        string $uid,
        string $cmd,
        int    $data = 0,
        string $source = 'player',
        int    $source_id = 0
    ): void
    {
        try {
            $beforePoint = $this->point;
            $beforeActionTime0 = $this->action_time;
            MachineLogger::sendCommand($this->machine->toArray(), $this->getCmdActionName($cmd), '開分開始', $this->getMachineCache());
            Gateway::sendToUid($uid, hex2bin($this->createCmd(self::PREFIX . $cmd, $data)));
            Gateway::sendToUid($uid, hex2bin($this->createCmd(self::PREFIX . self::MACHINE_POINT)));
            $beforeActionTime = $this->action_time;
            $handleDuration = 0;
            $sleep = 50000; // 50毫秒取一次值
            $lastLoggedPoint = $beforePoint;

            // ✅ 主动查询分数的时间节点（微秒）：1秒、2秒、3秒、5秒、7秒（间隔：1+1+1+2+2）
            $queryIntervals = [1000000, 2000000, 3000000, 5000000, 7000000];
            $queryIndex = 0;

            while (true) {
                $point = $this->point;
                $actionTime = $this->action_time;

                // ✅ 主动查询分数：在指定时间节点发送查询指令，提高响应速度
                if ($queryIndex < count($queryIntervals) && $handleDuration >= $queryIntervals[$queryIndex]) {
                    try {
                        // 发送查询分数指令（MACHINE_POINT = '21'）
                        Gateway::sendToUid($uid, hex2bin($this->createCmd(self::PREFIX . self::MACHINE_POINT)));
                        $queryIndex++;
                    } catch (\Exception $queryError) {
                        MachineLogger::warning($this->machine->toArray(), MachineLogger::ACTION_OPEN, '查詢分數失敗: ' . $queryError->getMessage(), $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                    }
                }

                // 分数变化时记录一次日志
                if ($point != $lastLoggedPoint) {
                    MachineLogger::receiveResponse($this->machine->toArray(), MachineLogger::ACTION_OPEN, '分數變化 前=' . $beforePoint . ' 後=' . $point, $this->getMachineCache());
                    $lastLoggedPoint = $point;
                }

                if ($actionTime > $beforeActionTime && $beforePoint < $point) {
                    MachineLogger::receiveResponse($this->machine->toArray(), MachineLogger::ACTION_OPEN, '開分結束', $this->getMachineCache());
                    if ($source == 'admin') {
                        sendSocketMessage('private-admin-1-' . $source_id, [
                            'msg_type' => 'machine_action_result',
                            'id' => $this->machine->id,
                            'description' => $this->getDescription(),
                        ]);
                    }
                    return;
                }
                if ($handleDuration >= $this->expirationTime) {
                    MachineLogger::error($this->machine->toArray(), MachineLogger::ACTION_OPEN, '開分等待硬體回覆超時', $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                    throw new Exception(trans('machine_action_fail', [], 'message'));
                }
                usleep($sleep);
                $handleDuration += $sleep;
            }
        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    /**
     * 读取当前分数
     * @param string $uid
     * @param string $cmd
     * @param string $source
     * @param int $source_id
     * @param int $attempts
     * @return void
     * @throws Exception
     * @throws PushException
     */
    private function machineAction(
        string $uid,
        string $cmd,
        string $source = 'player',
        int    $source_id = 0,
        int    $attempts = 0
    ): void
    {
        $maxRetries = 8;
        $expirationTime = 1000000;
        try {
            $beforeActionTime = $this->setActionVersion($cmd);
            if ($cmd == Jackpot::CLEAR_LOG) {
                Gateway::sendToUid($uid, hex2bin($this->createCmd(self::PREFIX . $cmd, 0, '09')));
            } else {
                Gateway::sendToUid($uid, hex2bin($this->createCmd(self::PREFIX . $cmd)));
            }
            $handleDuration = 0;
            $sleep = 5000; // 5毫秒取一次值
            while (true) {
                $actionTime = $this->getActionVersion($cmd);
                if ($actionTime > $beforeActionTime) {
                    $respondAction = $this->getCmdActionName($cmd);
                    if (!self::isSilentAction($respondAction)) {
                        static $responseDescMap = [
                            'read_point'      => '機台分數已讀取',
                            'read_win_number' => '中獎號碼已讀取',
                        ];
                        $responseDesc = ($responseDescMap[$respondAction] ?? '硬體已確認') . ' 耗時(ms)=' . round($handleDuration / 1000, 2);
                        MachineLogger::receiveResponse($this->machine->toArray(), $respondAction, $responseDesc, $this->getMachineCache());
                    }
                    if ($source == 'admin') {
                        sendSocketMessage('private-admin-1-' . $source_id, [
                            'msg_type' => 'machine_action_result',
                            'id' => $this->machine->id,
                            'description' => $this->getDescription($cmd),
                        ]);
                    }
                    return;
                }
                if ($handleDuration >= $expirationTime) {
                    throw new Exception(trans('machine_action_fail', [], 'message'));
                }
                usleep($sleep);
                $handleDuration += $sleep;
            }
        } catch (Exception $e) {
            $attempts++;
            if ($attempts >= $maxRetries) {
                $reason = '硬體未回覆，重試耗盡 cmd=' . $cmd . ' 嘗試次數=' . $attempts;
                MachineLogger::error($this->machine->toArray(), $this->getCmdActionName($cmd), '機台動作重試耗盡，硬體始終未回覆 嘗試次數=' . $attempts, $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                throw new Exception($reason);
            }
            usleep(50000);
            $this->machineAction($uid, $cmd, $source, $source_id, $attempts);
        }
    }

    /**
     * 设置操作版本号
     * @param $name
     * @return float
     */
    public function setActionVersion($name): float
    {
        $version = getMillisecond();

        Cache::set($this->cacheDataKey . '_' . 'action_' . $name, $version, 60 * 60);

        return $version;
    }

    /**
     * 获取操作版本号
     * @param $name
     * @return float
     */
    public function getActionVersion($name): float
    {
        return (float)Cache::get($this->cacheDataKey . '_' . 'action_' . $name);
    }
}
