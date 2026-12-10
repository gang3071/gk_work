<?php

namespace app\wallet\controller\game;

use app\Constants\TransactionType;
use app\model\PlayGameRecord;
use app\model\Player;
use app\service\game\GameServiceFactory;
use app\service\game\GameServiceInterface;
use app\service\game\SingleWalletServiceInterface;
use app\service\GameRecordCacheService;
use app\service\RedisLuaScripts;
use app\service\WalletService;
use Exception;
use support\Log;
use support\Redis;
use support\Request;
use support\Response;

/**
 * Pragmatic Play（PP）单一钱包回调（Seamless Wallet HTTP 服务，文档 3.4–3.15）
 *
 * 请求：application/x-www-form-urlencoded POST（服务器对服务器）；响应：JSON。
 * 签名：文档 3.2（全部参数按字母序拼 key=value&… 末尾拼 SECRET 后 MD5）。
 * 错误码：文档 3.17（0 成功 / 1 余额不足 / 2 玩家不存在或已登出 / 3 禁止下注 / 4 认证失败 /
 * 5 签名错误 / 6 玩家冻结 / 7 参数错误 / 100 内部错误需重试 / 130 EndRound 内部错误）。
 * 资金链路：RedisLuaScripts::atomicBet/atomicSettle/atomicCancel（原子扣款/派彩/退款）→
 * GameRecordCacheService 记录 → GameRecordSyncWorker 异步落 MySQL。
 * 注单模型（同 AS 范式，一局一单）：注单单号 = 局号 roundId，Bet/Result/Refund 共用同一单号；
 * Result 派彩经 atomicSettle 按单号直接更新下注单（win/diff 重算、标记已结算），下注 + 结算只产一条订单；
 * 全输局（无 Result 派彩回调）由 EndRound 按 win=0 收口（同 AS withdraw completed=true 范式）。
 * 幂等：Bet/Result/BonusWin/JackpotWin/PromoWin/Adjustment/Refund 均以 reference 为交易唯一键，
 * 重试只返回实际玩家余额（文档 3.6/3.7 等）；transactionId 首次生成后缓存 pp:tx:{op}:{reference}。
 */
class PPGameController
{
    use TelegramAlertTrait;

    /** 平台 code（game_platform 表 / config/game_platform.php / Redis 记录前缀均用它） */
    private const PLATFORM = 'PP';

    /** 幂等 transactionId 缓存 TTL（秒） */
    private const TX_TTL = 86400;

    private GameServiceInterface|SingleWalletServiceInterface $service;

    private $logger;

    public function __construct()
    {
        $this->service = GameServiceFactory::createService(GameServiceFactory::TYPE_PP);
        $this->logger = Log::channel('pp_server');
    }

    // ==================== 3.4 Authenticate ====================
    // 请求必需 hash、token、providerId；响应必需 userId、currency、cash、bonus、error、description

    public function authenticate(Request $request): Response
    {
        $params = $request->post();
        $token = (string)($params['token'] ?? '');
        // [PP-TRACE] PP 回调入口：如果本条都没打出来，说明 PP 回调根本没打到这台 gk_work
        $this->logger->info('[PP-TRACE] authenticate received', [
            'host' => gethostname(),
            'ip' => $request->getRealIp(),
            'token_fp' => \app\service\game\PPServiceInterface::tokenFp($token),
            'providerId' => (string)($params['providerId'] ?? ''),
            'userId' => (string)($params['userId'] ?? ''),
            'hash_fp' => substr(md5((string)($params['hash'] ?? '')), 0, 12),
            'params' =>$params
        ]);
        try {
            if (!$this->service->verifyHash($params)) {
                // [PP-TRACE] hash 不过 = PP 后台 secret 与本机 game_platform.PP.secret 不一致
                $this->logger->warning('[PP-TRACE] authenticate result: hash FAIL (error 5)', [
                    'host' => gethostname(),
                    'token_fp' => \app\service\game\PPServiceInterface::tokenFp($token),
                ]);
                return $this->ppResponse([], 5, 'Invalid hash code');
            }
            if ($missing = $this->missing($params, ['token', 'providerId'])) {
                return $this->ppResponse([], 7, 'Bad parameters: ' . implode(',', $missing));
            }
            $tokenData = $this->service->verifyToken($token);
            if ($tokenData === false) {
                // [PP-TRACE] token 验签失败（verifyToken 内已有 MISS 日志），PP 游戏端会显示"账号未登入"
                $this->logger->warning('[PP-TRACE] authenticate result: token FAIL (error 4)', [
                    'host' => gethostname(),
                    'token_fp' => \app\service\game\PPServiceInterface::tokenFp($token),
                ]);
                return $this->ppResponse([], 4, 'Authentication failed');
            }
            $player = Player::query()->where('id', (int)$tokenData['player_id'])->first();
            if ($err = $this->guardPlayer($player)) {
                // [PP-TRACE]
                $this->logger->warning('[PP-TRACE] authenticate result: player guarded', [
                    'host' => gethostname(),
                    'token_fp' => \app\service\game\PPServiceInterface::tokenFp($token),
                    'player_id' => $tokenData['player_id'] ?? null,
                ]);
                return $err;
            }
            logGameInteraction(self::PLATFORM, 'authenticate', $params, ['player_id' => $player->id]);
            // [PP-TRACE]
            $this->logger->info('[PP-TRACE] authenticate result: OK', [
                'host' => gethostname(),
                'token_fp' => \app\service\game\PPServiceInterface::tokenFp($token),
                'player_id' => $player->id,
            ]);
            // [PP-TRACE] 回给 PP 的响应体（规范 3.4：必须含 userId/currency/cash/bonus/error/description）
            $this->logger->info('[PP-TRACE] authenticate response', [
                'host' => gethostname(),
                'token_fp' => \app\service\game\PPServiceInterface::tokenFp($token),
                'userId' => (string)$player->uuid,
                'currency' => (string)$player->currency,
                'cash' => $this->service->balance(),
                'bonus' => 0,
                'error' => 0,
            ]);
            return $this->ppResponse([
                'userId' => (string)$player->uuid,
                'currency' => (string)$player->currency,
                'cash' => $this->service->balance(),
                'bonus' => 0,
                'token' => (string)$params['token'],
                'extraInfo' => ['promoAvailable' => (string)(config('game_platform.PP.promo_available') ?? 'y')],
            ]);
        } catch (Exception $e) {
            // [PP-TRACE]
            $this->logger->error('[PP-TRACE] authenticate result: EXCEPTION', [
                'host' => gethostname(),
                'token_fp' => \app\service\game\PPServiceInterface::tokenFp($token),
                'error' => $e->getMessage(),
            ]);
            return $this->handleException('authenticate', $e, $params);
        }
    }

