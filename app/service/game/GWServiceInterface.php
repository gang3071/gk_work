<?php

namespace app\service\game;

use app\exception\GameException;
use app\model\Game;
use app\model\GameExtend;
use app\model\GamePlatform;
use app\model\GameType;
use app\model\Player;
use app\model\PlayerGamePlatform;
use app\service\PlayerCacheService;
use app\service\WalletService;
use app\wallet\controller\game\GWGameController;
use Carbon\Carbon;
use Exception;
use support\Cache;
use support\Log;
use WebmanTech\LaravelHttpClient\Facades\Http;

class GWServiceInterface extends GameServiceFactory implements GameServiceInterface, SingleWalletServiceInterface
{
    use LimitGroupTrait;

    public $config;
    public $log;
    public $platform;
    public $player;
    public $requestId;

    public $path = [
        'getToken' => '/auth/token',
        'createPlayer' => '/auth/register',
        'gameLogin' => '/auth/play',
        'getGameList' => '/auth/games',
        'getGameHistories' => '/api/report/bets',
    ];

    /**
     * @param Player|null $player
     */
    public function __construct(Player $player = null)
    {
        $this->config = config('game_platform.GW');
        $this->log = Log::channel('gw_server');
        $this->platform = GamePlatform::query()->where('code', 'GW')->first();
        $this->player = $player;
    }

    /**
     * 組裝請求
     * @param $path
     * @param $params
     * @return array|mixed
     * @throws GameException
     */
    public function doCurl(string $path, array $params = [], string $method = 'POST', bool $retry = true)
    {
        $url = $this->config['api_domain'] . $this->path[$path];

        $headers = [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . self::getToken()
        ];

        if ($method == 'POST') {
            $response = Http::timeout(30)->withHeaders($headers)->post($url, $params);
        } else {
            $response = Http::timeout(30)->withHeaders($headers)->get($url);
        }

        if (! $response->ok()) {
            if ($response->status() == 401) {
                Cache::delete('gw_access_token');

                if ($retry) {
                    return self::doCurl($path, $params, $method, false);
                }
            }

            $this->log->error('接口請求失敗', [
                'url' => $url,
                'params' => $params,
                'headers' => $headers,
                'status' => $response->status(),
                'response' => $response->body()
            ]);

            throw new GameException(trans('system_busy', [], 'message'));
        }

        $result = $response->json();
        $success = $result['result'] ?? false;

        if (! $success) {
            $this->log->error('回調數據無效', [
                'url' => $url,
                'params' => $params,
                'headers' => $headers,
                'status' => $response->status(),
                'response' => $response->body()
            ]);

            throw new GameException(trans('system_busy', [], 'message'));
        }

        return $result;
    }

    /**
     * 獲取 token (每分鐘最多 10 次)
     * @return string|mixed
     * @throws GameException
     */
    public function getToken()
    {
        $cacheKey = 'gw_access_token';
        $token = Cache::get($cacheKey);

        if (! empty($token)) {
            return $token;
        }

        $url = $this->config['api_domain'] . $this->path['getToken'];

        $headers = [
            'x-operator' => $this->config['x_operator'],
            'x-key' => $this->config['x_key']
        ];

        $response = Http::asJson()
            ->timeout(30)
            ->withHeaders($headers)
            ->post($url);

        if (! $response->ok()) {
            $this->log->error('接口請求失敗', [
                'url' => $url,
                'headers' => $headers,
                'status' => $response->status(),
                'response' => $response->body()
            ]);

            throw new GameException(trans('system_busy', [], 'message'));
        }

        $result = $response->json();

        if (empty($result['token'])) {
            $this->log->error('回調數據無效', [
                'url' => $url,
                'headers' => $headers,
                'status' => $response->status(),
                'response' => $response->body()
            ]);

            throw new GameException(trans('system_busy', [], 'message'));
        }

        $expiresIn = $result['expiresIn'] ?? 3600;  // 預設 1 小時
        $cacheSeconds = intval($expiresIn) - 300;  // 以防萬一提早 5 分鐘失效
        Cache::set($cacheKey, $result['token'], $cacheSeconds);

        return $result['token'];
    }

