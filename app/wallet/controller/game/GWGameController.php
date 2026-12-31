<?php

namespace app\wallet\controller\game;

use app\Constants\TransactionType;
use app\service\game\GameServiceFactory;
use app\service\game\GameServiceInterface;
use app\service\game\SingleWalletServiceInterface;
use app\service\GameRecordCacheService;
use app\service\RedisLuaScripts;
use app\service\WalletService;
use Exception;
use support\Log;
use support\Request;
use support\Response;

class GWGameController
{
    use TelegramAlertTrait;

    public const API_CODE_SUCCESS = 0;
    public const API_CODE_INSUFFICIENT_BALANCE = 1001;
    public const API_CODE_PLAYER_NOT_EXIST = 1002;
    public const API_CODE_PLAYER_FREEZE = 1003;
    public const API_CODE_LIMIT_EXCEEDED = 1004;
    public const API_CODE_DECRYPT_ERROR = 1005;
    public const API_CODE_MAINTENANCE = 1006;
    public const API_CODE_INVALID_PARAM = 1007;
    public const API_CODE_ORDER_NOT_EXIST = 2001;
    public const API_CODE_ORDER_SETTLED = 2002;
    public const API_CODE_ORDER_CANCELLED = 2003;

    public const API_CODE_MAP = [
        self::API_CODE_SUCCESS => 'OK',
        self::API_CODE_INSUFFICIENT_BALANCE => 'Insufficient Balance',
        self::API_CODE_PLAYER_NOT_EXIST => 'Player Not Exist',
        self::API_CODE_PLAYER_FREEZE => 'Player Freeze',
        self::API_CODE_LIMIT_EXCEEDED => 'Limit Exceeded',
        self::API_CODE_DECRYPT_ERROR => 'Decrypt Error',
        self::API_CODE_MAINTENANCE => 'System Error',
        self::API_CODE_INVALID_PARAM => 'Invalid Param',
        self::API_CODE_ORDER_NOT_EXIST => 'Order Not Exist',
        self::API_CODE_ORDER_SETTLED => 'Order Settled',
        self::API_CODE_ORDER_CANCELLED => 'Order Cancelled'
    ];

    public $config;
    public $log;
    public $platform;
    private GameServiceInterface|SingleWalletServiceInterface $service;

    public function __construct()
    {
        $this->config = config('game_platform.GW');
        $this->log = Log::channel('gw_server');
        $this->platform = 'GW';
        $this->service = GameServiceFactory::createService(GameServiceFactory::TYPE_GW);
    }

