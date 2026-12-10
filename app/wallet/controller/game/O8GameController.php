<?php

namespace app\wallet\controller\game;

use app\Constants\TransactionType;
use app\model\GameExtend;
use app\model\PlayGameRecord;
use app\model\Player;
use app\service\game\GameServiceFactory;
use app\service\game\GameServiceInterface;
use app\service\game\O8ServiceInterface;
use app\service\game\SingleWalletServiceInterface;
use app\service\RedisLuaScripts;
use Exception;
use Firebase\JWT\JWT;
use support\Log;
use support\Request;
use support\Response;

/**
 * O8平台
 */
class O8GameController
{
    use TelegramAlertTrait;

    // 1. 使用常量定义状态码，更符合常量的语义
    public const API_CODE_SUCCESS = 0;
    public const API_CODE_TRANSACTIONID_DUPLICATE = 1;
    public const API_CODE_AMOUNT_OVER_BALANCE = 2;
    public const API_CODE_REFERENCEID_NOT_FOUND = 3;
    public const API_CODE_TOKEN_DOES_NOT_EXIST = 4;
    public const API_CODE_AUTHTOKEN_EXPIRED = 5;
    public const API_CODE_SESSION_TOKEN_EXPIRED = 6;
    public const API_CODE_TARGET_ID_NOT_FOUND = 7;
    public const API_CODE_ACCOUNT_LOCKED = 8;
    public const API_CODE_CERTIFICATE_ERROR = 10;
    public const API_CODE_REQUEST_A_TIMEOUT = 11;
    public const API_CODE_DATABASE_ERROR = 12;
    public const API_CODE_TRANSACTION_NOT_EXIST = 600;
    public const API_CODE_TRANSACTION_ALREADY_CANCELLED = 610;
    public const API_CODE_WAGER_TOO_EXPENSIVE = 100;


    // 2. 将状态码映射移到私有常量或属性
    public const API_CODE_MAP = [
        self::API_CODE_SUCCESS => 'Success',
        self::API_CODE_TRANSACTIONID_DUPLICATE => '交易識別碼重複',
        self::API_CODE_AMOUNT_OVER_BALANCE => '餘額不足',
        self::API_CODE_REFERENCEID_NOT_FOUND => '參考編號不存在',
        self::API_CODE_TOKEN_DOES_NOT_EXIST => '令牌無效',
        self::API_CODE_AUTHTOKEN_EXPIRED => '身份令牌不存在',
        self::API_CODE_SESSION_TOKEN_EXPIRED => '對話令牌不存在',
        self::API_CODE_TARGET_ID_NOT_FOUND => '目標交易ID不存在',
        self::API_CODE_ACCOUNT_LOCKED => '帳戶鎖定',
        self::API_CODE_CERTIFICATE_ERROR => 'Token has expired',
        self::API_CODE_REQUEST_A_TIMEOUT => '請求逾時',
        self::API_CODE_DATABASE_ERROR => '數據庫錯誤',
        self::API_CODE_TRANSACTION_NOT_EXIST => 'Transaction does not exist',
        self::API_CODE_TRANSACTION_ALREADY_CANCELLED => 'Transaction has already been cancelled',
        self::API_CODE_WAGER_TOO_EXPENSIVE => 'Insufficient funds to perform the operation',
    ];

    /** 下注记录 Redis Key 前缀（与 RedisLuaScripts/GameRecordCacheService 保持一致） */
    private const BET_RECORD_PREFIX = 'game:record:bet:O8:';

    /** 结算兜底记录 Redis Key 前缀 */
    private const SETTLE_RECORD_PREFIX = 'game:record:settle:O8:';

    /**
     * 同局关联标识字段（按反查优先级排列）。
     * refptxid 指向的可能是上一笔交易的 ptxid（链式），同局交易还共享 roundid/externalroundid，
     * 因此同局所有标识都登记映射、都参与反查，保证一局只归并到一条订单。
     * ⚠️ 不可放入 externalgameid/gamecode 等游戏级字段——同游戏所有局都会被并成一单。
     */
    private const LINK_FIELDS = ['refptxid', 'roundid', 'externalroundid', 'betid', 'txid', 'ptxid'];

    /** 同局交易归并映射：refptxid / 子交易 ptxid → 主订单号 */
    private const TX_MAP_PREFIX = 'o8:tx:map:';

    /** 同局交易归并映射 TTL（与下注记录同生命周期，1 小时内同局回调足够） */
    private const TX_MAP_TTL = 3600;

    /** 排除签名验证的接口 */
    protected array $noNeedSign = [];

    /**
     * @var O8ServiceInterface
     */
    private GameServiceInterface|SingleWalletServiceInterface $service;

    private $logger;

    /** 请求内已查过的数据库主单（order_no → PlayGameRecord），避免同单重复 SELECT */
    private array $dbOrderMemo = [];

    public function __construct()
    {
        $this->service = GameServiceFactory::createService(GameServiceFactory::TYPE_O8);
        $this->logger = Log::channel('o8_server');
    }


