<?php

namespace app\api\v1;

use app\exception\GameException;
use app\model\Game;
use app\model\GamePlatform;
use app\model\Player;
use app\model\PlayerEnterGameRecord;
use app\model\PlayerGamePlatform;
use app\service\game\GameServiceFactory;
use Exception;
use Illuminate\Support\Str;
use Respect\Validation\Exceptions\AllOfException;
use Respect\Validation\Validator as v;
use support\Db;
use support\Log;
use support\Request;
use support\Response;
use Tinywan\Jwt\JwtToken;

/**
 * 游戏平台代理控制器
 * 接收来自 gk_api 的游戏相关请求（通过零信任隧道）
 */
class GamePlatformProxyController
{
    /**
     * 从请求中获取玩家信息
     * @param Request $request
     * @return Player|null
     */
    private function getPlayer(Request $request): ?Player
    {
        try {
            // 优先从 X-Player-Id header 获取（来自 gk_api 代理）
            $playerId = $request->header('X-Player-Id', '');
            if (!empty($playerId)) {
                $player = Player::query()->where('id', $playerId)->first();
                if ($player) {
                    return $player;
                }
            }

            // 降级方案：尝试解析 JWT token（直接访问时）
            $authorization = $request->header('Authorization', '');
            if (empty($authorization)) {
                return null;
            }

            // 提取 token
            $token = str_replace('Bearer ', '', $authorization);
            if (empty($token)) {
                return null;
            }

            // 解析 token 获取用户 ID
            $id = JwtToken::getCurrentId();
            if (empty($id)) {
                return null;
            }

            // 查询玩家
            $player = Player::query()->where('id', $id)->first();

            return $player;

        } catch (Exception $e) {
            Log::error('Get player from token failed', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * 成功响应
     */
    private function success($data = [], string $message = 'success'): Response
    {
        return json([
            'code' => 200,
            'msg' => $message,
            'data' => $data,
        ]);
    }

    /**
     * 失败响应
     */
    private function fail(string $message, int $code = 100): Response
    {
        return json([
            'code' => $code,
            'msg' => $message,
            'data' => [],
        ]);
    }

    /**
     * 将技术性错误转换为用户友好的提示
     */
    private function convertErrorMessage(string $errorMsg): string
    {
        // 连接/网络错误
        if (stripos($errorMsg, 'connection') !== false ||
            stripos($errorMsg, 'timeout') !== false ||
            stripos($errorMsg, 'timed out') !== false ||
            stripos($errorMsg, 'could not resolve') !== false ||
            stripos($errorMsg, 'unreachable') !== false) {
            return '游戏服务器连接超时，请检查网络后重试';
        }

        // 余额相关
        if (stripos($errorMsg, 'balance') !== false ||
            stripos($errorMsg, '余额') !== false ||
            stripos($errorMsg, 'insufficient') !== false) {
            return '余额不足，请先充值后再试';
        }

        // 限制相关
        if (stripos($errorMsg, 'limit') !== false ||
            stripos($errorMsg, '限制') !== false ||
            stripos($errorMsg, 'exceeded') !== false) {
            return '操作受限，请稍后再试';
        }

        // 维护相关
        if (stripos($errorMsg, 'maintain') !== false ||
            stripos($errorMsg, '维护') !== false ||
            stripos($errorMsg, 'maintenance') !== false) {
            return '游戏正在维护中，请稍后再试';
        }

        // API/接口错误
        if (stripos($errorMsg, 'api') !== false ||
            stripos($errorMsg, 'curl') !== false ||
            stripos($errorMsg, 'http') !== false) {
            return '游戏服务暂时不可用，请稍后重试';
        }

        // 认证相关
        if (stripos($errorMsg, 'auth') !== false ||
            stripos($errorMsg, 'token') !== false ||
            stripos($errorMsg, 'login') !== false) {
            return '登录已过期，请重新登录';
        }


        // 数据库错误
        if (stripos($errorMsg, 'database') !== false ||
            stripos($errorMsg, 'query') !== false ||
            stripos($errorMsg, 'sql') !== false) {
            return '系统繁忙，请稍后重试';
        }

        // 默认友好提示
        return '操作失败，请稍后重试';
    }

    /**
     * 统一的异常处理
     * @param string $action 操作名称（用于日志和告警）
     * @param Exception $e 异常对象
     * @param Player|null $player 玩家对象
     * @param array $context 额外上下文信息
     * @return Response
     */
    private function handleException(string $action, Exception $e, ?Player $player = null, array $context = []): Response
    {
        // 游戏业务异常直接返回原始消息
        if ($e instanceof GameException) {
            Log::warning("{$action} failed - Game exception", array_merge([
                'player_id' => $player->id ?? null,
                'error' => $e->getMessage(),
            ], $context));
            return $this->fail($e->getMessage());
        }

        // 系统异常需要转换提示
        $errorMsg = $e->getMessage();

        // 记录详细日志
        Log::error("{$action} failed - System exception", array_merge([
            'player_id' => $player->id ?? null,
            'error' => $errorMsg,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ], $context));

        // 发送告警
        $this->sendTelegramAlert($action, $e, array_merge([
            'player_id' => $player->id ?? null,
        ], $context));

        // 转换为用户友好提示
        $userMessage = $this->convertErrorMessage($errorMsg);

        return $this->fail($userMessage);
    }

    /**
     * 发送 Telegram 告警通知
     */
    private function sendTelegramAlert(string $action, Exception $e, array $context = []): void
    {
        try {
            // 直接使用 Log::error() 会自动触发 TelegramService（已在 config/log.php 配置）
            Log::error('游戏平台代理异常: ' . $action . ' - ' . $e->getMessage(), array_merge($context, [
                'action' => $action,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]));
        } catch (\Throwable $te) {
            // 发送 Telegram 失败不影响主流程
            Log::warning('Send telegram alert failed: ' . $te->getMessage());
        }
    }

    /**
     * 进入游戏
     * @param Request $request
     * @return Response
     */
    public function enterGame(Request $request): Response
    {
        try {
            $player = $this->getPlayer($request);
            if (empty($player)) {
                return $this->fail('玩家未登录或登录已过期');
            }

            $data = $request->all();

            $validator = v::key('game_id',
                v::stringType()->notEmpty()->setName('游戏ID'))
                // 横竖屏进入方式（1=横式 2=直式），不传维持原本机制
                ->key('display_mode', v::intVal()->setName('显示模式'), false);

            try {
                $validator->assert($data);
            } catch (AllOfException $e) {
                return $this->fail($e->getMessage());
            }

            /** @var Game $game */
            $game = Game::query()
                ->where('id', $data['game_id'])
                ->first();

            if (empty($game)) {
                return $this->fail('游戏不存在');
            }

            if ($game->status == 0) {
                return $this->fail('游戏已禁用');
            }

            if (empty($game->gamePlatform)) {
                return $this->fail('游戏平台不存在');
            }

            if ($game->gamePlatform->status == 0) {
                return $this->fail('游戏平台已禁用');
            }

            $lang = $request->header('Accept-Language', 'zh-TW');
            $lang = Str::replace('_', '-', $lang);

            // 记录进入游戏
            try {
                $playerEnterGameRecord = new PlayerEnterGameRecord();
                $playerEnterGameRecord->player_id = $player->id;
                $playerEnterGameRecord->department_id = $player->department_id;
                $playerEnterGameRecord->game_id = $game->id;
                $playerEnterGameRecord->save();
            } catch (Exception $e) {
                Log::warning('Save enter game record failed', [
                    'error' => $e->getMessage(),
                ]);
            }


            // 调用游戏服务获取游戏URL
            $gameService = GameServiceFactory::createService(strtoupper($game->gamePlatform->code), $player);
            $gameUrl = $gameService->gameLogin($game, $lang);

            // 按平台处理游戏地址返回（横竖屏变量：request 传参优先，未传参取游戏配置）
            $gameUrl = $this->appendDisplayModeToGameUrl($gameUrl, $game->gamePlatform->code, $game, $data['display_mode'] ?? null);

            Log::info('Player enter game', [
                'player_id' => $player->id,
                'game_id' => $game->id,
                'platform' => $game->gamePlatform->code,
            ]);

            return $this->success([
                'url' => $gameUrl,
                'display_mode' => $game->display_mode
            ]);

        } catch (Exception $e) {
            return $this->handleException('进入游戏', $e, $player ?? null, [
                'game_id' => $data['game_id'] ?? null,
                'game_name' => $game->gameContent->first()->name ?? null,
                'platform' => $game->gamePlatform->code ?? null,
            ]);
        }
    }

    /**
     * 按平台处理进入游戏返回的游戏地址（横竖屏参数）
     *
     * 横竖判断：request 带 display_mode 传参时按传参；未传参时取游戏配置的
     * 展示模式（game.display_mode）判断。各平台按自己的约定处理游戏地址；
     * 无法判断横/竖（如展示模式为"全部"）或未适配的平台维持原本机制（地址不变）。
     *
     * @param string $gameUrl 游戏地址
     * @param string $platformCode 平台代码
     * @param Game $game 游戏配置（display_mode 作为未传参时的横竖判断依据）
     * @param mixed $displayMode request 传入的显示模式（1=横式 2=直式），未传时取游戏配置
     * @return string
     */
    protected function appendDisplayModeToGameUrl(string $gameUrl, string $platformCode, Game $game, $displayMode): string
    {
        // request 未传 display_mode：取游戏配置的展示模式判断横/竖
        if (!is_numeric($displayMode)) {
            $displayMode = $game->display_mode;
        }

        // 仅判断横/竖进入，具体 URL 变量约定由各平台分支决定
        $isLandscape = match ((int)$displayMode) {
            Game::DISPLAY_MODE_LANDSCAPE => true,
            Game::DISPLAY_MODE_PORTRAIT => false,
            default => null,
        };
        if ($isLandscape === null) {
            return $gameUrl;
        }

        // 各平台返回处理（后续平台在此增加 case，各自约定自己的 URL 变量），目前只有 GK 平台需要处理
        switch (strtoupper((string)$platformCode)) {
            case 'GK':
                // GK 约定：網址列帶變數 isHorizontal，横式=true 直式=false
                return $this->appendQueryToUrl($gameUrl, 'isHorizontal', $isLandscape ? 'true' : 'false');
            default:
                // 其它平台暂不处理，维持原本机制
                return $gameUrl;
        }
    }

    /**
     * 给游戏地址追加查询变量（自动处理 ?/& 分隔符与 #hash 片段）
     *
     * @param string $url 游戏地址
     * @param string $name 变量名
     * @param string $value 变量值
     * @return string
     */
    protected function appendQueryToUrl(string $url, string $name, string $value): string
    {
        // 先摘掉 hash 片段，保证查询变量拼在正确位置
        $fragment = '';
        if (($pos = strpos($url, '#')) !== false) {
            $fragment = substr($url, $pos);
            $url = substr($url, 0, $pos);
        }
        $separator = strpos($url, '?') === false ? '?' : '&';
        return $url . $separator . $name . '=' . $value . $fragment;
    }

    /**
     * 进入游戏大厅
     * @param Request $request
     * @return Response
     */
    public function lobbyLogin(Request $request): Response
    {
        try {
            $player = $this->getPlayer($request);
            if (empty($player)) {
                return $this->fail('玩家未登录或登录已过期');
            }

            $data = $request->all();

            $validator = v::key('game_platform_id',
                v::stringType()->notEmpty()->setName('游戏平台ID'));

            try {
                $validator->assert($data);
            } catch (AllOfException $e) {
                return $this->fail($e->getMessage());
            }

            /** @var GamePlatform $gamePlatform */
            $gamePlatform = GamePlatform::query()->find($data['game_platform_id']);

            if (empty($gamePlatform)) {
                return $this->fail('游戏平台不存在');
            }

            if ($gamePlatform->status == 0) {
                return $this->fail('游戏平台已禁用');
            }

            $lang = $request->header('Accept-Language', 'zh-CN');
            $lang = Str::replace('_', '-', $lang);

            // 调用游戏服务获取大厅URL
            $gameService = GameServiceFactory::createService(strtoupper($gamePlatform->code), $player);
            $lobbyUrl = $gameService->lobbyLogin(['lang' => $lang]);

            Log::info('Player enter lobby', [
                'player_id' => $player->id,
                'platform_id' => $gamePlatform->id,
                'platform' => $gamePlatform->code,
            ]);

            return $this->success(['lobby_url' => $lobbyUrl]);

        } catch (Exception $e) {
            Log::error('Lobby login failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('进入游戏大厅', $e, [
                'game_platform_id' => $data['game_platform_id'] ?? null,
                'player_id' => $player->id ?? null,
            ]);
            return $this->fail($e->getMessage() ?? '系统错误');
        }
    }

    /**
     * 平台转出到电子游戏
     * @param Request $request
     * @return Response
     */
    public function walletTransferOut(Request $request): Response
    {
        try {
            $player = $this->getPlayer($request);
            if (empty($player)) {
                return $this->fail('玩家未登录或登录已过期');
            }

            $data = $request->all();

            $validator = v::key('game_platform_id',
                v::stringType()->notEmpty()->setName('游戏平台ID'))
                ->key('amount', v::floatVal()->notEmpty()->setName('金额'));

            try {
                $validator->assert($data);
            } catch (AllOfException $e) {
                return $this->fail($e->getMessage());
            }

            /** @var GamePlatform $gamePlatform */
            $gamePlatform = GamePlatform::query()->find($data['game_platform_id']);

            if (empty($gamePlatform)) {
                return $this->fail('游戏平台不存在');
            }

            if ($gamePlatform->status != 1) {
                return $this->fail('游戏平台未启用');
            }

            $amount = (float)$data['amount'];

            $lang = $request->header('Accept-Language', 'zh-CN');
            $lang = Str::replace('_', '-', $lang);

            DB::beginTransaction();
            try {
                // 调用游戏服务进行转账
                $gameService = GameServiceFactory::createService(strtoupper($gamePlatform->code), $player);
                $result = $gameService->deposit($amount, ['lang' => $lang]);

                DB::commit();

                Log::info('Wallet transfer out', [
                    'player_id' => $player->id,
                    'platform_id' => $gamePlatform->id,
                    'amount' => $amount,
                ]);

                return $this->success($result ?? []);

            } catch (Exception $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (Exception|GameException $e) {
            Log::error('Wallet transfer out failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('钱包转出', $e, [
                'game_platform_id' => $data['game_platform_id'] ?? null,
                'amount' => $data['amount'] ?? null,
                'player_id' => $player->id ?? null,
            ]);
            return $this->fail($e->getMessage() ?? '系统错误');
        }
    }

    /**
     * 电子游戏转入到平台
     * @param Request $request
     * @return Response
     */
    public function walletTransferIn(Request $request): Response
    {
        try {
            $player = $this->getPlayer($request);
            if (empty($player)) {
                return $this->fail('玩家未登录或登录已过期');
            }

            $data = $request->all();

            $validator = v::key('game_platform_id',
                v::stringType()->notEmpty()->setName('游戏平台ID'))
                ->key('take_all', v::in(['false', 'true'])->notEmpty()->setName('是否全部转出'))
                ->key('amount', v::floatVal()->setName('金额'));

            try {
                $validator->assert($data);
            } catch (AllOfException $e) {
                return $this->fail('参数错误');
            }

            /** @var GamePlatform $gamePlatform */
            $gamePlatform = GamePlatform::query()->find($data['game_platform_id']);

            if (empty($gamePlatform)) {
                return $this->fail('游戏平台不存在');
            }

            if ($gamePlatform->status != 1) {
                return $this->fail('游戏平台未启用');
            }

            $lang = $request->header('Accept-Language', 'zh-CN');
            $lang = Str::replace('_', '-', $lang);

            DB::beginTransaction();
            try {
                // 调用游戏服务进行转账
                $gameService = GameServiceFactory::createService(strtoupper($gamePlatform->code), $player);

                $takeAll = $data['take_all'] === 'true';
                $amount = $takeAll ? null : (float)$data['amount'];

                $result = $gameService->withdraw($amount, ['lang' => $lang]);

                DB::commit();

                Log::info('Wallet transfer in', [
                    'player_id' => $player->id,
                    'platform_id' => $gamePlatform->id,
                    'amount' => $amount,
                    'take_all' => $takeAll,
                ]);

                return $this->success($result ?? []);

            } catch (Exception $e) {
                DB::rollBack();
                throw $e;
            }

        } catch (Exception|GameException $e) {
            Log::error('Wallet transfer in failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('钱包转入', $e, [
                'game_platform_id' => $data['game_platform_id'] ?? null,
                'amount' => $data['amount'] ?? null,
                'take_all' => $data['take_all'] ?? null,
                'player_id' => $player->id ?? null,
            ]);
            return $this->fail($e->getMessage() ?? '系统错误');
        }
    }

    /**
     * 查询电子游戏平台余额
     * @param Request $request
     * @return Response
     */
    public function getBalance(Request $request): Response
    {
        try {
            $player = $this->getPlayer($request);
            if (empty($player)) {
                return $this->fail('玩家未登录或登录已过期');
            }

            $data = $request->all();

            $validator = v::key('game_platform_id',
                v::stringType()->notEmpty()->setName('游戏平台ID'));

            try {
                $validator->assert($data);
            } catch (AllOfException $e) {
                return $this->fail('参数错误');
            }

            /** @var GamePlatform $gamePlatform */
            $gamePlatform = GamePlatform::query()->find($data['game_platform_id']);

            if (empty($gamePlatform)) {
                return $this->fail('游戏平台不存在');
            }

            if ($gamePlatform->status != 1) {
                return $this->fail('游戏平台未启用');
            }

            $lang = $request->header('Accept-Language', 'zh-CN');
            $lang = Str::replace('_', '-', $lang);

            // 调用游戏服务查询余额
            $gameService = GameServiceFactory::createService(strtoupper($gamePlatform->code), $player);
            $balance = $gameService->getBalance(['lang' => $lang]);

            return $this->success(['balance' => $balance]);

        } catch (Exception $e) {
            Log::error('Get balance failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('查询余额', $e, [
                'game_platform_id' => $data['game_platform_id'] ?? null,
                'player_id' => $player->id ?? null,
            ]);
            return $this->fail($e->getMessage() ?? '系统错误');
        }
    }

    /**
     * 查询所有电子游戏平台余额
     * @param Request $request
     * @return Response
     */
    public function getWallet(Request $request): Response
    {
        try {
            $player = $this->getPlayer($request);
            if (empty($player)) {
                return $this->fail('玩家未登录或登录已过期');
            }

            $lang = $request->header('Accept-Language', 'zh-CN');
            $lang = Str::replace('_', '-', $lang);

            $allBalance = 0;

            if (empty($player->channel->game_platform)) {
                return $this->success(['list' => [], 'all_balance' => $allBalance]);
            }

            $gamePlatform = json_decode($player->channel->game_platform, true);
            $data = PlayerGamePlatform::query()
                ->whereIn('platform_id', $gamePlatform)
                ->where('player_id', $player->id)
                ->where('status', 1)
                ->with('gamePlatform')
                ->get();

            $list = [];
            foreach ($data as $item) {
                try {
                    $gameService = GameServiceFactory::createService(strtoupper($item->gamePlatform->code), $player);
                    $balance = $gameService->getBalance(['lang' => $lang]);

                    $list[] = [
                        'game_platform_id' => $item->platform_id,
                        'platform_name' => $item->gamePlatform->name,
                        'balance' => $balance,
                    ];

                    $allBalance += $balance;
                } catch (Exception $e) {
                    Log::warning('Get platform balance failed', [
                        'platform_id' => $item->platform_id,
                        'error' => $e->getMessage(),
                    ]);
                    continue;
                }
            }

            return $this->success(['list' => $list, 'all_balance' => $allBalance]);

        } catch (Exception $e) {
            Log::error('Get wallet failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('查询所有钱包', $e, [
                'player_id' => $player->id ?? null,
            ]);
            return $this->fail($e->getMessage() ?? '系统错误');
        }
    }