    /**
     * 獲取玩家錢包
     * @param Request $request
     * @return Response
     * @throws Exception
     */
    public function balance(Request $request)
    {
        try {
            $data['body'] = $request->rawBody();
            $data['header'] = $request->header();
            $this->log->info('餘額查詢', ['body' => json_decode($data['body'], true), 'header' => $data['header']]);

            $this->service->decrypt($data);

            if ($this->service->error) {
                return self::error($this->service->error);
            }

            return self::success(['balance' => $this->service->balance()]);
        } catch (Exception $e) {
            $this->log->error('餘額查詢失敗', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            $this->sendTelegramAlert($this->platform, '餘額查詢異常', $e, ['params' => $request->post()]);

            return self::error(self::API_CODE_MAINTENANCE);
        }
    }

    /**
     * 下注
     * @param Request $request
     * @return Response
     * @throws Exception
     */
    public function bet(Request $request)
    {
        try {
            $data['body'] = $request->rawBody();
            $data['header'] = $request->header();
            $this->log->info('下注', ['body' => json_decode($data['body'], true), 'header' => $data['header']]);

            $this->service->decrypt($data);

            if ($this->service->error) {
                return self::error($this->service->error);
            }

            $body = json_decode($data['body'], true);

            if (empty($body['betId']) || empty($body['rootBetId']) || empty($body['enname']) || !isset($body['amount']) || empty($body['betTime'])) {
                return self::error(self::API_CODE_INVALID_PARAM);
            }

            $player = $this->service->player;
            $orderNo = $body['betId'];  // 單號
            $amount = abs($body['amount']);

            $this->log->info('開始調用下注處理器', [
                'order_no' => $orderNo,
                'player_id' => $player->id,
                'amount' => $amount
            ]);

            if ($this->service->checkAndHandleMachineCrash()) {
                $this->log->error('下注失敗：設備爆機', [
                    'order_no' => $orderNo,
                    'player_id' => $player->id,
                    'error' => $this->service->error
                ]);

                return self::error(self::API_CODE_INSUFFICIENT_BALANCE);
            }

            $luaParams = [
                'order_no' => $orderNo,
                'platform_id' => $this->service->platform->id,
                'amount' => $amount,
                'game_code' => $body['enname'],
                'transaction_type' => TransactionType::BET,
                'original_data' => $body
            ];

            // 參數驗證
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'platform_id' => ['required', 'integer'],
                'amount' => ['required', 'numeric', 'min:0'],
                'transaction_type' => ['required', 'string']
            ], 'atomicBet');

            $result = RedisLuaScripts::atomicBet($player->id, $this->platform, $luaParams);
            // 審計日誌
            logLuaScriptCall('bet', $this->platform, $player->id, $luaParams);

            if ($result['ok'] === 1) {
                // 保存下注記錄到 Redis
                GameRecordCacheService::saveBet($this->platform, [
                    'order_no' => $orderNo,
                    'player_id' => $player->id,
                    'platform_id' => $luaParams['platform_id'],
                    'amount' => $luaParams['amount'],
                    'game_code' => $luaParams['game_code'],
                    'original_data' => $luaParams['original_data'],
                    'balance_before' => $result['old_balance'] ?? 0,
                    'balance_after' => $result['balance']
                ]);

                // 遊戲交互日誌
                logGameInteraction($this->platform, 'bet', $body, [
                    'ok' => $result['ok'],
                    'balance' => $result['balance'],
                    'order_no' => $orderNo
                ]);

                $this->log->info('下注成功', ['order_no' => $orderNo]);
            }

            if ($result['ok'] === 0) {
                if ($result['error'] == 'duplicate_order') {
                    $this->log->info('下注重複請求', ['order_no' => $orderNo]);
                }

                if ($result['error'] == 'insufficient_balance') {
                    return self::error(self::API_CODE_INSUFFICIENT_BALANCE);
                }
            }

            return self::success(['balance' => $result['balance'] ?? WalletService::getBalance($player->id)]);
        } catch (Exception $e) {
            $this->log->error('下注失敗', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            $this->sendTelegramAlert($this->platform, '下注異常', $e, ['params' => $request->post()]);

            return self::error(self::API_CODE_MAINTENANCE);
        }
    }

    /**
     * 結算
     * @param Request $request
     * @return Response
     * @throws Exception
     */
    public function betResult(Request $request)
    {
        try {
            $data['body'] = $request->rawBody();
            $data['header'] = $request->header();
            $this->log->info('結算', ['body' => json_decode($data['body'], true), 'header' => $data['header']]);

            $this->service->decrypt($data);

            if ($this->service->error) {
                return self::error($this->service->error);
            }

            $body = json_decode($data['body'], true);

            if (empty($body['betId']) || empty($body['rootBetId']) || empty($body['enname']) || !isset($body['betAmount']) || !isset($body['winAmount'])) {
                return self::error(self::API_CODE_INVALID_PARAM);
            }

            $player = $this->service->player;
            $orderNo = $body['betId'];  // 單號
            $amount = abs($body['winAmount']);

            $this->log->info('開始調用結算處理器', [
                'order_no' => $orderNo,
                'player_id' => $player->id,
                'amount' => $amount
            ]);

            $betAmount = getBetAmountWithFallback($this->platform, $orderNo, $player->id, $this->service->platform->id);
            $diff = bcsub($amount, $betAmount, 2);

            $luaParams = [
                'order_no' => $orderNo,
                'platform_id' => $this->service->platform->id,
                'amount' => $amount,
                'diff' => $diff,
                'game_code' => $body['enname'],
                'transaction_type' => TransactionType::SETTLE,
                'original_data' => $body
            ];

            // 參數驗證
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'platform_id' => ['required', 'integer'],
                'amount' => ['required', 'numeric'],
                'diff' => ['required', 'numeric'],
                'transaction_type' => ['required', 'string']
            ], 'atomicSettle');