    /**
     * 進入遊戲
     * @param $game
     * @param $lang
     * @return string|mixed
     * @throws GameException
     */
    public function gameLogin(Game $game, string $lang = 'zh-TW')
    {
        self::checkPlayer();

        $params = [
            'username' => $this->player->uuid,
            'enname' => $game->game_extend->code,
            'ip' => request()->getRealIp()
        ];

        $limitConfig = self::getLimitRedConfig();

        if (! empty($limitConfig)) {
            $params['minBet'] = $limitConfig['MinBetAmount'];
            $params['maxBet'] = $limitConfig['MaxBetAmount'];

            $this->log->info('使用限紅配置', [
                'player_id'      => $this->player->id,
                'store_admin_id' => $this->player->store_admin_id,
                'limit_config'   => $limitConfig
            ]);
        }

        $result = self::doCurl('gameLogin', $params);

        if (empty($result['content']['url'])) {
            $this->log->error('進入遊戲失敗', [
                'params' => $params,
                'result' => $result,
            ]);

            throw new GameException(trans('system_busy', [], 'message'));
        }

        return $result['content']['url'];
    }

    /**
     * 確認玩家資料
     */
    public function checkPlayer()
    {
        $playerGamePlatform = PlayerGamePlatform::query()
            ->where('platform_id', $this->platform->id)
            ->where('player_id', $this->player->id)
            ->first();

        if (empty($playerGamePlatform)) {
            self::createPlayer();

            $playerGamePlatform = new PlayerGamePlatform;
            $playerGamePlatform->player_id = $this->player->id;
            $playerGamePlatform->platform_id = $this->platform->id;
            $playerGamePlatform->player_name = $this->player->name;
            $playerGamePlatform->player_code = $this->player->uuid;
            $playerGamePlatform->web_id = $this->getWebId();
            $playerGamePlatform->save();
        }

        return $playerGamePlatform;
    }

    /**
     * 創建玩家
     * @return bool
     */
    public function createPlayer()
    {
        $params = [
            'username' => $this->player->uuid,
            'operateId' => $this->config['operateId'],
            'fullname' => $this->player->name  // 選填
        ];

        self::doCurl('createPlayer', $params);

        return true;
    }

    /**
     * 獲取遊戲列表
     * @param $lang
     * @return bool
     */
    public function getGameList(string $lang = 'zh-TW')
    {
        $result = self::doCurl('getGameList');

        if (empty($result['content']['list'])) {
            return true;
        }

        $insertData = [];

        foreach ($result['content']['list'] as $value) {
            $insertData[] = [
                'platform_id' => $this->platform->id,
                'logo' => $value['icon'],
                'cate_id' => GameType::CATE_COMPUTER_GAME,
                'code' => $value['enname'],
                'game_id' => $value['enname'],
                'name' => $value['name'],
                'org_data' => json_encode($value),
                'status' => 1
            ];
        }

        if (! empty($insertData)) {
            GameExtend::query()->upsert($insertData, ['platform_id', 'code']);
        }

        return true;
    }

    /**
     * 查詢餘額
     * @return mixed
     */
    public function balance(): mixed
    {
        return WalletService::getBalance($this->player->id);
    }