    // ==================== 3.5 Balance ====================
    // 请求必需 hash、providerId、userId；响应必需 currency、cash、bonus、error、description

    public function balance(Request $request): Response
    {
        $params = $request->post();
        // [PP-TRACE] balance 是 authenticate 后第一个回调：userId 用 uuid 反查玩家，查不到即 error 2（PP 显示"账号未登入"）
        $this->logger->info('[PP-TRACE] balance received', [
            'host' => gethostname(),
            'ip' => $request->getRealIp(),
            'userId' => (string)($params['userId'] ?? ''),
            'providerId' => (string)($params['providerId'] ?? ''),
            'hash_fp' => substr(md5((string)($params['hash'] ?? '')), 0, 12),
        ]);
        try {
            if (!$this->service->verifyHash($params)) {
                // [PP-TRACE]
                $this->logger->warning('[PP-TRACE] balance result: hash FAIL (error 5)', [
                    'host' => gethostname(),
                    'userId' => (string)($params['userId'] ?? ''),
                ]);
                return $this->ppResponse([], 5, 'Invalid hash code');
            }
            if ($missing = $this->missing($params, ['userId', 'providerId'])) {
                return $this->ppResponse([], 7, 'Bad parameters: ' . implode(',', $missing));
            }
            $player = Player::query()->where('uuid', $params['userId'])->first();
            // [PP-TRACE] uuid 反查结果：not found 会走 guardPlayer 的 error 2
            $this->logger->info('[PP-TRACE] balance uuid lookup', [
                'host' => gethostname(),
                'userId' => (string)$params['userId'],
                'found' => !empty($player),
                'player_id' => $player->id ?? null,
                'status' => $player->status ?? null,
                'currency' => $player->currency ?? null,
            ]);
            if ($err = $this->guardPlayer($player)) {
                return $err;
            }
            return $this->ppResponse([
                'currency' => (string)$player->currency,
                'cash' => $this->service->balance(),
                'bonus' => 0,
            ]);
        } catch (Exception $e) {
            // [PP-TRACE]
            $this->logger->error('[PP-TRACE] balance result: EXCEPTION', [
                'host' => gethostname(),
                'userId' => (string)($params['userId'] ?? ''),
                'error' => $e->getMessage(),
            ]);
            return $this->handleException('balance', $e, $params);
        }
    }

    // ==================== 3.6 Bet ====================
    // 请求必需 hash、userId、gameId、roundId、amount(≥0.00)、reference、providerId、timestamp、roundDetails
    // 响应必需 transactionId、currency、cash、bonus、usedPromo、error、description

    public function bet(Request $request): Response
    {
        $params = $request->post();
        // 全量入口日志（任何校验失败都可见，排障第一现场）
        $this->logger->info('bet', [$params]);
        try {
            if (!$this->service->verifyHash($params)) {
                $this->logger->warning('bet 拒绝：签名校验失败', ['params' => $params]);
                return $this->ppResponse([], 5, 'Invalid hash code');
            }
            if ($missing = $this->missing($params, ['userId', 'gameId', 'roundId', 'amount', 'reference', 'providerId', 'timestamp', 'roundDetails'])) {
                $this->logger->warning('bet 拒绝：缺少必填参数', ['missing' => $missing, 'params' => $params]);
                return $this->ppResponse([], 7, 'Bad parameters: ' . implode(',', $missing));
            }
            if (!is_numeric($params['amount']) || (float)$params['amount'] < 0) {
                $this->logger->warning('bet 拒绝：amount 非法', ['amount' => $params['amount'] ?? null]);
                return $this->ppResponse([], 7, 'Bad parameters: amount');
            }
            $player = Player::query()->where('uuid', $params['userId'])->first();
            if ($err = $this->guardPlayer($player)) {
                return $err;
            }
            if ((int)$player->status_game_platform !== 1) {
                return $this->ppResponse([], 3, 'Bet is not allowed');
            }
            $this->service->player = $player;
            if ($this->service->checkAndHandleMachineCrash()) {
                return $this->ppResponse([], 1, 'Insufficient balance');
            }

            $reference = (string)$params['reference'];
            $amount = round((float)$params['amount'], 2);
            // 订单聚合键 = 局号（同 AS 范式：一局一单，派彩按单号合并进下注单）
            $orderNo = (string)$params['roundId'];

            // 幂等：同 reference 重复下注只创建一个交易，重试返回实际余额（3.6）
            if ($existingTx = $this->existingTransactionId('bet', $reference)) {
                return $this->betResponse($existingTx, $player);
            }

            $luaParams = [
                // ⚠️ 资金幂等键 = reference（每笔下注唯一）：
                // 同局多笔下注（不同 reference）各自扣款；同 reference 重试由 Lua 记录永久拦截。
                // 不能用局号做资金键——同局第二注会被误判 duplicate_order 而漏扣（PP 多注验收暴露）
                'order_no' => $reference,
                'platform_id' => $this->platformId(),
                'amount' => $amount,
                'game_code' => (string)$params['gameId'],
                'transaction_type' => TransactionType::BET,
                'original_data' => $params,
            ];
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'amount' => ['required', 'numeric', 'min:0'],
                'platform_id' => ['required', 'integer'],
                'transaction_type' => ['required', 'string'],
            ], 'atomicBet');
            $result = RedisLuaScripts::atomicBet($player->id, self::PLATFORM, $luaParams, $this->logger);
            logLuaScriptCall('bet', self::PLATFORM, $player->id, $luaParams);

            if (($result['ok'] ?? 0) !== 1) {
                $error = $result['error'] ?? 'unknown';
                if ($error === 'duplicate_order') {
                    return $this->betResponse($this->transactionId('bet', $reference), $player);
                }
                if ($error === 'insufficient_balance') {
                    return $this->ppResponse([], 1, 'Insufficient balance');
                }
                $this->logger->error('PP bet Lua 失败', ['params' => $params, 'result' => $result]);
                return $this->ppResponse([], 100, 'Internal error');
            }

            // reference→单号映射：Refund 只带原下注 reference（3.11），据此反查单号
            // （AS 的 refund 自带 roundId 直接用；PP 没有，用映射替代）
            Redis::connection()->setex('pp:bet:ref:' . $reference, self::TX_TTL, $orderNo);

            // 归并进局单（一局一单，bet 累加）；reference 子单只作资金幂等凭证、不入同步队列
            $this->mergeBetIntoRound($orderNo, $reference, $player, $amount, $params, $result);
            WalletService::checkMachineCrashAfterTransaction($player->id, (float)$result['balance'], $result['old_balance'] ?? null);
            logGameInteraction(self::PLATFORM, 'bet', $params, ['result' => $result]);

