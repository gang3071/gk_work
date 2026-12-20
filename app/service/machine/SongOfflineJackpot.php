<?php

namespace app\service\machine;

use app\model\AdminUser;
use app\model\GameType;
use app\model\Machine;
use app\model\MachineLotteryRecord;
use app\model\Notice;
use app\model\Player;
use app\service\LotteryServices;
use app\service\PlayerPointsQueueService;
use app\support\MachineLogger;
use Exception;
use GatewayWorker\Lib\Gateway;
use Illuminate\Support\Str;
use support\Cache;
use support\Log;
use support\Redis;
use Webman\Push\PushException;
use Webman\RedisQueue\Client;
use Workerman\Timer;
use yzh52521\WebmanLock\Locker;

/**
 * 线下版钢珠机（小淞工控）
 *
 * 基于 2024线上85x 协议（小淞线下版钢珠工控协议 - 更新版）
 *
 * 协议要点：
 * - 波特率: 9600，停止位: 1
 * - 默认分机号: 46H（70号）
 * - 分数上限: 建议 5万
 * - 转数上限: 980转（硬限制）
 * - 校验算法: S1=XOR, S2=ADD取后2位
 *
 * 主要指令：
 * - 心跳: 46C0/46C6 (36字节) + B5/B7（心跳固定附带外部按钮数据）
 * - 上分: 46CA + 上分码 + 金额
 * - 下分: 46CC + 下分码 (三次握手)
 * - 故障排除: 46CCB4（会清除外部按钮计数器）
 * - 查询: 46CEA2(分数) / 46CEA5(得分) / 46CEA6(转数) / 46CEA9(累积转数) / 46CEAC(外部码表)
 * - 操作: 46CEC1(上转) / 46CEC9(下转) / 46CECD(启动) / 46CECE(停止)
 *
 * 线下版特有功能：
 * - B5指令: 外部按钮开分次数（⚠️ 次数，不是金额）
 * - B7指令: 外部按钮洗分次数（⚠️ 次数，不是金额）
 * - 可配置分机号（默认46H）
 *
 * 新版工控调整（2024-09-04）：
 * - 查询回复改用专用格式：
 *   · 46CEA2 → 46EA (分数) / 46CEA5 → 46EB (得分) / 46CEA6 → 46EC (转数) / 46CEA9 → 46ED (累积转数)
 * - 新增查询外部码表：46CEAC → 46EE(开分) + 46EF(洗分)
 * - 心跳固定带上B5和B7外部按钮数据
 *
 * @property int $auto 自动状态（0=停止 1=启动）
 * @property int $reward_status 开奖状态（0=未开奖 1=开奖中）
 * @property int $play_start_time 开始游戏时间
 * @property int $gaming_user_id 游戏中玩家ID
 * @property int $gaming 是否游戏中
 * @property int $turn 剩余转数
 * @property int $point 当前分数（金额）
 * @property int $score 当前得分（WIN）
 * @property int $last_play_time 最后游戏时间
 * @property int $action_time 操作时间
 * @property int $win_number 累积转数（中洞对奖次数）
 * @property int $push_auto push auto状态
 * @property int $now_turn 当前累积转数
 * @property int $has_lock 机台锁定状态
 * @property int $ratio 扣趴比例（10-15%）
 * @property float $player_win_number 玩家使用转数（累积消耗的转数，用于打码量统计）
 * @property int $external_open_count 外部按钮开分次数（B5协议，次数非金额）
 * @property int $external_wash_count 外部按钮洗分次数（B7协议，次数非金额）
 * @property int $keep_seconds 保留剩余时长（秒）
 * @property int $keeping 保留状态（0=未保留 1=保留中）
 * @property int $keeping_user_id 保留玩家ID
 * @property int $last_keep_at 最后进入保留时间
 * @property int $lottery_record_id 本次开奖记录ID（临时状态，存 Redis）
 * @property int $lottery_score 开奖过程中累积的最后非零得分（跨心跳帧持久化，供 handleLotteryEnd 使用）
 *
 * @package app\service\machine
 * @author Claude Code
 * @date 2026-08-31
 */
class SongOfflineJackpot extends MachineServices implements BaseMachine
{
    // ==================== 查询指令（主动获取数据）====================
    // ✅ 新文档2024线上85x：全部使用46前缀
    const MACHINE_POINT = '46cea2';    // 查询机台目前分数（46 CE A2）→ 回复 46 EA xx xx xx S1 S2（新）或 46 C0 xx xx xx（旧）
    const MACHINE_SCORE = '46cea5';    // 查询机台目前得分WIN（46 CE A5）→ 回复 46 EB xx xx xx S1 S2（新）或 46 DA xx xx xx（旧）
    const MACHINE_TURN = '46cea6';     // 查询机台目前剩余转数（46 CE A6）→ 回复 46 EC xx xx S1 S2（新）或 46 DE xx xx（旧）
    const WIN_NUMBER = '46cea9';       // 查询机台累积转数（46 CE A9）→ 回复 46 ED xx xx xx S1 S2（新）或 46 D0 xx xx xx（旧）
    const EXTERNAL_BUTTON_QUERY = '46ceac'; // 查询外部开洗分码表（46 CE AC）→ 回复 46 EE xx xx EF xx xx xx S1 S2

    // ==================== 心跳状态码（被动接收）====================
    const GET_MACHINE_POINT = '46c0';  // 心跳-停止状态下的分数
    const AUTO_MACHINE_POINT = '46c6'; // 心跳-自动状态下的分数
    const GET_MACHINE_SCORE = '46da';  // 心跳-正常状态下的得分
    const FAULT1_MACHINE_SCORE = '46db'; // 心跳-故障1状态
    const FAULT_MACHINE_SCORE = '46dc';  // 心跳-故障2状态
    const GET_MACHINE_TURN = '46de';   // 心跳-剩余转数
    const GET_WIN_NUMBER = '46d0';     // 心跳-累积转数（未开奖）
    const REWARD_WIN_NUMBER = '46d5';  // 心跳-累积转数（开奖中）

    // ==================== 查询回复（新版工控）====================
    // ✅ 小淞线下版工控调整：查询指令使用专用回复格式
    const QUERY_REPLY_POINT = '46ea';      // 查询分数回复（新版）
    const QUERY_REPLY_SCORE = '46eb';      // 查询得分回复（新版）
    const QUERY_REPLY_TURN = '46ec';       // 查询转数回复（新版）
    const QUERY_REPLY_WIN_NUMBER = '46ed'; // 查询累积转数回复（新版）
    const QUERY_REPLY_EXTERNAL = '46ee';   // 查询外部码表回复-开分部分
    const QUERY_REPLY_EXTERNAL_WASH = '46ef'; // 查询外部码表回复-洗分部分

    // ==================== 管理指令 ====================
    // ✅ 新文档2024线上85x：全部使用46前缀
    const CHECK = '46ccb4';            // 故障排除（46 CC B4）
    const CLEAR_EXTERNAL_BUTTON = '46ccb3'; // 清除外部按钮码表（46 CC B3）- ⚠️ 新文档新增
    const CLEAR_LOG = '46ccba';        // 清除押得数值（46 CC BA）
    const MACHINE_OPEN = '46cebe';     // 开机（46 CE BE）
    const MACHINE_CLOSE = '46cebc';    // 关机（46 CE BC）
    const REWARD_SWITCH = '46ceb8';    // 查询大赏灯（46 CE B8）

    // ==================== 游戏控制指令 ====================
    // ✅ 新文档2024线上85x：全部使用46前缀
    const AUTO_UP_TURN = '46cecd';     // 启动机台（46 CE CD）
    const AUTO_STOP = '46cece';        // 停止机台（46 CE CE）
    const PUSH_THREE = '46ceb6';       // 连发PUSH（46 CE B6）
    const PUSH_ONE = '46ceb2';         // 单发PUSH（46 CE B2）

    // ==================== 转数/分数转换指令 ====================
    // ✅ 新文档2024线上85x：全部使用46前缀
    const POINT_TO_TURN = '46cec1';    // 分数变转数1次（46 CE C1）
    const TURN_UP_ALL = '46cecb';      // 分数全变转数（46 CE CB）
    const TURN_TO_POINT = '46ceca';    // 转数→分数-下转一次（推测46 CE CA）
    const TURN_DOWN_ALL = '46cec9';    // 转数换回分数（46 CE C9）
    const SCORE_TO_POINT = '46cec8';   // win换回分数（46 CE C8）

    // ==================== 资金操作指令 ====================
    // ✅ 上分和下分使用 46 前缀是正确的（文档：46 CA / 46 CC）
    const OPEN_ANY_POINT = '46ca';     // 开任意分数-上分（文档：46 CA）
    const WASH_ZERO = '46cc';          // 洗分清零-下分（文档：46 CC）

    // ==================== 心跳指令 ====================
    // ✅ 心跳使用 46 前缀是正确的
    const TESTING = '46c0';            // 心跳（停止状态）
    const TESTING2 = '46c6';           // 心跳（自动状态）

    // ==================== 业务限制 ====================
    const MAX_TURN = 980;              // 转数上限（协议限制）

    public $cacheData = [];
    public $expirationTime = 5000000;  // 5秒超时

    private string $extensionNumber = '46'; // 分机号（默认46H=70号）
    // ⚠️ P1-4修复：去重时间改用 Cache 存储，支持跨请求去重
    // 已移除 private array $lastCounterUpdateTime（实例变量跨请求失效）

    public function __construct(Machine $machine, $lang = 'zh_CN')
    {
        $this->machine = $machine;

        // ✅ 支持动态分机号配置（如果数据库中有配置则使用，否则使用默认46H）
        if (!empty($machine->extension_number)) {
            $this->extensionNumber = strtolower($machine->extension_number);
        }
        $this->cacheKey = self::CACHE_PREFIX . $this->machine->id;
        $this->cacheDataKey = self::MACHINE_DATA_PREFIX . $this->machine->id;

        // Redis缓存字段列表
        $this->cacheDataKeyArr = [
            $this->cacheDataKey . '_auto',           // 自动状态（0=停止 1=启动）
            $this->cacheDataKey . '_reward_status',  // 开奖状态（0=未开奖 1=开奖中）
            $this->cacheDataKey . '_play_start_time',
            $this->cacheDataKey . '_gaming_user_id', // 游戏中玩家ID
            $this->cacheDataKey . '_gaming',         // 是否游戏中
            $this->cacheDataKey . '_turn',           // 剩余转数
            $this->cacheDataKey . '_point',          // 当前分数（金额）
            $this->cacheDataKey . '_score',          // 当前得分（WIN）
            $this->cacheDataKey . '_last_play_time',
            $this->cacheDataKey . '_action_time',
            $this->cacheDataKey . '_win_number',     // 累积转数（中洞对奖次数）
            $this->cacheDataKey . '_push_auto',
            $this->cacheDataKey . '_now_turn',       // 当前累积转数
            $this->cacheDataKey . '_has_lock',       // 机台锁定状态
            $this->cacheDataKey . '_ratio',          // 扣趴比例（10-15%）
            $this->cacheDataKey . '_player_win_number',    // 玩家使用转数（累积消耗的转数）
            // ✅ 外部按钮计数器（B5/B7协议，仅线下版）
            $this->cacheDataKey . '_external_open_count',  // 外部按钮开分次数（B5）
            $this->cacheDataKey . '_external_wash_count',  // 外部按钮洗分次数（B7）
            // 保留时间（与线上机台统一用 Redis 追踪，由 machineOpenAnyFree 赋初值）
            $this->cacheDataKey . '_keep_seconds',   // 保留剩余时长（秒）
            $this->cacheDataKey . '_keeping',        // 保留状态（0=未保留 1=保留中）
            $this->cacheDataKey . '_keeping_user_id',// 保留玩家ID
            $this->cacheDataKey . '_last_keep_at',   // 最后进入保留时间
            $this->cacheDataKey . '_lottery_record_id',    // 本次开奖记录ID（防止中断后更新错记录）
            $this->cacheDataKey . '_lottery_score',         // 开奖过程中最后一个非零得分（跨心跳帧持久化，供 handleLotteryEnd 使用）
            $this->cacheDataKey . '_washed_point',          // WASH_ZERO 回覆的实际下分数（跨进程通信用）
        ];

        // 推送到前端的关键字段
        $this->machineInfo = [
            'auto',
            'reward_status',
            'turn',
            'point',
            'score',
            'win_number',
            'push_auto',
            'has_lock',
        ];

        $this->lang = $lang;
        $this->cacheData = $this->getMachineCache();
    }