            $result = RedisLuaScripts::atomicSettle($player->id, $this->platform, $luaParams);
            // 審計日誌
            logLuaScriptCall('settle', $this->platform, $player->id, $luaParams);

            if ($result['ok'] === 1) {
                // 保存結算記錄到 Redis
                GameRecordCacheService::saveSettle($this->platform, [
                    'order_no' => $orderNo,
                    'player_id' => $player->id,
                    'platform_id' => $luaParams['platform_id'],
                    'amount' => $amount,
                    'diff' => $diff,
                    'game_code' => $luaParams['game_code'],
                    'original_data' => $luaParams['original_data'],
                    'balance_before' => $result['old_balance'] ?? 0,
                    'balance_after' => $result['balance']
                ]);

                // 結算成功後檢查是否爆機，如果爆機更新狀態
                WalletService::checkMachineCrashAfterTransaction(
                    $player->id,
                    $result['balance'],
                    $result['old_balance'] ?? null
                );

                $this->log->info('結算成功', [
                    'order_no' => $orderNo,
                    'win_amount' => $amount,
                    'balance_before' => $result['old_balance'],
                    'balance_after' => $result['balance']
                ]);
            }

            if ($result['ok'] === 0) {
                if ($result['error'] == 'duplicate_settle') {
                    $this->log->info('重複結算', [
                        'order_no' => $orderNo,
                        'balance' => $result['balance']
                    ]);
                }
            }

