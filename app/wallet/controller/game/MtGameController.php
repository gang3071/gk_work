<?php

namespace app\wallet\controller\game;

use app\Constants\TransactionType;
use app\model\Player;
use app\service\game\GameServiceFactory;
use app\service\game\GameServiceInterface;
use app\service\game\SingleWalletServiceInterface;
use app\service\PlayerCacheService;
use app\service\RedisLuaScripts;
use Exception;
use support\Log;
use support\Request;
use support\Response;

class MtGameController
{
    use TelegramAlertTrait;

    // 1. 使用常量定义状态码，更符合常量的语义
    public const API_CODE_SUCCESS = '00000';
    public const API_CODE_INVALID_PARAM = '20001';
    public const API_CODE_DECRYPT_ERROR = '20002';
    public const API_CODE_MAINTENANCE = '20003';
    public const API_CODE_FAILURE = '20004';
    public const API_CODE_PLAYER_NOT_EXIST = '20101';
    public const API_CODE_INSUFFICIENT_BALANCE = '20102';
    public const API_CODE_ORDER_NOT_EXIST = '20201';
    public const API_CODE_DUPLICATE_ORDER = '20202';
    public const API_CODE_ORDER_SETTLED = '20203';
    public const API_CODE_ORDER_CANCELLED = '20204';
    public const API_CODE_DUPLICATE_SERIAL = '20501';

    // 2. 将状态码映射移到私有常量或属性
    public const API_CODE_MAP = [
        self::API_CODE_SUCCESS => '成功',
        self::API_CODE_INVALID_PARAM => '無效參數',
        self::API_CODE_DECRYPT_ERROR => '解密異常',
        self::API_CODE_MAINTENANCE => '系統維護中',
        self::API_CODE_FAILURE => '執行失敗',
        self::API_CODE_PLAYER_NOT_EXIST => '此玩家帳戶不存在',
        self::API_CODE_INSUFFICIENT_BALANCE => '餘額不足',
        self::API_CODE_ORDER_NOT_EXIST => '單號不存在',
        self::API_CODE_DUPLICATE_ORDER => '重複單號',
        self::API_CODE_ORDER_SETTLED => '注單已結算',
        self::API_CODE_ORDER_CANCELLED => '注單已取消',
        self::API_CODE_DUPLICATE_SERIAL => '重覆序號',
    ];

    // MT平台状态常量
    private const BET_STATUS_NOT = 2;  // 未中奖
    private const BET_STATUS_WIN = 3;  // 中奖
    private const BET_STATUS_TIE = 4;  // 和局

    /** 排除签名验证的接口 */
    protected array $noNeedSign = [];

    protected array $column = [
        'msg',
        'apici',
        'apisi',
        'apits'
    ];

    private GameServiceInterface|SingleWalletServiceInterface $service;

    public function __construct()
    {
        $this->service = GameServiceFactory::createService(GameServiceFactory::TYPE_MT);
    }

    /**
     * 从MT平台user_id中提取真实的玩家uuid
     *
     * MT平台传入的user_id格式：{system_code}_{uuid}
     * 例如：yjbmt_29 → 29
     *
     * @param string $mtUserId MT平台的user_id
     * @return string 玩家的真实uuid
     */
    private function extractPlayerUuid(string $mtUserId): string
    {
        // 如果包含下划线，去掉前缀
        if (str_contains($mtUserId, '_')) {
            return substr($mtUserId, strpos($mtUserId, '_') + 1);
        }
        // 兼容旧格式（无前缀）
        return $mtUserId;
    }