            return $this->betResponse($this->transactionId('bet', $reference), $player, (float)$result['balance']);
        } catch (Exception $e) {
            return $this->handleException('bet', $e, $params);
        }
    }

    // ==================== 3.7 Result ====================
    // 请求必需 hash、userId、gameId、roundId、amount(赢奖)、reference、providerId、timestamp、roundDetails
    // 可选 promoWinAmount+promoWinReference+promoCampaignID+promoCampaignType（四者同现，金额加到 cash）
    // 响应必需 transactionId、currency、cash、bonus、error、description

    public function result(Request $request): Response
    {
        $params = $request->post();
        // 全量入口日志（任何校验失败都可见，排障第一现场）
        $this->logger->info('result', [$params]);
        try {
            if (!$this->service->verifyHash($params)) {
                $this->logger->warning('result 拒绝：签名校验失败', ['params' => $params]);
                return $this->ppResponse([], 5, 'Invalid hash code');
            }
            if ($missing = $this->missing($params, ['userId', 'gameId', 'roundId', 'amount', 'reference', 'providerId', 'timestamp', 'roundDetails'])) {
                $this->logger->warning('result 拒绝：缺少必填参数', ['missing' => $missing, 'params' => $params]);
                return $this->ppResponse([], 7, 'Bad parameters: ' . implode(',', $missing));
            }
            if (!is_numeric($params['amount']) || (float)$params['amount'] < 0) {
                $this->logger->warning('result 拒绝：amount 非法', ['amount' => $params['amount'] ?? null]);
                return $this->ppResponse([], 7, 'Bad parameters: amount');
            }
            // 促销天降奖励（R）：promoWin* 四字段须同现，金额必须加到 cash（3.7）
            $promoWin = 0.0;
            if (isset($params['promoWinAmount']) && $params['promoWinAmount'] !== '') {
                if (!$this->hasAll($params, ['promoWinReference', 'promoCampaignID', 'promoCampaignType']) || !is_numeric($params['promoWinAmount'])) {
                    $this->logger->warning('result 拒绝：promoWin* 参数不完整', ['params' => $params]);
                    return $this->ppResponse([], 7, 'Bad parameters: promoWin*');
                }
                $promoWin = round((float)$params['promoWinAmount'], 2);
            }

            $player = Player::query()->where('uuid', $params['userId'])->first();
            if ($err = $this->guardPlayer($player)) {
                $this->logger->warning('result 拒绝：玩家不可用', ['userId' => $params['userId'] ?? null]);
                return $err;
            }
            $reference = (string)$params['reference'];
            $totalWin = round((float)$params['amount'] + $promoWin, 2);
            // 注单单号 = 局号（同 AS 范式：一局一单，与 Bet 同单号）
            $orderNo = (string)$params['roundId'];

            // 幂等：同 reference 重复派彩只创建一个交易（3.7）
            if ($existingTx = $this->existingTransactionId('result', $reference)) {
                $this->logger->info('result 幂等重试：返回缓存响应', [
                    'order_no' => $orderNo,
                    'reference' => $reference,
                    'transaction_id' => $existingTx,
                ]);
                return $this->winResponse($existingTx, $player);
            }

            $luaParams = [
                'order_no' => $orderNo,
                'platform_id' => $this->platformId(),
                'amount' => $totalWin,
                'diff' => $totalWin,
                'transaction_type' => TransactionType::SETTLE,
                'game_code' => (string)$params['gameId'],
                'original_data' => $params,
            ];
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'amount' => ['required', 'numeric', 'min:0'],
                'diff' => ['required', 'numeric'],
                'platform_id' => ['required', 'integer'],
                'transaction_type' => ['required', 'string'],
            ], 'atomicSettle');
            $result = RedisLuaScripts::atomicSettle($player->id, self::PLATFORM, $luaParams, $this->logger);
            logLuaScriptCall('settle', self::PLATFORM, $player->id, $luaParams);

            if (($result['ok'] ?? 0) !== 1) {
                if (($result['error'] ?? '') === 'duplicate_settle') {
                    $this->logger->info('result 重复结算（Lua 幂等）：返回成功', [
                        'order_no' => $orderNo,
                        'reference' => $reference,
                        'result' => $result,
                    ]);
                    return $this->winResponse($this->transactionId('result', $reference), $player);
                }
                $this->logger->error('PP result Lua 失败', ['params' => $params, 'result' => $result]);
                return $this->ppResponse([], 100, 'Internal error');
            }

            // 派彩直接更新下注单（Lua 已按单号写 win/diff 并收口）：
            // saveSettle 只补充结算字段并重新入队（不覆盖 Lua 写入的 win/diff）；
            // 下注单不存在时 Lua 走独立结算记录，saveSettle 落该兜底单
            GameRecordCacheService::saveSettle(self::PLATFORM, [
                'order_no' => $orderNo,
                'player_id' => $player->id,
                'platform_id' => $this->platformId(),
                'amount' => $totalWin,
                'diff' => $totalWin,
                'settle_type' => 'settle',
                'game_code' => (string)$params['gameId'],
                'original_data' => $params,
                'balance_before' => $result['old_balance'] ?? 0,
                'balance_after' => $result['balance'],
            ]);
            WalletService::checkMachineCrashAfterTransaction($player->id, (float)$result['balance'], $result['old_balance'] ?? null);
            logGameInteraction(self::PLATFORM, 'result', $params, ['result' => $result]);

            // 结算结果日志（排障：订单收口状态 win/diff/settlement_status）
            $this->logger->info('result 结算完成', [
                'order_no' => $orderNo,
                'reference' => $reference,
                'player_id' => $player->id,
                'win' => $totalWin,
                'balance' => (float)$result['balance'],
                'order' => $this->orderState($orderNo),
            ]);

            // FRB 回合总赢记账（分）：bonusWin 只作对账校验不再加款（PP 验收建议方案二），
            // 此累计值即该 bonusCode 下逐局派彩的实际已付总额
            $this->recordFrbCredited((int)$player->id, (string)($params['bonusCode'] ?? ''), $totalWin);

            return $this->winResponse($this->transactionId('result', $reference), $player, (float)$result['balance']);
        } catch (Exception $e) {
            return $this->handleException('result', $e, $params);
        }
    }

    // ==================== 3.8 BonusWin（FRB 免费回合赢奖，异步） ====================

    /**
     * 3.9 BonusWin（FRB 免费回合总赢）—— 只作对账校验，不加款（PP 验收建议方案二）。
     *
     * FRB 期间 /result 已逐局派彩；bonusWin 只携带回合总赢，若再加款会双派
     * （2026-12-10 验收实测：Result 2.25 + BonusWin 2.25 = 共派 4.5，期望 2.25）。
     * 行为：校验金额与该 bonusCode 已派彩累计额一致（仅记日志，不阻断），
     * 幂等返回 transactionId 与当前余额，不动钱包、不产生订单记录。
     */
    public function bonusWin(Request $request): Response
    {
        $params = $request->post();
        // 全量入口日志（任何校验失败都可见，排障第一现场）
        $this->logger->info('bonusWin', [$params]);
        try {
            if (!$this->service->verifyHash($params)) {
                $this->logger->warning('bonusWin 拒绝：签名校验失败', ['params' => $params]);
                return $this->ppResponse([], 5, 'Invalid hash code');
            }
            if ($missing = $this->missing($params, ['userId', 'amount', 'reference', 'providerId', 'timestamp'])) {
                $this->logger->warning('bonusWin 拒绝：缺少必填参数', ['missing' => $missing, 'params' => $params]);
                return $this->ppResponse([], 7, 'Bad parameters: ' . implode(',', $missing));
            }
            if (!is_numeric($params['amount']) || (float)$params['amount'] < 0) {
                $this->logger->warning('bonusWin 拒绝：amount 非法', ['amount' => $params['amount'] ?? null]);
                return $this->ppResponse([], 7, 'Bad parameters: amount');
            }
            $player = Player::query()->where('uuid', $params['userId'])->first();
            if ($err = $this->guardPlayer($player)) {
                return $err;
            }
            $reference = (string)$params['reference'];
            $win = round((float)$params['amount'], 2);

            // 幂等：同 reference 重试返回同一 transactionId（3.6 语义）
            if ($existingTx = $this->existingTransactionId('bonusWin', $reference)) {
                return $this->winResponse($existingTx, $player);
            }

            // 对账校验（checksum）：与该 bonusCode 已逐局派彩累计额比对，仅记录不加款
            $this->verifyFrbCredited((int)$player->id, (string)($params['bonusCode'] ?? ''), $win, $reference);

            logGameInteraction(self::PLATFORM, 'bonusWin', $params, [
                'credited' => 0,
                'checksum_amount' => $win,
            ]);

            // 不加款：返回当前余额
            return $this->winResponse($this->transactionId('bonusWin', $reference), $player);
        } catch (Exception $e) {
            return $this->handleException('bonusWin', $e, $params);
        }
    }

    /** FRB 已派彩记账（分）：result 逐局派彩后累计，供 bonusWin 对账 */
    private function recordFrbCredited(int $playerId, string $bonusCode, float $winYuan): void
    {
        if ($bonusCode === '' || $winYuan == 0) {
            return;
        }
        try {
            $key = 'pp:frb:credited:' . $playerId . ':' . $bonusCode;
            Redis::connection()->incrBy($key, (int)round($winYuan * 100));
            Redis::connection()->expire($key, 86400);
        } catch (\Throwable $e) {
            $this->logger->warning('FRB 派彩记账失败', ['player_id' => $playerId, 'bonus_code' => $bonusCode, 'error' => $e->getMessage()]);
        }
    }

    /**
     * bonusWin 对账校验（仅记日志，不影响响应）：
     * 报送总额与逐局派彩累计一致 → info；不一致 → warning（供运营核对，PP 侧仍按成功响应）。
     */
    private function verifyFrbCredited(int $playerId, string $bonusCode, float $winYuan, string $reference): void
    {
        if ($bonusCode === '') {
            $this->logger->info('bonusWin 对账跳过：无 bonusCode', ['reference' => $reference, 'amount' => $winYuan]);
            return;
        }
        try {
            $creditedCents = (int)Redis::connection()->get('pp:frb:credited:' . $playerId . ':' . $bonusCode);
            $reportedCents = (int)round($winYuan * 100);
            if ($creditedCents === $reportedCents) {
                $this->logger->info('bonusWin 对账一致', [
                    'reference' => $reference,
                    'bonus_code' => $bonusCode,
                    'amount_yuan' => $winYuan,
                ]);
            } else {
                $this->logger->warning('bonusWin 对账不一致：报送总赢与逐局派彩累计不符', [
                    'reference' => $reference,
                    'bonus_code' => $bonusCode,
                    'reported_yuan' => $winYuan,
                    'credited_yuan' => round($creditedCents / 100, 2),
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('bonusWin 对账失败', ['reference' => $reference, 'error' => $e->getMessage()]);
        }
    }

    // ==================== 3.9 JackpotWin（累积奖金派彩） ====================

    public function jackpotWin(Request $request): Response
    {
        return $this->simpleWin(
            $request,
            'jackpotWin',
            ['userId', 'gameId', 'roundId', 'jackpotId', 'amount', 'reference', 'providerId', 'timestamp'],
            TransactionType::SETTLE_JACKPOT,
            'jackpot'
        );
    }

    // ==================== 3.13 PromoWin（锦标赛/现金返还/社区大奖，异步） ====================

    public function promoWin(Request $request): Response
    {
        return $this->simpleWin(
            $request,
            'promoWin',
            ['userId', 'campaignId', 'campaignType', 'amount', 'currency', 'reference', 'providerId', 'timestamp'],
            TransactionType::SETTLE_REWARD,
            'reward'
        );
    }

    /**
     * 纯派彩类回调通用处理（BonusWin/JackpotWin/PromoWin）：
     * 无对应下注记录，atomicSettle 自动建独立结算记录，diff = 派彩额（纯赢）。
     */
    private function simpleWin(Request $request, string $action, array $required, string $transactionType, string $settleType): Response
    {
        $params = $request->post();
        // 全量入口日志（任何校验失败都可见，排障第一现场）
        $this->logger->info($action, [$params]);
        try {
            if (!$this->service->verifyHash($params)) {
                $this->logger->warning($action . ' 拒绝：签名校验失败', ['params' => $params]);
                return $this->ppResponse([], 5, 'Invalid hash code');
            }
            if ($missing = $this->missing($params, $required)) {
                $this->logger->warning($action . ' 拒绝：缺少必填参数', ['missing' => $missing, 'params' => $params]);
                return $this->ppResponse([], 7, 'Bad parameters: ' . implode(',', $missing));
            }
            if (!is_numeric($params['amount']) || (float)$params['amount'] < 0) {
                $this->logger->warning($action . ' 拒绝：amount 非法', ['amount' => $params['amount'] ?? null]);
                return $this->ppResponse([], 7, 'Bad parameters: amount');
            }
            $player = Player::query()->where('uuid', $params['userId'])->first();
            if ($err = $this->guardPlayer($player)) {
                return $err;
            }
            $reference = (string)$params['reference'];
            $win = round((float)$params['amount'], 2);

            if ($existingTx = $this->existingTransactionId($action, $reference)) {
                return $this->winResponse($existingTx, $player);
            }

            $gameCode = (string)($params['gameId'] ?? '');
            $luaParams = [
                'order_no' => $reference,
                'platform_id' => $this->platformId(),
                'amount' => $win,
                'diff' => $win,
                'transaction_type' => $transactionType,
                'game_code' => $gameCode,
                'original_data' => $params,
            ];
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'amount' => ['required', 'numeric', 'min:0'],
                'diff' => ['required', 'numeric'],
                'platform_id' => ['required', 'integer'],
                'transaction_type' => ['required', 'string'],
            ], 'atomicSettle');
            $result = RedisLuaScripts::atomicSettle($player->id, self::PLATFORM, $luaParams, $this->logger);
            logLuaScriptCall('settle', self::PLATFORM, $player->id, $luaParams);

            if (($result['ok'] ?? 0) !== 1) {
                if (($result['error'] ?? '') === 'duplicate_settle') {
                    return $this->winResponse($this->transactionId($action, $reference), $player);
                }
                $this->logger->error("PP {$action} Lua 失败", ['params' => $params, 'result' => $result]);
                return $this->ppResponse([], 100, 'Internal error');
            }

            GameRecordCacheService::saveSettle(self::PLATFORM, [
                'order_no' => $reference,
                'player_id' => $player->id,
                'platform_id' => $this->platformId(),
                'amount' => $win,
                'diff' => $win,
                'settle_type' => $settleType,
                'game_code' => $gameCode,
                'original_data' => $params,
                'balance_before' => $result['old_balance'] ?? 0,
                'balance_after' => $result['balance'],
            ]);
            WalletService::checkMachineCrashAfterTransaction($player->id, (float)$result['balance'], $result['old_balance'] ?? null);
            logGameInteraction(self::PLATFORM, $action, $params, ['result' => $result]);

            return $this->winResponse($this->transactionId($action, $reference), $player, (float)$result['balance']);
        } catch (Exception $e) {
            return $this->handleException($action, $e, $params);
        }
    }

    // ==================== 3.11 Refund ====================
    // 请求必需 hash、userId、reference（=原赌注交易的参考）、providerId；可选 amount（不传退原注）
    // 原单找不到：不做任何操作直接返回成功（3.11 重要信息）；响应仅 transactionId、error、description

    public function refund(Request $request): Response
    {
        $params = $request->post();
        // 全量入口日志（任何校验失败都可见，排障第一现场）
        $this->logger->info('refund', [$params]);
        try {
            if (!$this->service->verifyHash($params)) {
                $this->logger->warning('refund 拒绝：签名校验失败', ['params' => $params]);
                return $this->ppResponse([], 5, 'Invalid hash code');
            }
            if ($missing = $this->missing($params, ['userId', 'reference', 'providerId'])) {
                $this->logger->warning('refund 拒绝：缺少必填参数', ['missing' => $missing, 'params' => $params]);
                return $this->ppResponse([], 7, 'Bad parameters: ' . implode(',', $missing));
            }
            $player = Player::query()->where('uuid', $params['userId'])->first();
            if ($err = $this->guardPlayer($player)) {
                return $err;
            }
            $reference = (string)$params['reference'];

            // 注单单号 = 局号（同 AS 范式，退款按单号就地撤销）；
            // PP 的 Refund 只带原下注 reference（3.11），经下注时写入的映射反查单号
            $orderNo = $this->resolveBetOrder($reference);

            // 原赌注不存在：无操作直接成功（3.11）
            if ($orderNo === '') {
                return $this->refundResponse($this->transactionId('refund', $reference));
            }

            // 幂等：同 reference 重复退款只创建一个交易
            if ($existingTx = $this->existingTransactionId('refund', $reference)) {
                return $this->refundResponse($existingTx);
            }

            // 多注局逐笔退：原注记录在 reference 子单（局单是汇总值）；旧单（改造前）无子单回退局单
            $childKey = 'game:record:bet:' . self::PLATFORM . ':' . $reference;
            $hasChild = (bool)Redis::connection()->exists($childKey);
            $moneyOrderNo = $hasChild ? $reference : $orderNo;

            // 退款额：amount 参数优先，缺省退原注全额（该 reference 对应的那笔注）
            if (isset($params['amount']) && $params['amount'] !== '' && is_numeric($params['amount']) && (float)$params['amount'] > 0) {
                $refundAmount = round((float)$params['amount'], 2);
            } else {
                $refundAmount = round((float)getBetAmountWithFallback(self::PLATFORM, $moneyOrderNo, $player->id, $this->platformId(), $this->logger), 2);
            }
            if ($refundAmount <= 0) {
                return $this->refundResponse($this->transactionId('refund', $reference));
            }

            $luaParams = [
                // 资金幂等键 = 该注的子单：多注局逐笔退互不干扰（用局号会把第二笔退判成重复取消）
                'order_no' => $moneyOrderNo,
                'platform_id' => $this->platformId(),
                'refund_amount' => $refundAmount,
                'transaction_type' => TransactionType::CANCEL_REFUND,
                'original_data' => $params,
            ];
            validateLuaScriptParams($luaParams, [
                'order_no' => ['required', 'string'],
                'refund_amount' => ['required', 'numeric', 'min:0'],
                'transaction_type' => ['required', 'string'],
            ], 'atomicCancel');
            $result = RedisLuaScripts::atomicCancel($player->id, self::PLATFORM, $luaParams);
            logLuaScriptCall('cancel', self::PLATFORM, $player->id, $luaParams);

            if (($result['ok'] ?? 0) !== 1) {
                $error = $result['error'] ?? 'unknown';
                if (in_array($error, ['duplicate_order', 'duplicate_cancel', 'order_not_found'], true)) {
                    // 原单找不到 / 重复退款：不做任何操作直接成功（3.11）
                    return $this->refundResponse($this->transactionId('refund', $reference));
                }
                $this->logger->error('PP refund Lua 失败', ['params' => $params, 'result' => $result]);
                return $this->ppResponse([], 100, 'Internal error');
            }

            // 局单 bet 反向扣减（多注局局部退款不整单作废）；全额退完才收口取消
            $this->reverseBetFromRound($orderNo, $player, $refundAmount, $params, $result);
            WalletService::checkMachineCrashAfterTransaction($player->id, (float)$result['balance'], $result['old_balance'] ?? null);
            logGameInteraction(self::PLATFORM, 'refund', $params, ['result' => $result]);

            return $this->refundResponse($this->transactionId('refund', $reference));
        } catch (Exception $e) {
            return $this->handleException('refund', $e, $params);
        }
    }

    // ==================== 3.10 EndRound（回合结束通知，可选） ====================
    // 请求必需 hash、userId、gameId、roundId、providerId；win 字段仅通知不作交易
    // 响应必需 cash、bonus、error、description（无 transactionId）；重复请求忽略并返回成功
    // 全输局（无 Result 派彩回调）按 win=0 收口下注单，否则订单一直停在未结算

    public function endRound(Request $request): Response
    {
        $params = $request->post();
        // 全量入口日志（任何校验失败都可见，排障第一现场）
        $this->logger->info('endRound', [$params]);
        try {
            if (!$this->service->verifyHash($params)) {
                $this->logger->warning('endRound 拒绝：签名校验失败', ['params' => $params]);
                return $this->ppResponse([], 5, 'Invalid hash code');
            }
            if ($missing = $this->missing($params, ['userId', 'gameId', 'roundId', 'providerId'])) {
                $this->logger->warning('endRound 拒绝：缺少必填参数', ['missing' => $missing, 'params' => $params]);
                return $this->ppResponse([], 7, 'Bad parameters: ' . implode(',', $missing));
            }
            $player = Player::query()->where('uuid', $params['userId'])->first();
            if ($err = $this->guardPlayer($player)) {
                $this->logger->warning('endRound 拒绝：玩家不可用', ['userId' => $params['userId'] ?? null]);
                return $err;
            }

            // 全输局（无 Result 派彩）按 win=0 收口；已结算/已取消/无下注单则忽略（3.10 重复请求忽略）
            $this->closeUnsettledRound((string)$params['roundId'], $params);

            logGameInteraction(self::PLATFORM, 'endRound', $params, null);
            // 响应契约（文档 3.10）：cash/bonus/error/description，无 transactionId
            return $this->ppResponse([
                'cash' => $this->cash($player),
                'bonus' => 0,
            ]);
        } catch (\Throwable $e) {
            // Throwable 兜底：任何异常都回文档契约的 JSON（error=130），避免 500 破坏回调契约
            return $this->handleException('endRound', $e, $params, 130);
        }
    }

    /**
     * 全输局收口（同 AS withdraw completed=true 范式）：
     * 输局无 Result 派彩回调，回合结束（EndRound）时按 win=0 收口下注单：
     * diff = −bet、不动余额、标记已结算；已结算/已取消/无下注单则忽略。
     */
    private function closeUnsettledRound(string $roundId, array $params): void
    {
        if ($roundId === '') {
            return;
        }
        $redis = Redis::connection();
        $betKey = 'game:record:bet:' . self::PLATFORM . ':' . $roundId;
        if (!$redis->exists($betKey)) {
            $this->logger->info('收口跳过：下注单不存在', ['order_no' => $roundId]);
            return;
        }
        $settlementStatus = (int)$redis->hGet($betKey, 'settlement_status');
        if ($settlementStatus !== PlayGameRecord::SETTLEMENT_STATUS_UNSETTLED) {
            $this->logger->info('收口跳过：订单已处理', [
                'order_no' => $roundId,
                'settlement_status' => $settlementStatus,
            ]);
            return;
        }

        // win=0 收口：diff = win − bet = −bet，不动余额（无派彩交易）
        $closed = GameRecordCacheService::saveSettleIntoBet(self::PLATFORM, $roundId, [
            'amount' => 0,
            'is_final' => true,
            'settle_type' => 'settle',
            'original_data' => $params,
        ]);

        $this->logger->info('全输局收口', [
            'order_no' => $roundId,
            'closed' => $closed,
            'order' => $this->orderState($roundId),
        ]);
    }

    /** 订单收口状态（记录字段存分，返回元；用于结算/收口日志排障） */
    private function orderState(string $orderNo): array
    {
        $redis = Redis::connection();
        $order = $redis->hGetAll('game:record:bet:' . self::PLATFORM . ':' . $orderNo);
        if (empty($order)) {
            // 下注单缺失时看独立结算兜底单
            $order = $redis->hGetAll('game:record:settle:' . self::PLATFORM . ':' . $orderNo);
        }
        return [
            'bet' => round((int)($order['amount'] ?? 0) / 100, 2),
            'win' => round((int)($order['win'] ?? 0) / 100, 2),
            'diff' => round((int)($order['diff'] ?? 0) / 100, 2),
            'settlement_status' => (int)($order['settlement_status'] ?? -1),
        ];
    }

    // ==================== 3.15 Adjustment（真人游戏余额调整，可正可负） ====================
    // 请求必需 hash、userId、gameId、roundId、amount、reference、providerId、validBetAmount、timestamp
    // 负数且余额不足：error 1，描述 'Insufficient balance'（3.15）

    public function adjustment(Request $request): Response
    {
        $params = $request->post();
        // 全量入口日志（任何校验失败都可见，排障第一现场）
        $this->logger->info('adjustment', [$params]);
        try {
            if (!$this->service->verifyHash($params)) {
                $this->logger->warning('adjustment 拒绝：签名校验失败', ['params' => $params]);
                return $this->ppResponse([], 5, 'Invalid hash code');
            }
            if ($missing = $this->missing($params, ['userId', 'gameId', 'roundId', 'amount', 'reference', 'providerId', 'validBetAmount', 'timestamp'])) {
                $this->logger->warning('adjustment 拒绝：缺少必填参数', ['missing' => $missing, 'params' => $params]);
                return $this->ppResponse([], 7, 'Bad parameters: ' . implode(',', $missing));
            }
            if (!is_numeric($params['amount'])) {
                $this->logger->warning('adjustment 拒绝：amount 非法', ['amount' => $params['amount'] ?? null]);
                return $this->ppResponse([], 7, 'Bad parameters: amount');
            }
            $player = Player::query()->where('uuid', $params['userId'])->first();
            if ($err = $this->guardPlayer($player)) {
                return $err;
            }
            $reference = (string)$params['reference'];
            $amount = round((float)$params['amount'], 2);

            if ($existingTx = $this->existingTransactionId('adjustment', $reference)) {
                return $this->winResponse($existingTx, $player);
            }

            $result = null;
            if ($amount > 0) {
                // 入账调整：独立派彩记录
                $luaParams = [
                    'order_no' => $reference,
                    'platform_id' => $this->platformId(),
                    'amount' => $amount,
                    'diff' => $amount,
                    'transaction_type' => TransactionType::SETTLE_ADJUST,
                    'game_code' => (string)$params['gameId'],
                    'original_data' => $params,
                ];
                validateLuaScriptParams($luaParams, [
                    'order_no' => ['required', 'string'],
                    'amount' => ['required', 'numeric', 'min:0'],
                    'diff' => ['required', 'numeric'],
                    'platform_id' => ['required', 'integer'],
                    'transaction_type' => ['required', 'string'],
                ], 'atomicSettle');
                $result = RedisLuaScripts::atomicSettle($player->id, self::PLATFORM, $luaParams, $this->logger);
                logLuaScriptCall('settle', self::PLATFORM, $player->id, $luaParams);
                if (($result['ok'] ?? 0) !== 1) {
                    if (($result['error'] ?? '') === 'duplicate_settle') {
                        return $this->winResponse($this->transactionId('adjustment', $reference), $player);
                    }
                    $this->logger->error('PP adjustment Lua 失败', ['params' => $params, 'result' => $result]);
                    return $this->ppResponse([], 100, 'Internal error');
                }
                GameRecordCacheService::saveSettle(self::PLATFORM, [
                    'order_no' => $reference,
                    'player_id' => $player->id,
                    'platform_id' => $this->platformId(),
                    'amount' => $amount,
                    'diff' => $amount,
                    'settle_type' => 'adjust',
                    'game_code' => (string)$params['gameId'],
                    'original_data' => $params,
                    'balance_before' => $result['old_balance'] ?? 0,
                    'balance_after' => $result['balance'],
                ]);
            } elseif ($amount < 0) {
                // 扣款调整（同 BTG 范式：BET_ADJUST 原子扣款）
                $deduct = round(abs($amount), 2);
                $luaParams = [
                    'order_no' => $reference,
                    'platform_id' => $this->platformId(),
                    'amount' => $deduct,
                    'game_code' => (string)$params['gameId'],
                    'transaction_type' => TransactionType::BET_ADJUST,
                    'original_data' => $params,
                ];
                validateLuaScriptParams($luaParams, [
                    'order_no' => ['required', 'string'],
                    'amount' => ['required', 'numeric', 'min:0'],
                    'platform_id' => ['required', 'integer'],
                    'transaction_type' => ['required', 'string'],
                ], 'atomicBet');
                $result = RedisLuaScripts::atomicBet($player->id, self::PLATFORM, $luaParams, $this->logger);
                logLuaScriptCall('bet', self::PLATFORM, $player->id, $luaParams);
                if (($result['ok'] ?? 0) !== 1) {
                    $error = $result['error'] ?? 'unknown';
                    if ($error === 'duplicate_order') {
                        return $this->winResponse($this->transactionId('adjustment', $reference), $player);
                    }
                    if ($error === 'insufficient_balance') {
                        return $this->ppResponse([], 1, 'Insufficient balance');
                    }
                    $this->logger->error('PP adjustment Lua 失败', ['params' => $params, 'result' => $result]);
                    return $this->ppResponse([], 100, 'Internal error');
                }
                GameRecordCacheService::saveBet(self::PLATFORM, [
                    'order_no' => $reference,
                    'player_id' => $player->id,
                    'platform_id' => $this->platformId(),
                    'amount' => $deduct,
                    'game_code' => (string)$params['gameId'],
                    'original_data' => $params,
                    'balance_before' => $result['old_balance'] ?? 0,
                    'balance_after' => $result['balance'],
                ]);
            }

            $cash = $this->service->balance();
            if ($result !== null) {
                $cash = (float)$result['balance'];
                WalletService::checkMachineCrashAfterTransaction($player->id, $cash, $result['old_balance'] ?? null);
            }
            logGameInteraction(self::PLATFORM, 'adjustment', $params, ['result' => $result]);

            return $this->winResponse($this->transactionId('adjustment', $reference), $player, $cash);
        } catch (Exception $e) {
            return $this->handleException('adjustment', $e, $params);
        }
    }

    // ==================== 公共工具 ====================

    /** PP 响应统一出口：200 + JSON 扁平结构，error/description 见文档 3.17 */
    private function ppResponse(array $data, int $error = 0, string $description = 'Success'): Response
    {
        // [PP-TRACE] 任何回调的错误响应（balance/bet/result 等）统一留痕，成功响应不记避免刷屏
        if ($error !== 0) {
            $this->logger->warning('[PP-TRACE] ppResponse error', [
                'host' => gethostname(),
                'error' => $error,
                'description' => $description,
            ]);
        }
        $payload = array_merge($data, ['error' => $error, 'description' => $description]);
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /** Bet 响应（含 usedPromo，恒 0） */
    private function betResponse(string $transactionId, Player $player, ?float $cash = null): Response
    {
        return $this->ppResponse([
            'transactionId' => $transactionId,
            'currency' => (string)$player->currency,
            'cash' => $cash ?? $this->service->balance(),
            'bonus' => 0,
            'usedPromo' => 0,
        ]);
    }

    /** 派彩类响应（Result/BonusWin/JackpotWin/PromoWin/Adjustment） */
    private function winResponse(string $transactionId, Player $player, ?float $cash = null): Response
    {
        return $this->ppResponse([
            'transactionId' => $transactionId,
            'currency' => (string)$player->currency,
            'cash' => $cash ?? $this->service->balance(),
            'bonus' => 0,
        ]);
    }

    /** Refund 响应：仅 transactionId、error、description（3.11） */
    private function refundResponse(string $transactionId): Response
    {
        return $this->ppResponse(['transactionId' => $transactionId]);
    }

    /** 玩家校验：不存在/已登出 → 2；冻结/停用 → 6 */
    private function guardPlayer(?Player $player): ?Response
    {
        if (!$player) {
            // [PP-TRACE] error 2 是"账号未登入"的最可能来源（玩家反查失败）
            $this->logger->warning('[PP-TRACE] guardPlayer FAIL: player not found (error 2)', [
                'host' => gethostname(),
            ]);
            return $this->ppResponse([], 2, 'Player not found or is logged out');
        }
        if ((int)$player->status !== Player::STATUS_ENABLE) {
            // [PP-TRACE]
            $this->logger->warning('[PP-TRACE] guardPlayer FAIL: player frozen (error 6)', [
                'host' => gethostname(),
                'player_id' => $player->id,
                'status' => $player->status,
            ]);
            return $this->ppResponse([], 6, 'Player is frozen');
        }
        // 本控制器按请求构造 service（未传 player，$this->service->player 为 null），
        // 而 service->balance() 等资金方法依赖 $this->player->id；所有回调都经此守卫，统一在此绑定
        $this->service->player = $player;
        return null;
    }

    /** 当前余额（元，2 位小数） */
    private function cash(Player $player): float
    {
        return round((float)WalletService::getBalance($player->id), 2);
    }

    private function platformId(): int
    {
        $id = (int)($this->service->platform->id ?? 0);
        if ($id <= 0) {
            throw new Exception('GamePlatform 表缺少 code=PP 记录，无法入账');
        }
        return $id;
    }

    /** 缺失必填参数名列表（空串视为缺失；amount=0 合法） */
    private function missing(array $params, array $keys): array
    {
        $missing = [];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $params) || $params[$key] === '' || $params[$key] === null) {
                $missing[] = $key;
            }
        }
        return $missing;
    }

    private function hasAll(array $params, array $keys): bool
    {
        return $this->missing($params, $keys) === [];
    }

    /** 首次生成并缓存 transactionId（幂等重试返回同一值） */
    private function transactionId(string $op, string $reference): string
    {
        $key = 'pp:tx:' . $op . ':' . $reference;
        $redis = Redis::connection();
        $existing = $redis->get($key);
        if ($existing) {
            return (string)$existing;
        }
        $tx = (string)createOrderNo();
        $redis->setex($key, self::TX_TTL, $tx);
        return $tx;
    }

    /** 幂等预检：已生成过 transactionId 即视为重复请求 */
    private function existingTransactionId(string $op, string $reference): ?string
    {
        $existing = Redis::connection()->get('pp:tx:' . $op . ':' . $reference);
        return $existing ? (string)$existing : null;
    }

    /**
     * 同局下注归并进局单（一局一单）：
     * - 首注：从 reference 子单拷建局单（保留 Lua 写入的分口径字段）并入队
     * - 追加注：bet 累加进局单，重新入队保持原下注时间做 score（先注先入库）
     * - 局单已入库时按汇总绝对值直写数据库（SyncWorker 结算更新只写 win/diff 不修 bet）
     *
     * 子单（game:record:bet:PP:{reference}）仅作资金幂等凭证：Lua 不入队、不同步，
     * 打 merged_into 标供反查，一局只产生一条订单。
     */
    private function mergeBetIntoRound(string $roundId, string $reference, Player $player, float $amountYuan, array $params, array $result): void
    {
        $redis = Redis::connection();
        $roundKey = 'game:record:bet:' . self::PLATFORM . ':' . $roundId;
        $childKey = 'game:record:bet:' . self::PLATFORM . ':' . $reference;
        $amountCents = (int)round($amountYuan * 100);

        if ($redis->exists($roundKey)) {
            // 追加下注：bet 累加进局单
            if ($amountCents !== 0) {
                $redis->hIncrBy($roundKey, 'amount', $amountCents);
            }
            $redis->hSet($roundKey, 'balance_after', (int)round(((float)($result['balance'] ?? 0)) * 100));
            $redis->hSet($roundKey, 'status', 'pending');
            // ⚠️ 入队 score 用原下注时间：重入队不得改变单据入库先后顺序
            $queueScore = (int)$redis->hGet($roundKey, 'bet_time') ?: time();
            $redis->zAdd('game:sync:queue', $queueScore, $roundKey);
            $this->logger->info('PP同局下注归并进局单', [
                'round_id' => $roundId,
                'reference' => $reference,
                'bet' => $amountYuan,
            ]);
        } else {
            // 首注：子单拷建局单（saveBet 为追加式，须先建记录）
            $child = $redis->hGetAll($childKey);
            if (!empty($child)) {
                $child['order_no'] = $roundId;
                $redis->hMSet($roundKey, $child);
            }
            GameRecordCacheService::saveBet(self::PLATFORM, [
                'order_no' => $roundId,
                'player_id' => $player->id,
                'platform_id' => $this->platformId(),
                'amount' => $amountYuan,
                'game_code' => (string)$params['gameId'],
                'original_data' => $params,
                'balance_before' => $result['old_balance'] ?? 0,
                'balance_after' => $result['balance'],
            ]);
        }

        $redis->hSet($childKey, 'merged_into', $roundId);
        $this->syncRoundBetToDb($roundId);
    }

    /**
     * 退款反向归并：局单 bet 扣减本笔退款额（多注局局部退款不整单作废），
     * 全额退完才按整单取消收口。
     */
    private function reverseBetFromRound(string $roundId, Player $player, float $amountYuan, array $params, array $result): void
    {
        $redis = Redis::connection();
        $roundKey = 'game:record:bet:' . self::PLATFORM . ':' . $roundId;
        if (!$redis->exists($roundKey)) {
            return;
        }

        $refundCents = (int)round($amountYuan * 100);
        if ($refundCents !== 0) {
            $redis->hIncrBy($roundKey, 'amount', -$refundCents);
        }
        $remain = (int)$redis->hGet($roundKey, 'amount');
        if ($remain <= 0) {
            // 整单已全额退回：收口取消（原 saveCancel 语义）
            GameRecordCacheService::saveCancel(self::PLATFORM, [
                'order_no' => $roundId,
                'player_id' => $player->id,
                'platform_id' => $this->platformId(),
                'refund_amount' => $amountYuan,
                'cancel_type' => 'refund',
                'original_data' => $params,
                'balance_before' => $result['old_balance'] ?? 0,
                'balance_after' => $result['balance'],
            ]);
            return;
        }

        $redis->hSet($roundKey, 'status', 'pending');
        $queueScore = (int)$redis->hGet($roundKey, 'bet_time') ?: time();
        $redis->zAdd('game:sync:queue', $queueScore, $roundKey);
        $this->syncRoundBetToDb($roundId);
        $this->logger->info('PP退款反向归并局单', [
            'round_id' => $roundId,
            'refund' => $amountYuan,
            'remain_bet' => $remain / 100,
        ]);
    }

    /** 局单已入库时按汇总绝对值同步 bet（元）到数据库，防止行停在首注金额 */
    private function syncRoundBetToDb(string $roundId): void
    {
        try {
            $record = PlayGameRecord::query()->where('order_no', $roundId)->orderByDesc('id')->first();
            if (!$record) {
                return;
            }
            $betCents = (int)Redis::connection()->hGet('game:record:bet:' . self::PLATFORM . ':' . $roundId, 'amount');
            $record->bet = round($betCents / 100, 2);
            $record->save();
        } catch (\Throwable $e) {
            $this->logger->warning('PP局单 bet 同步数据库失败', [
                'round_id' => $roundId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 解析原下注的注单单号（一局一单后单号 = 局号）：
     * PP 的 Refund 只带原下注 reference（3.11），经下注时写入的映射 pp:bet:ref:{reference} 反查；
     * 映射缺失时兼容旧单与归并子单（子单经 merged_into 指向局单）。找不到返回 ''。
     */
    private function resolveBetOrder(string $reference): string
    {
        $redis = Redis::connection();
        $orderNo = (string)$redis->get('pp:bet:ref:' . $reference);
        if ($orderNo !== '') {
            return $orderNo;
        }
        $key = 'game:record:bet:' . self::PLATFORM . ':' . $reference;
        if ($redis->exists($key)) {
            // 归并子单（一局一单改造后）：跟随 merged_into 指向局单
            $mergedInto = (string)$redis->hGet($key, 'merged_into');
            return $mergedInto !== '' ? $mergedInto : $reference;
        }
        return '';
    }

    /** 异常统一出口：日志 + Telegram 告警 + 内部错误码（默认 100，EndRound 用 130） */
    private function handleException(string $action, \Throwable $e, array $params, int $error = 100): Response
    {
        // [PP-TRACE] 任何回调（bet/result/refund 等）异常都会经过这里
        $this->logger->error('[PP-TRACE] PP ' . $action . ' 异常: ' . $e->getMessage(), ['params' => $params, 'trace' => $e->getTraceAsString()]);
        $this->sendTelegramAlert(self::PLATFORM, $action . ' 异常', $e, ['params' => $params]);
        return $this->ppResponse([], $error, 'Internal error');
    }
}