            return self::success(['balance' => $result['balance'] ?? WalletService::getBalance($player->id)]);
        } catch (Exception $e) {
            $this->log->error('結算失敗', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            $this->sendTelegramAlert($this->platform, '結算異常', $e, ['params' => $request->post()]);

            return self::error(self::API_CODE_MAINTENANCE);
        }
    }

    /**
     * 取消下注
     * @param Request $request
     * @return Response
     * @throws Exception
     */
    public function cancelBet(Request $request)
    {
        try {
            $data['body'] = $request->rawBody();
            $data['header'] = $request->header();
            $this->log->info('取消下注', ['body' => json_decode($data['body'], true), 'header' => $data['header']]);

            $this->service->decrypt($data);

            if ($this->service->error) {
                return self::error($this->service->error);
            }

            $body = json_decode($data['body'], true);

            if (empty($body['betId']) || empty($body['rootBetId']) || empty($body['enname']) || !isset($body['amount'])) {
                return self::error(self::API_CODE_INVALID_PARAM);
            }

            $player = $this->service->player;
            $orderNo = $body['betId'];  // 單號

            // ✅ 先确认下注记录是否存在
            $betRecordKey = "game:record:bet:{$this->platform}:{$orderNo}";
            if (!\support\Redis::exists($betRecordKey)) {
                $this->log->warning('取消下注：訂單不存在', ['order_no' => $orderNo]);
                return self::error(self::API_CODE_ORDER_NOT_EXIST);
            }

            $refundAmount = getBetAmountWithFallback($this->platform, $orderNo, $player->id, $this->service->platform->id);

            // ✅ 金额校验：仅在能读取到原始下注额时才对比（允许 0.01 浮点误差）
            if ($refundAmount > 0 && abs($refundAmount - abs((float)$body['amount'])) > 0.01) {
                $this->log->error('取消下注金額不一致', [
                    'order_no' => $orderNo,
                    'refundAmount' => $refundAmount,
                    'betAmount' => $body['amount']
                ]);

                return self::error(self::API_CODE_INVALID_PARAM);
            }

            // 退款金額：优先使用 Redis 读取的原始下注额，降级使用平台传入的值
            $refundAmount = $refundAmount > 0 ? $refundAmount : abs((float)$body['amount']);

            $luaParams = [
                'order_no' => $orderNo,
                'platform_id' => $this->service->platform->id,
                'refund_amount' => $refundAmount,
                'transaction_type' => TransactionType::CANCEL_REFUND,
                'original_data' => $body
            ];

            // 參數驗證
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'platform_id' => ['required', 'integer'],
                'refund_amount' => ['required', 'numeric', 'min:0'],
                'transaction_type' => ['required', 'string']
            ], 'atomicCancel');

            $result = RedisLuaScripts::atomicCancel($player->id, $this->platform, $luaParams);
            // 審計日誌
            logLuaScriptCall('cancel', $this->platform, $player->id, $luaParams);

            if ($result['ok'] === 1) {
                // 保存取消記錄到 Redis
                GameRecordCacheService::saveCancel($this->platform, [
                    'order_no' => $orderNo,
                    'player_id' => $player->id,
                    'platform_id' => $luaParams['platform_id'],
                    'refund_amount' => $luaParams['refund_amount'],
                    'original_data' => $luaParams['original_data'],
                    'balance_before' => $result['old_balance'] ?? 0,
                    'balance_after' => $result['balance']
                ]);

                $this->log->info('退款成功', [
                    'order_no' => $orderNo,
                    'refund_amount' => $refundAmount,
                    'balance_before' => $result['old_balance'],
                    'balance_after' => $result['balance']
                ]);
            }

            if ($result['ok'] === 0) {
                if ($result['error'] == 'duplicate_cancel') {
                    $this->log->info('重複取消下注', [
                        'order_no' => $orderNo,
                        'balance' => $result['balance']
                    ]);
                }

                if ($result['error'] == 'order_not_found') {
                    $this->log->error('取消下注訂單不存在', ['order_no' => $orderNo]);
                    return self::error(self::API_CODE_ORDER_NOT_EXIST);
                }
            }

            return self::success(['balance' => $result['balance'] ?? WalletService::getBalance($player->id)]);
        } catch (Exception $e) {
            $this->log->error('取消下注失敗', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            $this->sendTelegramAlert($this->platform, '取消下注異常', $e, ['params' => $request->post()]);

            return self::error(self::API_CODE_MAINTENANCE);
        }
    }

    /**
     * 成功響應方法
     * @param $data 響應數據
     * @param $httpCode HTTP 狀態碼
     * @return Response
     */
    public function success(array $data, int $httpCode = 200): Response
    {
        $params = [
            'code' => self::API_CODE_SUCCESS,
            'message' => self::API_CODE_MAP[self::API_CODE_SUCCESS],
            'content' => $data
        ];

        $timestamp = time();
        $string = $timestamp . "\n" . $this->service->requestId . "\n" . json_encode($params);
        $signature = hash_hmac('sha256', $string, $this->config['key']);

        $headers = [
            'Content-Type' => 'application/json',
            'X-Wallet-Timestamp' => $timestamp,
            'X-Wallet-Signature' => $signature
        ];

        $this->log->info('返回紀錄', ['params' => $params, 'headers' => $headers]);

        return (new Response($httpCode, $headers, json_encode($params)));
    }

    /**
     * 失敗響應方法
     * @param $code 錯誤碼
     * @param $httpCode HTTP 狀態碼
     * @return Response
     */
    public function error(int $code, int $httpCode = 200): Response
    {
        $params = [
            'code' => $code,
            'message' => self::API_CODE_MAP[$code]
        ];

        $timestamp = time();
        $string = $timestamp . "\n" . $this->service->requestId . "\n" . json_encode($params);
        $signature = hash_hmac('sha256', $string, $this->config['key']);

        $headers = [
            'Content-Type' => 'application/json',
            'X-Wallet-Timestamp' => $timestamp,
            'X-Wallet-Signature' => $signature
        ];

        $this->log->info('返回紀錄', ['params' => $params, 'headers' => $headers]);

        return (new Response($httpCode, $headers, json_encode($params)));
    }
}