    /**
     * 获取玩家钱包
     * @param Request $request
     * @return Response
     * @throws Exception
     */
    public function balance(Request $request): Response
    {
        try {
            $params = $request->post();
            $signatureError = $this->validateApiRequest($request);

            if ($signatureError) {
                return $signatureError;
            }

            $data = $this->service->decrypt($params['msg']);
            Log::channel('mt_server')->info('MT余额查询记录', ['params' => $data]);
            if ($this->service->error) {
                return $this->error($this->service->error);
            }
            $balance = $this->service->balance();
            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], ['balance' => $balance]);
        } catch (Exception $e) {
            Log::error('MT balance failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('MT', '余额查询异常', $e, [
                'params' => $request->post(),
            ]);
            return $this->error(self::API_CODE_FAILURE, $e->getMessage());
        }
    }

    /**
     * 下注（Lua原子操作）
     * @param Request $request
     * @return Response
     * @throws Exception
     */
    public function bet(Request $request): Response
    {
        try {
            $params = $request->post();
            $signatureError = $this->validateApiRequest($request);

            if ($signatureError) {
                return $signatureError;
            }

            // 1. 解密和验证
            $data = $this->service->decrypt($params['msg']);
            Log::channel('mt_server')->info('MT下注请求（Lua原子）', ['params' => $data]);

            if ($this->service->error) {
                return $this->error($this->service->error);
            }

            // 2. 验证必需参数
            $validationError = $this->validateRequiredParams(
                $data,
                ['user_id', 'bet_sn', 'order_money', 'game_code'],
                '下注'
            );
            if ($validationError) {
                return $validationError;
            }

            // 3. 查询玩家
            $player = PlayerCacheService::getByUuid($this->extractPlayerUuid($data['user_id']));
            if (!$player) {
                return $this->error(self::API_CODE_PLAYER_NOT_EXIST);
            }
            $this->service->player = $player;

            $orderNo = (string)($data['bet_sn'] ?? '');

            //判断当前设备是否爆机
            if ($this->service->checkAndHandleMachineCrash()) {
                return $this->error($this->service->error);
            }

            // 3. Lua 原子下注
            $luaParams = [
                'order_no' => $orderNo,
                'platform_id' => $this->service->platform->id,
                'amount' => $data['order_money'],
                'game_code' => $data['game_code'],
                'game_type' => $data['game_code'] ?? '',
                'game_name' => $data['game_name'] ?? '',
                'transaction_type' => TransactionType::BET,
                'original_data' => $data,
            ];

            // 参数验证
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'amount' => ['required', 'numeric', 'min:0'],
                'platform_id' => ['required', 'integer'],
                'transaction_type' => ['required', 'string'],
            ], 'atomicBet');

            $result = RedisLuaScripts::atomicBet($player->id, 'MT', $luaParams);

            // 审计日志
            logLuaScriptCall('bet', 'MT', $player->id, $luaParams);

            // 游戏交互日志
            logGameInteraction('MT', 'bet', $data, [
                'ok' => $result['ok'],
                'balance' => $result['balance'],
                'order_no' => $orderNo,
            ]);

            // 保存下注记录到 Redis（供 GameRecordSyncWorker 同步和推送）
            if ($result['ok'] === 1) {
                \app\service\GameRecordCacheService::saveBet('MT', [
                    'order_no' => $orderNo,
                    'player_id' => $player->id,
                    'platform_id' => $this->service->platform->id,
                    'amount' => $data['order_money'],
                    'game_code' => $data['game_code'] ?? '',
                    'game_type' => $data['game_code'] ?? '',
                    'game_name' => $data['game_name'] ?? '',
                    'original_data' => $data,
                    // ✅ 传入余额数据供 Worker 推送
                    'balance_before' => $result['old_balance'] ?? 0,
                    'balance_after' => $result['balance'],
                ]);
            }

            // 4. 处理结果
            if ($result['ok'] === 0) {
                if ($result['error'] === 'duplicate_order') {
                    Log::channel('mt_server')->info('MT下注重复请求（Lua检测）', ['order_no' => $orderNo]);
                    return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], ['balance' => round((float)$result['balance'], 2)]);
                } elseif ($result['error'] === 'insufficient_balance') {
                    return $this->error(self::API_CODE_INSUFFICIENT_BALANCE);
                }
            }

            Log::channel('mt_server')->info('MT下注成功（Lua原子）', ['order_no' => $orderNo]);

            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], [
                'balance' => round((float)$result['balance'], 2)
            ]);

        } catch (Exception $e) {
            // 游戏交互日志
            logGameInteraction('MT', 'bet', $data ?? [], [
                'error' => $e->getMessage(),
                'ok' => 0,
            ]);

            Log::error('MT bet failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('MT', '下注异常', $e, [
                'params' => $request->post(),
            ]);
            return $this->error(self::API_CODE_FAILURE, $e->getMessage());
        }
    }

    /**
     * 取消下注（Lua原子操作）
     * @param Request $request
     * @return Response
     */
    public function cancelBet(Request $request): Response
    {
        try {
            $params = $request->post();
            $signatureError = $this->validateApiRequest($request);

            if ($signatureError) {
                return $signatureError;
            }

            // 1. 解密和验证
            $data = $this->service->decrypt($params['msg']);
            Log::channel('mt_server')->info('MT取消下注请求（Lua原子）', ['params' => $data]);

            if ($this->service->error) {
                return $this->error($this->service->error);
            }

            // 2. 验证必需参数
            $validationError = $this->validateRequiredParams(
                $data,
                ['user_id', 'bet_sn'],
                '取消下注'
            );
            if ($validationError) {
                return $validationError;
            }

            // 3. 查询玩家
            $player = PlayerCacheService::getByUuid($this->extractPlayerUuid($data['user_id']));
            if (!$player) {
                return $this->error(self::API_CODE_PLAYER_NOT_EXIST);
            }

            $orderNo = (string)($data['bet_sn']);
            $refundAmount = getBetAmountWithFallback('MT', $orderNo, $player->id, $this->service->platform->id);

            // 4. Lua 原子取消
            $luaParams = [
                'order_no' => $orderNo,
                'platform_id' => $this->service->platform->id,
                'refund_amount' => $refundAmount,
                'transaction_type' => TransactionType::CANCEL,
                'original_data' => $data,
            ];

            // 参数验证
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'refund_amount' => ['required', 'numeric', 'min:0'],
                'platform_id' => ['required', 'integer'],
                'transaction_type' => ['required', 'string'],
            ], 'atomicCancel');

            $result = RedisLuaScripts::atomicCancel($player->id, 'MT', $luaParams);

            // 审计日志
            logLuaScriptCall('cancel', 'MT', $player->id, $luaParams);

            // 游戏交互日志
            logGameInteraction('MT', 'cancel', $data, [
                'ok' => $result['ok'],
                'balance' => $result['balance'],
                'order_no' => $orderNo,
                'refund_amount' => $refundAmount,
            ]);

            // 保存取消记录到 Redis
            if ($result['ok'] === 1) {
                \app\service\GameRecordCacheService::saveCancel('MT', [
                    'order_no' => $orderNo,
                    'player_id' => $player->id,
                    'platform_id' => $this->service->platform->id,
                    'refund_amount' => $refundAmount,
                    'original_data' => $data,
                    'balance_before' => $result['old_balance'] ?? 0,
                    'balance_after' => $result['balance'],
                ]);
            }

            // 4. 处理结果
            if ($result['ok'] === 0 && $result['error'] === 'duplicate_order') {
                Log::channel('mt_server')->info('MT取消下注重复请求（Lua检测）', ['order_no' => $orderNo]);
                return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], ['balance' => round((float)$result['balance'], 2)]);
            }

            Log::channel('mt_server')->info('MT取消下注成功（Lua原子）', ['order_no' => $orderNo]);

            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], [
                'balance' => round((float)$result['balance'], 2)
            ]);

        } catch (Exception $e) {
            // 游戏交互日志
            logGameInteraction('MT', 'cancel', $data ?? [], [
                'error' => $e->getMessage(),
                'ok' => 0,
            ]);

            Log::error('MT cancelBet failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('MT', '取消下注异常', $e, [
                'params' => $request->post(),
            ]);
            return $this->error(self::API_CODE_FAILURE, $e->getMessage());
        }
    }

    /**
     * 結算（Lua原子操作）
     * @param Request $request
     * @return Response
     */
    public function betResult(Request $request): Response
    {
        try {
            $params = $request->post();
            $signatureError = $this->validateApiRequest($request);

            if ($signatureError) {
                return $signatureError;
            }

            // 1. 解密和验证
            $data = $this->service->decrypt($params['msg']);
            Log::channel('mt_server')->info('MT结算请求（Lua原子）', ['params' => $data]);

            if ($this->service->error) {
                return $this->error($this->service->error);
            }

            // 2. 验证必需参数
            $validationError = $this->validateRequiredParams(
                $data,
                ['user_id', 'bet_sn'],
                '结算'
            );
            if ($validationError) {
                return $validationError;
            }

            // 3. 查询玩家
            $player = PlayerCacheService::getByUuid($this->extractPlayerUuid($data['user_id']));
            if (!$player) {
                return $this->error(self::API_CODE_PLAYER_NOT_EXIST);
            }

            $orderNo = (string)($data['bet_sn'] ?? '');
            $winMoney = $data['win_money'] ?? 0;
            $diff = $data['profit'] ?? 0;
            $status = $data['status'] ?? null;

            // 3. Lua 原子结算
            $luaParams = [
                'order_no' => $orderNo,
                'platform_id' => $this->service->platform->id,
                'amount' => $winMoney,
                'diff' => $diff,  // MT的win_money就是输赢金额
                'transaction_type' => TransactionType::SETTLE,
                'original_data' => $data,
            ];

            // 参数验证
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'amount' => ['required', 'numeric'],
                'diff' => ['required', 'numeric'],
                'platform_id' => ['required', 'integer'],
                'transaction_type' => ['required', 'string'],
            ], 'atomicSettle');

            $result = RedisLuaScripts::atomicSettle($player->id, 'MT', $luaParams);

            // 审计日志
            logLuaScriptCall('settle', 'MT', $player->id, $luaParams);

            // 游戏交互日志
            logGameInteraction('MT', 'settle', $data, [
                'ok' => $result['ok'],
                'balance' => $result['balance'],
                'order_no' => $orderNo,
                'win_amount' => $winMoney,
            ]);

            // 保存结算记录到 Redis（供 GameRecordSyncWorker 同步和推送）
            if ($result['ok'] === 1) {
                \app\service\GameRecordCacheService::saveSettle('MT', [
                    'order_no' => $orderNo,
                    'player_id' => $player->id,
                    'platform_id' => $this->service->platform->id,
                    'amount' => $winMoney,
                    'diff' => $diff,
                    'game_code' => $data['game_code'] ?? '',
                    'original_data' => $data,
                    // ✅ 传入余额数据供 Worker 推送
                    'balance_before' => $result['old_balance'] ?? 0,
                    'balance_after' => $result['balance'],
                ]);

                // ✅ 结算成功后检查是否爆机，如果爆机则更新状态
                \app\service\WalletService::checkMachineCrashAfterTransaction(
                    $player->id,
                    $result['balance'],
                    $result['old_balance'] ?? null
                );
            }

            // 4. 处理结果
            if ($result['ok'] === 0 && $result['error'] === 'duplicate_order') {
                Log::channel('mt_server')->info('MT结算重复请求（Lua检测）', ['bet_sn' => $orderNo]);
                return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], [
                    'bet_sn' => $orderNo,
                    'balance' => round((float)$result['balance'], 2)
                ]);
            }

            Log::channel('mt_server')->info('MT结算成功（Lua原子）', ['bet_sn' => $orderNo]);

            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], [
                'bet_sn' => $orderNo,
                'balance' => round((float)$result['balance'], 2)
            ]);

        } catch (Exception $e) {
            // 游戏交互日志
            logGameInteraction('MT', 'settle', $data ?? [], [
                'error' => $e->getMessage(),
                'ok' => 0,
            ]);

            Log::error('MT betResult failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('MT', '结算异常', $e, [
                'params' => $request->post(),
            ]);
            return $this->error(self::API_CODE_FAILURE, $e->getMessage());
        }
    }

    /**
     * 重新結算（Lua原子操作）
     * @param Request $request
     * @return Response
     */
    public function reBetResult(Request $request): Response
    {
        try {
            $params = $request->post();
            $signatureError = $this->validateApiRequest($request);

            if ($signatureError) {
                return $signatureError;
            }

            // 1. 解密和验证
            $data = $this->service->decrypt($params['msg']);
            Log::channel('mt_server')->info('MT重新结算请求（Lua原子）', ['params' => $data]);

            if ($this->service->error) {
                return $this->error($this->service->error);
            }

            // 2. 验证必需参数
            $validationError = $this->validateRequiredParams(
                $data,
                ['user_id', 'bet_sn'],
                '重新结算'
            );
            if ($validationError) {
                return $validationError;
            }

            // 3. 查询玩家
            $player = PlayerCacheService::getByUuid($this->extractPlayerUuid($data['user_id']));
            if (!$player) {
                return $this->error(self::API_CODE_PLAYER_NOT_EXIST);
            }

            $orderNo = (string)($data['bet_sn'] ?? '');
            $winMoney = $data['win_money'] ?? 0;
            $profit = $data['profit'] ?? $winMoney;  // profit = win_money - bet_amount

            // 3. Lua 原子重新结算
            $luaParams = [
                'order_no' => $orderNo,
                'platform_id' => $this->service->platform->id,
                'amount' => $winMoney,
                'diff' => $profit,  // ✅ 使用profit（输赢金额）
                'transaction_type' => TransactionType::SETTLE_ADJUST,  // 重新结算标记为调整
                'original_data' => $data,
            ];

            // 参数验证
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'amount' => ['required', 'numeric'],
                'diff' => ['required', 'numeric'],
                'platform_id' => ['required', 'integer'],
                'transaction_type' => ['required', 'string'],
            ], 'atomicSettle');

            $result = RedisLuaScripts::atomicSettle($player->id, 'MT', $luaParams);

            // 审计日志
            logLuaScriptCall('settle', 'MT', $player->id, $luaParams);

            // 游戏交互日志
            logGameInteraction('MT', 'resettle', $data, [
                'ok' => $result['ok'],
                'balance' => $result['balance'],
                'order_no' => $orderNo,
                'win_amount' => $winMoney,
                'profit' => $profit,
            ]);

            // 保存重新结算记录到 Redis（供 GameRecordSyncWorker 同步和推送）
            if ($result['ok'] === 1) {
                \app\service\GameRecordCacheService::saveSettle('MT', [
                    'order_no' => $orderNo,
                    'player_id' => $player->id,
                    'platform_id' => $this->service->platform->id,
                    'amount' => $winMoney,
                    'diff' => $profit,  // ✅ 保存正确的输赢金额
                    'settle_type' => 'adjust',  // 标记为重新结算
                    'game_code' => $data['game_code'] ?? '',
                    'original_data' => $data,
                    'balance_before' => $result['old_balance'] ?? 0,
                    'balance_after' => $result['balance'],
                ]);

                // ✅ 结算成功后检查是否爆机，如果爆机则更新状态
                \app\service\WalletService::checkMachineCrashAfterTransaction(
                    $player->id,
                    $result['balance'],
                    $result['old_balance'] ?? null
                );
            }

            // 4. 处理结果
            if ($result['ok'] === 0 && $result['error'] === 'duplicate_order') {
                Log::channel('mt_server')->info('MT重新结算重复请求（Lua检测）', ['bet_sn' => $orderNo]);
                return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], [
                    'bet_sn' => $orderNo,
                    'balance' => round((float)$result['balance'], 2)
                ]);
            }

            Log::channel('mt_server')->info('MT重新结算成功（Lua原子）', [
                'bet_sn' => $orderNo,
                'win_money' => $winMoney,
                'profit' => $profit,
            ]);

            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], [
                'bet_sn' => $orderNo,
                'balance' => round((float)$result['balance'], 2)
            ]);

        } catch (Exception $e) {
            Log::error('MT reBetResult failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('MT', '重新结算异常', $e, [
                'params' => $request->post(),
            ]);
            return $this->error(self::API_CODE_FAILURE, $e->getMessage());
        }
    }

    /**
     * 送礼/打赏（Lua原子操作）
     * @param Request $request
     * @return Response
     */
    public function gift(Request $request): Response
    {
        try {
            $params = $request->post();
            $signatureError = $this->validateApiRequest($request);

            if ($signatureError) {
                return $signatureError;
            }

            // 1. 解密和验证
            $data = $this->service->decrypt($params['msg']);
            Log::channel('mt_server')->info('MT打赏请求（Lua原子）', ['params' => $data]);

            if ($this->service->error) {
                return $this->error($this->service->error);
            }

            // 2. 验证必需参数
            $validationError = $this->validateRequiredParams(
                $data,
                ['user_id', 'tip_sn', 'money'],
                '打赏'
            );
            if ($validationError) {
                return $validationError;
            }

            // 3. 查询玩家
            $player = PlayerCacheService::getByUuid($this->extractPlayerUuid($data['user_id']));
            if (!$player) {
                return $this->error(self::API_CODE_PLAYER_NOT_EXIST);
            }
            $this->service->player = $player;

            $orderNo = (string)($data['tip_sn'] ?? '');  // MT使用tip_sn
            $giftAmount = $data['money'] ?? 0;

            //判断当前设备是否爆机
            if ($this->service->checkAndHandleMachineCrash()) {
                return $this->error($this->service->error);
            }

            // 3. Lua 原子打赏（打赏是扣款操作，使用bet）
            $luaParams = [
                'order_no' => $orderNo,
                'platform_id' => $this->service->platform->id,
                'amount' => $giftAmount,
                'game_code' => $data['game_code'] ?? 'gift',
                'game_type' => 'gift',
                'game_name' => '打赏',
                'transaction_type' => TransactionType::BET_GIFT,  // 标记为gift类型
                'original_data' => $data,
            ];

            // 参数验证
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'amount' => ['required', 'numeric', 'min:0'],
                'platform_id' => ['required', 'integer'],
                'transaction_type' => ['required', 'string'],
            ], 'atomicBet');

            $result = RedisLuaScripts::atomicBet($player->id, 'MT', $luaParams);

            // 审计日志
            logLuaScriptCall('bet', 'MT', $player->id, $luaParams);

            // 4. 处理结果
            if ($result['ok'] === 1) {
                // Success
            } elseif ($result['ok'] === 0) {
                if ($result['error'] === 'duplicate_order') {
                    Log::channel('mt_server')->info('MT打赏重复请求（Lua检测）', ['tip_sn' => $orderNo]);
                    return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], ['balance' => round((float)$result['balance'], 2)]);
                } elseif ($result['error'] === 'insufficient_balance') {
                    return $this->error(self::API_CODE_INSUFFICIENT_BALANCE);
                }
            }

            Log::channel('mt_server')->info('MT打赏成功（Lua原子）', [
                'tip_sn' => $orderNo,
                'amount' => $giftAmount,
            ]);

            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], [
                'balance' => round((float)$result['balance'], 2)
            ]);

        } catch (Exception $e) {
            Log::error('MT gift failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('MT', '打赏异常', $e, [
                'params' => $request->post(),
            ]);
            return $this->error(self::API_CODE_FAILURE, $e->getMessage());
        }
    }

    /**
     * 成功响应方法
     *
     * @param string $message 响应消息
     * @param array $data 响应数据
     * @param int $httpCode HTTP状态码
     * @return Response
     */
    public function success(string $message = '', array $data = [], int $httpCode = 200): Response
    {
        $responseData = [
            'code' => self::API_CODE_SUCCESS, // 使用业务状态码常量
            'message' => $message ?: self::API_CODE_MAP[self::API_CODE_SUCCESS],
            'timestamp' => time(),
            'data' => $data,
        ];

        return new Response(
            $httpCode,
            ['Content-Type' => 'text/plain'],
            $this->service->encrypt(json_encode($responseData, JSON_UNESCAPED_UNICODE))
        );
    }

    /**
     * 失败响应方法
     *
     * @param string $code 错误码
     * @param string|null $message 自定义错误信息
     * @param array $data 额外数据
     * @param int $httpCode HTTP状态码
     * @return Response
     */
    public function error(string $code, ?string $message = null, array $data = [], int $httpCode = 200): Response
    {
        $responseData = [
            'code' => $code,
            'message' => $message ?: (self::API_CODE_MAP[$code] ?? '未知错误'),
            'timestamp' => time(),
            'data' => $data,
        ];

        return new Response(
            $httpCode,
            ['Content-Type' => 'text/plain'],
            $this->service->encrypt(json_encode($responseData, JSON_UNESCAPED_UNICODE))
        );
    }

    /**
     * 根据业务错误码返回响应
     *
     * @param string $apiCode 业务错误码常量
     * @param array $data 响应数据
     * @param int $httpCode HTTP状态码
     * @return Response
     */
    public function responseWithApiCode(string $apiCode, array $data = [], int $httpCode = 200): Response
    {
        if ($apiCode === self::API_CODE_SUCCESS) {
            return $this->success(self::API_CODE_MAP[$apiCode], $data, $httpCode);
        }

        return $this->error($apiCode, self::API_CODE_MAP[$apiCode] ?? null, $data, $httpCode);
    }

    /**
     * 验证 MT 商户 API 请求标头与签名
     */
    private function validateApiRequest(Request $request): ?Response
    {
        $params = $request->post();
        $msg = $params['msg'] ?? '';
        $apici = (string) $request->header('APICI', '');
        $apisi = strtolower((string) $request->header('APISI', ''));
        $apits = (string) $request->header('APITS', '');

        if ($msg === '' || $apici === '' || $apisi === '' || $apits === '') {
            return $this->error(self::API_CODE_INVALID_PARAM);
        }

        if (!ctype_digit($apits) || abs(time() - (int) $apits) > 30) {
            return $this->error(self::API_CODE_INVALID_PARAM);
        }

        $config = config('game_platform.MT');

        if (($config['client_id'] ?? '') === '' || !hash_equals((string) $config['client_id'], $apici)) {
            return $this->error(self::API_CODE_INVALID_PARAM);
        }

        $expectedSignature = md5(
            $apits .
            ($config['client_secret'] ?? '') .
            $apici .
            $msg
        );

        if (!hash_equals($expectedSignature, $apisi)) {
            return $this->error(self::API_CODE_DECRYPT_ERROR);
        }

        return null;
    }

    /**
     * 验证必需参数
     *
     * @param array $data 解密后的数据
     * @param array $requiredFields 必需字段列表
     * @param string $action 操作名称（用于日志）
     * @return Response|null 如果验证失败返回错误响应，成功返回 null
     */
    private function validateRequiredParams(array $data, array $requiredFields, string $action): ?Response
    {
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || $data[$field] === null || $data[$field] === '') {
                Log::channel('mt_server')->error("MT{$action}请求缺少{$field}参数", [
                    'data' => $data,
                    'required_fields' => $requiredFields,
                    'action' => $action,
                ]);
                return $this->error(self::API_CODE_INVALID_PARAM, "缺少{$field}参数");
            }
        }

        return null;
    }
}