    /**
     * 全部转出
     * @param Request $request
     * @return Response
     */
    public function withdrawAmountAll(Request $request): Response
    {
        try {
            $player = $this->getPlayer($request);
            if (empty($player)) {
                return $this->fail('玩家未登录或登录已过期');
            }

            if (empty($player->channel->game_platform)) {
                return $this->fail('游戏平台不存在');
            }

            $gamePlatform = json_decode($player->channel->game_platform, true);
            $playerGamePlatformList = PlayerGamePlatform::query()
                ->whereIn('platform_id', $gamePlatform)
                ->where('player_id', $player->id)
                ->get();

            if (empty($playerGamePlatformList)) {
                return $this->fail('游戏平台不存在');
            }

            $lang = $request->header('Accept-Language', 'zh-CN');
            $lang = Str::replace('_', '-', $lang);

            foreach ($playerGamePlatformList as $playerGamePlatform) {
                try {
                    $gameService = GameServiceFactory::createService(strtoupper($playerGamePlatform->gamePlatform->code), $player);
                    $gameService->withdraw(null, ['lang' => $lang]); // null 表示全部转出
                } catch (Exception $e) {
                    Log::warning('Withdraw all from platform failed', [
                        'platform_id' => $playerGamePlatform->platform_id,
                        'error' => $e->getMessage(),
                    ]);
                    continue;
                }
            }

            Log::info('Withdraw all completed', [
                'player_id' => $player->id,
            ]);

            return $this->success();

        } catch (Exception $e) {
            Log::error('Withdraw all failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('全部转出', $e, [
                'player_id' => $player->id ?? null,
            ]);
            return $this->fail($e->getMessage() ?? '系统错误');
        }
    }

    /**
     * 快速转出电子游戏钱包余额
     * @param Request $request
     * @return Response
     */
    public function fastTransfer(Request $request): Response
    {
        try {
            $player = $this->getPlayer($request);
            if (empty($player)) {
                return $this->fail('玩家未登录或登录已过期');
            }

            $playerGamePlatform = PlayerGamePlatform::query()->where('player_id', $player->id)->get();

            if (empty($playerGamePlatform)) {
                return $this->success();
            }

            $lang = $request->header('Accept-Language', 'zh-CN');
            $lang = Str::replace('_', '-', $lang);

            foreach ($playerGamePlatform as $item) {
                try {
                    $gameService = GameServiceFactory::createService(strtoupper($item->gamePlatform->code), $player);
                    $gameService->withdraw(null, ['lang' => $lang]); // null 表示全部转出
                } catch (Exception $e) {
                    Log::warning('Fast transfer from platform failed', [
                        'platform_id' => $item->platform_id,
                        'error' => $e->getMessage(),
                    ]);
                    continue;
                }
            }

            Log::info('Fast transfer completed', [
                'player_id' => $player->id,
            ]);

            return $this->success();

        } catch (Exception $e) {
            Log::error('Fast transfer failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('快速转出', $e, [
                'player_id' => $player->id ?? null,
            ]);
            return $this->fail($e->getMessage() ?? '系统错误');
        }
    }

    /**
     * 获取游戏列表
     * @param Request $request
     * @return Response
     */
    public function getGameList(Request $request): Response
    {
        try {
            $player = $this->getPlayer($request);
            if (empty($player)) {
                return $this->fail('玩家未登录或登录已过期');
            }

            $data = $request->all();

            $validator = v::key('game_platform_id',
                v::stringType()->notEmpty()->setName('游戏平台ID'));

            try {
                $validator->assert($data);
            } catch (AllOfException $e) {
                return $this->fail($e->getMessage());
            }

            /** @var GamePlatform $gamePlatform */
            $gamePlatform = GamePlatform::query()->find($data['game_platform_id']);

            if (empty($gamePlatform)) {
                return $this->fail('游戏平台不存在');
            }

            if ($gamePlatform->status == 0) {
                return $this->fail('游戏平台已禁用');
            }

            $lang = $request->header('Accept-Language', 'zh-CN');
            $lang = Str::replace('_', '-', $lang);

            // 调用游戏服务获取游戏列表并保存到数据库
            $gameService = GameServiceFactory::createService(strtoupper($gamePlatform->code), $player);
            $gameService->getGameList($lang);

            Log::info('Get game list', [
                'player_id' => $player->id,
                'platform_id' => $gamePlatform->id,
                'platform' => $gamePlatform->code,
            ]);

            return $this->success([
                'message' => '游戏列表已更新'
            ]);

        } catch (Exception $e) {
            Log::error('Get game list failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->sendTelegramAlert('获取游戏列表', $e, [
                'game_platform_id' => $data['game_platform_id'] ?? null,
                'player_id' => $player->id ?? null,
            ]);
            return $this->fail($e->getMessage() ?? '系统错误');
        }
    }
}