    /**
     * 获取玩家钱包
     * @param Request $request
     * @return Response
     * @throws Exception
     */
    public function token(Request $request): Response
    {
        try {
            $params = $request->post();

            $this->logger->info('o8_server 获取token', ['params' => $params]);

            $clientId = $params['client_id'];
            $clientSecret = $params['client_secret'];
            $grantType = $params['grant_type'];
            $scope = $params['scope'];

            $SessionTokenPayload = [
                'grant_type' => $grantType, // 签发时间
                'scope' => $scope, // 签发时间
                'iat' => time(), // 签发时间
                'nbf' => time(), // 某个时间点后才能访问
                'exp' => time() + 3600, // 过期时间
            ];

            $key = $clientId . $clientSecret;
            $token = JWT::encode($SessionTokenPayload, $key, 'HS256');


            // 3. 使用常量获取状态码描述
            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], [
                'access_token' => $token,
                'token_type' => 'Bearer',
                'expires_in' => 3600,
                'scope' => 'wallet',
            ]);
        } catch (Exception $e) {
            Log::error('O8 token failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            $this->sendTelegramAlert('O8', '获取Token异常', $e, ['params' => $request->post()]);
            return $this->error(self::API_CODE_CERTIFICATE_ERROR);
        }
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
            $token = request()->header('authorization');

            $this->logger->info('o8_server余额查询记录', ['params' => $params, 'token' => $token]);

            $this->service->verifyToken($token);
            $users = $params['users'];

            // ✅ 性能优化：批量查询玩家和余额，避免 N+1 问题
            $userIds = array_column($users, 'userid');

            // 1. 批量查询玩家（1 次数据库查询）
            $players = Player::query()->whereIn('uuid', $userIds)->get()->keyBy('uuid');

            // 2. 批量查询余额（使用 WalletService::getBatchBalance）
            $playerIds = $players->pluck('id')->toArray();
            $balances = \app\service\WalletService::getBatchBalance($playerIds);

            $this->logger->info('O8余额查询:余额数据', ['balances' => $balances]);

            // 3. 组装返回数据
            $return = [];
            foreach ($users as $user) {
                $player = $players->get($user['userid']);
                if (!$player) {
                    continue;
                }

                $balance = $balances[$player->id] ?? 0;
                $return['users'][] = [
                    'userid' => $user['userid'],
                    'wallets' => [
                        ['code' => 'MainWallet', 'bal' => round((float)$balance, 2), 'cur' => 'TWD']
                    ]
                ];
            }

            // 3. 使用常量获取状态码描述
            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], $return);
        } catch (Exception $e) {
            Log::error('O8 balance failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            $this->sendTelegramAlert('O8', '余额查询异常', $e, ['params' => $request->post()]);
            return $this->error(self::API_CODE_DATABASE_ERROR);
        }
    }

    /**
     * 下注（Lua原子操作 - 批量处理）
     * @param Request $request
     * @return Response
     * @throws Exception
     */
    public function bet(Request $request): Response
    {
        try {
            $params = $request->post();
            $token = request()->header('authorization');

            $this->logger->info('o8_server下注请求（Lua原子）', ['params' => $params, 'token' => $token]);

            $this->service->verifyToken($token);

            $orders = $params['transactions'];
            $return = ['transactions' => []];

            // ✅ 批量预载玩家（一次查询，避免批次内逐条查库 N+1）
            $players = $this->preloadPlayers($orders);

            // 批量处理每个订单（每个订单一次 Lua 原子操作）
            foreach ($orders as $order) {
                /** @var Player $player */
                $player = $players->get((string)($order['userid'] ?? ''));
                if (empty($player)) {
                    continue;
                }
                $this->service->player = $player;

                $orderNo = (string)$order['ptxid'];
                $refPtxid = (string)($order['refptxid'] ?? '');
                $bet = $order['amt'];  // 下注金额（元）

                // ✅ 同局归并：按关联标识（refptxid/局号等）查已存在的主单
                // （交易映射 → 下注记录 → 数据库），命中则本笔 bet 累加进主单，一局只产一条订单
                $mergeOrderNo = $this->resolveMergeTarget($order, (int)$player->id, $orderNo);

                //判断当前设备是否爆机
                if ($this->service->checkAndHandleMachineCrash()) {
                    return $this->error($this->service->error);
                }

                // 查询平台ID（gamecode 经 GameExtend 映射，下注/结算/取消保持一致）
                $platformId = $this->resolvePlatformId($order);

                // Lua 原子下注（传入"元"，RedisLuaScripts 内部会转为"分"）
                $luaParams = [
                    'order_no' => $orderNo,
                    'platform_id' => $platformId,
                    'amount' => $bet,  // ✅ 传入"元"
                    'game_code' => $order['gamecode'],
                    'transaction_type' => TransactionType::BET,
                    'original_data' => $order,
                ];

                // 参数验证
                validateLuaScriptParams($luaParams, [
                    'order_no' => ['required', 'string'],
                    'amount' => ['required', 'numeric', 'min:0'],
                    'platform_id' => ['required', 'integer'],
                    'transaction_type' => ['required', 'string'],
                ], 'atomicBet');

                $result = RedisLuaScripts::atomicBet($player->id, 'O8', $luaParams);

                // 审计日志
                logLuaScriptCall('bet', 'O8', $player->id, $luaParams);
                // 游戏交互日志
                logGameInteraction('O8', 'bet', $params, [
                    'ok' => $result['ok'],
                    'balance' => $result['balance'],
                    'order_no' => $orderNo,
                    'merge_order_no' => $mergeOrderNo,
                ]);


                if ($result['ok'] === 0) {
                    if ($result['error'] === 'duplicate_order') {
                        $this->logger->info('O8下注重复请求（Lua检测）', ['order_no' => $orderNo]);
                        // ✅ 重复订单不是错误：返回 dup: true
                        $return['transactions'][] = [
                            'txid' => $orderNo,
                            'ptxid' => $order['ptxid'],
                            'dup' => true
                        ];
                        continue;
                    }

                    if ($result['error'] === 'insufficient_balance') {
                        $this->logger->warning('O8下注失败：余额不足', [
                            'order_no' => $orderNo,
                            'bet_amount' => $bet,
                            'balance' => $result['balance']
                        ]);
                        // ✅ 部分失败：在该 transaction 中返回 err（不包括 bal, cur, dup）
                        return $this->error(self::API_CODE_WAGER_TOO_EXPENSIVE);
                    }

                    // ✅ 未知错误：在该 transaction 中返回 err
                    $this->logger->error('O8下注失败：未知错误', [
                        'order_no' => $orderNo,
                        'error' => $result['error'],
                        'result' => $result
                    ]);
                    $return['transactions'][] = [
                        'txid' => $orderNo,
                        'ptxid' => $order['ptxid'],
                        'err' => self::API_CODE_DATABASE_ERROR,
                        'errdesc' => self::API_CODE_MAP[self::API_CODE_DATABASE_ERROR]
                    ];
                    continue;
                }

                // 保存下注记录（供 GameRecordSyncWorker 同步和推送）
                if ($result['ok'] === 1) {
                    if ($mergeOrderNo !== null && $mergeOrderNo !== $orderNo) {
                        // 同局追加下注：bet 累加进主单，不产生第二条订单
                        $merged = $this->mergeBetIntoOrder(
                            $mergeOrderNo,
                            (int)$player->id,
                            (float)$bet,
                            (float)$result['balance']
                        );
                        if ($merged) {
                            // 子交易记录只用于资金幂等（不入同步队列），标记并入主单供后续归并反查
                            \support\Redis::hSet(self::BET_RECORD_PREFIX . $orderNo, 'merged_into', $mergeOrderNo);
                            $this->rememberOrderLinks($order, $mergeOrderNo);
                            $this->logger->info('O8同局下注归并进主单', [
                                'order_no' => $orderNo,
                                'merge_order_no' => $mergeOrderNo,
                                'bet' => $bet,
                            ]);
                        } else {
                            // 主单丢失（TTL 过期等）：回退独立订单，数据不丢失
                            $this->logger->warning('O8同局下注归并失败：主单不存在，回退独立订单', [
                                'order_no' => $orderNo,
                                'refptxid' => $refPtxid,
                            ]);
                            \app\service\GameRecordCacheService::saveBet('O8', [
                                'order_no' => $orderNo,
                                'player_id' => $player->id,
                                'platform_id' => $platformId,
                                'amount' => $bet,
                                'game_code' => $order['gamecode'] ?? '',
                                'original_data' => $order,
                                'balance_before' => $result['old_balance'] ?? 0,
                                'balance_after' => $result['balance'],
                            ]);
                            $this->rememberOrderLinks($order, $orderNo);
                        }
                    } else {
                        \app\service\GameRecordCacheService::saveBet('O8', [
                            'order_no' => $orderNo,
                            'player_id' => $player->id,
                            'platform_id' => $platformId,
                            'amount' => $bet,
                            'game_code' => $order['gamecode'] ?? '',
                            'original_data' => $order,
                            'balance_before' => $result['old_balance'] ?? 0,
                            'balance_after' => $result['balance'],
                        ]);
                        // 登记同局映射：后续下注/派彩按任一关联标识归并到本单
                        $this->rememberOrderLinks($order, $orderNo);
                    }
                }

                $return['transactions'][] = [
                    'txid' => $orderNo,
                    'ptxid' => $order['ptxid'],
                    'bal' => round((float)$result['balance'], 2),
                    'cur' => 'TWD',
                    'dup' => false
                ];
            }

            $this->logger->info('O8下注成功（Lua原子）', ['count' => count($orders),'return'=>$return]);

            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], $return);
        } catch (Exception $e) {
            Log::error('O8 bet failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            $this->sendTelegramAlert('O8', '下注异常', $e, ['params' => $request->post()]);
            return $this->error(self::API_CODE_DATABASE_ERROR);
        }
    }

    /**
     * 結算（Lua原子操作 - 批量处理）
     * @param Request $request
     * @return Response
     */
    public function betResult(Request $request): Response
    {
        try {
            $params = $request->post();
            $token = request()->header('authorization');

            $this->logger->info('o8_server结算请求（Lua原子）', ['params' => $params, 'token' => $token]);

            $this->service->verifyToken($token);

            $orders = $params['transactions'];
            $return = ['transactions' => []];

            // ✅ 批量预载玩家（一次查询，避免批次内逐条查库 N+1）
            $players = $this->preloadPlayers($orders);

            // 批量处理每个订单（每个订单一次 Lua 原子操作）
            foreach ($orders as $order) {
                /** @var Player $player */
                $player = $players->get((string)($order['userid'] ?? ''));
                if (empty($player)) {
                    continue;
                }

                $orderNo = (string)($order['refptxid'] ?? '');
                $ptxid = (string)($order['ptxid'] ?? '');
                $txtype = $order['txtype'];
                $refPtxid = $orderNo;

                // ✅ 同局归并：按关联标识（refptxid/局号等）查已存在的主单
                // （交易映射 → 下注记录 → 数据库），一局只产一条订单
                $mergeOrderNo = $this->resolveMergeTarget($order, (int)$player->id, $ptxid);

                // ✅ 根据 txtype 区分 settle 和 cancel 操作
                if ($txtype == 560) {
                    // Cancel 操作：从 Redis 读取原始下注金额
                    // 归并子单按其自身 ptxid 找记录（原子下注留下的幂等记录）；否则回退到主单
                    $cancelOrderNo = $refPtxid;
                    $betRecordKey = $this->existingRecordKey($refPtxid);
                    if ($betRecordKey === null) {
                        $cancelOrderNo = $mergeOrderNo ?? ($refPtxid !== '' ? $refPtxid : $ptxid);
                        $betRecordKey = $this->existingRecordKey($cancelOrderNo) ?? self::BET_RECORD_PREFIX . $cancelOrderNo;
                    }
                    if (!\support\Redis::exists($betRecordKey)) {
                        $this->logger->warning('O8取消交易失败：交易不存在', ['refptxid' => $orderNo]);
                        $currentBalance = \app\service\WalletService::getBalance($player->id);
                        $return['transactions'][] = [
                            'txid' => $orderNo,
                            'ptxid' => $order['ptxid'],
                            'bal' => round((float)$currentBalance, 2),
                            'cur' => 'TWD',
                            'dup' => false,
                            'err' => self::API_CODE_TRANSACTION_NOT_EXIST,
                            'errdesc' => self::API_CODE_MAP[self::API_CODE_TRANSACTION_NOT_EXIST]
                        ];
                        continue;
                    }

                    // 从 Redis 读取原始下注金额
                    // 🎯 单位转换：Redis存储的是"分"，转换为"元"
                    $amountInCents = (int)\support\Redis::hGet($betRecordKey, 'amount');
                    $originalBetAmount = round($amountInCents / 100, 2);

                    if ($originalBetAmount <= 0) {
                        $this->logger->error('O8取消交易失败：无法读取原始下注金额', [
                            'refptxid' => $orderNo,
                            'redis_key' => $betRecordKey
                        ]);
                        $currentBalance = \app\service\WalletService::getBalance($player->id);
                        $return['transactions'][] = [
                            'txid' => $orderNo,
                            'ptxid' => $order['ptxid'],
                            'bal' => round((float)$currentBalance, 2),
                            'cur' => 'TWD',
                            'dup' => false,
                            'err' => self::API_CODE_DATABASE_ERROR,
                            'errdesc' => self::API_CODE_MAP[self::API_CODE_DATABASE_ERROR]
                        ];
                        continue;
                    }

                    // 验证平台传入的金额是否一致
                    $platformAmt = $order['amt'] ?? 0;
                    if (abs($platformAmt - $originalBetAmount) > 0.01) {
                        $this->logger->warning('O8取消交易：平台传入金额与原始下注金额不一致', [
                            'refptxid' => $orderNo,
                            'platform_amt' => $platformAmt,
                            'original_bet_amount' => $originalBetAmount,
                            'diff' => $platformAmt - $originalBetAmount
                        ]);
                    }

                    // 使用原始下注金额作为退款金额（元）
                    $refundAmount = $originalBetAmount;

                    // Lua 原子取消（传入"元"，RedisLuaScripts 内部会转为"分"）
                    $luaParams = [
                        'order_no' => $cancelOrderNo,
                        'platform_id' => $this->resolvePlatformId($order),
                        'refund_amount' => $refundAmount,  // ✅ 传入"元"
                        'transaction_type' => TransactionType::CANCEL_REFUND,
                        'original_data' => $order,
                    ];

                    // 参数验证
                    validateLuaScriptParams($luaParams, [
                        'order_no' => ['required', 'string'],
                        'refund_amount' => ['required', 'numeric', 'min:0'],
                        'platform_id' => ['required', 'integer'],
                        'transaction_type' => ['required', 'string'],
                    ], 'atomicCancel');

                    $result = RedisLuaScripts::atomicCancel($player->id, 'O8', $luaParams);

                    // 审计日志
                    logLuaScriptCall('cancel', 'O8', $player->id, $luaParams);

                    // 处理 Lua 返回的错误
                    if ($result['ok'] === 0) {
                        $currentBalance = $result['balance'] ?? \app\service\WalletService::getBalance($player->id);

                        if ($result['error'] === 'order_not_found') {
                            $this->logger->warning('O8取消交易失败：订单不存在', ['refptxid' => $orderNo]);
                            $return['transactions'][] = [
                                'txid' => $orderNo,
                                'ptxid' => $order['ptxid'],
                                'bal' => round((float)$currentBalance, 2),
                                'cur' => 'TWD',
                                'dup' => false,
                                'err' => self::API_CODE_TRANSACTION_NOT_EXIST,
                                'errdesc' => self::API_CODE_MAP[self::API_CODE_TRANSACTION_NOT_EXIST]
                            ];
                            continue;
                        }

                        if ($result['error'] === 'duplicate_cancel') {
                            $this->logger->info('O8取消交易重复请求（Lua检测）', ['refptxid' => $orderNo]);
                            $return['transactions'][] = [
                                'txid' => $orderNo,
                                'ptxid' => $order['ptxid'],
                                'bal' => round((float)$currentBalance, 2),
                                'cur' => 'TWD',
                                'dup' => true
                            ];
                            continue;
                        }

                        // 其他错误
                        $this->logger->error('O8取消交易失败', ['refptxid' => $orderNo, 'error' => $result['error']]);
                        $return['transactions'][] = [
                            'txid' => $orderNo,
                            'ptxid' => $order['ptxid'],
                            'bal' => round((float)$currentBalance, 2),
                            'cur' => 'TWD',
                            'dup' => false,
                            'err' => self::API_CODE_DATABASE_ERROR,
                            'errdesc' => self::API_CODE_MAP[self::API_CODE_DATABASE_ERROR]
                        ];
                        continue;
                    }

                    // 保存取消记录到 Redis
                    if ($result['ok'] === 1) {
                        \app\service\GameRecordCacheService::saveCancel('O8', [
                            'order_no' => $cancelOrderNo,
                            'player_id' => $player->id,
                            'platform_id' => $this->resolvePlatformId($order),
                            'refund_amount' => $refundAmount,
                            'original_data' => $order,
                            'balance_before' => $result['old_balance'] ?? 0,
                            'balance_after' => $result['balance'],
                        ]);

                        // 归并子单撤销：主单 bet 同步扣减，避免同局汇总金额虚高
                        $mergedInto = (string)\support\Redis::hGet($betRecordKey, 'merged_into');
                        if ($mergedInto !== '') {
                            $this->mergeBetIntoOrder(
                                $mergedInto,
                                (int)$player->id,
                                -$refundAmount,
                                (float)$result['balance']
                            );
                            $this->logger->info('O8归并子单撤销，主单bet扣减', [
                                'order_no' => $cancelOrderNo,
                                'merge_order_no' => $mergedInto,
                                'refund_amount' => $refundAmount,
                            ]);
                        }
                    }

                    $this->logger->info('O8取消交易成功（Lua原子）', ['refptxid' => $orderNo]);

                    $return['transactions'][] = [
                        'txid' => $orderNo,
                        'ptxid' => $order['ptxid'],
                        'bal' => round((float)$result['balance'], 2),
                        'cur' => 'TWD',
                        'dup' => false
                    ];
                    continue;
                }

                // ✅ Settle 操作：直接使用 O8 传入的 amt 字段（派彩金额）
                // O8 API 字段含义：
                // - amt: 派彩金额（本笔返还给玩家的金额，含本金；同局多段派彩逐笔累加）
                // - turnover: 累计流水（统计用）
                // - ggr: 累计GGR（统计用）
                $settleAmount = $order['amt'] ?? 0;  // 派彩金额（元）

                if ($mergeOrderNo !== null) {
                    // ✅ 同局派彩归并：资金以本笔 ptxid 幂等入账（多段派彩各入账一次），
                    // win 累加进主单、diff = win − bet 汇总，不产生第二条订单
                    $luaParams = [
                        'order_no' => $ptxid,   // 本笔派彩唯一幂等键
                        'platform_id' => $this->resolvePlatformId($order),
                        'amount' => $settleAmount,
                        'diff' => $settleAmount,
                        'transaction_type' => TransactionType::SETTLE,
                        'original_data' => $order,
                    ];

                    validateLuaScriptParams($luaParams, [
                        'order_no' => ['required', 'string'],
                        'amount' => ['required', 'numeric'],
                        'diff' => ['required', 'numeric'],
                        'platform_id' => ['required', 'integer'],
                        'transaction_type' => ['required', 'string'],
                    ], 'atomicSettle');

                    $result = RedisLuaScripts::atomicSettle($player->id, 'O8', $luaParams);

                    // 审计日志
                    logLuaScriptCall('settle', 'O8', $player->id, $luaParams);

                    if ($result['ok'] === 0 && in_array($result['error'], ['duplicate_order', 'duplicate_settle'], true)) {
                        $this->logger->info('O8结算重复请求（Lua检测）', [
                            'order_no' => $ptxid,
                            'merge_order_no' => $mergeOrderNo,
                        ]);
                        $return['transactions'][] = [
                            'txid' => $orderNo,
                            'ptxid' => $order['ptxid'],
                            'bal' => round((float)$result['balance'], 2),
                            'cur' => 'TWD',
                            'dup' => true
                        ];
                        continue;
                    }

                    if ($result['ok'] === 0) {
                        // 其他错误：该笔派彩未入账，按交易粒度返回 err
                        $this->logger->error('O8同局派彩归并失败：入账未执行', [
                            'order_no' => $ptxid,
                            'merge_order_no' => $mergeOrderNo,
                            'error' => $result['error'] ?? 'unknown',
                        ]);
                        $return['transactions'][] = [
                            'txid' => $orderNo,
                            'ptxid' => $order['ptxid'],
                            'bal' => round((float)($result['balance'] ?? 0), 2),
                            'cur' => 'TWD',
                            'dup' => false,
                            'err' => self::API_CODE_DATABASE_ERROR,
                            'errdesc' => self::API_CODE_MAP[self::API_CODE_DATABASE_ERROR]
                        ];
                        continue;
                    }

                    if ($result['ok'] === 1) {
                        $merged = $this->mergeSettleIntoOrder(
                            $mergeOrderNo,
                            (int)$player->id,
                            (float)$settleAmount,
                            $order
                        );
                        if (!$merged) {
                            // 主单彻底丢失：回退独立结算单，派彩数据不丢失
                            $this->logger->warning('O8同局派彩归并失败：主单不存在，回退独立结算单', [
                                'order_no' => $ptxid,
                                'refptxid' => $refPtxid,
                            ]);
                            \app\service\GameRecordCacheService::saveSettle('O8', [
                                'order_no' => $ptxid,
                                'player_id' => $player->id,
                                'platform_id' => $this->resolvePlatformId($order),
                                'amount' => $settleAmount,
                                'diff' => $settleAmount,
                                'game_code' => $order['gamecode'] ?? '',
                                'original_data' => $order,
                                'balance_before' => $result['old_balance'] ?? 0,
                                'balance_after' => $result['balance'],
                            ]);
                            // 后续同局交易归并到本兜底单，避免再出第二条
                            $this->rememberOrderLinks($order, $ptxid);
                        } else {
                            $this->logger->info('O8同局派彩归并进主单', [
                                'order_no' => $ptxid,
                                'merge_order_no' => $mergeOrderNo,
                                'win' => $settleAmount,
                            ]);
                            $this->rememberOrderLinks($order, $mergeOrderNo);
                        }

                        // ✅ 结算成功后检查是否爆机，如果爆机则更新状态
                        \app\service\WalletService::checkMachineCrashAfterTransaction(
                            $player->id,
                            $result['balance'],
                            $result['old_balance'] ?? null
                        );
                    }

                    $return['transactions'][] = [
                        'txid' => $orderNo,
                        'ptxid' => $order['ptxid'],
                        'bal' => round((float)($result['balance'] ?? 0), 2),
                        'cur' => 'TWD',
                        'dup' => false
                    ];
                    continue;
                }

                // 无已有主单（refptxid 为空 / 归并未命中）：独立结算兜底
                // order_no 取 refptxid，为空时用 ptxid，避免写坏单号
                $standaloneOrderNo = $refPtxid !== '' ? $refPtxid : $ptxid;

                // 计算实际变化金额（用于统计）
                // diff = 派彩金额 - 下注金额 = amt - (从Redis读取的原始下注金额)
                $betRecordKey = self::BET_RECORD_PREFIX . $standaloneOrderNo;
                $originalBetAmount = 0;
                if (\support\Redis::exists($betRecordKey)) {
                    // 🎯 单位转换：Redis存储的是"分"，转换为"元"用于计算 diff
                    $amountInCents = (int)\support\Redis::hGet($betRecordKey, 'amount');
                    $originalBetAmount = round($amountInCents / 100, 2);
                }

                // 计算输赢差额（元）
                $diffAmount = bcsub($settleAmount, $originalBetAmount, 2);

                // Lua 原子结算（传入"元"，RedisLuaScripts 内部会转为"分"）
                $luaParams = [
                    'order_no' => $standaloneOrderNo,
                    'platform_id' => $this->resolvePlatformId($order),
                    'amount' => $settleAmount,  // ✅ 传入"元"
                    'diff' => $diffAmount,      // ✅ 传入"元"
                    'transaction_type' => TransactionType::SETTLE,
                    'original_data' => $order,
                ];

                // 参数验证
                validateLuaScriptParams($luaParams, [
                    'order_no' => ['required', 'string'],
                    'amount' => ['required', 'numeric'],
                    'diff' => ['required', 'numeric'],
                    'platform_id' => ['required', 'integer'],
                    'transaction_type' => ['required', 'string'],
                ], 'atomicSettle');

                $result = RedisLuaScripts::atomicSettle($player->id, 'O8', $luaParams);

                // 审计日志
                logLuaScriptCall('settle', 'O8', $player->id, $luaParams);

                if ($result['ok'] === 0 && in_array($result['error'], ['duplicate_order', 'duplicate_settle'], true)) {
                    $this->logger->info('O8结算重复请求（Lua检测）', ['order_no' => $standaloneOrderNo]);
                    $return['transactions'][] = [
                        'txid' => $orderNo,
                        'ptxid' => $order['ptxid'],
                        'bal' => round((float)$result['balance'], 2),
                        'cur' => 'TWD',
                        'dup' => true
                    ];
                    continue;
                }

                // 保存结算记录到 Redis（供 GameRecordSyncWorker 同步和推送）
                if ($result['ok'] === 1) {
                    \app\service\GameRecordCacheService::saveSettle('O8', [
                        'order_no' => $standaloneOrderNo,
                        'player_id' => $player->id,
                        'platform_id' => $this->resolvePlatformId($order),
                        'amount' => $settleAmount,  // ✅ 传入"元"（虽然不会被使用，但保持一致）
                        'diff' => $diffAmount,      // ✅ 传入"元"
                        'game_code' => $order['gamecode'] ?? '',
                        'original_data' => $order,
                        'balance_before' => $result['old_balance'] ?? 0,
                        'balance_after' => $result['balance'],
                    ]);
                    // 登记同局映射：后到的下注/派彩归并到本单，不再出第二条
                    $this->rememberOrderLinks($order, $standaloneOrderNo);

                    // ✅ 结算成功后检查是否爆机，如果爆机则更新状态
                    \app\service\WalletService::checkMachineCrashAfterTransaction(
                        $player->id,
                        $result['balance'],
                        $result['old_balance'] ?? null
                    );
                }

                $return['transactions'][] = [
                    'txid' => $orderNo,
                    'ptxid' => $order['ptxid'],
                    'bal' => round((float)$result['balance'], 2),
                    'cur' => 'TWD',
                    'dup' => false
                ];
            }

            $this->logger->info('O8结算成功（Lua原子）', ['count' => count($orders),'return'=>$return]);

            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], $return);
        } catch (Exception $e) {
            Log::error('O8 betResult failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            $this->sendTelegramAlert('O8', '结算异常', $e, ['params' => $request->post()]);
            return $this->error(self::API_CODE_DATABASE_ERROR);
        }
    }

    /**
     * UGS Cancel接口 - 取消失败的Debit操作
     * @param Request $request
     * @return Response
     */
    public function cancel(Request $request): Response
    {
        try {
            $params = $request->post();
            $token = request()->header('authorization');

            $this->logger->info('O8取消交易请求（Lua原子）', ['params' => $params, 'token' => $token]);

            $this->service->verifyToken($token);

            $orders = $params['transactions'];
            $return = ['transactions' => []];

            // ✅ 批量预载玩家（一次查询，避免批次内逐条查库 N+1）
            $players = $this->preloadPlayers($orders);

            foreach ($orders as $order) {
                /** @var Player $player */
                $player = $players->get((string)($order['userid'] ?? ''));
                if (empty($player)) {
                    $return['transactions'][] = [
                        'txid' => '',
                        'ptxid' => $order['refptxid'],
                        'bal' => 0,
                        'cur' => 'TWD',
                        'dup' => false,
                        'err' => self::API_CODE_TARGET_ID_NOT_FOUND,
                        'errdesc' => self::API_CODE_MAP[self::API_CODE_TARGET_ID_NOT_FOUND]
                    ];
                    continue;
                }

                $refPtxid = (string)($order['refptxid'] ?? '');
                $refundAmount = $order['amt'] ?? 0;
                $refundAmountInCents = (int)round($refundAmount * 100);

                // UGS规范：检查订单是否存在（Lua未返回此错误）
                // 归并子单保留自身幂等记录；refptxid 指向同局主单时经映射/数据库反查
                $cancelOrderNo = $refPtxid;
                $betRecordKey = $this->existingRecordKey($refPtxid);
                if ($betRecordKey === null) {
                    $cancelOrderNo = $this->resolveMergeTarget($order, (int)$player->id, '')
                        ?? ($refPtxid !== '' ? $refPtxid : (string)($order['ptxid'] ?? ''));
                    $betRecordKey = $this->existingRecordKey($cancelOrderNo) ?? self::BET_RECORD_PREFIX . $cancelOrderNo;
                }
                if (!\support\Redis::exists($betRecordKey)) {
                    $this->logger->warning('O8取消交易失败：交易不存在', ['refptxid' => $refPtxid]);
                    $currentBalance = \app\service\WalletService::getBalance($player->id);
                    $return['transactions'][] = [
                        'txid' => $refPtxid,
                        'ptxid' => $order['refptxid'],
                        'bal' => round((float)$currentBalance, 2),
                        'cur' => 'TWD',
                        'dup' => false,
                        'err' => self::API_CODE_TRANSACTION_NOT_EXIST,
                        'errdesc' => self::API_CODE_MAP[self::API_CODE_TRANSACTION_NOT_EXIST]
                    ];
                    continue;
                }

                // UGS规范：检查订单是否已取消（Lua未返回此错误）
                $transactionType = \support\Redis::hGet($betRecordKey, 'transaction_type');
                if ($transactionType === 'cancel' || $transactionType === 'refund') {
                    $this->logger->info('O8取消交易失败：已被取消', ['refptxid' => $refPtxid]);
                    $currentBalance = \app\service\WalletService::getBalance($player->id);
                    $return['transactions'][] = [
                        'txid' => $refPtxid,
                        'ptxid' => $order['refptxid'],
                        'bal' => round((float)$currentBalance, 2),
                        'cur' => 'TWD',
                        'dup' => true,
                        'err' => self::API_CODE_TRANSACTION_ALREADY_CANCELLED,
                        'errdesc' => self::API_CODE_MAP[self::API_CODE_TRANSACTION_ALREADY_CANCELLED]
                    ];
                    continue;
                }

                // Lua 原子取消
                $luaParams = [
                    'order_no' => $cancelOrderNo,
                    'platform_id' => $this->resolvePlatformId($order),
                    'refund_amount' => $refundAmount,  // ✅ 传入"元"
                    'transaction_type' => TransactionType::CANCEL_REFUND,
                    'original_data' => $order,
                ];

                // 参数验证
                validateLuaScriptParams($luaParams, [
                    'order_no' => ['required', 'string'],
                    'refund_amount' => ['required', 'numeric', 'min:0'],
                    'platform_id' => ['required', 'integer'],
                    'transaction_type' => ['required', 'string'],
                ], 'atomicCancel');

                $result = RedisLuaScripts::atomicCancel($player->id, 'O8', $luaParams);

                // 审计日志
                logLuaScriptCall('cancel', 'O8', $player->id, $luaParams);

                // 游戏交互日志
                logGameInteraction('O8', 'cancel', $params, [
                    'ok' => $result['ok'],
                    'balance' => $result['balance'],
                ]);

                // 处理Lua返回的duplicate_cancel（冗余检查，保留作为防御）
                if ($result['ok'] === 0) {
                    if ($result['error'] === 'duplicate_cancel') {
                        $this->logger->info('O8重复取消（Lua检测）', ['refptxid' => $refPtxid]);
                        $return['transactions'][] = [
                            'txid' => $refPtxid,
                            'ptxid' => $order['refptxid'],
                            'bal' => round((float)$result['balance'], 2),
                            'cur' => 'TWD',
                            'dup' => true
                        ];
                        continue;
                    }
                }

                $this->logger->info('O8取消交易成功（Lua原子）', [
                    'refptxid' => $refPtxid,
                    'refund_amount' => $refundAmount,
                    'balance_before' => $result['old_balance'],
                    'balance_after' => $result['balance'],
                ]);

                // 保存取消记录到 Redis
                if ($result['ok'] === 1) {
                    \app\service\GameRecordCacheService::saveCancel('O8', [
                        'order_no' => $cancelOrderNo,
                        'player_id' => $player->id,
                        'platform_id' => $this->resolvePlatformId($order),
                        'refund_amount' => $refundAmount,
                        'original_data' => $order,
                        'balance_before' => $result['old_balance'] ?? 0,
                        'balance_after' => $result['balance'],
                    ]);

                    // 归并子单撤销：主单 bet 同步扣减，避免同局汇总金额虚高
                    $mergedInto = (string)\support\Redis::hGet($betRecordKey, 'merged_into');
                    if ($mergedInto !== '') {
                        $this->mergeBetIntoOrder(
                            $mergedInto,
                            (int)$player->id,
                            -(float)$refundAmount,
                            (float)$result['balance']
                        );
                        $this->logger->info('O8归并子单撤销，主单bet扣减', [
                            'order_no' => $cancelOrderNo,
                            'merge_order_no' => $mergedInto,
                            'refund_amount' => $refundAmount,
                        ]);
                    }
                }

                $return['transactions'][] = [
                    'txid' => $refPtxid,
                    'ptxid' => $order['refptxid'],
                    'bal' => round((float)$result['balance'], 2),
                    'cur' => 'TWD',
                    'dup' => false
                ];
            }

            $this->logger->info('O8取消交易批量完成（Lua原子）', ['count' => count($orders),'return'=>$return]);

            return $this->success(self::API_CODE_MAP[self::API_CODE_SUCCESS], $return);
        } catch (Exception $e) {
            Log::error('O8 cancel failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            $this->sendTelegramAlert('O8', '取消交易异常', $e, ['params' => $request->post()]);
            return $this->error(self::API_CODE_DATABASE_ERROR);
        }
    }

    /**
     * 解析交易所属平台ID：gamecode 经 GameExtend 映射（下注/结算/取消必须写同一平台，
     * 否则同局记录分裂到两个平台），映射不到回退 O8 平台本身。
     *
     * ⚠️ 进程内缓存（映射几乎不变）：game_extend 无可靠索引证据，逐笔查库是热路径负担，
     * 缓存 TTL 过后自动重新加载，兼顾效率与映射变更生效。
     */
    private static array $platformIdCache = [];

    private const PLATFORM_ID_CACHE_TTL = 300;

    private function resolvePlatformId(array $order): int
    {
        $gameCode = (string)($order['gamecode'] ?? '');
        $now = time();
        if (isset(self::$platformIdCache[$gameCode]) && self::$platformIdCache[$gameCode]['exp'] > $now) {
            return self::$platformIdCache[$gameCode]['id'];
        }

        $platformId = (int)(GameExtend::query()
            ->where('code', $gameCode)
            ->value('platform_id') ?? $this->service->platform->id);

        self::$platformIdCache[$gameCode] = ['id' => $platformId, 'exp' => $now + self::PLATFORM_ID_CACHE_TTL];

        return $platformId;
    }

    /**
     * 解析同局归并主单号（仅 Redis，O(1)）：交易映射 → 下注记录（含 merged_into 子单）。
     * 一局（同一 refptxid 引用链）只允许一条订单：后续下注/派彩按此主单汇总 bet/win/diff。
     */
    private function resolveMergeOrder(string $refPtxid, int $playerId): ?string
    {
        if ($refPtxid === '') {
            return null;
        }

        // 1. 同局交易映射（合并子单/链式引用时写入）
        $mapped = (string)\support\Redis::get(self::TX_MAP_PREFIX . $refPtxid);
        if ($mapped !== '') {
            return $mapped;
        }

        // 2. 下注记录：refptxid 即主单号，或已并入主单的子交易记录
        $betKey = self::BET_RECORD_PREFIX . $refPtxid;
        if (\support\Redis::exists($betKey)) {
            $mergedInto = (string)\support\Redis::hGet($betKey, 'merged_into');
            return $mergedInto !== '' ? $mergedInto : $refPtxid;
        }

        return null;
    }

    /**
     * 批量预载玩家（uuid 有唯一索引 uk_uuid）：一次 whereIn 取回本请求全部玩家，
     * 供批次循环零查库取用
     */
    private function preloadPlayers(array $orders): \Illuminate\Support\Collection
    {
        $userIds = array_values(array_unique(array_filter(array_map(
            static fn($o) => (string)($o['userid'] ?? ''),
            $orders
        ))));

        if (empty($userIds)) {
            return new \Illuminate\Support\Collection();
        }

        return Player::query()->whereIn('uuid', $userIds)->get()->keyBy('uuid');
    }

    /**
     * 按单号查数据库订单（只走 idx_order_no 索引单行查询）。
     *
     * ⚠️ 禁止用 original_data/action_data 的 JSON 表达式做关联匹配：
     * json_unquote(json_extract(...)) 无法走索引，OR 拼串会全表扫描，
     * 曾把正式库拖垮（慢查询 1.8s/次 × 高频调用）。关联反查一律先走 Redis，
     * 数据库只承担"按单号更新已入库行"与"单号直接命中的兜底"。
     */
    private function findDbOrder(string $orderNo, int $playerId): ?PlayGameRecord
    {
        if ($orderNo === '') {
            return null;
        }

        // 请求内记忆：同一单号在一次请求里可能被反查与归并各取一次，避免重复 SELECT
        if (isset($this->dbOrderMemo[$orderNo])) {
            return $this->dbOrderMemo[$orderNo];
        }

        try {
            /** @var PlayGameRecord|null $record */
            $record = PlayGameRecord::query()
                ->where('order_no', $orderNo)
                ->where('player_id', $playerId)
                ->orderByDesc('id')
                ->first();

            if ($record !== null) {
                $this->dbOrderMemo[$orderNo] = $record;
            }

            return $record;
        } catch (\Throwable $e) {
            $this->logger->warning('O8归并主单数据库查询失败', [
                'order_no' => $orderNo,
                'player_id' => $playerId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * 反查本笔交易所属的同局主单：
     * 1) 先按关联标识（refptxid → roundid → externalroundid → betid → txid → ptxid）逐个查 Redis（O(1)）；
     * 2) 全未命中时，仅用 refptxid 做一次索引查询兜底（roundid/betid 等从不是单号，查库纯浪费）。
     */
    private function resolveMergeTarget(array $order, int $playerId, string $selfOrderNo = ''): ?string
    {
        foreach (self::LINK_FIELDS as $field) {
            $id = (string)($order[$field] ?? '');
            if ($id === '' || $id === $selfOrderNo) {
                continue;
            }
            $found = $this->resolveMergeOrder($id, $playerId);
            if ($found !== null && $found !== $selfOrderNo) {
                return $found;
            }
        }

        // Redis 全未命中：用 refptxid 做一次单号索引查询兜底（每笔交易最多 1 次 SQL）
        $refPtxid = (string)($order['refptxid'] ?? '');
        if ($refPtxid !== '' && $refPtxid !== $selfOrderNo) {
            $record = $this->findDbOrder($refPtxid, $playerId);
            if ($record !== null && (string)$record->order_no !== $selfOrderNo) {
                return (string)$record->order_no;
            }
        }

        return null;
    }

    /**
     * 登记本笔交易全部关联标识 → 主订单号映射（后续交易按任一标识归并到同一条订单）
     */
    private function rememberOrderLinks(array $order, string $orderNo): void
    {
        foreach (self::LINK_FIELDS as $field) {
            $this->rememberTxMap((string)($order[$field] ?? ''), $orderNo);
        }
    }

    /**
     * 登记同局交易映射（refptxid / 归并子单 ptxid → 主订单号），供后续交易归并反查
     */
    private function rememberTxMap(string $txid, string $orderNo): void
    {
        if ($txid === '' || $orderNo === '' || $txid === $orderNo) {
            return;
        }
        \support\Redis::setex(self::TX_MAP_PREFIX . $txid, self::TX_MAP_TTL, $orderNo);
    }

    /**
     * 同局下注归并：bet 累加进主单（Redis 与数据库同步汇总），不产生第二条订单。
     * 金额为负时表示撤销归并（子单取消），主单 bet 同步扣减。
     *
     * 主单记录允许在下注/结算两个命名空间（结算先到时可能已建兜底结算单），
     * 后到的下注直接归并进已有记录，保证一局一条订单。
     *
     * @return bool 是否已并入主单（false=主单不存在，调用方回退独立订单）
     */
    private function mergeBetIntoOrder(string $orderNo, int $playerId, float $betYuan, ?float $balanceAfterYuan = null): bool
    {
        $betCents = (int)round($betYuan * 100);
        $recordKey = $this->existingRecordKey($orderNo);
        $redisExists = $recordKey !== null;

        if ($recordKey !== null) {
            if ($betCents !== 0) {
                \support\Redis::hIncrBy($recordKey, 'amount', $betCents);
            }
            if ($balanceAfterYuan !== null) {
                \support\Redis::hSet($recordKey, 'balance_after', (int)round($balanceAfterYuan * 100));
            }
            \support\Redis::hSet($recordKey, 'status', 'pending');
            // ⚠️ 入队 score 用原下注时间：合并重入队不得改变单据入库先后顺序
            $queueScore = (int)\support\Redis::hGet($recordKey, 'bet_time') ?: time();
            \support\Redis::zAdd('game:sync:queue', $queueScore, $recordKey);
        }

        // 数据库主单汇总：Redis 在时按汇总绝对值写入（避免重复累加），Redis 过期时在库上累加
        $record = $this->findDbOrder($orderNo, $playerId);
        if ($record === null) {
            return $redisExists;
        }

        if ($redisExists) {
            $record->bet = round((int)\support\Redis::hGet($recordKey, 'amount') / 100, 2);
            if ($balanceAfterYuan !== null) {
                $record->balance_after = round($balanceAfterYuan, 2);
            }
        } else {
            $record->bet = round((float)$record->bet + $betYuan, 2);
            $record->diff = round((float)$record->win - (float)$record->bet, 2);
        }
        $record->save();

        return true;
    }

    /**
     * 查同局主单已有记录的 Redis Key（下注记录优先，其次结算兜底记录），不存在返回 null
     */
    private function existingRecordKey(string $orderNo): ?string
    {
        if ($orderNo === '') {
            return null;
        }
        $betKey = self::BET_RECORD_PREFIX . $orderNo;
        if (\support\Redis::exists($betKey)) {
            return $betKey;
        }
        $settleKey = self::SETTLE_RECORD_PREFIX . $orderNo;
        if (\support\Redis::exists($settleKey)) {
            return $settleKey;
        }
        return null;
    }

    /**
     * 同局派彩归并：win 累加进主单、diff = win − bet 汇总（Redis 与数据库同步），不产生第二条订单。
     *
     * @return bool 是否已并入主单（false=主单不存在，调用方回退独立结算单）
     */
    private function mergeSettleIntoOrder(string $orderNo, int $playerId, float $winYuan, array $order): bool
    {
        $merged = \app\service\GameRecordCacheService::saveSettleIntoBet('O8', $orderNo, [
            'amount' => $winYuan,
            'settle_type' => 'settle',
            'is_final' => true,
            'original_data' => $order,
        ]);

        $betKey = self::BET_RECORD_PREFIX . $orderNo;
        if ($merged) {
            // 数据库主单同步为 Redis 汇总绝对值（已入库时立即生效；SyncWorker 对已结算行不再覆盖）
            $record = $this->findDbOrder($orderNo, $playerId);
            if ($record !== null) {
                $record->win = round((int)\support\Redis::hGet($betKey, 'win') / 100, 2);
                $record->diff = round((int)\support\Redis::hGet($betKey, 'diff') / 100, 2);
                $record->settlement_status = PlayGameRecord::SETTLEMENT_STATUS_SETTLED;
                $record->save();
            }
            return true;
        }

        // 下注记录已过期但同局兜底结算记录还在（结算先到场景）：win 累加进该记录
        $settleKey = self::SETTLE_RECORD_PREFIX . $orderNo;
        if (\support\Redis::exists($settleKey)) {
            $winCents = (int)round($winYuan * 100);
            if ($winCents !== 0) {
                \support\Redis::hIncrBy($settleKey, 'win', $winCents);
            }
            $winTotal = (int)\support\Redis::hGet($settleKey, 'win');
            $betTotal = (int)\support\Redis::hGet($settleKey, 'amount');
            \support\Redis::hMSet($settleKey, [
                'diff' => $winTotal - $betTotal,
                'settlement_status' => PlayGameRecord::SETTLEMENT_STATUS_SETTLED,
                'status' => 'pending',
            ]);
            $queueScore = (int)\support\Redis::hGet($settleKey, 'bet_time') ?: time();
            \support\Redis::zAdd('game:sync:queue', $queueScore, $settleKey);

            $record = $this->findDbOrder($orderNo, $playerId);
            if ($record !== null) {
                $record->win = round($winTotal / 100, 2);
                $record->diff = round(($winTotal - $betTotal) / 100, 2);
                $record->settlement_status = PlayGameRecord::SETTLEMENT_STATUS_SETTLED;
                $record->save();
            }
            return true;
        }

        // Redis 主单已过期：直接在数据库主单上汇总 win/diff
        $record = $this->findDbOrder($orderNo, $playerId);
        if ($record === null) {
            return false;
        }
        $win = round((float)$record->win + $winYuan, 2);
        $record->win = $win;
        $record->diff = round($win - (float)$record->bet, 2);
        $record->settlement_status = PlayGameRecord::SETTLEMENT_STATUS_SETTLED;
        $record->save();

        return true;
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
        return (new Response(
            $httpCode,
            ['Content-Type' => 'application/json'],
            json_encode($data)
        ));
    }

    /**
     * 失败响应方法（整个操作失败时使用）
     *
     * @param int $code 错误码
     * @param string|null $message 自定义错误信息
     * @return Response
     */
    public function error(int $code, ?string $message = null): Response
    {
        $responseData = [
            'err' => $code,
            'errdesc' => $message ?: (self::API_CODE_MAP[$code] ?? '未知错误'),
        ];

        $this->logger->error('O8操作失败', [
            'error_code' => $code,
            'error_message' => $responseData['errdesc'],
        ]);

        return (new Response(
            200,  // ✅ O8 规范：失败响应也返回 HTTP 200
            ['Content-Type' => 'application/json'],
            json_encode($responseData)
        ));
    }
}