    /**
     * 取得區間內遊戲紀錄
     * @return array
     * @throws Exception
     */
    public function handleGameHistories()
    {
        $list = [];

        try {
            $result = self::getGameHistories();

            if (! empty($result['content']['list'])) {
                foreach ($result['content']['list'] as $value) {
                    $player = Player::withTrashed()->where('uuid', $value['username'])->first();

                    if (empty($player)) {
                        continue;
                    }

                    $list[] = [
                        'player_id' => $player->id,
                        'parent_player_id' => $player->recommend_id ?? 0,
                        'player_uuid' => $player->uuid,
                        'platform_id' => $this->platform->id,
                        'game_code' => $value['enname'],
                        'department_id' => $player->department_id,
                        'bet' => $value['totalBet'],
                        'win' => $value['winAmount'],
                        'diff' => $value['winAmount'] - $value['totalBet'],
                        'order_no' => $value['betId'],
                        'original_data' => json_encode($value),
                        'platform_action_at' => date('Y-m-d H:i:s', strtotime($value['createTime']))
                    ];
                }
            }
        } catch (Exception $e) {
            $this->log->error('handleGameHistories 異常', [
                'error_message' => $e->getMessage(),
                'error_code' => $e->getCode(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);

            return [];
        }

        return $list;
    }

    /**
     * 取得區間內遊戲紀錄
     * @return array
     */
    public function getGameHistories()
    {
        $params = [
            'from' => Carbon::now()->format('Y-m-d H:i:s'),
            'to' => Carbon::now()->format('Y-m-d H:i:s'),
            'enname' => 'Aries',  // 遊戲代碼，選填
            'operateId' => $this->config['operateId'],  // 選填
            'username' => $this->player->uuid,  // 選填
        ];

        return self::doCurl('getGameHistories', $params, 'GET');
    }

    /**
     * 解密
     * @param $data
     * @return bool|int
     */
    public function decrypt($data)
    {
        $body = json_decode($data['body'], true);
        $header = $data['header'];

        if (empty($body['username']) || empty($header['x-wallet-timestamp']) || empty($header['x-wallet-request-id']) || empty($header['x-wallet-signature'])) {
            return $this->error = GWGameController::API_CODE_INVALID_PARAM;
        }

        $this->requestId = $header['x-wallet-request-id'];
        $string = $header['x-wallet-timestamp'] . "\n" . $header['x-wallet-request-id'] . "\n" . $data['body'];
        $signature = hash_hmac('sha256', $string, $this->config['key']);

        if (strpos($header['x-wallet-signature'], ',') !== false) {
            // 更換簽名字串時，新舊簽名會一併傳送，若簽名不在其中則驗證失敗
            $walletSignature = explode(',', $header['x-wallet-signature']);

            if (! in_array($signature, $walletSignature)) {
                return $this->error = GWGameController::API_CODE_DECRYPT_ERROR;
            }
        } else {
            if ($signature != $header['x-wallet-signature']) {
                return $this->error = GWGameController::API_CODE_DECRYPT_ERROR;
            }
        }

        $player = PlayerCacheService::getByUuid($body['username']);

        if (! $player) {
            return $this->error = GWGameController::API_CODE_PLAYER_NOT_EXIST;
        }

        $this->player = $player;

        return true;
    }

    /**
     * 取得玩家限紅配置
     * @return array
     */
    public function getLimitRedConfig()
    {
        $limitGroupConfig = $this->getLimitGroupConfig('gw_server');

        if (! $this->hasLimitGroupConfigData($limitGroupConfig)) {
            return null;
        }

        $configData = $limitGroupConfig->config_data;
        $limitConfig = [];

        if (isset($configData['min_bet_amount']) && $configData['min_bet_amount'] > 0) {
            $limitConfig['MinBetAmount'] = $configData['min_bet_amount'];
        }

        if (isset($configData['max_bet_amount']) && $configData['max_bet_amount'] > 0) {
            $limitConfig['MaxBetAmount'] = $configData['max_bet_amount'];
        }

        return empty($limitConfig) ? null : $limitConfig;
    }

    public function lobbyLogin()
    {
        // TODO: Implement lobbyLogin() method.
    }

    public function getPlayer()
    {
        // TODO: Implement getPlayer() method.
    }

    public function userLogout()
    {
        // TODO: Implement userLogout() method.
    }

    public function replay()
    {
        // TODO: Implement replay() method.
    }

    public function bet($data)
    {
        // TODO: Implement bet() method.
    }

    public function cancelBet($data)
    {
        // TODO: Implement cancelBet() method.
    }

    public function betResulet($data)
    {
        // TODO: Implement betResulet() method.
    }

    public function reBetResulet($data)
    {
        // TODO: Implement reBetResulet() method.
    }

    public function gift($data)
    {
        // TODO: Implement gift() method.
    }
}