    /**
     * 获取属性（从Redis读取）
     */
    public function __get($name)
    {
        $key = $this->cacheDataKey . '_' . $name;
        if (in_array($key, $this->cacheDataKeyArr)) {
            try {
                return Cache::get($key, 0);
            } catch (Exception $e) {
                try {
                    $value = Cache::get($key, 0);
                    \support\Log::warning('Redis缓存读取失败后重试成功', [
                        'machine_id' => $this->machine->id,
                        'field' => $name,
                        'error' => $e->getMessage()
                    ]);
                    return $value;
                } catch (Exception $e2) {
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
     * 设置属性（写入Redis并推送WebSocket）
     */
    public function __set($name, $value)
    {
        $key = $this->cacheDataKey . '_' . $name;
        if (in_array($key, $this->cacheDataKeyArr)) {
            // ⚠️ CRITICAL：上分成功时（gaming_user_id 从0变为非0），立即更新 last_play_time
            if ($name === 'gaming_user_id' && !empty($value) && empty($this->gaming_user_id)) {
                Cache::set($this->cacheDataKey . '_last_play_time', time());
            }
            if ($name === 'gaming_user_id' && empty($value) && !empty($this->gaming_user_id)) {
                $this->lottery_record_id = 0;
            }

            // 只有需要推送到前端的字段才读旧值（用于跳过无变化的推送），其余字段不读节省Redis GET
            $oldValue = in_array($name, $this->machineInfo) ? Cache::get($key) : null;
            try {
                $saveResult = Cache::set($this->cacheDataKey . '_' . $name, $value);
                if (!$saveResult) {
                    $saveResult = Cache::set($this->cacheDataKey . '_' . $name, $value);
                }
            } catch (Exception $e) {
                try {
                    $saveResult = Cache::set($this->cacheDataKey . '_' . $name, $value);
                    \support\Log::warning('Redis缓存保存异常后重试成功', [
                        'machine_id' => $this->machine->id,
                        'field' => $name,
                        'error' => $e->getMessage()
                    ]);
                } catch (Exception $e2) {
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

            // ✅ 关键字段保存失败时必须抛出异常
            if (!$saveResult) {
                $mustSuccessFields = ['has_lock', 'gaming', 'gaming_user_id'];
                if (in_array($name, $mustSuccessFields)) {
                    \support\Log::critical('关键字段Redis保存失败，抛出异常', [
                        'machine_id' => $this->machine->id,
                        'machine_code' => $this->machine->code,
                        'field' => $name,
                        'value' => $value
                    ]);

                    // ✅ 发送 Telegram CRITICAL 告警
                    try {
                        $token = env('TELEGRAM_BOT_TOKEN');
                        $chatId = env('TELEGRAM_CHAT_ID');

                        if (!empty($token) && !empty($chatId)) {
                            $telegram = new \app\service\TelegramService($token, $chatId, \Monolog\Logger::ERROR);
                            $telegram->sendAlert([
                                'datetime' => new \DateTime(),
                                'level_name' => 'CRITICAL',
                                'message' => '[MachineServices:SongOfflineJackpot] Redis 关键字段保存失败',
                                'context' => [
                                    'machine_id' => $this->machine->id ?? null,
                                    'machine_code' => $this->machine->code ?? '',
                                    'field' => $name,
                                    'value' => $value,
                                    'error' => 'Redis关键字段保存失败，可能导致DB/Redis数据不一致',
                                ],
                            ]);
                        }
                    } catch (\Throwable $telegramEx) {
                        \support\Log::warning('[MachineServices:SongOfflineJackpot] Telegram 告警发送失败', [
                            'error' => $telegramEx->getMessage(),
                        ]);
                    }

                    throw new Exception("Redis关键字段保存失敗: {$name}，请立即檢查Redis服务");
                }
            }

            // 推送WebSocket消息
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
                    'last_point_at' => 0, // ✅ 线下版不跟踪上下分时间
                    'odds_x' => $this->machine->odds_x,
                    'odds_y' => $this->machine->odds_y,
                    'type' => $this->machine->type,
                    'gaming_user_id' => $machineCacheInfo[$this->cacheDataKey . '_gaming_user_id'] ?? 0,
                    'gaming' => $machineCacheInfo[$this->cacheDataKey . '_gaming'] ?? 0,
                    'auto' => $machineCacheInfo[$this->cacheDataKey . '_auto'] ?? 0,
                    'reward_status' => $machineCacheInfo[$this->cacheDataKey . '_reward_status'] ?? 0,
                    'play_start_time' => $machineCacheInfo[$this->cacheDataKey . '_play_start_time'] ?? 0,
                    'turn' => $machineCacheInfo[$this->cacheDataKey . '_turn'] ?? 0,
                    'point' => $machineCacheInfo[$this->cacheDataKey . '_point'] ?? 0,
                    'score' => $machineCacheInfo[$this->cacheDataKey . '_score'] ?? 0,
                    'last_play_time' => $machineCacheInfo[$this->cacheDataKey . '_last_play_time'] ?? 0,
                    'action_time' => $machineCacheInfo[$this->cacheDataKey . '_action_time'] ?? 0,
                    'win_number' => $machineCacheInfo[$this->cacheDataKey . '_win_number'] ?? 0,
                    'push_auto' => $machineCacheInfo[$this->cacheDataKey . '_push_auto'] ?? 0,
                    'now_turn' => $machineCacheInfo[$this->cacheDataKey . '_now_turn'] ?? 0,
                    'has_lock' => $machineCacheInfo[$this->cacheDataKey . '_has_lock'] ?? 0,
                    'keep_seconds' => $machineCacheInfo[$this->cacheDataKey . '_keep_seconds'] ?? 0,
                    'keeping' => $machineCacheInfo[$this->cacheDataKey . '_keeping'] ?? 0,
                    // ✅ 玩家使用转数（从Redis缓存读取，由心跳累加）
                    'player_win_number' => $machineCacheInfo[$this->cacheDataKey . '_player_win_number'] ?? 0,
                    // ✅ 外部按钮计数器（仅线下版）
                    'external_open_count' => $machineCacheInfo[$this->cacheDataKey . '_external_open_count'] ?? 0,
                    'external_wash_count' => $machineCacheInfo[$this->cacheDataKey . '_external_wash_count'] ?? 0,
                    'chip_amount' => bcmul(
                        (string) ($machineCacheInfo[$this->cacheDataKey . '_player_win_number'] ?? 0),
                        (string) $turnUsedPoint,
                        2
                    ),
                ];

                switch ($name) {
                    case 'gaming_user_id':
                        if (!empty($this->machine->gamingPlayer)) {
                            $this->sendMachineRealTimeInformation($this->machine->gamingPlayer->department_id,
                                'game_start', $info);
                        }
                        break;
                    case 'auto':
                    case 'turn':
                    case 'win_number':
                    case 'push_auto':
                    case 'reward_status':
                    case 'score':
                    case 'external_open_count':  // ✅ 外部按钮次数变化
                    case 'external_wash_count':  // ✅ 外部按钮次数变化
                        if (!empty($this->machine->gamingPlayer)) {
                            $this->sendMachineRealTimeInformation($this->machine->gamingPlayer->department_id,
                                'game_info_change', $info);
                        }
                        break;
                }

                $currentGamingUserId = $machineCacheInfo[$this->cacheDataKey . '_gaming_user_id'] ?? 0;
                if (in_array($name, $this->machineInfo) && !empty($currentGamingUserId)
                    && (string)$oldValue !== (string)$value) {
                    $this->sendMachineNowInfoMessage($currentGamingUserId, $this->machine->id, $name, $info);
                }
            }
        }
    }

    /**
     * 获取所有属性
     */
    public function getAllData(): iterable
    {
        return Cache::getMultiple($this->cacheDataKeyArr, 0);
    }

    /**
     * 线下钢珠消息处理（核心方法）
     *
     * 处理所有来自硬件的消息：
     * - 36字节心跳（46C0/46C6）
     * - 10/12/14/16字节指令回复
     *
     * @param string $msg 十六进制字符串（不含空格，如 "46C0051419D0030A0FDA000000DE0000AF12"）
     * @return bool
     */
    /**
     * 处理来自机台的消息（主入口，消息路由）
     */
    public function jackPotCmd(string $msg): bool
    {
        try {
            $len = mb_strlen($msg);

            // 验证消息长度
            $this->validateMessageLength($len, $msg);

            // 保存当前机台状态（用于后续对比变化）
            $originalState = [
                'gamingUserId' => $this->gaming_user_id,
                'rewardStatus' => $this->reward_status,
                'turn' => $this->turn,
                'winNumber' => $this->win_number,
            ];

            // 判断并处理心跳消息
            if ($this->isHeartbeatMessage($msg, $len)) {
                return $this->processHeartbeatMessage($msg, $len, $originalState);
            }

            // 处理独立的外部按钮指令（B5/B7）
            if ($this->processIndependentExternalButton($msg, $len)) {
                return true;
            }

            // 处理指令回复消息
            return $this->processCommandMessage($msg, $len, $originalState['gamingUserId']);

        } catch (Exception $e) {
            MachineLogger::error($this->machine->toArray(), 'message_error', '訊息處理錯誤: ' . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
            return false;
        }
    }

    /**
     * 验证消息长度
     */
    private function validateMessageLength(int $len, string $msg): void
    {
        // ✅ 新版工控新增：20（查询外部码表回复：46 EE xx xx EF xx xx xx S1 S2）
        // 26 = QUERY_REPLY_TURN(8) + 外部按键数据(18)，组合报文合法长度
        // 18 = WASH_ZERO 回覆含 4 字节下分数（46 CC [code] [4B score] S1 S2 = 9 bytes）
        $validLengths = [10, 12, 14, 16, 18, 20, 26, 36, 46, 50, 58, 60];

        if (!in_array($len, $validLengths)) {
            if ($len < 10) {
                throw new Exception('指令長度錯誤: ' . $len . ' 原始指令=' . $msg);
            }

            $hasB5B7 = (stripos($msg, 'b5') !== false || stripos($msg, 'b7') !== false);
            if (!$hasB5B7) {
                // 含 b5/b7 外部按键数据的组合报文属正常，不记警告
                MachineLogger::receiveResponse($this->machine->toArray(), 'message_parse', '收到非標準長度訊息，嘗試解析 長度=' . $len . ' 內容=' . $msg, $this->getMachineCache());
            }
        }
    }

    /**
     * 判断是否是心跳消息
     */
    private function isHeartbeatMessage(string $msg, int $len): bool
    {
        $prefix = substr($msg, 0, 2);
        $statusCode = substr($msg, 2, 2);
        return $prefix == '46' && ($statusCode == 'c0' || $statusCode == 'c6') && $len > 10;
    }

    /**
     * 处理心跳消息（包含分离外部按钮数据）
     */
    private function processHeartbeatMessage(string $msg, int $len, array $originalState): bool
    {
        [$heartbeat, $externalData] = $this->separateHeartbeatWithExternal($msg, $len);

        $result = $this->handleHeartbeat(
            $heartbeat,
            $originalState['gamingUserId'],
            $originalState['rewardStatus'],
            $originalState['winNumber'],
            $originalState['turn']
        );

        if (!empty($externalData)) {
            $this->handleExternalButtonData($externalData);
        }

        return $result;
    }

    /**
     * 分离心跳和外部按钮数据
     *
     * @return array [heartbeat, externalData]
     */
    private function separateHeartbeatWithExternal(string $msg, int $len): array
    {
        // ✅ 注意：$len 和这里的长度都是 hex 字符数，不是字节数
        // 50字符 = 25字节（C004机台实际返回的心跳长度）
        // 72字符 = 36字节，28字符 = 14字节，24字符 = 12字节，20字符 = 10字节
        $possibleHeartbeatLengths = [72, 50, 28, 24, 20];

        foreach ($possibleHeartbeatLengths as $hbLen) {
            if ($len >= $hbLen) {
                $possibleHb = substr($msg, 0, $hbLen);

                if ($this->validateChecksumS1S2($possibleHb)) {
                    $heartbeat = $possibleHb;
                    $externalData = '';

                    if ($len > $hbLen) {
                        $remaining = substr($msg, $hbLen);
                        if (empty($remaining) || preg_match('/^b[57]/i', $remaining)) {
                            $externalData = $remaining;
                        }
                    }

                    return [$heartbeat, $externalData];
                }
            }
        }

        throw new Exception('心跳S1/S2校驗失敗（嘗試所有可能長度均失敗）');
    }

    /**
     * 验证S1/S2校验和
     */
    private function validateChecksumS1S2(string $data): bool
    {
        $s1 = substr($data, -4, 2);
        $s2 = substr($data, -2, 2);
        $payload = substr($data, 0, -4);

        $calculatedS1 = self::calculateS1($payload);
        $calculatedS2 = self::calculateS2($payload, $calculatedS1);

        return $s1 == $calculatedS1 && $s2 == $calculatedS2;
    }

    /**
     * 处理独立的外部按钮指令
     *
     * @return bool true表示已处理，false表示不是外部按钮指令
     */
    private function processIndependentExternalButton(string $msg, int $len): bool
    {
        // 检查B5指令（含B5+B7合包：心跳46前缀丢失后仅剩B5+B7段）
        if ($len >= 10) {
            if (substr($msg, 0, 2) == 'b5') {
                // 合包检测：b5[2字节]b7[3字节]S1S2 = 18字符
                $extLen = ($len >= 18 && substr($msg, 6, 2) == 'b7') ? 18 : 10;
                $this->handleExternalButtonData(substr($msg, 0, $extLen));
                return true;
            }
            if ($len >= 12 && substr($msg, 2, 2) == 'b5') {
                $extLen = ($len >= 20 && substr($msg, 8, 2) == 'b7') ? 18 : 10;
                $this->handleExternalButtonData(substr($msg, 2, $extLen));
                return true;
            }
        }

        // 检查B7指令
        if ($len >= 12) {
            if (substr($msg, 0, 2) == 'b7') {
                $availableLen = min(14, $len);
                $this->handleExternalButtonData(substr($msg, 0, $availableLen));
                return true;
            }
            if ($len >= 14 && substr($msg, 2, 2) == 'b7') {
                $availableLen = min(14, $len - 2);
                $this->handleExternalButtonData(substr($msg, 2, $availableLen));
                return true;
            }
        }

        return false;
    }

    /**
     * 处理指令回复消息
     */
    private function processCommandMessage(string $msg, int $len, int $gamingUserId): bool
    {
        // 分离主指令和外部按钮数据
        [$mainCmd, $externalData] = $this->separateCommandWithExternal($msg, $len);

        // 校验主指令的S1/S2（短格式查询回复8字符无独立S1S2，校验在外部数据末尾，跳过）
        if (mb_strlen($mainCmd) > 8 && !$this->validateChecksumS1S2($mainCmd)) {
            throw new Exception('指令S1/S2校驗失敗 原始指令=' . $mainCmd);
        }

        // 验证分机号
        $this->validateExtensionNumber($mainCmd);

        // 提取功能码（转小写以匹配常量定义）
        $fun = strtolower(substr($mainCmd, 0, 6));
        $fun1 = strtolower(substr($mainCmd, 0, 4));

        // 处理指令回复
        $result = $this->handleCommandReply($mainCmd, $fun, $fun1, $gamingUserId);

        // 处理附加的外部按钮数据
        if (!empty($externalData)) {
            $this->handleExternalButtonData($externalData);
        }

        return $result;
    }

    /**
     * 分离主指令和外部按钮数据
     *
     * @return array [mainCmd, externalData]
     */
    private function separateCommandWithExternal(string $msg, int $len): array
    {
        // ✅ 新版工控新增：20（查询外部码表回复）
        $stdLengths = [10, 12, 14, 16, 20];

        foreach ($stdLengths as $cmdLen) {
            if ($len > $cmdLen) {
                $possibleMain = substr($msg, 0, $cmdLen);
                $possibleExt = substr($msg, $cmdLen);

                if (preg_match('/^b[57]/i', $possibleExt) && $this->validateChecksumS1S2($possibleMain)) {
                    return [$possibleMain, $possibleExt];
                }
            }
        }

        // 短格式查询回复（46ea/46eb/46ec/46ed）无独立S1S2，整体校验由外部数据末尾的S1S2承担
        $shortQueryReplies = ['46ea', '46eb', '46ec', '46ed'];
        if ($len >= 26 && in_array(strtolower(substr($msg, 0, 4)), $shortQueryReplies)) {
            $possibleExt = substr($msg, 8);
            if (preg_match('/^b[57]/i', $possibleExt)) {
                return [substr($msg, 0, 8), $possibleExt];
            }
        }

        return [$msg, ''];
    }

    /**
     * 验证分机号匹配
     */
    private function validateExtensionNumber(string $mainCmd): void
    {
        $receivedExtension = substr($mainCmd, 0, 2);
        if ($receivedExtension !== $this->extensionNumber) {
            MachineLogger::warning($this->machine->toArray(), 'message_parse', '收到不匹配的分機號訊息 預期分機號=' . $this->extensionNumber . ' 收到分機號=' . $receivedExtension, $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
        }
    }

    /**
     * 处理外部按钮开洗分数据（B5/B7指令）
     *
     * ⚠️ 注意：B5/B7 是操作次数，不是金额！
     *
     * @param string $data 附加数据（可能包含B5和/或B7指令）
     */
    private function handleExternalButtonData(string $data): void
    {
        // ✅ P0-2修复：使用分布式锁防止并发读取-计算-更新的竞态条件
        $lockKey = "external_button_parse_{$this->machine->id}";
        $lock =  Locker::lock($lockKey, 10);
        $lockAcquired = false;  // ✅ P2-9修复：标记锁是否成功获取

        try {
            if (!$lock->acquire()) {
                MachineLogger::warning($this->machine->toArray(), 'external_button', '[小松鋼珠線下-外部按鈕] 取得解析鎖失敗，跳過本次處理', $this->getMachineCache(), MachineLogger::DIR_EVENT);
                return;
            }
            $lockAcquired = true;  // ✅ 标记已成功获取锁

            $offset = 0;
            $len = strlen($data);
            $now = time();

            while ($offset < $len) {
                $cmd = substr($data, $offset, 2);

                if ($cmd == 'b5' && ($len - $offset) >= 18 && substr($data, $offset + 6, 2) == 'b7') {
                    // B5+B7 合包：心跳46前缀丢失导致，跳过S1/S2直接解析两个计数器
                    $b5Count = hexdec(substr($data, $offset + 2, 2)) * 100 + hexdec(substr($data, $offset + 4, 2));
                    $b7Count = hexdec(substr($data, $offset + 8, 2)) * 10000
                        + hexdec(substr($data, $offset + 10, 2)) * 100
                        + hexdec(substr($data, $offset + 12, 2));

                    MachineLogger::warning($this->machine->toArray(), 'b5_protocol', '[小松鋼珠線下-B5B7合包] 收到B5+B7合包（心跳訊號前缀丟失），跳過S1/S2 開分=' . $b5Count . ' 洗分=' . $b7Count, $this->getMachineCache(), MachineLogger::DIR_RESPONSE, $data);

                    if ($b5Count <= 9999) {
                        $oldCount = $this->external_open_count ?? 0;
                        $result = $this->processCounterChange('open', $oldCount, $b5Count, $now);
                        if ($result['should_update']) {
                            $this->external_open_count = $b5Count;
                        }
                    }

                    if ($b7Count <= 999999) {
                        $oldCount = $this->external_wash_count ?? 0;
                        $result = $this->processCounterChange('wash', $oldCount, $b7Count, $now);
                        if ($result['should_update']) {
                            $this->external_wash_count = $b7Count;
                        }
                    }

                    $offset += 18;
                } elseif ($cmd == 'b5' && ($len - $offset) >= 10) {
                    // B5 xx xx S1 S2: 外部按钮开分次数（10字符）
                    // ⚠️ count 是次数，不是金额
                    $b5Data = substr($data, $offset, 10);

                    // ✅ P0-11修复：校验B5的S1/S2
                    $s1 = substr($b5Data, -4, 2);
                    $s2 = substr($b5Data, -2, 2);
                    $b5Content = substr($b5Data, 0, -4);

                    $calculatedS1 = self::calculateS1($b5Content);
                    if ($s1 != $calculatedS1) {
                        MachineLogger::error($this->machine->toArray(), 'b5_protocol', '[小松鋼珠線下-B5協議] S1校驗失敗 預期=' . $calculatedS1 . ' 實際=' . $s1, $this->getMachineCache(), MachineLogger::DIR_RESPONSE, $data);
                        $offset += 10;
                        continue;
                    }

                    $calculatedS2 = self::calculateS2($b5Content, $calculatedS1);
                    if ($s2 != $calculatedS2) {
                        MachineLogger::error($this->machine->toArray(), 'b5_protocol', '[小松鋼珠線下-B5協議] S2校驗失敗 預期=' . $calculatedS2 . ' 實際=' . $s2, $this->getMachineCache(), MachineLogger::DIR_RESPONSE, $data);
                        $offset += 10;
                        continue;
                    }

                    $newCount = hexdec(substr($b5Data, 2, 2)) * 100 + hexdec(substr($b5Data, 4, 2));

                    // ✅ P2-5修复：检测计数器溢出（B5最大9999）
                    if ($newCount > 9999) {
                        MachineLogger::error($this->machine->toArray(), 'b5_protocol', '[小松鋼珠線下-B5協議] 計數器溢出，資料異常 計數值=' . $newCount, $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                        $offset += 10;
                        continue;
                    }

                    $oldCount = $this->external_open_count ?? 0;

                    // ✅ 处理计数器变化
                    $result = $this->processCounterChange('open', $oldCount, $newCount, $now);

                    if ($result['should_update']) {
                        $this->external_open_count = $newCount;
                    }

                    $offset += 10;
                } elseif ($cmd == 'b7' && ($len - $offset) >= 12) {
                    // B7 xx xx xx S1 S2: 外部按钮洗分次数（实际可能是12或14字符）
                    // ⚠️ count 是次数，不是金额
                    $availableLen = min(14, $len - $offset);
                    $b7Data = substr($data, $offset, $availableLen);

                    if ($availableLen >= 12) {
                        // ✅ P0-11修复：校验B7的S1/S2
                        $s1 = substr($b7Data, -4, 2);
                        $s2 = substr($b7Data, -2, 2);
                        $b7Content = substr($b7Data, 0, -4);

                        $calculatedS1 = self::calculateS1($b7Content);
                        if ($s1 != $calculatedS1) {
                            $offset += $availableLen;
                            continue;
                        }

                        $calculatedS2 = self::calculateS2($b7Content, $calculatedS1);
                        if ($s2 != $calculatedS2) {
                            $offset += $availableLen;
                            continue;
                        }

                        $newCount = hexdec(substr($b7Data, 2, 2)) * 10000
                            + hexdec(substr($b7Data, 4, 2)) * 100
                            + hexdec(substr($b7Data, 6, 2));

                        // ✅ P2-5修复：检测计数器溢出（B7最大999999）
                        if ($newCount > 999999) {
                            $offset += $availableLen;
                            continue;
                        }

                        $oldCount = $this->external_wash_count ?? 0;

                        // ✅ 处理计数器变化
                        $result = $this->processCounterChange('wash', $oldCount, $newCount, $now);

                        if ($result['should_update']) {
                            $this->external_wash_count = $newCount;
                        }
                    }

                    $offset += $availableLen;
                } else {
                    // 未知指令，跳过2字符
                    MachineLogger::warning($this->machine->toArray(), 'external_button', '未知的附加指令 指令碼=' . $cmd, $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                    break;
                }
            }
        } finally {
            // ✅ P2-9修复：只有成功获取锁才释放
            if ($lockAcquired) {
                $lock->release();
            }
        }
    }

    /**
     * 处理计数器变化
     *
     * @param string $type 类型：open/wash
     * @param int $oldCount 旧计数
     * @param int $newCount 新计数
     * @param int $now 当前时间戳
     * @return array ['should_update' => bool, 'recorded' => bool, 'reason' => string]
     */
    private function processCounterChange(string $type, int $oldCount, int $newCount, int $now): array
    {
        // ========== 情况1：计数器减少 ==========
        if ($newCount < $oldCount) {
            // 检查是否刚执行过故排
            $hasRecentCheck = Cache::get('check_flag_' . $this->machine->id);

            if ($hasRecentCheck) {
                // 故排后归零，正常
                MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'counter', "[{$type}計數器] 故排後歸零 舊值={$oldCount} 新值={$newCount}", ['machine_data' => $this->getMachineCache()]);
                return ['should_update' => true, 'recorded' => false, 'reason' => '故排归零'];
            } else {
                // 异常减少，告警（可能是换卡或重启）
                MachineLogger::error($this->machine->toArray(), 'counter', "[{$type}計數器] 異常減少 舊值={$oldCount} 新值={$newCount} 減少量=" . ($oldCount - $newCount), $this->getMachineCache(), MachineLogger::DIR_EVENT);

                // 发送机台异常通知
                try {
                    sendMachineException($this->machine, Notice::TYPE_MACHINE_LOCK, 0);
                } catch (Exception $e) {
                    MachineLogger::error($this->machine->toArray(), 'machine_exception', '發送機台異常通知失敗: ' . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_EVENT);
                }

                return ['should_update' => true, 'recorded' => false, 'reason' => '异常减少'];
            }
        }

        // ========== 情况2：计数器不变 ==========
        if ($newCount == $oldCount) {
            return ['should_update' => false, 'recorded' => false, 'reason' => '无变化'];
        }

        // ========== 情况3：计数器增加 ==========
        $increment = $newCount - $oldCount;

        // ✅ P1-4修复：使用 Cache 存储去重时间，支持跨请求去重
        $cacheKey = "last_counter_update_{$this->machine->id}_{$type}";
        $lastUpdate = Cache::get($cacheKey, 0);
        if ($now - $lastUpdate < 2) {
            MachineLogger::warning($this->machine->toArray(), 'counter', "[{$type}計數器] 短時間內重複心跳，跳過 間隔(秒)=" . ($now - $lastUpdate) . " 增量={$increment}", $this->getMachineCache(), MachineLogger::DIR_EVENT);
            return ['should_update' => false, 'recorded' => false, 'reason' => '重复心跳'];
        }

        // 异常增量检查（单次心跳增量不应超过20）
        if ($increment > 20) {
            MachineLogger::warning($this->machine->toArray(), 'counter', "[{$type}計數器] 單次增量異常 增量={$increment} 舊值={$oldCount} 新值={$newCount}", $this->getMachineCache(), MachineLogger::DIR_EVENT);
            // 仍然记录，但记录警告
        }

        // ✅ P0-6修复：记录操作（捕获异常，防止 Redis-数据库不一致）
        try {
            $this->recordExternalButtonOperation($type, $increment);
            $recorded = true;
            $reason = '正常增量';

            // ✅ P1-4修复：只有数据库记录成功才更新去重时间（5秒有效期）
            Cache::set($cacheKey, $now, 5);

        } catch (Exception $e) {
            MachineLogger::error($this->machine->toArray(), 'counter', "[{$type}計數器] 資料庫記錄失敗，不更新Redis 增量={$increment}: " . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_EVENT);
            $recorded = false;
            $reason = '数据库记录失败';
        }

        return [
            'should_update' => $recorded,  // ✅ 只有数据库成功才允许更新 Redis
            'recorded' => $recorded,
            'reason' => $reason
        ];
    }

    /**
     * 记录外部按钮开洗分操作
     *
     * ⚠️ P1-7修复：移除内层锁（外层 handleExternalButtonData 已有锁保护）
     *
     * @param string $type 类型：open=开分, wash=洗分
     * @param int $times 次数（每次固定100分）
     * @throws Exception 数据库操作失败时抛出异常
     */
    private function recordExternalButtonOperation(string $type, int $times): void
    {
        if ($times <= 0) {
            return;
        }

        // 每次固定100分（机台分数）
        $machinePointPerTime = 100;
        $totalMachinePoint = $machinePointPerTime * $times;

        // 根据机台比值转换成玩家钱包分数
        // 公式：walletAmount = machinePoint / odds_y * odds_x
        if (!$this->machine->odds_y || $this->machine->odds_y <= 0) {
            MachineLogger::error($this->machine->toArray(), 'external_button', '[小松鋼珠線下-外部按鈕] 機台賠率Y無效，無法記錄 賠率Y=' . $this->machine->odds_y, $this->getMachineCache(), MachineLogger::DIR_EVENT);
            throw new Exception("機台 {$this->machine->code} 的 odds_y 無效");
        }

        $walletAmount = floor($totalMachinePoint / $this->machine->odds_y * $this->machine->odds_x);

        // 获取当前游戏玩家（可能为空）
        $gamingUserId = $this->gaming_user_id ?? 0;
        $player = null;

        if ($gamingUserId > 0) {
            $player = Player::with(['recommend_promoter', 'recommend_promoter.national_promoter'])
                ->find($gamingUserId);
        }

        // ✅ 创建 PlayerGameLog（带事务保护）
        // ⚠️ P0-6修复：如果失败会抛出异常，不再吞掉
        $this->createExternalButtonGameLog($type, $totalMachinePoint, $walletAmount, $player);

        MachineLogger::playerEvent(
            $this->machine->toArray(),
            $player ? ['id' => $player->id, 'uuid' => $player->uuid ?? ''] : ['id' => 0, 'uuid' => ''],
            $type === 'open' ? MachineLogger::ACTION_OPEN : MachineLogger::ACTION_WASH,
            "[小松鋼珠線下-外部按鈕]{$type} 次數={$times} 機台分數={$totalMachinePoint} 錢包金額={$walletAmount}",
            $this->getMachineCache()
        );
    }

    /**
     * 创建外部按钮游戏日志（带事务保护）
     *
     * @param string $type 类型：open=开分, wash=洗分
     * @param int $machinePoint 机台分数
     * @param float $walletAmount 钱包金额
     * @param Player|null $player 玩家（可能为空）
     * @throws Exception
     */
    private function createExternalButtonGameLog(string $type, int $machinePoint, float $walletAmount, ?Player $player): void
    {
        // ✅ 使用事务保护
        \support\Db::beginTransaction();

        try {
            $playerGameLog = new \app\model\PlayerGameLog();

            // 玩家信息（可能为0）
            $playerGameLog->player_id = $player->id ?? 0;
            $playerGameLog->parent_player_id = $player->recommend_id ?? 0;

            // 渠道ID和门店ID：有玩家时从player获取，无玩家时从ChannelMachine获取
            if ($player) {
                // 有玩家：从玩家获取
                $playerGameLog->department_id = $player->department_id;
                $playerGameLog->store_id = $player->store_admin_id;
                $playerGameLog->store_agent_id = $player->agent_admin_id;
            } else {
                // 无玩家：从机台绑定获取
                $channelMachine = \app\model\ChannelMachine::where('machine_id', $this->machine->id)->first();
                if ($channelMachine) {
                    $playerGameLog->department_id = $channelMachine->department_id;
                    $playerGameLog->store_id = $channelMachine->store_admin_id;

                    // 门店代理ID：从门店的上级获取
                    if ($channelMachine->store_admin_id) {
                        $storeAdmin = AdminUser::find($channelMachine->store_admin_id);
                        $playerGameLog->store_agent_id = $storeAdmin->parent_admin_id ?? null;
                    }
                }
            }

            // 玩家代理信息
            $playerGameLog->agent_player_id = $player->recommend_promoter?->recommend_id ?? 0;

            // 机台信息
            $playerGameLog->game_id = $this->machine->machineCategory?->game_id ?? 0;
            $playerGameLog->machine_id = $this->machine->id;
            $playerGameLog->type = $this->machine->type;
            $playerGameLog->odds = $this->machine->odds_x . ':' . $this->machine->odds_y;
            $playerGameLog->control_open_point = $this->machine->control_open_point ?? 0;

            // 操作类型和分数
            if ($type === 'open') {
                $playerGameLog->action = \app\model\PlayerGameLog::ACTION_OPEN;
                $playerGameLog->open_point = $machinePoint;
                $playerGameLog->wash_point = 0;
            } else {
                $playerGameLog->action = \app\model\PlayerGameLog::ACTION_DOWN;
                $playerGameLog->open_point = 0;
                $playerGameLog->wash_point = $machinePoint;
            }

            // 金额信息（✅ 如果有玩家，读取实际余额）
            $playerGameLog->gift_point = 0;
            $playerGameLog->game_amount = $walletAmount;

            if ($player) {
                try {
                    $currentBalance = \app\service\WalletService::getBalance($player->id);
                    $playerGameLog->before_game_amount = $currentBalance;
                    $playerGameLog->after_game_amount = $currentBalance; // 外部按钮不扣款，余额不变
                } catch (Exception $e) {
                    MachineLogger::warning($this->machine->toArray(), 'external_button', '[小松鋼珠線下-外部按鈕] 取得玩家餘額失敗，使用0: ' . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_EVENT);
                    $playerGameLog->before_game_amount = 0;
                    $playerGameLog->after_game_amount = 0;
                }
            } else {
                $playerGameLog->before_game_amount = 0;
                $playerGameLog->after_game_amount = 0;
            }

            $playerGameLog->machine_amount = 0;

            // ⚠️ 关键：标记为外部按钮来源
            $playerGameLog->source_type = \app\model\PlayerGameLog::SOURCE_TYPE_OFFLINE_BUTTON;

            // 游戏记录ID（尝试关联，可能为null）
            $gameRecordId = $this->getOrCreateGameRecordId($player);

            // ✅ P0-20修复：game_record_id 可能为 null（无玩家时），设置为 0
            // 数据库 game_record_id 字段不允许 NULL，0 表示无关联游戏记录
            $playerGameLog->game_record_id = ($gameRecordId !== null) ? $gameRecordId : 0;

            // 管理员信息（外部按钮无管理员）
            $playerGameLog->user_id = 0;
            $playerGameLog->user_name = '';
            $playerGameLog->is_system = 0;
            $playerGameLog->is_test = $player->is_test ?? 0;

            $playerGameLog->save();

            // ✅ 更新 PlayerGameRecord：累加金额并标记（使用行锁防止并发丢失数据）
            if ($gameRecordId > 0) {
                // ⚠️ P0-8修复：使用 lockForUpdate 并检查 status，防止更新到已结束的游戏记录
                $gameRecord = \app\model\PlayerGameRecord::query()
                    ->where('id', $gameRecordId)
                    ->where('status', \app\model\PlayerGameRecord::STATUS_START)  // ✅ 必须再次检查状态
                    ->lockForUpdate()  // SELECT ... FOR UPDATE
                    ->first();

                if ($gameRecord) {
                    // 累加机台分数和钱包金额
                    if ($type === 'open') {
                        $gameRecord->open_point = bcadd($gameRecord->open_point, $machinePoint, 2);
                        $gameRecord->open_amount = bcadd($gameRecord->open_amount, $walletAmount, 2);
                    } else {
                        $gameRecord->wash_point = bcadd($gameRecord->wash_point, $machinePoint, 2);
                        $gameRecord->wash_amount = bcadd($gameRecord->wash_amount, $walletAmount, 2);
                    }

                    // 标记包含实体按键操作
                    $gameRecord->has_external_button = 1;

                    // ⚠️ 注意：外部按钮不改变钱包余额，所以 after_game_amount 不更新
                    // 实际钱包余额在玩家通过系统开洗分时才变化

                    $gameRecord->save();

                    MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'game_record', '[小松鋼珠線下-外部按鈕] 更新遊戲記錄 記錄ID=' . $gameRecordId . ' 類型=' . $type, ['machine_data' => $this->getMachineCache()]);
                } else {
                    // ✅ P0-8修复：游戏记录已结束或不存在，不累加（只记录日志）
                    MachineLogger::warning($this->machine->toArray(), 'game_record', '[小松鋼珠線下-外部按鈕] 遊戲記錄已結束或不存在，跳過更新 記錄ID=' . $gameRecordId, $this->getMachineCache(), MachineLogger::DIR_EVENT);
                }
            }

            \support\Db::commit();

            MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'game_log', '[小松鋼珠線下-外部按鈕] 建立遊戲日誌 類型=' . $type . ' 日誌ID=' . $playerGameLog->id, ['machine_data' => $this->getMachineCache()]);

        } catch (Exception $e) {
            \support\Db::rollBack();
            MachineLogger::error($this->machine->toArray(), 'game_log', '[小松鋼珠線下-外部按鈕] 建立遊戲日誌失敗: ' . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_EVENT);
            throw $e; // ✅ 抛出异常，让上层处理
        }
    }

    /**
     * 获取或创建游戏记录ID
     *
     * @param Player|null $player
     * @return int|null
     */
    private function getOrCreateGameRecordId(?Player $player): ?int
    {
        if (!$player) {
            return null; // 无玩家时返回null
        }

        try {
            // 查找当前玩家在该机台的进行中游戏记录
            $gameRecord = \app\model\PlayerGameRecord::query()
                ->where('machine_id', $this->machine->id)
                ->where('player_id', $player->id)
                ->where('status', \app\model\PlayerGameRecord::STATUS_START)
                ->orderBy('created_at', 'desc')
                ->first();

            if ($gameRecord) {
                // ✅ 直接返回ID，更新操作在 createExternalButtonGameLog() 中统一处理
                return $gameRecord->id;
            }

            // ⚠️ 没有进行中的记录，不自动创建（外部按钮操作不应该创建新游戏记录）
            return null;

        } catch (Exception $e) {
            MachineLogger::error($this->machine->toArray(), 'game_record', '[小松鋼珠線下-外部按鈕] 取得遊戲記錄失敗: ' . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_EVENT);
            return null;
        }
    }

    /**
     * 处理心跳数据（支持36字符标准心跳和14字符短心跳）
     *
     * ✅ P0-18修复：支持14字符短心跳（仅在线检测，不解析详细数据）
     * @throws Exception
     */
    /**
     * 处理心跳消息（主方法，协调各子流程）
     */
    private function handleHeartbeat(string $msg, int $gamingUserId, int $orgRewardStatus, int $orgWinNumber, float $orgTurn): bool
    {
        $len = strlen($msg);

        // 短心跳处理
        if ($len < 36) {
            return $this->handleShortHeartbeat($msg, $len, $gamingUserId);
        }

        // 验证机台健康状态
        $this->validateMachineHealthStatus($msg, $gamingUserId);

        // 解析心跳并更新机台状态
        $state = $this->parseAndUpdateMachineState($msg, $gamingUserId, $orgTurn, $orgWinNumber);

        // 处理开奖开始
        $this->handleLotteryStart($state['nowRewardStatus'], $orgRewardStatus, $gamingUserId);

        // win_number异常检测
        if ($this->checkWinNumberAnomaly($orgWinNumber, $state['nowWinNumber'], $state['nowRewardStatus'], $orgRewardStatus)) {
            return true;
        }

        // 处理开奖结束
        $this->handleLotteryEnd($state['nowRewardStatus'], $orgRewardStatus, $state['nowScore'], $gamingUserId);

        // 处理转数变化（累加player_win_number、投递打码量）
        $this->processTurnChange($state['nowRewardStatus'], $gamingUserId, $state['nowTurn'], $orgTurn, $state['nowWinNumber'], $orgWinNumber);

        // 转数为0时清理礼物缓存（需传入 orgTurn 以区分"刚打完"与"还没开始打"）
        $this->cleanupGiftCacheIfNeeded($state['nowTurn'], $orgTurn, $gamingUserId);

        // 推送机台状态到前端
        $this->sendMachineNowStatusMessage($this->machine->id);
        return true;
    }

    /**
     * 处理短心跳（14字符）：仅维持在线状态
     */
    private function handleShortHeartbeat(string $msg, int $len, int $gamingUserId): bool
    {
        MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_RESPONSE, 'heartbeat', '[小松鋼珠線下-心跳] 收到短心跳，跳過詳細解析 長度=' . $len, ['machine_data' => $this->getMachineCache()]);

        // 短心跳只维持在线状态，不更新详细数据
        // 详细数据从Redis缓存读取（保持上次标准心跳的状态）
        return true;
    }

    /**
     * 验证机台健康状态（检查第18-19字节）
     *
     * 心跳格式：46 C0 ... DA 00 00 00 ...
     *          （字节18-19）
     * DA = 正常
     * DB = 故障1
     * DC = 故障2/机台故障
     */
    private function validateMachineHealthStatus(string $msg, int $gamingUserId): void
    {
        $healthCode = strtolower(substr($msg, 18, 2));

        if ($healthCode == 'da') {
            // ✅ 正常状态：清除故障锁定
            if ($this->has_lock == 1) {
                MachineLogger::warning($this->machine->toArray(), 'machine_health', '[小松鋼珠線下-機台健康] 故障已恢復', $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
            }
            $this->has_lock = 0;
        } elseif ($healthCode == 'db' || $healthCode == 'dc') {
            // ⚠️ 故障状态：设置故障锁定
            $faultType = $healthCode == 'db' ? '故障1' : '机台故障';

            if ($this->has_lock != 1) {
                MachineLogger::error($this->machine->toArray(), 'machine_health', '[小松鋼珠線下-機台健康] 檢測到故障', $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
            }

            $this->has_lock = 1;
            sendMachineException($this->machine, Notice::TYPE_MACHINE_LOCK, $gamingUserId);
            throw new Exception('機台故障: ' . $faultType);
        } else {
            // ⚠️ 未知状态码
            MachineLogger::warning($this->machine->toArray(), 'machine_health', '[小松鋼珠線下-機台健康] 未知健康狀態碼 健康碼=' . $healthCode, $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
        }
    }

    /**
     * 解析心跳数据并更新机台状态
     *
     * @return array 包含nowPoint, nowRatio, nowWinNumber, nowScore, nowTurn, nowAuto, nowRewardStatus
     */
    private function parseAndUpdateMachineState(string $msg, int $gamingUserId, float $orgTurn, int $orgWinNumber): array
    {
        // 解析心跳数据
        [$nowPoint, $nowRatio, $nowWinNumber, $nowScore, $nowTurn] = self::parseHeartbeat($msg);
        $nowAuto = (substr($msg, 2, 2) == 'c6') ? 1 : 0;
        $nowRewardStatus = (substr($msg, 10, 2) == 'd5') ? 1 : 0; // D5=开奖中

        // 更新Redis状态
        $this->point = $nowPoint;
        $this->auto = $nowAuto;
        $this->win_number = $nowWinNumber;
        $this->score = $nowScore;
        $this->turn = $nowTurn;
        $this->reward_status = $nowRewardStatus;
        $this->now_turn = $nowWinNumber;
        $this->ratio = $nowRatio;

        // 记录机台实时状态日志（放在 Redis 更新后，getMachineCache() 才能读到本次心跳的新值）
        $this->logMachineStatus($gamingUserId, $nowAuto, $nowRewardStatus, $nowPoint, $nowScore, $nowTurn, $nowWinNumber, $nowRatio, $orgTurn, $orgWinNumber, $msg);

        // 开奖中持续刷新活动时间，防止机台因闲置进入保留状态导致保留时间被扣除
        // processTurnChange 在开奖中会 return，不会更新 last_play_time，
        // 此处由心跳驱动持续保持机台活跃，与 Jackpot.php 通过 win_number 变化更新的机制等价
        if ($nowRewardStatus == 1 && !empty($gamingUserId)) {
            $this->last_play_time = time();
        }

        // 开奖中途帧会携带非零 score，但结束帧（nowRewardStatus=0）的 score 为 0。
        // 把开奖期间最后一个非零 score 存入 lottery_score，供 handleLotteryEnd 使用。
        if ($nowRewardStatus == 1 && $nowScore > 0) {
            $this->lottery_score = $nowScore;
        }

        // 设置查询指令的actionVersion（心跳包含所有查询数据）
        $this->setActionVersion(self::MACHINE_POINT);
        $this->setActionVersion(self::MACHINE_SCORE);
        $this->setActionVersion(self::MACHINE_TURN);
        $this->setActionVersion(self::WIN_NUMBER);

        // ✅ 同时设置心跳版本号（单向指令需要检测心跳更新）
        $this->setActionVersion(self::GET_MACHINE_POINT);
        $this->setActionVersion(self::AUTO_MACHINE_POINT);

        return compact('nowPoint', 'nowRatio', 'nowWinNumber', 'nowScore', 'nowTurn', 'nowAuto', 'nowRewardStatus');
    }

    /**
     * 记录机台实时状态日志
     */
    private function logMachineStatus(int $gamingUserId, int $nowAuto, int $nowRewardStatus, $nowPoint, $nowScore, $nowTurn, $nowWinNumber, $nowRatio, float $orgTurn, int $orgWinNumber, string $msg): void
    {
        MachineLogger::heartbeat($this->machine->toArray(), $this->getMachineCache());
        MachineLogger::log(
            $this->machine->toArray(),
            MachineLogger::SOURCE_SYSTEM,
            MachineLogger::STATUS_NORMAL,
            MachineLogger::DIR_RESPONSE,
            'heartbeat',
            '[小松鋼珠線下-心跳] 分=' . $nowPoint . ' 得分=' . $nowScore . ' 轉數=' . $nowTurn . ' 中洞=' . $nowWinNumber . ' 扣趴=' . $nowRatio . ' 開獎=' . $nowRewardStatus . ' 自動=' . $nowAuto . ' 玩家=' . $gamingUserId,
            ['machine_data' => $this->getMachineCache()]
        );
    }

    /**
     * 处理开奖开始
     */
    private function handleLotteryStart(int $nowRewardStatus, int $orgRewardStatus, int $gamingUserId): void
    {
        if ($nowRewardStatus == 1 && $orgRewardStatus == 0) {
            $this->lottery_score = 0; // 新一轮开奖开始，清除上轮残留（双保险）
            $machineLotteryRecord = new MachineLotteryRecord();
            $machineLotteryRecord->machine_id = $this->machine->id;
            $machineLotteryRecord->player_id = $gamingUserId;
            $machineLotteryRecord->department_id = $this->machine->gamingPlayer->department_id ?? 0;
            $machineLotteryRecord->draw_bet = $this->win_number;
            $machineLotteryRecord->use_turn = $this->now_turn;
            $machineLotteryRecord->odds_x = $this->machine->odds_x ?? 1;
            $machineLotteryRecord->odds_y = $this->machine->odds_y ?? 1;
            $machineLotteryRecord->save();
            $this->lottery_record_id = $machineLotteryRecord->id;
        }
    }

    /**
     * 检测win_number异常（累积转数不应该减少）
     *
     * @return bool true表示检测到异常，已处理完毕，终止后续流程
     */
    private function checkWinNumberAnomaly(int $orgWinNumber, int $nowWinNumber, int $nowRewardStatus, int $orgRewardStatus): bool
    {
        if ($orgWinNumber > 0 && $orgWinNumber > $nowWinNumber &&
            $nowRewardStatus == 0 && $orgRewardStatus == 0) {
            MachineLogger::error($this->machine->toArray(), 'win_number_anomaly', "累積轉數異常減少 舊值={$orgWinNumber} 新值={$nowWinNumber}", $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
            sendMachineException($this->machine, Notice::TYPE_MACHINE_WIN_NUMBER);
            $this->win_number = $nowWinNumber;
            return true;
        }
        return false;
    }

    /**
     * 处理开奖结束
     */
    private function handleLotteryEnd(int $nowRewardStatus, int $orgRewardStatus, $nowScore, int $gamingUserId): void
    {
        if ($nowRewardStatus == 0 && $orgRewardStatus == 1) {
            // 彩金检查、积分通知等非核心操作隔离在独立 try-catch 中，
            // 任何失败都不能阻止后续的下珠指令。
            try {
                // 结束帧的 nowScore 通常为 0（硬件不在结束帧重复发得分）。
                // 用开奖过程中累积的 lottery_score 兜底，确保彩金检查使用真实得分。
                $lotteryScore = ($nowScore > 0) ? $nowScore : (int)($this->lottery_score ?? 0);
                $this->lottery_score = 0; // 本轮使用完毕，重置防止下轮污染（先重置再记日志，避免异常导致残留）
                // 记录结束帧原始数据，用于确认硬件实际发来的 score 值
                MachineLogger::receiveResponse($this->machine->toArray(), 'lottery_end_score', '開獎結束幀得分原始數據 nowScore=' . $nowScore . ' lotteryScore=' . $lotteryScore, $this->getMachineCache());

                // 触发彩池抽奖（防重：machine_id + 5s NX，挡住同一局的状态抖动重复触发）
                if (!empty($this->machine->gamingPlayer)) {
                    $dedupKey = 'fixed_lottery_reward_dedup:' . $this->machine->id;
                    $canRun = \support\Redis::connection()->client()->set($dedupKey, 1, ['NX', 'EX' => 5]);
                    if ($canRun) {
                        (new LotteryServices())
                            ->setMachine($this->machine)
                            ->setPlayer($this->machine->gamingPlayer)
                            ->fixedPotCheckLottery($lotteryScore);
                    }
                }

                // 线下版钢珠机不参与机台活动，不发送 play-activity 队列
                // 但保留钢珠报喜功能（广播功能，非活动）
                if ($lotteryScore > 0) {
                    // 钢珠报喜：检测珠数是否达到阈值并广播
                    \app\service\SteelBallBroadcastService::checkAndBroadcast($this->machine, $lotteryScore);

                    // 钢珠下珠赠送积分（由 gk_admin 消费者根据门店开关决定是否发放）
                    \Webman\RedisQueue\Client::send('steel-ball-points-gift', [
                        'player_id'      => $gamingUserId,
                        'machine_id'     => $this->machine->id,
                        'department_id'  => $this->machine->department_id,
                        'store_admin_id' => $this->machine->gamingPlayer?->store_admin_id ?? 0,
                        'score'          => $lotteryScore,
                    ]);
                }

                // 记录开奖结果得分
                MachineLotteryRecord::query()
                    ->where('id', $this->lottery_record_id)
                    ->whereNull('lottery_win')
                    ->first()
                    ?->update(['lottery_win' => $lotteryScore]);
                $this->lottery_record_id = 0;

                // 通知前端开奖结束
                sendSocketMessage('group-' . $this->machine->id, [
                    'msg_type' => 'machine_reward_end',
                    'machine_id' => $this->machine->id,
                    'machine_code' => $this->machine->code,
                    'gaming_user_id' => $gamingUserId,
                ]);
            } catch (\Throwable $e) {
                MachineLogger::error(
                    $this->machine->toArray(),
                    'reward_post_process',
                    '开奖后处理异常（下珠不受影响）: ' . $e->getMessage(),
                    $this->getMachineCache(),
                    MachineLogger::DIR_EVENT
                );
            }

            // 下珠指令：独立执行，确保无论上方流程是否出错都能触发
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

    /**
     * 异步发送 SCORE_TO_POINT 指令（Timer 确认回复，避免在 onMessage 中阻塞事件循环）
     */
    private function sendScoreToPointAsync(int $gamingUserId, int $attempts = 0): void
    {
        $maxRetries = 5;
        $uid = $this->machine->domain . ':' . $this->machine->port;

        if (!Gateway::isUidOnline($uid)) {
            MachineLogger::error($this->machine->toArray(), 'score_to_point', '機台離線，跳過得分轉分數', $this->getMachineCache(), MachineLogger::DIR_COMMAND);
            return;
        }

        $sentVersion = $this->setActionVersion(self::SCORE_TO_POINT);
        Gateway::sendToUid($uid, hex2bin($this->createCmd(self::SCORE_TO_POINT)));

        MachineLogger::sendCommand($this->machine->toArray(), 'score_to_point', '得分轉分數 異步發送 第' . ($attempts + 1) . '次', $this->getMachineCache());

        $machineId = $this->machine->id;
        // 间隔递增：1s→2s→3s，第4次起固定3s，给机台更多响应时间
        $delay = min($attempts + 1, 3);

        Timer::add($delay, function () use ($machineId, $gamingUserId, $attempts, $maxRetries, $sentVersion) {
            $machine = Machine::find($machineId);
            if (!$machine) return;

            $svc = new static($machine);
            $currentVersion = $svc->getActionVersion(self::SCORE_TO_POINT);

            if ($currentVersion > $sentVersion) {
                MachineLogger::receiveResponse($svc->machine->toArray(), 'score_to_point', '得分轉分數 確認成功 第' . ($attempts + 1) . '次', $svc->getMachineCache());
                return;
            }

            $newAttempts = $attempts + 1;
            if ($newAttempts >= $maxRetries) {
                MachineLogger::error($svc->machine->toArray(), 'score_to_point', '得分轉分數 重試耗盡 嘗試次數=' . $newAttempts, $svc->getMachineCache(), MachineLogger::DIR_RESPONSE);
                return;
            }

            MachineLogger::warning($svc->machine->toArray(), 'score_to_point', '得分轉分數 超時未回覆，重試 第' . $newAttempts . '次', $svc->getMachineCache(), MachineLogger::DIR_RESPONSE);
            $svc->sendScoreToPointAsync($gamingUserId, $newAttempts);
        }, null, false); // false = 只触发一次，不循环
    }

    /**
     * 处理转数变化（累加player_win_number、投递打码量统计）
     *
     * ⚠️ 重要：基于 turn（剩余转数）的减少来累加，与线上版逻辑一致
     * turn 的减少直接反映玩家实际消耗的转数，比 win_number（中洞对奖次数）更准确
     */
    private function processTurnChange(int $nowRewardStatus, int $gamingUserId, $nowTurn, float $orgTurn, int $nowWinNumber, int $orgWinNumber): void
    {
        // 开奖状态中不处理转数累加
        if ($nowRewardStatus != 0) {
            if (!empty($gamingUserId)) {
                MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'turn_change', '[小松鋼珠線下-轉數累加] 開獎狀態中，跳過累加 彩金狀態=' . $nowRewardStatus, ['machine_data' => $this->getMachineCache()]);
            }
            return;
        }

        // 没有玩家时不处理
        if (empty($gamingUserId)) {
            return;
        }

        // ✅ 监测 turn（剩余转数）的减少
        // turn 是剩余转数，玩家每次游玩都会减少，直接反映实际消耗
        $turnDelta = bcsub($nowTurn, $orgTurn, 2);

        // 检查是否刚执行过上转下转操作
        if ($this->isTurnActionFlagSet()) {
            MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'turn_change', '[小松鋼珠線下-轉數累加] 檢測到上轉/下轉操作標記，跳過本次累加 差值=' . $turnDelta, ['machine_data' => $this->getMachineCache()]);
            return;
        }

        // turn 是剩余转数，负增量说明玩家消耗了转数（正常游玩）
        // 但需要过滤大幅减少（可能是下转操作）
        if (bccomp($turnDelta, '0', 2) < 0 && bccomp($turnDelta, '-10', 2) >= 0) {
            // 负增量在 -10 到 0 之间，且无上转下转标记，说明是正常游玩消耗
            $consumed = abs($turnDelta);  // 消耗的转数（绝对值）
            $this->handleTurnConsumption($consumed, $gamingUserId);

            MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'turn_change', '[小松鋼珠線下-轉數累加] 轉數減少，累加打碼量 差值=' . $turnDelta . ' 消耗=' . $consumed, ['machine_data' => $this->getMachineCache()]);
        } else if (bccomp($turnDelta, '-10', 2) < 0) {
            // turn 大幅减少：可能是下转操作
            MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'turn_change', '[小松鋼珠線下-轉數累加] 轉數大幅減少，可能是下轉操作，不累加 差值=' . $turnDelta, ['machine_data' => $this->getMachineCache()]);
        } else if (bccomp($turnDelta, '0', 2) > 0) {
            // turn 增加：可能是上转操作
        }

        // 累加彩池：win_number 增加时投递 lottery-machine 队列（对齐 SongJackpot 在线版）
        if ($nowWinNumber > $orgWinNumber) {
            Client::send('lottery-machine', [
                'num' => $nowWinNumber,
                'last_num' => $orgWinNumber,
                'machine_id' => $this->machine->id,
                'player_id' => $gamingUserId,
            ]);
        }
    }

    /**
     * 检查是否设置了上转/下转操作标记
     */
    private function isTurnActionFlagSet(): bool
    {
        return (bool)Cache::get('turn_action_flag_' . $this->machine->id);
    }

    /**
     * 处理转数消耗（累加player_win_number、投递打码量）
     */
    private function handleTurnConsumption(float $consumed, int $gamingUserId): void
    {
        // 累加到 player_win_number
        $playerNumber = $this->player_win_number ?? 0;
        $this->player_win_number = bcadd($playerNumber, $consumed, 2);

        // 更新最后游玩时间
        $this->last_play_time = time();

        // 投递保留状态队列：累加保留时间 + 若在保留中则解除
        if (!empty($gamingUserId)) {
            Client::send('play-keep-machine', [
                'change_amount' => $consumed,
                'machine_id' => $this->machine->id,
                'machine_cache_key' => sprintf('machine:domain:%s:port:%s:type:%s',
                    $this->machine->domain, $this->machine->port, $this->machine->type
                ),
                'player_id' => $gamingUserId,
                'gaming_user_id' => $gamingUserId,
                'keep_seconds' => $this->keep_seconds,
                'keeping' => $this->keeping,
            ]);
        }

        // 投递打码量统计
        $this->sendBetStatistics($consumed, $gamingUserId);
    }

    /**
     * 投递打码量统计
     */
    private function sendBetStatistics(float $consumed, int $gamingUserId): void
    {
        $cateId = $this->machine->cate_id;
        $turnUsedPointCacheKey = "machine_category:{$cateId}:turn_used_point";
        $turnUsedPoint = \support\Cache::get($turnUsedPointCacheKey);

        if ($turnUsedPoint === null) {
            $turnUsedPoint = \app\model\MachineCategory::query()
                ->where('id', $cateId)
                ->value('turn_used_point') ?? 0;
            \support\Cache::set($turnUsedPointCacheKey, $turnUsedPoint, 3600);
        }

        $betAmount = bcmul($consumed, $turnUsedPoint, 2);

        if (bccomp($betAmount, '0', 2) > 0) {
            Log::channel('bet_statistics')->info('[小松鋼珠線下-下注統計] SongOfflineJackpot 投递打码量', [
                'machine_id' => $this->machine->id,
                'player_id' => $gamingUserId,
                'consumed_turn' => $consumed,
                'turn_used_point' => $turnUsedPoint,
                'bet_amount' => floatval($betAmount),
            ]);

            Client::send('bet-statistics', [
                'player_id' => $gamingUserId,
                'stat_type' => 'machine',
                'bet_amount' => floatval($betAmount),
                'source' => 'song_offline_jackpot',
                'machine_id' => $this->machine->id,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            PlayerPointsQueueService::send([
                'player_id'        => $gamingUserId,
                'platform_amounts' => [0 => floatval($betAmount)],
                'source'           => 'machine',
                'created_at'       => date('Y-m-d H:i:s'),
                'batch_id'         => 'machine_' . $this->machine->id . '_' . $gamingUserId . '_' . (int)(microtime(true) * 1000),
            ]);
        }
    }

    /**
     * 转数为0时清理礼物缓存
     *
     * 必须同时满足：nowTurn == 0 且 orgTurn > 0（转数刚从正数变为0）
     * 若 orgTurn == 0 表示开分后转数还未开始变化，不能视为"打完"，否则会错误清除刚写入的 gift_cache。
     */
    private function cleanupGiftCacheIfNeeded($nowTurn, float $orgTurn, int $gamingUserId): void
    {
        if ($nowTurn <= 0 && $orgTurn > 0 && !empty($gamingUserId)) {
            $cacheKey = 'gift_cache_' . $this->machine->id . '_' . $gamingUserId;
            if (Cache::has($cacheKey)) {
                $giftCache = Cache::get($cacheKey);
                // 玩家打完转数，属正常结束，赠点无需扣回，清理缓存
                MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'gift_cache', '[小松鋼珠線下-禮物快取] 轉數打完，清理禮物快取 玩家ID=' . $gamingUserId . ' gift_point=' . ($giftCache['gift_point'] ?? 0), ['machine_data' => $this->getMachineCache()]);
                Cache::delete($cacheKey);
            }
        }
    }

    /**
     * 开分赠点后自动全部上转，并轮询心跳确认转数增加。
     * 只适用于小松钢珠线下机台（本类），调用方无需再做机型判断。
     */
    public function giftPointTurnUpAll(int $giftScore, int $playerId): void
    {
        // 主动发送 MACHINE_POINT 查询刷新分数（不依赖被动心跳）
        // OPEN_ANY_POINT 确认后机台已有分数，但 $this->point 只在心跳/MACHINE_POINT 回复时更新
        // 直接查询可立即获得 46EA 回复并写入 $this->point，无需等 1-3s 心跳
        try {
            $this->sendCmd(self::MACHINE_POINT, 0, 'player', $playerId);
        } catch (\Exception $e) {
            // 查询失败时退化为被动轮询心跳（最多 3s）
            $pollWaited = 0;
            while ($pollWaited < 3000000 && ($this->point ?? 0) < 100) {
                usleep(200000);
                $pollWaited += 200000;
            }
        }

        $turnBefore = $this->turn ?? 0;
        $this->sendCmd(self::TURN_UP_ALL, 0, 'player', $playerId);

        // 轮询等待心跳确认转数增加（MACHINE_TURN 响应异步写入 Redis）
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
     * 处理指令回复
     */
    private function handleCommandReply(string $msg, string $fun, string $fun1, int $gamingUserId): bool
    {
        switch ($fun) {
            // 确认类指令（只更新版本号）
            case self::REWARD_SWITCH:
            case self::MACHINE_OPEN:
            case self::MACHINE_CLOSE:
            case self::TURN_DOWN_ALL:
            case self::TURN_UP_ALL:
            case self::PUSH_THREE:
            case self::PUSH_ONE:
            case self::POINT_TO_TURN:
            case self::TURN_TO_POINT:
                $this->setActionVersion($fun);
                break;

            // ⚠️ 单向指令不会回复专用消息，不会进入这些 case
            // 实际处理在 sendCmd 的 executeOneWayCommand 方法中

            case self::AUTO_UP_TURN:
                $this->auto = 1;
                $this->setActionVersion($fun);
                break;

            case self::AUTO_STOP:
                $this->auto = 0;
                $this->setActionVersion($fun);
                break;

            // ✅ P0-14修复：SCORE_TO_POINT 是6位指令，需要用 $fun 匹配
            case self::SCORE_TO_POINT:
                $this->setActionVersion(self::SCORE_TO_POINT);
                break;

            default:
                return $this->handleActionReply($msg, $fun1, $gamingUserId);
        }

        return true;
    }

    /**
     * 处理动作回复（查询、上下分等）
     *
     * ✅ P0-19修复：添加详细日志
     */
    private function handleActionReply(string $msg, string $action, int $gamingUserId): bool
    {
        switch ($action) {
            // 上分回复
            case self::OPEN_ANY_POINT:
                Redis::publish($this->machine->domain . ':' . $this->machine->port, '设备返回的消息');
                $this->setActionVersion(substr($msg, 0, 6));
                break;

            // 故障码
            case self::FAULT1_MACHINE_SCORE:
            case self::FAULT_MACHINE_SCORE:
                $this->has_lock = 1;
                $faultCode = ($action == self::FAULT1_MACHINE_SCORE) ? 'FAULT1' : 'FAULT2';
            MachineLogger::error($this->machine->toArray(), 'machine_lock', "機台已鎖定-故障碼 {$faultCode}", $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                sendMachineException($this->machine, Notice::TYPE_MACHINE_LOCK, $gamingUserId);
                throw new Exception('機台故障');

            // 下分回复（三次握手）
            case self::WASH_ZERO:
                $cmd = substr($msg, 0, 6);

                // CF 回复：本次无法下分（转数处理中），不做握手，设 flag
                // washPoint 循环每 50ms 检查此 flag，检测到后立即中断并阻止重试
                if (strtolower(substr($cmd, 4, 2)) === 'cf') {
                    MachineLogger::warning($this->machine->toArray(), 'wash_cf',
                        '[小松鋼珠線下-下分回覆] 收到CF回覆，本次無法下分（轉數處理中）',
                        $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                    \support\Cache::set("wash_cf_{$this->machine->id}", true, 10);
                    break;
                }

                Redis::publish($this->machine->domain . ':' . $this->machine->port, '设备返回的消息');

                // 解析 WASH_ZERO 实际下分数：cmd(3B) + score(3B或4B) + S1S2(2B)
                // 3B 分数（msg=16chars）：hexdec(b0)*10000 + hexdec(b1)*100 + hexdec(b2)
                // 4B 分数（msg=18chars）：hexdec(b0)*1000000 + hexdec(b1)*10000 + hexdec(b2)*100 + hexdec(b3)
                $scoreHex = substr($msg, 6, strlen($msg) - 10); // 去掉 cmd(6) 和 S1S2(4)
                $scoreBytes = str_split($scoreHex, 2);
                $this->washed_point = count($scoreBytes) >= 4
                    ? hexdec($scoreBytes[0]) * 1000000 + hexdec($scoreBytes[1]) * 10000 + hexdec($scoreBytes[2]) * 100 + hexdec($scoreBytes[3])
                    : hexdec($scoreBytes[0]) * 10000 + hexdec($scoreBytes[1]) * 100 + (hexdec($scoreBytes[2] ?? '00'));

                MachineLogger::receiveResponse($this->machine->toArray(), 'wash', '收到下分回覆 實際下分=' . $this->washed_point, $this->getMachineCache());

                $this->setActionVersion($cmd);
                $s1 = substr($msg, -4, 2);
                $s2 = substr($msg, -2, 2);
                $uid = $this->machine->domain . ':' . $this->machine->port;
                Gateway::sendToUid($uid, hex2bin($cmd . $s1 . $s2));

                MachineLogger::sendCommand($this->machine->toArray(), 'wash_zero', '[小松鋼珠線下-下分回覆] 發送第二次握手', $this->getMachineCache());
                break;

            // 查询分数响应
            case self::GET_MACHINE_POINT:   // 46c0
            case self::AUTO_MACHINE_POINT:  // 46c6
                $point = self::parseScore(substr($msg, 4, 6));
                $this->point = $point;
                $this->setActionVersion(self::MACHINE_POINT);
                // ✅ 同时设置心跳版本号（单向指令需要检测）
                $this->setActionVersion($action);  // GET_MACHINE_POINT 或 AUTO_MACHINE_POINT
                break;

            // 查询得分响应
            case self::GET_MACHINE_SCORE:  // 46da
                $score = self::parseScore(substr($msg, 4, 6));
                $this->score = $score;
                $this->setActionVersion(self::MACHINE_SCORE);
                break;

            // 查询转数响应
            case self::GET_MACHINE_TURN:  // 46de
                $prevTurnDe = (float)($this->turn ?? 0);
                $turn = self::parseScore('00' . substr($msg, 4, 4));
                $this->turn = $turn;

                // ✅ 检查是否是上转/下转后的主动获取（检查标记）
                $isTurnAction = Cache::get('turn_action_flag_' . $this->machine->id);
                if ($isTurnAction) {
                    // 清除标记
                    Cache::delete('turn_action_flag_' . $this->machine->id);
                    MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_EVENT, 'turn_change', '[小松鋼珠線下-查詢轉數] 清除上轉/下轉操作標記 轉數=' . $turn, ['machine_data' => $this->getMachineCache()]);
                }

                $this->setActionVersion(self::MACHINE_TURN);
                // 查询响应也需检查转数归零，防止心跳先于此写入 orgTurn=0 导致清理不触发
                $this->cleanupGiftCacheIfNeeded($turn, $prevTurnDe, $gamingUserId);
                break;

            // 查询累积转数响应（文档：46 D0 XX xx xx，3字节数据）
            case self::GET_WIN_NUMBER:     // 46d0
            case self::REWARD_WIN_NUMBER:  // 46d5
                // ✅ 修复：查询响应是3字节（位置4-9），不是2字节
                // 文档：46 D0 XX xx xx S1 S2，数据从位置4开始，共6个字符（3字节）
                $winNumber = self::parseScore(substr($msg, 4, 6));
                $oldWinNumber = $this->win_number;
                $delta = $winNumber - $oldWinNumber;

                // 防止异常值
                if (abs($delta) > 100) {
                    MachineLogger::error($this->machine->toArray(), 'win_number_anomaly', '檢測到異常的中洞兌獎次數，拒絕更新 舊值=' . $oldWinNumber . ' 新值=' . $winNumber . ' 差值=' . $delta, $this->getMachineCache(), MachineLogger::DIR_RESPONSE, $msg);
                } else {
                    $this->win_number = $winNumber;
                }
                $this->setActionVersion(self::WIN_NUMBER);
                break;

            // ==================== 新版查询回复格式 ====================
            // ✅ 小淞线下版工控调整：查询指令回复改用专用格式

            // 查询分数响应（新版）：46 EA xx xx xx S1 S2
            case self::QUERY_REPLY_POINT:  // 46ea
                $point = self::parseScore(substr($msg, 4, 6));
                $this->point = $point;
                $this->setActionVersion(self::MACHINE_POINT);
                MachineLogger::receiveResponse($this->machine->toArray(), 'recv_point', '[小松鋼珠線下-新版查詢] 收到分數查詢回覆 分數=' . $point, $this->getMachineCache());
                break;

            // 查询得分响应（新版）：46 EB xx xx xx S1 S2
            case self::QUERY_REPLY_SCORE:  // 46eb
                $score = self::parseScore(substr($msg, 4, 6));
                $this->score = $score;
                $this->setActionVersion(self::MACHINE_SCORE);
                MachineLogger::receiveResponse($this->machine->toArray(), 'recv_score', '[小松鋼珠線下-新版查詢] 收到得分查詢回覆 得分=' . $score, $this->getMachineCache());
                break;

            // 查询转数响应（新版）：46 EC xx xx S1 S2
            case self::QUERY_REPLY_TURN:  // 46ec
                $prevTurnEc = (float)($this->turn ?? 0);
                $turn = self::parseScore('00' . substr($msg, 4, 4));
                $this->turn = $turn;
                $this->setActionVersion(self::MACHINE_TURN);
                MachineLogger::receiveResponse($this->machine->toArray(), 'recv_turn', '[小松鋼珠線下-新版查詢] 收到轉數查詢回覆 轉數=' . $turn, $this->getMachineCache());
                // 查询响应也需检查转数归零，防止心跳先于此写入 orgTurn=0 导致清理不触发
                $this->cleanupGiftCacheIfNeeded($turn, $prevTurnEc, $gamingUserId);
                break;

            // 查询累积转数响应（新版）：46 ED [ratio] [win_hi] [win_lo] S1 S2
            // 第5字节是扣趴（同心跳格式），转数只有2字节（同 46D0 心跳）
            case self::QUERY_REPLY_WIN_NUMBER:  // 46ed
                $winNumber = self::parseScore('00' . substr($msg, 6, 4));
                $oldWinNumber = $this->win_number;
                $delta = $winNumber - $oldWinNumber;

                // 防止异常值
                if (abs($delta) > 100) {
                    MachineLogger::error($this->machine->toArray(), 'win_number_anomaly', '[小松鋼珠線下-新版查詢] 檢測到異常的中洞兌獎次數，拒絕更新 舊值=' . $oldWinNumber . ' 新值=' . $winNumber . ' 差值=' . $delta, $this->getMachineCache(), MachineLogger::DIR_RESPONSE, $msg);
                } else {
                    $this->win_number = $winNumber;
                    MachineLogger::receiveResponse($this->machine->toArray(), 'recv_win_number', '[小松鋼珠線下-新版查詢] 收到累積中洞兌獎次數回覆 次數=' . $winNumber, $this->getMachineCache());
                }
                $this->setActionVersion(self::WIN_NUMBER);
                break;

            // 查询外部开洗分码表响应（新版）：46 EE xx xx EF xx xx xx S1 S2
            case self::QUERY_REPLY_EXTERNAL:  // 46ee
                // 格式：46 EE xx xx（开分次数） EF xx xx xx（洗分次数） S1 S2
                // EE后2字节是开分次数（千位+百位，十位+个位）
                // EF后3字节是洗分次数（十万+万位，千+百位，十+个位）
                // ⚠️ S1/S2校验已在 processCommandMessage 中完成，此处无需再验证
                if (strlen($msg) >= 20) {  // 46EExxxxEFxxxxxxS1S2 = 20字符
                    // 验证中间的EF标识
                    $efMarker = substr($msg, 8, 2);
                    if ($efMarker !== 'ef') {
                        MachineLogger::error($this->machine->toArray(), 'external_button', '[小松鋼珠線下-新版查詢] 外部碼表回覆格式錯誤，缺少EF標識 實際標識=' . $efMarker, $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                        break;
                    }

                    $openCountHex = substr($msg, 4, 4);  // xx xx
                    $washCountHex = substr($msg, 10, 6); // xx xx xx

                    // 解析开分次数（2字节BCD）
                    $openCount = self::parseScore('00' . $openCountHex);

                    // 解析洗分次数（3字节BCD）
                    $washCount = self::parseScore($washCountHex);

                    // ✅ 校验数据合理性
                    if ($openCount > 9999) {
                        MachineLogger::error($this->machine->toArray(), 'external_button', '[小松鋼珠線下-新版查詢] 外部開分次數超出範圍 開分次數=' . $openCount . ' 上限=9999', $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                        break;
                    }

                    if ($washCount > 999999) {
                        MachineLogger::error($this->machine->toArray(), 'external_button', '[小松鋼珠線下-新版查詢] 外部洗分次數超出範圍 洗分次數=' . $washCount . ' 上限=999999', $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                        break;
                    }

                    // ✅ 获取旧计数器值
                    $oldOpenCount = $this->external_open_count ?? 0;
                    $oldWashCount = $this->external_wash_count ?? 0;
                    $now = time();

                    // ✅ 处理开分计数器变化（与B5逻辑一致）
                    if ($openCount != $oldOpenCount) {
                        $result = $this->processCounterChange('open', $oldOpenCount, $openCount, $now);
                        if ($result['should_update']) {
                            $this->external_open_count = $openCount;
                        }

                        MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_RESPONSE, 'external_button', '[小松鋼珠線下-新版查詢] 開分計數器變化 舊值=' . $oldOpenCount . ' 新值=' . $openCount . ' 原因=' . $result['reason'], ['machine_data' => $this->getMachineCache()]);
                    } else {
                        $this->external_open_count = $openCount;
                    }

                    // ✅ 处理洗分计数器变化（与B7逻辑一致）
                    if ($washCount != $oldWashCount) {
                        $result = $this->processCounterChange('wash', $oldWashCount, $washCount, $now);
                        if ($result['should_update']) {
                            $this->external_wash_count = $washCount;
                        }

                        MachineLogger::log($this->machine->toArray(), MachineLogger::SOURCE_SYSTEM, MachineLogger::STATUS_NORMAL, MachineLogger::DIR_RESPONSE, 'external_button', '[小松鋼珠線下-新版查詢] 洗分計數器變化 舊值=' . $oldWashCount . ' 新值=' . $washCount . ' 原因=' . $result['reason'], ['machine_data' => $this->getMachineCache()]);
                    } else {
                        $this->external_wash_count = $washCount;
                    }

                    $this->setActionVersion(self::EXTERNAL_BUTTON_QUERY);

                    MachineLogger::receiveResponse($this->machine->toArray(), 'recv_external_open', '[小松鋼珠線下-新版查詢] 收到外部開洗分碼表查詢回覆 開分碼=' . $openCount . ' 洗分碼=' . $washCount, $this->getMachineCache());
                } else {
                    MachineLogger::error($this->machine->toArray(), 'external_button', '[小松鋼珠線下-新版查詢] 外部碼表回覆格式錯誤 預期長度=20 實際長度=' . strlen($msg), $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                }
                break;

            // ✅ P0-14修复：SCORE_TO_POINT 已移至 handleCommandReply()（6位指令用$fun匹配）

            default:
                throw new Exception('不存在的指令: ' . $action . ' 原始指令=' . $msg);
        }

        return true;
    }

    /**
     * 计算S1校验位 (XOR异或校验)
     * @param string $data 指令数据（不含S1/S2）
     * @return string 16进制的S1校验位
     */
    public static function calculateS1(string $data): string
    {
        $bytes = str_split($data, 2);
        $xor = 0;
        foreach ($bytes as $byte) {
            $xor ^= hexdec($byte);
        }
        return str_pad(dechex($xor), 2, '0', STR_PAD_LEFT);
    }

    /**
     * 计算S2校验位 (ADD累加校验)
     * @param string $data 指令数据（不含S1/S2）
     * @param string $s1 计算出的S1值
     * @return string 16进制的S2校验位（取最后2位）
     */
    public static function calculateS2(string $data, string $s1): string
    {
        $bytes = str_split($data, 2);
        $add = 0;
        foreach ($bytes as $byte) {
            $add += hexdec($byte);
        }
        $add += hexdec($s1);
        $result = $add & 0xFF;
        return str_pad(dechex($result), 2, '0', STR_PAD_LEFT);
    }

    /**
     * 解析心跳指令中的数据
     *
     * 格式（36字节）：
     * 46 C0 05 14 19 D0 03 0A 0F DA 00 00 00 DE 00 00 (S1) (S2)
     * │  │  └─┴─┴── │  │  └─┴── │  └─┴─┴── │  └─┴──
     * │  │  分数    │  扣 转数  │  得分    │  剩余转数
     * │  │          │  趴      │          │
     * │  │          └─ 开奖旗标 └─ 机台状态
     * │  │             D0=未开奖    DA=正常
     * │  │             D5=开奖中    DB/DC=故障
     * │  └─ 自动状态
     * │     C0=停止
     * │     C6=启动
     * └─ 分机号
     *
     * 扣趴对照：00=10%, 01=11%, 02=12%, 03=13%, 04=14%, 05=15%
     *
     * @param string $command 心跳指令（36字节）
     * @return array [分数, 扣趴, 累积转数, 得分, 剩余转数]
     */
    public static function parseHeartbeat(string $command): array
    {
        $cleanCommand = str_replace(' ', '', strtoupper(trim($command)));

        $parts = [
            'point_section' => substr($cleanCommand, 4, 6),    // 字节3-5: 当前分数
            'ratio_section' => substr($cleanCommand, 12, 2),   // 字节6: 扣趴
            'win_number_section' => substr($cleanCommand, 14, 4), // 字节7-8: 累积转数
            'score_section' => substr($cleanCommand, 20, 6),   // 字节10-12: 得分
            'turn_section' => substr($cleanCommand, 28, 4)     // 字节14-15: 剩余转数
        ];

        // 扣趴对照表（协议定义）
        $ratioArr = [
            '00' => '10', '01' => '11', '02' => '12',
            '03' => '13', '04' => '14', '05' => '15',
        ];

        // ✅ 扣趴异常值处理（默认10%）
        $ratioCode = $parts['ratio_section'];
        $ratio = $ratioArr[$ratioCode] ?? null;

        if ($ratio === null) {
            $ratio = '10'; // 默认10%（未定义的扣趴码，静态方法中无法访问实例状态）
        }

        return [
            self::parseScore($parts['point_section']),
            $ratio,
            self::parseScore('00' . $parts['win_number_section']),
            self::parseScore($parts['score_section']),
            self::parseScore('00' . $parts['turn_section']),
        ];
    }

    /**
     * 解析BCD编码的分数
     *
     * 格式: xx yy zz
     * 例: 01 05 1E → 10000 + 500 + 30 = 10530
     */
    private static function parseScore($scoreSection): float|int
    {
        $bytes = str_split($scoreSection, 2);
        $bcd2 = $bytes[0]; // 万位
        $bcd1 = $bytes[1]; // 千百位
        $bcd0 = $bytes[2]; // 十个位
        return (hexdec($bcd2) * 10000) + (hexdec($bcd1) * 100) + hexdec($bcd0);
    }

    /**
     * 设置操作版本号（用于异步指令确认）
     */
    public function setActionVersion($name): float
    {
        $version = getMillisecond();
        Cache::set($this->cacheDataKey . '_' . 'action_' . $name, $version, 60 * 60);
        return $version;
    }

    /**
     * 发送指令到硬件
     *
     * @param string $cmd 指令码
     * @param int $data 数据（分数）
     * @param string $source 来源（player/admin/system）
     * @param int $source_id 来源ID
     * @param int $isSystem 是否系统操作
     * @return bool
     * @throws Exception
     * @throws PushException
     */
    public function sendCmd(
        string $cmd,
        int $data = 0,
        string $source = 'player',
        int $source_id = 0,
        int $isSystem = 0
    ): bool
    {
        $uid = $this->machine->domain . ':' . $this->machine->port;

        $cmdAction = $this->getCmdActionName($cmd);

        try {
            MachineLogger::sendCommand($this->machine->toArray(), $cmdAction, $this->getCmdDescription($cmd), $this->getMachineCache(), '', $source === 'admin' ? MachineLogger::SOURCE_ADMIN : ($source === 'player' ? MachineLogger::SOURCE_PLAYER : MachineLogger::SOURCE_SYSTEM));

            // 检查设备在线
            $isOnline = Gateway::isUidOnline($uid);
            if (!$isOnline) {
                MachineLogger::error($this->machine->toArray(), $cmdAction, '裝置離線', $this->getMachineCache(), MachineLogger::DIR_COMMAND);
                throw new Exception(trans('machine_has_offline', ['{code}' => $this->machine->code], 'message'));
            }

            // 检查机台锁定（仅允许归0指令，其他操作须先 CHECK 解锁）
            if ($this->has_lock == 1 && $cmd != self::CHECK) {
                MachineLogger::error($this->machine->toArray(), $cmdAction, '機台已鎖定', $this->getMachineCache(), MachineLogger::DIR_COMMAND);
                throw new Exception(trans('machine_lock', ['{code}' => $this->machine->code], 'message'));
            }

            // 玩家操作时更新活动时间并累加保留时间
            if ($source == 'player') {
                $currentGamingUserId = $this->gaming_user_id;
                if (!empty($currentGamingUserId)) {
                    $this->last_play_time = time();
                    \Webman\RedisQueue\Client::send('play-keep-machine', [
                        'change_amount'     => 1,
                        'machine_id'        => $this->machine->id,
                        'machine_cache_key' => sprintf('machine:domain:%s:port:%s:type:%s',
                            $this->machine->domain, $this->machine->port, $this->machine->type
                        ),
                        'player_id'         => $currentGamingUserId,
                        'gaming_user_id'    => $currentGamingUserId,
                        'keep_seconds'      => $this->keep_seconds,
                        'keeping'           => $this->keeping,
                    ]);
                }
            }

            switch ($cmd) {
                case self::SCORE_TO_POINT:
                    if ($this->reward_status == 1) {
                        throw new Exception(trans('machine_reward_drawing', ['{code}' => $this->machine->code], 'message'));
                    }
                    $this->machineAction($uid, $cmd, $source, $source_id);
                    break;

                case self::TURN_UP_ALL:
                    if ($this->point < 100) {
                        throw new Exception(trans('machine_point_insufficient', ['{code}' => $this->machine->code], 'message'));
                    }
                    // ✅ 验证转数上限（协议限制：980转）
                    $currentTurn = $this->turn ?? 0;
                    if ($currentTurn >= self::MAX_TURN) {
                        throw new Exception("轉數已达上限({$currentTurn}/{self::MAX_TURN})，無法繼續上轉");
                    }
                    // 等待机版回复 46 CE CB S1 S2 再继续，防止心跳异常
                    $this->machineAction($uid, $cmd, $source, $source_id);
                    break;

                case self::POINT_TO_TURN:
                    // ✅ 单次上转也检查上限
                    $currentTurn = $this->turn ?? 0;
                    if ($currentTurn >= self::MAX_TURN) {
                        throw new Exception("轉數已达上限({$currentTurn}/{self::MAX_TURN})，無法繼續上轉");
                    }
                    $this->machineAction($uid, $cmd, $source, $source_id);
                    break;

                case self::TURN_DOWN_ALL:
                    $this->machineAction($uid, $cmd, $source, $source_id);
                    break;

                case self::TURN_TO_POINT:
                case self::MACHINE_SCORE:
                case self::MACHINE_POINT:
                case self::MACHINE_TURN:
                case self::WIN_NUMBER:
                case self::EXTERNAL_BUTTON_QUERY:  // ✅ 新版工控：查询外部开洗分码表
                    $this->machineAction($uid, $cmd, $source, $source_id);
                    break;

                case self::OPEN_ANY_POINT:
                    $code = sprintf('%02x', rand(0, 0x63));
                    $this->openPoint($uid, $cmd . $code, $data, $source, $source_id);
                    break;

                case self::WASH_ZERO:
                    $code = sprintf('%02x', rand(0, 0x63));
                    $this->washPoint($uid, $cmd . $code, $data, $source, $source_id);
                    break;

                case self::AUTO_UP_TURN:
                    if ($this->reward_status == 1) {
                        throw new Exception(trans('machine_reward_drawing', ['{code}' => $this->machine->code], 'message'));
                    }
                    if ($this->score > 0) {
                        throw new Exception(trans('machine_sore_exist', ['{code}' => $this->machine->code, '{score}' => $this->score], 'message'));
                    }
                    // 等待机版回复（启动→46 CE CD，停止→46 CE CE），防止状态未同步
                    $actualCmd = ($this->auto == 1) ? self::AUTO_STOP : self::AUTO_UP_TURN;
                    $this->machineAction($uid, $actualCmd, $source, $source_id);
                    break;

                case self::REWARD_SWITCH:
                case self::MACHINE_OPEN:
                case self::MACHINE_CLOSE:
                case self::PUSH_THREE:
                case self::PUSH_ONE:
                    $this->machineAction($uid, $cmd, $source, $source_id);
                    break;

                case self::CHECK:
                case self::CLEAR_EXTERNAL_BUTTON:
                case self::CLEAR_LOG:
                    // ⚠️ 单向指令：不回复专用消息，但会立即触发心跳
                    $this->executeOneWayCommand($uid, $cmd, $source, $source_id);
                    break;

                default:
                    Gateway::sendToUid($uid, hex2bin($this->createCmd($cmd, $data)));
                    break;
            }
        } catch (Exception $e) {
            if (in_array($cmd, [self::OPEN_ANY_POINT, self::WASH_ZERO])) {
                // CF 回复（转数处理中）：机台实际未执行任何操作，不锁机
                // 立即清除旗标（防止重试误判）并保留 gift_cache 供玩家重试使用
                if (\support\Cache::get("wash_cf_{$this->machine->id}")) {
                    \support\Cache::delete("wash_cf_{$this->machine->id}");
                    \support\Cache::set("wash_cf_no_gift_clear_{$this->machine->id}", true, 10);
                    throw new Exception($e->getMessage());
                }
                $wasAlreadyLocked = $this->has_lock == 1;
                $this->has_lock = 1;
                MachineLogger::error($this->machine->toArray(), 'machine_lock', '指令執行異常-機台已鎖定 指令碼='.$cmd.' '.$e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_COMMAND);
                // 已锁定时重试失败不重复发送通知（防止通知轰炸）
                if (!$wasAlreadyLocked) {
                    sendMachineException($this->machine, Notice::TYPE_MACHINE_LOCK, $this->gaming_user_id);
                }
            }
            throw new Exception($e->getMessage(). $cmd);
        }

        if ($source == 'admin') {
            sendSocketMessage('private-admin-1-' . $source_id, [
                'msg_type' => 'machine_action_result',
                'id' => $this->machine->id,
                'description' => $this->getDescription($cmd),
            ]);
        }

        return true;
    }

    /**
     * 机台动作（带重试）
     */
    private function machineAction(
        string $uid,
        string $cmd,
        string $source = 'player',
        int $source_id = 0,
        int $attempts = 0
    ): void
    {
        $maxRetries = 8;
        $expirationTime = 1000000; // 1秒

        try {
            $beforeActionTime = $this->setActionVersion($cmd);
            Gateway::sendToUid($uid, hex2bin($this->createCmd($cmd)));

            $handleDuration = 0;
            $sleep = 5000; // 5ms

            while (true) {
                $actionTime = $this->getActionVersion($cmd);
                if ($actionTime > $beforeActionTime) {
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
                throw new Exception(trans('machine_action_fail', [], 'message'));
            }
            usleep(50000);
            $this->machineAction($uid, $cmd, $source, $source_id, $attempts);
        }
    }

    /**
     * 执行单向指令（通过心跳确认）
     *
     * 单向指令不回复专用确认消息，但会立即触发心跳
     * 根据协议文档：
     * - 46CCB3: 归0机台"外部按钮跳表"，马上给心跳
     * - 46CCB4: 故障排除，会触发心跳
     * - 46CCBA: 归0目前"押得"，清除后机板会马上回复心跳
     */
    private function executeOneWayCommand(
        string $uid,
        string $cmd,
        string $source = 'player',
        int $source_id = 0
    ): void
    {
        $expirationTime = 3000000; // 3秒超时（心跳应该立即到来）
        $cmdAction = $this->getCmdActionName($cmd);

        try {
            // 记录发送前的心跳版本号和状态（检查两种心跳：46c0停止状态、46c6自动状态）
            $beforeHeartbeatVersionC0 = $this->getActionVersion(self::GET_MACHINE_POINT);
            $beforeHeartbeatVersionC6 = $this->getActionVersion(self::AUTO_MACHINE_POINT);
            $beforeHeartbeatVersion = max($beforeHeartbeatVersionC0, $beforeHeartbeatVersionC6);

            $beforeState = [
                'has_lock' => $this->has_lock ?? null,                     // 故障锁定状态
                'external_open_count' => $this->external_open_count ?? null, // B5外部按钮开分次数
                'external_wash_count' => $this->external_wash_count ?? null, // B7外部按钮洗分次数
                'score' => $this->score ?? null,                           // 得分（押得数值）DA 00 00 00
                'win_number' => $this->win_number ?? null,                 // 累积转数（中洞对奖次数）D0 00 00
            ];

            MachineLogger::sendCommand($this->machine->toArray(), $cmdAction, '[小松鋼珠線下-單向指令] 發送指令', $this->getMachineCache(), '', $source === 'admin' ? MachineLogger::SOURCE_ADMIN : MachineLogger::SOURCE_PLAYER);

            // 发送指令
            Gateway::sendToUid($uid, hex2bin($this->createCmd($cmd)));

            // 执行指令特定的本地状态更新
            $this->executeOneWayCommandLocalUpdate($cmd);

            $handleDuration = 0;
            $sleep = 100000; // 100ms检查一次

            // 等待心跳更新（检查两种心跳类型）
            while (true) {
                $currentHeartbeatVersionC0 = $this->getActionVersion(self::GET_MACHINE_POINT);
                $currentHeartbeatVersionC6 = $this->getActionVersion(self::AUTO_MACHINE_POINT);
                $currentHeartbeatVersion = max($currentHeartbeatVersionC0, $currentHeartbeatVersionC6);

                if ($currentHeartbeatVersion > $beforeHeartbeatVersion) {
                    // 收到心跳，获取当前状态
                    $afterState = [
                        'has_lock' => $this->has_lock ?? null,
                        'external_open_count' => $this->external_open_count ?? null,
                        'external_wash_count' => $this->external_wash_count ?? null,
                        'score' => $this->score ?? null,
                        'win_number' => $this->win_number ?? null,
                    ];

                    // 验证结果
                    $verification = $this->verifyOneWayCommandResult($cmd, $beforeState, $afterState);

                    MachineLogger::receiveResponse($this->machine->toArray(), $cmdAction, '[小松鋼珠線下-單向指令] 收到心跳確認 等待(ms)=' . ($handleDuration / 1000) . ' 已驗證=' . ($verification['verified'] ? '是' : '否'), $this->getMachineCache());

                    if (!$verification['verified']) {
                        MachineLogger::warning($this->machine->toArray(), 'one_way_cmd', '[小松鋼珠線下-單向指令] 驗證失敗 原因=' . $verification['reason'], $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
                        throw new Exception('指令執行失敗: ' . $verification['reason']);
                    }

                    MachineLogger::receiveResponse($this->machine->toArray(), $cmdAction, '[小松鋼珠線下-單向指令] 執行成功 等待(ms)=' . ($handleDuration / 1000), $this->getMachineCache());

                    // ✅ 设置指令版本号，让前端的 sendRawCmdWithReply 能检测到完成
                    $this->setActionVersion($cmd);

                    // ✅ 发送 WebSocket 消息给管理员（包含翻译后的验证结果）
                    if ($source == 'admin') {
                        sendSocketMessage('private-admin-1-' . $source_id, [
                            'msg_type' => 'machine_action_result',
                            'id' => $this->machine->id,
                            'description' => $verification['reason'],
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
            MachineLogger::error($this->machine->toArray(), 'one_way_cmd', '[小松鋼珠線下-單向指令] 執行失敗: ' . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_COMMAND);
            throw new Exception(trans('machine_action_fail', [], 'message'));
        }
    }

    /**
     * 执行单向指令的本地状态更新
     */
    private function executeOneWayCommandLocalUpdate(string $cmd): void
    {
        switch ($cmd) {
            case self::CHECK: // 46ccb4 - 故障排除
                // 设置故排标记（用于计数器归零检测）
                Cache::set('check_flag_' . $this->machine->id, true, 10);
                // 清除外部按钮计数器（协议规定）
                $this->external_open_count = 0;
                $this->external_wash_count = 0;
                break;

            case self::CLEAR_EXTERNAL_BUTTON: // 46ccb3 - 清除外部按钮码表
                // 设置清除标记
                Cache::set('check_flag_' . $this->machine->id, true, 10);
                // 清除外部按钮计数器
                $this->external_open_count = 0;
                $this->external_wash_count = 0;
                break;

            case self::CLEAR_LOG: // 46ccba - 清除押得数值
                // ⚠️ 这个指令只清除机台端的押得数值（score/得分）
                // 不清除 win_number（累积转数），win_number 只在特定情况下清零
                // 本地不需要特殊处理，等待心跳更新即可
                break;
        }
    }

    /**
     * 验证单向指令执行结果
     *
     * @return array ['verified' => bool, 'reason' => string, 'details' => array]
     */
    private function verifyOneWayCommandResult(string $cmd, array $beforeState, array $afterState): array
    {
        switch ($cmd) {
            case self::CHECK: // 46ccb4 - 故障排除
                // 验证：心跳中的健康状态码 DA（正常）
                // 心跳字节18-19: DA=正常, DB=故障1, DC=故障2
                $beforeHasLock = ($beforeState['has_lock'] ?? 0);
                $afterHasLock = ($afterState['has_lock'] ?? 1);
                $faultCleared = ($afterHasLock === 0);

                // 根据执行前后状态生成准确的提示信息
                if ($beforeHasLock === 0 && $afterHasLock === 0) {
                    $reason = trans('one_way_verify_fault_normal', [], 'machine_operation', $this->lang);
                } elseif ($beforeHasLock === 1 && $afterHasLock === 0) {
                    $reason = trans('one_way_verify_fault_cleared', [], 'machine_operation', $this->lang);
                } elseif ($beforeHasLock === 1 && $afterHasLock === 1) {
                    $reason = trans('one_way_verify_fault_not_cleared', [], 'machine_operation', $this->lang);
                } else {
                    $reason = trans('one_way_verify_fault_abnormal', [], 'machine_operation', $this->lang);
                }

                return [
                    'verified' => $faultCleared,
                    'reason' => $reason,
                    'details' => [
                        'before_has_lock' => $beforeHasLock,
                        'after_has_lock' => $afterHasLock,
                        'fault_cleared' => $faultCleared,
                    ],
                ];

            case self::CLEAR_EXTERNAL_BUTTON: // 46ccb3 - 清除外部按钮码表
                // 验证：B5/B7外部按钮计数器应该为0
                $beforeOpen = $beforeState['external_open_count'] ?? 0;
                $beforeWash = $beforeState['external_wash_count'] ?? 0;
                $afterOpen = $afterState['external_open_count'] ?? null;
                $afterWash = $afterState['external_wash_count'] ?? null;

                $openCleared = ($afterOpen === 0);
                $washCleared = ($afterWash === 0);
                $allCleared = $openCleared && $washCleared;

                // 根据执行前后状态生成准确的提示信息
                if ($beforeOpen === 0 && $beforeWash === 0 && $allCleared) {
                    $reason = trans('one_way_verify_external_already_zero', [], 'machine_operation', $this->lang);
                } elseif ($allCleared) {
                    $reason = trans('one_way_verify_external_cleared', ['{open}' => $afterOpen, '{wash}' => $afterWash], 'machine_operation', $this->lang);
                } elseif (!$openCleared && !$washCleared) {
                    $reason = trans('one_way_verify_external_both_not_cleared', ['{open}' => $afterOpen, '{wash}' => $afterWash], 'machine_operation', $this->lang);
                } elseif (!$openCleared) {
                    $reason = trans('one_way_verify_external_open_not_cleared', ['{count}' => $afterOpen], 'machine_operation', $this->lang);
                } else {
                    $reason = trans('one_way_verify_external_wash_not_cleared', ['{count}' => $afterWash], 'machine_operation', $this->lang);
                }

                return [
                    'verified' => $allCleared,
                    'reason' => $reason,
                    'details' => [
                        'before_open_count' => $beforeOpen,
                        'before_wash_count' => $beforeWash,
                        'after_open_count' => $afterOpen,
                        'after_wash_count' => $afterWash,
                        'open_cleared' => $openCleared,
                        'wash_cleared' => $washCleared,
                    ],
                ];

            case self::CLEAR_LOG: // 46ccba - 清除押得数值
                // 验证：只验证 score(押得/得分) 是否归0
                // 协议文档："归0目前'押得'"，不包括 win_number
                // score: DA 00 00 00 (得分为0)
                $beforeScore = $beforeState['score'] ?? 0;
                $afterScore = $afterState['score'] ?? null;
                $scoreCleared = ($afterScore === 0);

                // 根据执行前后状态生成准确的提示信息
                if ($beforeScore === 0 && $scoreCleared) {
                    $reason = trans('one_way_verify_score_already_zero', [], 'machine_operation', $this->lang);
                } elseif ($scoreCleared) {
                    $reason = trans('one_way_verify_score_cleared', [], 'machine_operation', $this->lang);
                } else {
                    $reason = trans('one_way_verify_score_not_cleared', ['{score}' => $afterScore], 'machine_operation', $this->lang);
                }

                return [
                    'verified' => $scoreCleared,
                    'reason' => $reason,
                    'details' => [
                        'before_score' => $beforeScore,
                        'after_score' => $afterScore,
                        'score_cleared' => $scoreCleared,
                        // win_number 不参与验证，仅记录
                        'before_win_number' => $beforeState['win_number'] ?? null,
                        'after_win_number' => $afterState['win_number'] ?? null,
                    ],
                ];

            default:
                return [
                    'verified' => false,
                    'reason' => trans('unknown_command', [], 'machine_operation', $this->lang),
                    'details' => [],
                ];
        }
    }

    private function getCmdDescription(string $cmd): string
    {
        $action = $this->getCmdActionName($cmd);
        static $map = [
            'read_point'            => '讀取分數',
            'read_score'            => '讀取得分',
            'read_turn'             => '讀取轉數',
            'read_win_number'       => '讀取中獎號',
            'read_external_button'  => '讀取外部按鈕',
            'heartbeat'             => '心跳查詢',
            'recv_point'            => '接收分數回覆',
            'recv_score'            => '接收得分回覆',
            'recv_turn'             => '接收轉數回覆',
            'recv_win_number'       => '接收中獎號回覆',
            'recv_external_open'    => '接收外部開分回覆',
            'recv_external_wash'    => '接收外部下分回覆',
            'fault_clear'           => '故障排除歸零',
            'clear_external_button' => '清除外部按鈕計數',
            'clear_log'             => '清除日誌',
            'machine_open'          => '開啟機台',
            'machine_close'         => '關閉機台',
            'reward_switch'         => '彩金開關',
            'auto_start'            => '啟動自動',
            'auto_stop'             => '停止自動',
            'push_three'            => '推球三次',
            'push_one'              => '推球一次',
            'point_to_turn'         => '分數換轉',
            'turn_up_all'           => '全部上轉',
            'turn_to_point'         => '轉數換分',
            'turn_down_all'         => '全部下轉',
            'score_to_point'        => '得分轉分數',
            MachineLogger::ACTION_OPEN => '開分',
            MachineLogger::ACTION_WASH => '下分',
        ];
        return $map[$action] ?? ('發送指令 指令碼=' . strtoupper(substr($cmd, 0, 8)));
    }

    /** 将 hex 指令常量转换为语义化 action 名称，用于 MachineLogger */
    private function getCmdActionName(string $cmd): string
    {
        static $map = [
            self::MACHINE_POINT          => 'read_point',
            self::MACHINE_SCORE          => 'read_score',
            self::MACHINE_TURN           => 'read_turn',
            self::WIN_NUMBER             => 'read_win_number',
            self::EXTERNAL_BUTTON_QUERY  => 'read_external_button',
            self::GET_MACHINE_POINT      => 'heartbeat',
            self::AUTO_MACHINE_POINT     => 'heartbeat',
            self::GET_MACHINE_SCORE      => 'heartbeat',
            self::FAULT1_MACHINE_SCORE   => 'heartbeat',
            self::FAULT_MACHINE_SCORE    => 'heartbeat',
            self::GET_MACHINE_TURN       => 'heartbeat',
            self::GET_WIN_NUMBER         => 'heartbeat',
            self::REWARD_WIN_NUMBER      => 'heartbeat',
            self::QUERY_REPLY_POINT      => 'recv_point',
            self::QUERY_REPLY_SCORE      => 'recv_score',
            self::QUERY_REPLY_TURN       => 'recv_turn',
            self::QUERY_REPLY_WIN_NUMBER => 'recv_win_number',
            self::QUERY_REPLY_EXTERNAL   => 'recv_external_open',
            self::QUERY_REPLY_EXTERNAL_WASH => 'recv_external_wash',
            self::CHECK                  => 'fault_clear',
            self::CLEAR_EXTERNAL_BUTTON  => 'clear_external_button',
            self::CLEAR_LOG              => 'clear_log',
            self::MACHINE_OPEN           => 'machine_open',
            self::MACHINE_CLOSE          => 'machine_close',
            self::REWARD_SWITCH          => 'reward_switch',
            self::AUTO_UP_TURN           => 'auto_start',
            self::AUTO_STOP              => 'auto_stop',
            self::PUSH_THREE             => 'push_three',
            self::PUSH_ONE               => 'push_one',
            self::POINT_TO_TURN          => 'point_to_turn',
            self::TURN_UP_ALL            => 'turn_up_all',
            self::TURN_TO_POINT          => 'turn_to_point',
            self::TURN_DOWN_ALL          => 'turn_down_all',
            self::SCORE_TO_POINT         => 'score_to_point',
            self::OPEN_ANY_POINT         => 'open',
            self::WASH_ZERO              => 'wash',
            self::TESTING                => 'heartbeat',
            self::TESTING2               => 'heartbeat',
        ];
        // 前4字节前缀匹配（open/wash附加随机码时命中父前缀）
        return $map[$cmd] ?? $map[substr($cmd, 0, 4)] ?? 'send_cmd';
    }

    private static function isSilentAction(string $action): bool
    {
        static $silent = ['read_point', 'read_win_number', 'read_score', 'read_turn', 'clear_log',
                          'recv_point', 'recv_score', 'recv_turn', 'recv_win_number'];
        return in_array($action, $silent, true);
    }

    /**
     * 创建指令（添加S1/S2校验）
     *
     * ✅ 支持动态分机号：将指令常量中的前2位替换为实际分机号
     */
    private function createCmd(string $cmd, mixed $data = 0): string
    {
        $cmdAction = $this->getCmdActionName($cmd);
        $cmdDesc = $this->getCmdDescription($cmd); // 在 $cmd 被修改前計算描述
        // ✅ 替换分机号（指令常量硬编码为46，需要替换为实际分机号）
        if (strlen($cmd) >= 2 && $this->extensionNumber !== '46') {
            $cmd = $this->extensionNumber . substr($cmd, 2);
        }

        $hexString = '';
        if (!empty($data)) {
            $bytes = $this->scoreToBytes($data);
            $hexString = $this->toHexString($bytes);
        }
        $cmd .= $hexString;
        $s1 = self::calculateS1($cmd);
        $s2 = self::calculateS2($cmd, $s1);
        return $cmd . $s1 . $s2;
    }

    /**
     * 将分数转换为3个BCD字节
     */
    public static function scoreToBytes(int $score): array
    {
        $score = max(0, min(99999, $score));
        $tenThousands = intval($score / 10000);
        $thousandsHundreds = intval(($score % 10000) / 100);
        $tensOnes = $score % 100;
        return [$tenThousands, $thousandsHundreds, $tensOnes];
    }

    /**
     * 字节数组转十六进制字符串
     */
    public static function toHexString($bytes): string
    {
        return implode('', array_map(function ($b) {
            return strtoupper(str_pad(dechex($b), 2, '0', STR_PAD_LEFT));
        }, $bytes));
    }

    /**
     * 获取操作版本号
     */
    public function getActionVersion($name): float
    {
        return (float)Cache::get($this->cacheDataKey . '_' . 'action_' . $name);
    }

    /**
     * 获取机台描述
     */
    public function getDescription(string $fun = ''): string
    {
        locale(Str::replace('-', '_', $this->lang));
        $autoStatus = $this->auto == 1 ? trans('machine_status_yes', [], 'machine_action') : trans('machine_status_no', [], 'machine_action');
        $lotteryStatus = $this->reward_status == 1 ? trans('machine_status_yes', [], 'machine_action') : trans('machine_status_no', [], 'machine_action');

        if (empty($fun)) {
            $description = trans('machine_auto_status', [], 'machine_action') . $autoStatus . PHP_EOL;
            $description .= trans('machine_lottery_status', [], 'machine_action') . $lotteryStatus . PHP_EOL;
            $description .= trans('machine_point', [], 'machine_action') . ($this->point ?? 0) . PHP_EOL;
            $description .= trans('machine_score', [], 'machine_action') . ($this->score ?? 0) . PHP_EOL;
            $description .= trans('machine_turn', [], 'machine_action') . ($this->turn ?? 0) . PHP_EOL;
            $description .= trans('now_turn', [], 'machine_action') . ($this->now_turn ?? 0) . PHP_EOL;
        } else {
            $description = trans('function.' . GameType::TYPE_STEEL_BALL . '_' . Machine::CONTROL_TYPE_SONG . '.' . $fun, [], 'machine_action');
            switch ($fun) {
                case self::MACHINE_POINT:
                    $description .= ': ' . $this->point;
                    break;
                case self::MACHINE_SCORE:
                    $description .= ': ' . $this->score;
                    break;
                case self::MACHINE_TURN:
                    $description .= ': ' . $this->turn;
                    break;
                case self::WIN_NUMBER:
                    $description .= ': ' . $this->win_number;
                    break;
            }
        }

        return $description;
    }

    /**
     * 上分操作
     */
    private function openPoint(
        string $uid,
        string $cmd,
        int $data,
        string $source = 'player',
        int $source_id = 0,
    ): void
    {
        $expirationTime = 10000000; // 10秒超时
        try {
            $beforeActionTime = $this->setActionVersion($cmd);
            MachineLogger::sendCommand($this->machine->toArray(), MachineLogger::ACTION_OPEN, '開分開始', $this->getMachineCache(), '', $source === 'player' ? MachineLogger::SOURCE_PLAYER : MachineLogger::SOURCE_ADMIN);
            Gateway::sendToUid($uid, hex2bin($this->createCmd($cmd, $data)));
            $handleDuration = 0;
            $sleep = 50000; // 50ms检查一次

            // ✅ 主动查询分数的时间节点（微秒）：1秒、2秒、3秒、5秒、7秒（间隔：1+1+1+2+2）
            $queryIntervals = [1000000, 2000000, 3000000, 5000000, 7000000];
            $queryIndex = 0;

            while (true) {
                $actionTime = $this->getActionVersion($cmd);

                // ✅ 主动查询分数：在指定时间节点发送查询指令，提高响应速度
                if ($queryIndex < count($queryIntervals) && $handleDuration >= $queryIntervals[$queryIndex]) {
                    try {
                        Gateway::sendToUid($uid, hex2bin($this->createCmd(self::MACHINE_POINT)));
                        MachineLogger::sendCommand($this->machine->toArray(), 'open_point', '[小松鋼珠線下-開分查詢] 主動查詢分數', $this->getMachineCache());
                        $queryIndex++;
                    } catch (\Exception $queryError) {
                        MachineLogger::warning($this->machine->toArray(), 'open_point', '[小松鋼珠線下-開分查詢] 查詢分數失敗', $this->getMachineCache(), MachineLogger::DIR_EVENT, $queryError->getMessage());
                    }
                }

                if ($actionTime > $beforeActionTime) {
                    // ✅ 开分成功，设置外层版本号（用于 sendRawCmdWithReply）
                    $baseCmd = substr($cmd, 0, 4); // '46ca3f' → '46ca'
                    $this->setActionVersion($baseCmd);

                    MachineLogger::receiveResponse($this->machine->toArray(), MachineLogger::ACTION_OPEN, '開分結束', $this->getMachineCache());
                    return;
                }

                if ($handleDuration >= $expirationTime) {
                    throw new Exception('開分超時（機台10秒無回覆） cmd=' . $cmd);
                }
                usleep($sleep);
                $handleDuration += $sleep;
            }
        } catch (Exception $e) {
            MachineLogger::error($this->machine->toArray(), MachineLogger::ACTION_OPEN, '開分失敗: ' . $e->getMessage(), $this->getMachineCache(), MachineLogger::DIR_RESPONSE);
            throw new Exception($e->getMessage());
        }
    }

    /**
     * 洗分操作（三次握手）
     *
     * ✅ P0-19修复：添加详细日志，优化超时处理
     */
    private function washPoint(
        string $uid,
        string $cmd,
        int $data,
        string $source = 'player',
        int $source_id = 0,
        int $attempts = 0
    ): void
    {
        $maxRetries = 3;
        $expirationTime = 5000000; // 最後一次主動查詢在4秒，5秒給1秒回覆視窗後超時

        try {
            $this->washed_point = 0; // 清除上次残留，防止超时重试时读到旧值
            $beforeActionTime = $this->setActionVersion($cmd);
            $sendCmd = $this->createCmd($cmd . 'c1', 0);

            // ✅ 详细日志：记录下分请求
            MachineLogger::sendCommand($this->machine->toArray(), MachineLogger::ACTION_WASH, '下分開始', $this->getMachineCache());

            Gateway::sendToUid($uid, hex2bin($sendCmd));
            $handleDuration = 0;
            $sleep = 50000; // 50ms检查一次
            $checkCount = 0;

            // 主动查询分数的时间节点（微秒）：1秒、2秒、3秒、4秒（5秒超时前各查一次）
            $queryIntervals = [1000000, 2000000, 3000000, 4000000];
            $queryIndex = 0;

            while (true) {
                // CF 回复：machine 本次无法下分（转数处理中），立即中断等待，不重试
                if (\support\Cache::get("wash_cf_{$this->machine->id}")) {
                    MachineLogger::warning($this->machine->toArray(), 'wash_point',
                        '[小松鋼珠線下-下分CF] 偵測到CF旗標，中斷等待迴圈',
                        $this->getMachineCache(), MachineLogger::DIR_EVENT);
                    throw new Exception('__wash_cf__');
                }

                $actionTime = $this->getActionVersion($cmd);
                // ✅ 主动查询分数：在指定时间节点发送查询指令，提高响应速度
                if ($queryIndex < count($queryIntervals) && $handleDuration >= $queryIntervals[$queryIndex]) {
                    try {
                        Gateway::sendToUid($uid, hex2bin($this->createCmd(self::MACHINE_POINT)));
                        MachineLogger::sendCommand($this->machine->toArray(), 'wash_point', '[小松鋼珠線下-下分查詢] 主動查詢分數', $this->getMachineCache());
                        $queryIndex++;
                    } catch (\Exception $queryError) {
                        MachineLogger::warning($this->machine->toArray(), 'wash_point', '[小松鋼珠線下-下分查詢] 查詢分數失敗', $this->getMachineCache(), MachineLogger::DIR_EVENT, $queryError->getMessage());
                    }
                }

                if ($actionTime > $beforeActionTime) {
                    // ✅ 下分成功，设置外层版本号（用于 sendRawCmdWithReply）
                    $baseCmd = substr($cmd, 0, 4); // '46cb3f' → '46cb'
                    $this->setActionVersion($baseCmd);

                    MachineLogger::receiveResponse($this->machine->toArray(), MachineLogger::ACTION_WASH, '下分結束', $this->getMachineCache());
                    return;
                }

                if ($handleDuration >= $expirationTime) {
                    MachineLogger::warning($this->machine->toArray(), 'wash_point', '[小松鋼珠線下-下分超時] 等待機台回覆超時 嘗試次數=' . $attempts, $this->getMachineCache(), MachineLogger::DIR_EVENT);
                    throw new Exception(trans('machine_action_fail', [], 'message'));
                }

                usleep($sleep);
                $handleDuration += $sleep;
            }
        } catch (Exception $e) {
            $attempts++;

            // CF 回复：不重试，直接向上抛出 machine_turn_processing 错误
            if ($e->getMessage() === '__wash_cf__' || \support\Cache::get("wash_cf_{$this->machine->id}")) {
                MachineLogger::warning($this->machine->toArray(), 'wash_point',
                    '[小松鋼珠線下-下分CF] CF旗標阻斷重試，退出washPoint',
                    $this->getMachineCache(), MachineLogger::DIR_EVENT);
                throw new Exception(trans('machine_turn_processing', [], 'message'));
            }

            // ✅ 重试日志
            if ($attempts < $maxRetries) {
                MachineLogger::warning($this->machine->toArray(), 'wash_point', '[小松鋼珠線下-下分重試] 準備重試 第' . $attempts . '/' . $maxRetries . '次', $this->getMachineCache(), MachineLogger::DIR_EVENT);
                usleep(100000); // 重试前等待100ms
                $this->washPoint($uid, $cmd, $data, $source, $source_id, $attempts);
            } else {
                // ✅ 最终失败日志
                MachineLogger::error($this->machine->toArray(), MachineLogger::ACTION_WASH, '下分失敗: 重試次數已用盡 嘗試=' . $attempts, $this->getMachineCache(), MachineLogger::DIR_EVENT);
                throw new Exception(trans('machine_action_fail', [], 'message'));
            }
        }
    }
}
