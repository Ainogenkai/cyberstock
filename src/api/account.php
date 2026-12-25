<?php
/**
 * 赛博多人股市 2.0 - 账户域 (注册登录 / 资产组合 / 签到救助 / 自动交易策略)
 *
 * 包含:
 *  - 认证接口: 注册/登录/注销/改密 (authDispatch)
 *  - 资产接口: 持仓/流水/签到/破产救助 (portfolioDispatch)
 *  - 自动交易策略引擎与接口 (autoDispatch; 由市场 tick 调用评估)
 */

require_once __DIR__ . '/core.php';
require_once __DIR__ . '/trading.php';

// ==============================================================================
// HTTP 入口: 认证 (旧网址 /api/auth.php → api.php 路由至此)
// ==============================================================================
function authDispatch(): void {
$action = $_GET['action'] ?? '';
$input = getJsonInput();

switch ($action) {
    case 'register':
        $username = trim($input['username'] ?? '');
        $password = trim($input['password'] ?? '');
        $inviteCode = trim($input['invite_code'] ?? '');

        if (!preg_match('/^[a-zA-Z0-9_\x{4e00}-\x{9fa5}]{2,20}$/u', $username)) {
            errorResponse('用户名需为2-20位中文字符、字母、数字或下划线');
        }
        if (strlen($password) < 6 || strlen($password) > 32) {
            errorResponse('密码长度需在6-32位之间');
        }
        if (empty($inviteCode)) {
            errorResponse('请输入群友内测邀请码');
        }

        $db = DB::getConnection();
        DB::beginTransaction();
        try {
            // 校验邀请码
            $stmtCode = $db->prepare('
                SELECT id, max_uses, used_count, is_active, expires_at 
                FROM invite_codes 
                WHERE code = :code FOR UPDATE
            ');
            $stmtCode->execute(['code' => $inviteCode]);
            $codeRow = $stmtCode->fetch();

            // 如果是系统默认邀请码且数据库中完全不存在，才自动兜底写入初始记录
            if (!$codeRow && $inviteCode === DEFAULT_INVITE_CODE) {
                $stmtIns = $db->prepare('
                    INSERT INTO invite_codes (code, max_uses, used_count, is_active, note) 
                    VALUES (:code, 1000, 0, TRUE, :note) 
                    ON CONFLICT (code) DO NOTHING
                ');
                $stmtIns->execute(['code' => DEFAULT_INVITE_CODE, 'note' => '默认内测邀请码']);
                $stmtCode->execute(['code' => $inviteCode]);
                $codeRow = $stmtCode->fetch();
            }

            // PostgreSQL 布尔字段在 PDO 中返回字符 't' 或 'f'，在 PHP 中直接 !'f' 会错误判定为 false (即误判为生效)！
            // 必须使用 filter_var 严格将 'f'/'t' 解析为真实布尔值：
            $codeActive = $codeRow ? filter_var($codeRow['is_active'], FILTER_VALIDATE_BOOLEAN) : false;

            if (!$codeRow || !$codeActive) {
                DB::rollBack();
                errorResponse('邀请码无效或已被禁用');
            }

            if ($codeRow['used_count'] >= $codeRow['max_uses']) {
                DB::rollBack();
                errorResponse('该邀请码已达到最大使用次数');
            }

            // 检查用户名冲突
            $stmtCheckUser = $db->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:u)');
            $stmtCheckUser->execute(['u' => $username]);
            if ($stmtCheckUser->fetch()) {
                DB::rollBack();
                errorResponse('该用户名已被注册，请更换');
            }

            // 创建用户
            $hash = password_hash($password, PASSWORD_BCRYPT);
            $initialFund = INITIAL_FUND;
            $stmtUser = $db->prepare('
                INSERT INTO users (username, password_hash, role, balance, locked_margin, initial_fund)
                VALUES (:u, :p, :role, :bal, 0, :init) RETURNING id
            ');
            $stmtUser->execute([
                'u' => $username,
                'p' => $hash,
                'role' => 'user',
                'bal' => $initialFund,
                'init' => $initialFund
            ]);
            $userId = $stmtUser->fetchColumn();

            // 邀请码使用次数 +1
            $stmtInc = $db->prepare('UPDATE invite_codes SET used_count = used_count + 1 WHERE id = :id');
            $stmtInc->execute(['id' => $codeRow['id']]);

            // 初始资金记账
            $stmtLedger = $db->prepare('
                INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, description)
                VALUES (:uid, :type, :amt, :bal_after, 0, :ref, :desc)
            ');
            $stmtLedger->execute([
                'uid' => $userId,
                'type' => 'INITIAL_DEPOSIT',
                'amt' => $initialFund,
                'bal_after' => $initialFund,
                'ref' => 'REGISTER',
                'desc' => '新玩家开户初始虚拟资金注入'
            ]);

            // 创建会话 Token
            $token = bin2hex(random_bytes(32));
            $expiresAt = date('Y-m-d H:i:s', time() + 86400 * 30);
            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

            $stmtSess = $db->prepare('
                INSERT INTO user_sessions (user_id, token, ip_address, user_agent, expires_at)
                VALUES (:uid, :tok, :ip, :ua, :exp)
            ');
            $stmtSess->execute([
                'uid' => $userId,
                'tok' => $token,
                'ip' => $ip,
                'ua' => $ua,
                'exp' => $expiresAt
            ]);

            DB::commit();

            setcookie('cyberstock_token', $token, [
                'expires' => time() + 86400 * 30,
                'path' => '/',
                'httponly' => true,
                'secure' => isHttpsRequest(),
                'samesite' => 'Lax'
            ]);

            jsonResponse([
                'token' => $token,
                'user' => [
                    'id' => (int)$userId,
                    'username' => $username,
                    'role' => 'user',
                    'balance' => (float)$initialFund,
                    'locked_margin' => 0.0,
                    'initial_fund' => (float)$initialFund
                ]
            ], '注册成功，欢迎加入赛博股市！');
        } catch (Exception $e) {
            DB::rollBack();
            error_log('Register error: ' . $e->getMessage());
            // 安全脱敏：原始数据库异常仅写入日志，不向前端泄露内部细节
            errorResponse('注册失败，请稍后重试或联系管理员', 500);
        }
        break;

    case 'login':
        $username = trim($input['username'] ?? '');
        $password = trim($input['password'] ?? '');

        if (empty($username) || empty($password)) {
            errorResponse('请输入用户名和密码');
        }

        $db = DB::getConnection();

        // 暴力破解防护: 同一用户名+IP 在 10 分钟内失败达 8 次则临时锁定
        $loginIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmtFail = $db->prepare('
            SELECT COUNT(*) FROM login_failures
            WHERE username = :u AND ip_address = :ip AND failed_at >= CURRENT_TIMESTAMP - INTERVAL \'10 minutes\'
        ');
        $stmtFail->execute(['u' => strtolower($username), 'ip' => $loginIp]);
        if ((int)$stmtFail->fetchColumn() >= 8) {
            errorResponse('登录尝试过于频繁，账户已临时锁定 10 分钟，请稍后再试', 429);
        }

        $stmt = $db->prepare('
            SELECT id, username, password_hash, role, balance, locked_margin, initial_fund, status 
            FROM users 
            WHERE LOWER(username) = LOWER(:u)
        ');
        $stmt->execute(['u' => $username]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            // 记录失败尝试并顺带清理 1 天前的过期记录
            try {
                $stmtInsFail = $db->prepare('INSERT INTO login_failures (username, ip_address) VALUES (:u, :ip)');
                $stmtInsFail->execute(['u' => strtolower($username), 'ip' => $loginIp]);
                $db->exec("DELETE FROM login_failures WHERE failed_at < CURRENT_TIMESTAMP - INTERVAL '1 day'");
            } catch (Exception $logEx) {
                error_log('Login failure log error: ' . $logEx->getMessage());
            }
            errorResponse('用户名或密码错误');
        }

        if ($user['status'] === 'banned') {
            errorResponse('该账户已被管理员封禁，无法登录');
        }

        // 登录成功: 清空该用户的失败计数
        try {
            $stmtClrFail = $db->prepare('DELETE FROM login_failures WHERE username = :u');
            $stmtClrFail->execute(['u' => strtolower($username)]);
        } catch (Exception $clrEx) {
            error_log('Login failure clear error: ' . $clrEx->getMessage());
        }

        // 生成新 Token
        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + 86400 * 30);
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

        $stmtSess = $db->prepare('
            INSERT INTO user_sessions (user_id, token, ip_address, user_agent, expires_at)
            VALUES (:uid, :tok, :ip, :ua, :exp)
        ');
        $stmtSess->execute([
            'uid' => $user['id'],
            'tok' => $token,
            'ip' => $ip,
            'ua' => $ua,
            'exp' => $expiresAt
        ]);

        setcookie('cyberstock_token', $token, [
            'expires' => time() + 86400 * 30,
            'path' => '/',
            'httponly' => true,
            'secure' => isHttpsRequest(),
            'samesite' => 'Lax'
        ]);

        jsonResponse([
            'token' => $token,
            'user' => [
                'id' => (int)$user['id'],
                'username' => $user['username'],
                'role' => $user['role'],
                'balance' => (float)$user['balance'],
                'locked_margin' => (float)$user['locked_margin'],
                'initial_fund' => (float)$user['initial_fund']
            ]
        ], '登录成功');
        break;

    case 'logout':
        $token = getBearerToken();
        if ($token) {
            $db = DB::getConnection();
            $stmt = $db->prepare('DELETE FROM user_sessions WHERE token = :tok');
            $stmt->execute(['tok' => $token]);
        }
        setcookie('cyberstock_token', '', ['expires' => time() - 3600, 'path' => '/']);
        jsonResponse(null, '已安全退出登录');
        break;

    case 'me':
        $user = requireAuth();
        jsonResponse([
            'user' => [
                'id' => (int)$user['id'],
                'username' => $user['username'],
                'role' => $user['role'],
                'balance' => (float)$user['balance'],
                'locked_margin' => (float)$user['locked_margin'],
                'initial_fund' => (float)$user['initial_fund'],
                'created_date' => $user['created_date'] ?? date('Y-m-d')
            ]
        ]);
        break;

    case 'delete_account':
        $user = requireAuth();
        $password = trim($input['password'] ?? '');

        if (empty($password)) {
            errorResponse('请输入密码以确认注销账户');
        }

        $db = DB::getConnection();

        // 校验密码
        $stmtP = $db->prepare('SELECT password_hash FROM users WHERE id = :id');
        $stmtP->execute(['id' => $user['id']]);
        $hash = $stmtP->fetchColumn();

        if (!password_verify($password, $hash)) {
            errorResponse('密码不正确，无法注销账户');
        }

        // 检查是否尚有持仓
        $stmtPos = $db->prepare('SELECT COUNT(*) FROM positions WHERE user_id = :uid AND quantity > 0');
        $stmtPos->execute(['uid' => $user['id']]);
        if ((int)$stmtPos->fetchColumn() > 0) {
            errorResponse('账户中尚有多头持仓或空单，请先在持仓/交易页清仓平仓后再注销账户');
        }

        if ($user['role'] === 'admin') {
            errorResponse('管理员账号禁止注销');
        }

        DB::beginTransaction();
        try {
            // 资金清算: 注销会把该账户现金(余额+锁定保证金)带离系统, 属"外部流出"。
            // 记录一条挂账在系统账户名下的清算台账, 使现金守恒等式在注销后依然成立:
            //   流出冲销额 = 该用户初始资金 + 管理员调整 + 签到注入 + 破产救助注入 - 带离现金
            // 注意: daily_checkins / bankruptcy_bailouts 随用户级联删除, 其注入额必须在此冲销,
            // 否则"钱只进不出"的守恒等式会永久偏正 (漂移 = 签到额 + 救助额) 并触发市场自动冻结。
            $stmtSnap = $db->prepare('SELECT COALESCE(balance,0) AS b, COALESCE(locked_margin,0) AS lm, COALESCE(initial_fund,0) AS f FROM users WHERE id = :id');
            $stmtSnap->execute(['id' => $user['id']]);
            $snap = $stmtSnap->fetch() ?: ['b' => 0, 'lm' => 0, 'f' => 0];
            $stmtAdj = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM account_ledger WHERE user_id = :id AND change_type IN ('ADMIN_ADJUST','ACCOUNT_DELETION')");
            $stmtAdj->execute(['id' => $user['id']]);
            $userAdj = (float)$stmtAdj->fetchColumn();
            $stmtGift = $db->prepare("SELECT
                COALESCE((SELECT SUM(reward_amount) FROM daily_checkins WHERE user_id = :uid), 0)
              + COALESCE((SELECT SUM(bailout_amount) FROM bankruptcy_bailouts WHERE user_id = :uid), 0)");
            $stmtGift->execute(['uid' => $user['id']]);
            $userGift = (float)$stmtGift->fetchColumn();
            // NewAPI 额度兑换流出: 兑换时已把虚拟资金换成了外部额度, 其 QUOTA_EXCHANGE 台账随用户级联删除,
            // 因此注销清算额必须同步冲销该用户历次兑换额 (负值), 避免"已换走的钱"被重复计入应计侧。
            $stmtQuota = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM account_ledger WHERE user_id = :uid AND change_type = 'QUOTA_EXCHANGE'");
            $stmtQuota->execute(['uid' => $user['id']]);
            $userQuota = (float)$stmtQuota->fetchColumn();
            $cashOut = round((float)$snap['b'] + (float)$snap['lm'], 2);
            $writeoff = round((float)$snap['f'] + $userAdj + $userGift + $userQuota - $cashOut, 2);

            $sysId = (int)$db->query("SELECT id FROM users WHERE role = 'system' ORDER BY id LIMIT 1")->fetchColumn();
            if ($sysId > 0) {
                $db->prepare("
                    INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, description)
                    VALUES (:sid, 'ACCOUNT_DELETION', :amt, 0, 0, 'SYSTEM', :desc)
                ")->execute([
                    'sid' => $sysId,
                    'amt' => $writeoff,
                    'desc' => sprintf('账户注销资金清算: %s 带离现金 ¥%s (初始资金 ¥%s, 管理员调整 ¥%s, 签到/救助注入 ¥%s, 额度兑换流出 ¥%s)',
                        $user['username'], number_format($cashOut, 2), number_format((float)$snap['f'], 2), number_format($userAdj, 2), number_format($userGift, 2), number_format($userQuota, 2)),
                ]);
            }

            $stmtDel = $db->prepare('DELETE FROM users WHERE id = :id');
            $stmtDel->execute(['id' => $user['id']]);
            DB::commit();

            setcookie('cyberstock_token', '', ['expires' => time() - 3600, 'path' => '/']);
            jsonResponse(null, '账户已安全注销，所有数据已清除');
        } catch (Exception $e) {
            DB::rollBack();
            error_log('Delete account error: ' . $e->getMessage());
            errorResponse('注销账户失败，请稍后重试', 500);
        }
        break;

    case 'change_password':
        $user = requireAuth();
        $oldPass = trim($input['old_password'] ?? '');
        $newPass = trim($input['new_password'] ?? '');

        if (strlen($newPass) < 6 || strlen($newPass) > 32) {
            errorResponse('新密码长度需在6-32位之间');
        }

        $db = DB::getConnection();
        $stmt = $db->prepare('SELECT password_hash FROM users WHERE id = :id');
        $stmt->execute(['id' => $user['id']]);
        $currHash = $stmt->fetchColumn();

        if (!password_verify($oldPass, $currHash)) {
            errorResponse('当前密码不正确');
        }

        $newHash = password_hash($newPass, PASSWORD_BCRYPT);
        $stmtUp = $db->prepare('UPDATE users SET password_hash = :p, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        $stmtUp->execute(['p' => $newHash, 'id' => $user['id']]);

        // 安全加固：使该账号所有其他会话失效 (保留当前会话，避免改密后自己被登出)
        $curToken = getBearerToken();
        if ($curToken) {
            $stmtDelSess = $db->prepare('DELETE FROM user_sessions WHERE user_id = :id AND token <> :cur');
            $stmtDelSess->execute(['id' => $user['id'], 'cur' => $curToken]);
        } else {
            $stmtDelSess = $db->prepare('DELETE FROM user_sessions WHERE user_id = :id');
            $stmtDelSess->execute(['id' => $user['id']]);
        }

        jsonResponse(null, '密码修改成功，其他设备已自动退出登录');
        break;

    default:
        errorResponse('未知的认证操作: ' . htmlspecialchars($action), 404);
        break;
}
}


// ==============================================================================
// HTTP 入口: 资产组合 (旧网址 /api/portfolio.php → api.php 路由至此)
// ==============================================================================
// ==============================================================================
// 2.1 NewAPI 网关客户端 (仅服务端调用; 令牌来自环境变量, 不落日志不外泄)
// ==============================================================================
function newapiParseResponse(string $raw, int $http): array {
    $json = json_decode($raw, true);
    if (!is_array($json)) {
        error_log('[newapi] invalid response: HTTP ' . $http);
        return ['ok' => false, 'http' => $http, 'json' => null, 'error' => '网关响应异常'];
    }
    $ok = ($http >= 200 && $http < 300) && (($json['success'] ?? false) === true);
    return [
        'ok'    => $ok,
        'http'  => $http,
        'json'  => $json,
        'error' => $ok ? '' : (string)($json['message'] ?? ('HTTP ' . $http)),
    ];
}

function newapiRequest(string $method, string $path, ?array $body = null): array {
    if (NEWAPI_BASE_URL === '' || NEWAPI_EXCHANGE_TOKEN === '') {
        return ['ok' => false, 'http' => 0, 'json' => null, 'error' => '未配置'];
    }
    $upper = strtoupper($method);
    $payload = ($upper === 'POST') ? json_encode($body ?? [], JSON_UNESCAPED_UNICODE) : null;

    // 无 curl 扩展的便携运行环境 (如本地预览) 降级为 PHP streams; 生产镜像走 curl
    if (!function_exists('curl_init')) {
        if (!ini_get('allow_url_fopen')) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'error' => 'HTTP 客户端不可用'];
        }
        $headerLines = [
            'Authorization: Bearer ' . NEWAPI_EXCHANGE_TOKEN,
            'Accept: application/json',
        ];
        if ($payload !== null) {
            $headerLines[] = 'Content-Type: application/json';
        }
        $httpOpts = [
            'method'        => $upper,
            'timeout'       => QUOTA_HTTP_TIMEOUT,
            'ignore_errors' => true,
            'header'        => implode("\r\n", $headerLines) . "\r\n",
        ];
        if ($payload !== null) {
            $httpOpts['content'] = $payload;
        }
        $ctx = stream_context_create(['http' => $httpOpts]);
        $raw = @file_get_contents(NEWAPI_BASE_URL . $path, false, $ctx);
        $http = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})/', $http_response_header[0], $m)) {
            $http = (int)$m[1];
        }
        if ($raw === false) {
            error_log('[newapi] stream request failed');
            return ['ok' => false, 'http' => 0, 'json' => null, 'error' => '网关连接失败'];
        }
        return newapiParseResponse($raw, $http);
    }

    $ch = curl_init(NEWAPI_BASE_URL . $path);
    $headers = [
        'Authorization: Bearer ' . NEWAPI_EXCHANGE_TOKEN,
        'Accept: application/json',
    ];
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => QUOTA_HTTP_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER     => $headers,
    ];
    if ($upper === 'POST') {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $payload;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $errno !== 0) {
        error_log('[newapi] request failed: ' . $err);
        return ['ok' => false, 'http' => $http, 'json' => null, 'error' => '网关连接失败'];
    }
    return newapiParseResponse($raw, $http);
}

function portfolioDispatch(): void {
$user = requireAuth();
$db = DB::getConnection();
$action = $_GET['action'] ?? 'overview';

switch ($action) {
    case 'overview':
        // 1. 获取用户账户最新资金
        $stmtU = $db->prepare('SELECT id, balance, locked_margin, initial_fund, newapi_username, newapi_user_id, bailout_debt FROM users WHERE id = :id');
        $stmtU->execute(['id' => $user['id']]);
        $uRow = $stmtU->fetch();

        $balance = (float)$uRow['balance'];
        $lockedMargin = (float)$uRow['locked_margin'];
        $initialFund = (float)$uRow['initial_fund'];
        $bailoutDebt = (float)($uRow['bailout_debt'] ?? 0);

        // 本月破产救助领取次数 (自然月边界按北京时间)
        $stmtBailMonth = $db->prepare("
            SELECT COUNT(*) FROM bankruptcy_bailouts
            WHERE user_id = :uid
              AND created_at AT TIME ZONE 'Asia/Shanghai' >= date_trunc('month', CURRENT_TIMESTAMP AT TIME ZONE 'Asia/Shanghai')
        ");
        $stmtBailMonth->execute(['uid' => $user['id']]);
        $bailoutCountMonth = (int)$stmtBailMonth->fetchColumn();

        // 2. 获取多头持仓及现价市值
        $stmtLong = $db->prepare('
            SELECT p.id, p.stock_code, s.name AS stock_name, s.industry, s.current_price,
                   p.quantity, p.available_quantity, p.avg_cost,
                   ROUND((p.quantity * s.current_price), 2) AS market_value,
                   ROUND(((s.current_price - p.avg_cost) * p.quantity), 2) AS floating_pnl,
                   ROUND(((s.current_price - p.avg_cost) / GREATEST(0.0001, p.avg_cost) * 100.0), 2) AS floating_pnl_percent
            FROM positions p
            JOIN stocks s ON p.stock_code = s.code
            WHERE p.user_id = :uid AND p.position_type = \'LONG\' AND p.quantity > 0
            ORDER BY market_value DESC
        ');
        $stmtLong->execute(['uid' => $user['id']]);
        $longPositions = $stmtLong->fetchAll();

        $longMarketValue = 0.0;
        $longFloatingPnl = 0.0;
        foreach ($longPositions as &$lp) {
            $lp['current_price'] = (float)$lp['current_price'];
            $lp['avg_cost'] = (float)$lp['avg_cost'];
            $lp['quantity'] = (int)$lp['quantity'];
            $lp['available_quantity'] = (int)$lp['available_quantity'];
            $lp['market_value'] = (float)$lp['market_value'];
            $lp['floating_pnl'] = (float)$lp['floating_pnl'];
            $lp['floating_pnl_percent'] = (float)$lp['floating_pnl_percent'];
            $longMarketValue += $lp['market_value'];
            $longFloatingPnl += $lp['floating_pnl'];
        }

        // 3. 获取空头持仓及保证金净值
        $stmtShort = $db->prepare('
            SELECT p.id, p.stock_code, s.name AS stock_name, s.industry, s.current_price,
                   p.quantity, p.avg_cost, p.locked_margin,
                   ROUND(((p.avg_cost - s.current_price) * p.quantity), 2) AS floating_pnl,
                   ROUND(((p.avg_cost - s.current_price) / GREATEST(0.0001, p.avg_cost) * 100.0), 2) AS floating_pnl_percent,
                   ROUND(((p.locked_margin + (p.avg_cost - s.current_price) * p.quantity) / GREATEST(0.01, (s.current_price * p.quantity)) * 100.0), 2) AS margin_ratio_percent,
                   ROUND((p.avg_cost + (p.locked_margin / GREATEST(1, p.quantity)) * (1.0 - ' . MAINTENANCE_MARGIN_RATE . ')), 2) AS est_liquidation_price
            FROM positions p
            JOIN stocks s ON p.stock_code = s.code
            WHERE p.user_id = :uid AND p.position_type = \'SHORT\' AND p.quantity > 0
            ORDER BY p.updated_at DESC
        ');
        $stmtShort->execute(['uid' => $user['id']]);
        $shortPositions = $stmtShort->fetchAll();

        $shortFloatingPnl = 0.0;
        foreach ($shortPositions as &$sp) {
            $sp['current_price'] = (float)$sp['current_price'];
            $sp['avg_cost'] = (float)$sp['avg_cost'];
            $sp['quantity'] = (int)$sp['quantity'];
            $sp['locked_margin'] = (float)$sp['locked_margin'];
            $sp['floating_pnl'] = (float)$sp['floating_pnl'];
            $sp['floating_pnl_percent'] = (float)$sp['floating_pnl_percent'];
            $sp['margin_ratio_percent'] = (float)$sp['margin_ratio_percent'];
            $sp['est_liquidation_price'] = (float)$sp['est_liquidation_price'];
            $shortFloatingPnl += $sp['floating_pnl'];
        }

        // 4. 计算总资产与总收益率
        // 总资产 = 可用现金 + 锁定保证金 + 多头市值 + 空头浮盈
        $totalAssets = round($balance + $lockedMargin + $longMarketValue + $shortFloatingPnl, 2);
        $totalFloatingPnl = round($longFloatingPnl + $shortFloatingPnl, 2);
        $totalReturn = round($totalAssets - $initialFund, 2);
        $totalReturnPercent = round(($totalReturn / max(1.0, $initialFund)) * 100.0, 2);

        // 5. 统计用户累计成就与交易数据 (供前端个人主页与成就系统评估)
        $stmtTrAll = $db->prepare('
            SELECT t.direction, t.pnl, t.amount, t.fee, t.stock_code, s.industry,
                   TO_CHAR(t.created_at, \'YYYY-MM-DD\') AS trade_date
            FROM trades t
            JOIN stocks s ON t.stock_code = s.code
            WHERE t.user_id = :uid
            ORDER BY t.created_at ASC
        ');
        $stmtTrAll->execute(['uid' => $user['id']]);
        $allTrades = $stmtTrAll->fetchAll();

        $tradeCount = count($allTrades);
        $totalProfit = 0.0;
        $totalLoss = 0.0;
        $totalFees = 0.0;
        $largeTrades = 0;
        $holdMaotai = false;
        $sectorsTraded = [];
        $dayTradeMap = [];
        $currStreak = 0;
        $maxStreak = 0;
        $doubleBaggers = 0;

        foreach ($allTrades as $tr) {
            $pnl = (float)$tr['pnl'];
            $amt = (float)$tr['amount'];
            $fee = (float)$tr['fee'];
            $totalFees += $fee;

            if ($amt >= 100000.0) {
                $largeTrades++;
            }
            if ($tr['stock_code'] === '600519') {
                $holdMaotai = true;
            }
            if (!empty($tr['industry'])) {
                $sectorsTraded[$tr['industry']] = true;
            }

            $dtKey = $tr['trade_date'] . '_' . $tr['stock_code'];
            $dayTradeMap[$dtKey] = ($dayTradeMap[$dtKey] ?? 0) + 1;

            if ($pnl > 0) {
                $totalProfit += $pnl;
                $currStreak++;
                if ($currStreak > $maxStreak) $maxStreak = $currStreak;
            } elseif ($pnl < 0) {
                $totalLoss += abs($pnl);
                $currStreak = 0;
            }
        }

        foreach ($longPositions as $lp) {
            if ($lp['stock_code'] === '600519') {
                $holdMaotai = true;
            }
            if (!empty($lp['floating_pnl_percent']) && (float)$lp['floating_pnl_percent'] >= 100.0) {
                $doubleBaggers++;
            }
        }

        $dayTradesCount = 0;
        foreach ($dayTradeMap as $cnt) {
            if ($cnt >= 2) $dayTradesCount++;
        }

        $stats = [
            'tradeCount' => $tradeCount,
            'totalProfit' => round($totalProfit, 2),
            'totalLoss' => round($totalLoss, 2),
            'netProfit' => round($totalProfit - $totalLoss, 2),
            'maxHoldings' => count($longPositions),
            'maxReturn' => $totalReturnPercent / 100.0,
            'profitStreak' => $maxStreak,
            'sectorsTraded' => count($sectorsTraded),
            'largeTrades' => $largeTrades,
            'holdMaotai' => $holdMaotai,
            'dayTrades' => $dayTradesCount,
            'doubleBaggers' => $doubleBaggers,
            'totalFees' => round($totalFees, 2)
        ];

        jsonResponse([
            'summary' => [
                'total_assets' => $totalAssets,
                'available_cash' => $balance,
                'locked_margin' => $lockedMargin,
                'long_market_value' => round($longMarketValue, 2),
                'total_floating_pnl' => $totalFloatingPnl,
                'total_return' => $totalReturn,
                'total_return_percent' => $totalReturnPercent,
                'initial_fund' => $initialFund,
                'daily_reward' => DAILY_CHECKIN_REWARD,
                'has_checked_in_today' => (bool)($db->query("SELECT 1 FROM daily_checkins WHERE user_id = " . (int)$user['id'] . " AND checkin_date = CURRENT_DATE")->fetchColumn()),
                'can_claim_bailout' => ($totalAssets < BANKRUPTCY_THRESHOLD) && ($bailoutCountMonth < BAILOUT_MONTHLY_LIMIT),
                'bailout_low_assets' => ($totalAssets < BANKRUPTCY_THRESHOLD),
                'bailout_used_this_month' => (bool)($bailoutCountMonth >= BAILOUT_MONTHLY_LIMIT),
                'bailout_monthly_limit' => BAILOUT_MONTHLY_LIMIT,
                'bailout_debt' => round($bailoutDebt, 2),
                'bankruptcy_threshold' => BANKRUPTCY_THRESHOLD,
                'bailout_amount' => BANKRUPTCY_BAILOUT_AMOUNT,
                // NewAPI 额度兑换
                'newapi_configured' => (NEWAPI_BASE_URL !== '' && NEWAPI_EXCHANGE_TOKEN !== ''),
                'newapi_username' => $uRow['newapi_username'] ?? null,
                'newapi_bound' => !empty($uRow['newapi_user_id']),
                'quota_cny_per_usd' => QUOTA_CNY_PER_USD,
                'quota_points_per_usd' => QUOTA_POINTS_PER_USD,
                'quota_exchange_min_cny' => QUOTA_EXCHANGE_MIN_CNY
            ],
            'long_positions' => $longPositions,
            'short_positions' => $shortPositions,
            'stats' => $stats
        ]);
        break;

    case 'trades':
        $limit = max(5, min(100, (int)($_GET['limit'] ?? 50)));
        $stmt = $db->prepare('
            SELECT t.id, t.stock_code, s.name AS stock_name, t.direction, t.price, t.quantity, t.amount, t.fee, t.pnl,
                   TO_CHAR(t.created_at, \'YYYY-MM-DD HH24:MI:SS\') AS trade_time
            FROM trades t
            JOIN stocks s ON t.stock_code = s.code
            WHERE t.user_id = :uid
            ORDER BY t.created_at DESC
            LIMIT :limit
        ');
        $stmt->bindValue(':uid', $user['id'], PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $trades = $stmt->fetchAll();

        jsonResponse([
            'trades' => array_map(function($t) {
                return [
                    'id' => (int)$t['id'],
                    'stock_code' => $t['stock_code'],
                    'stock_name' => $t['stock_name'],
                    'direction' => $t['direction'],
                    'price' => (float)$t['price'],
                    'quantity' => (int)$t['quantity'],
                    'amount' => (float)$t['amount'],
                    'fee' => (float)$t['fee'],
                    'pnl' => (float)$t['pnl'],
                    'time' => $t['trade_time']
                ];
            }, $trades)
        ]);
        break;

    case 'ledger':
        $limit = max(5, min(100, (int)($_GET['limit'] ?? 50)));
        $stmt = $db->prepare('
            SELECT id, change_type, amount, balance_after, locked_margin_after, description,
                   TO_CHAR(created_at, \'YYYY-MM-DD HH24:MI:SS\') AS log_time
            FROM account_ledger
            WHERE user_id = :uid
            ORDER BY created_at DESC
            LIMIT :limit
        ');
        $stmt->bindValue(':uid', $user['id'], PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $ledger = $stmt->fetchAll();

        jsonResponse([
            'ledger' => array_map(function($l) {
                return [
                    'id' => (int)$l['id'],
                    'change_type' => $l['change_type'],
                    'amount' => (float)$l['amount'],
                    'balance_after' => (float)$l['balance_after'],
                    'locked_margin_after' => (float)$l['locked_margin_after'],
                    'description' => $l['description'],
                    'time' => $l['log_time']
                ];
            }, $ledger)
        ]);
        break;

    case 'checkin':
        // 每日签到扶持金
        DB::beginTransaction();
        try {
            $stmtCheck = $db->prepare('SELECT id FROM daily_checkins WHERE user_id = :uid AND checkin_date = CURRENT_DATE FOR UPDATE');
            $stmtCheck->execute(['uid' => $user['id']]);
            if ($stmtCheck->fetch()) {
                DB::rollBack();
                errorResponse('您今天已经完成签到，请明天再来领取扶持金！', 400, ['has_checked_in' => true]);
            }

            // 写入签到记录
            $stmtIns = $db->prepare('INSERT INTO daily_checkins (user_id, checkin_date, reward_amount) VALUES (:uid, CURRENT_DATE, :amt)');
            $stmtIns->execute(['uid' => $user['id'], 'amt' => DAILY_CHECKIN_REWARD]);

            // 发放扶持金入账
            $stmtU = $db->prepare('SELECT balance, locked_margin FROM users WHERE id = :id FOR UPDATE');
            $stmtU->execute(['id' => $user['id']]);
            $uRow = $stmtU->fetch();
            $newBal = round((float)$uRow['balance'] + DAILY_CHECKIN_REWARD, 4);

            $stmtUp = $db->prepare('UPDATE users SET balance = :b, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
            $stmtUp->execute(['b' => $newBal, 'id' => $user['id']]);

            // 写入账目流水
            $stmtL = $db->prepare('
                INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, ref_id, description)
                VALUES (:uid, \'DAILY_CHECKIN\', :amt, :bal, :lm, \'SYSTEM\', \'CHECKIN\', :desc)
            ');
            $stmtL->execute([
                'uid' => $user['id'],
                'amt' => DAILY_CHECKIN_REWARD,
                'bal' => $newBal,
                'lm' => (float)$uRow['locked_margin'],
                'desc' => sprintf('每日签到打卡奖励金 ¥%s 到账', number_format(DAILY_CHECKIN_REWARD, 2))
            ]);

            DB::commit();
            jsonResponse([
                'reward_amount' => DAILY_CHECKIN_REWARD,
                'balance' => $newBal,
                'has_checked_in_today' => true
            ], sprintf('签到成功！已发放每日扶持金 ¥%s 元到您的可用现金账户。', number_format(DAILY_CHECKIN_REWARD, 2)));
        } catch (Exception $e) {
            DB::rollBack();
            errorResponse('签到失败，请稍后重试或联系管理员', 500);
        }
        break;

    case 'bailout':
        // 破产重组低保救济金
        DB::beginTransaction();
        try {
            // 计算用户当前真实总资产
            $stmtU = $db->prepare('SELECT balance, locked_margin FROM users WHERE id = :id FOR UPDATE');
            $stmtU->execute(['id' => $user['id']]);
            $uRow = $stmtU->fetch();
            $curBal = (float)$uRow['balance'];
            $curLock = (float)$uRow['locked_margin'];

            // 计算多头市值
            $stmtLong = $db->prepare('
                SELECT COALESCE(SUM(p.quantity * s.current_price), 0)
                FROM positions p
                JOIN stocks s ON p.stock_code = s.code
                WHERE p.user_id = :uid AND p.position_type = \'LONG\' AND p.quantity > 0
            ');
            $stmtLong->execute(['uid' => $user['id']]);
            $longVal = (float)$stmtLong->fetchColumn();

            // 计算空头浮盈
            $stmtShort = $db->prepare('
                SELECT COALESCE(SUM((p.avg_cost - s.current_price) * p.quantity), 0)
                FROM positions p
                JOIN stocks s ON p.stock_code = s.code
                WHERE p.user_id = :uid AND p.position_type = \'SHORT\' AND p.quantity > 0
            ');
            $stmtShort->execute(['uid' => $user['id']]);
            $shortPnl = (float)$stmtShort->fetchColumn();

            $realTotalAssets = round($curBal + $curLock + $longVal + $shortPnl, 2);

            // 自然月限领 (按北京时间): 当月已达上限则拒绝
            $stmtMonth = $db->prepare("
                SELECT COUNT(*) FROM bankruptcy_bailouts
                WHERE user_id = :uid
                  AND created_at AT TIME ZONE 'Asia/Shanghai' >= date_trunc('month', CURRENT_TIMESTAMP AT TIME ZONE 'Asia/Shanghai')
            ");
            $stmtMonth->execute(['uid' => $user['id']]);
            if ((int)$stmtMonth->fetchColumn() >= BAILOUT_MONTHLY_LIMIT) {
                DB::rollBack();
                errorResponse(sprintf('本月破产救助领取次数已达上限（每自然月 %d 次），请下月再申请', BAILOUT_MONTHLY_LIMIT), 400,
                    ['bailout_used_this_month' => true]);
            }

            if ($realTotalAssets >= BANKRUPTCY_THRESHOLD) {
                DB::rollBack();
                errorResponse(sprintf('当前总资产为 ¥%s，未跌破破产阈值 ¥%s，暂不可申请破产救济！',
                    number_format($realTotalAssets, 2), number_format(BANKRUPTCY_THRESHOLD, 2)), 400);
            }

            // 发放破产救济金 + 记一笔等额救助欠款 (余额 ≥ 触发线时由市场引擎自动扣还, 保留生活底线)
            $newBal = round($curBal + BANKRUPTCY_BAILOUT_AMOUNT, 4);
            $stmtUp = $db->prepare('UPDATE users SET balance = :b, bailout_debt = bailout_debt + :d, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
            $stmtUp->execute(['b' => $newBal, 'd' => BANKRUPTCY_BAILOUT_AMOUNT, 'id' => $user['id']]);
            $newDebt = round((float)$db->query('SELECT bailout_debt FROM users WHERE id = ' . (int)$user['id'])->fetchColumn(), 2);

            // 写入救济记录
            $stmtIns = $db->prepare('INSERT INTO bankruptcy_bailouts (user_id, bailout_amount, total_assets_before) VALUES (:uid, :amt, :before)');
            $stmtIns->execute(['uid' => $user['id'], 'amt' => BANKRUPTCY_BAILOUT_AMOUNT, 'before' => $realTotalAssets]);

            // 写入账目流水
            $stmtL = $db->prepare('
                INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, ref_id, description)
                VALUES (:uid, \'BANKRUPTCY_BAILOUT\', :amt, :bal, :lm, \'SYSTEM\', \'BAILOUT\', :desc)
            ');
            $stmtL->execute([
                'uid' => $user['id'],
                'amt' => BANKRUPTCY_BAILOUT_AMOUNT,
                'bal' => $newBal,
                'lm' => $curLock,
                'desc' => sprintf('破产重组低保金 ¥%s 到账 (申请前总资产: ¥%s)', number_format(BANKRUPTCY_BAILOUT_AMOUNT, 2), number_format($realTotalAssets, 2))
            ]);

            // 全服广播破产再起快讯
            $newsTitle = '【破产救助】热血群友浴火重组！';
            $newsContent = sprintf('玩家 [%s] 在激烈角逐中总资产跌至 ¥%s，经赛博救助委员会审核通过，已领走 ¥%s 紧急重组救济金重返股市！',
                $user['username'], number_format($realTotalAssets, 2), number_format(BANKRUPTCY_BAILOUT_AMOUNT, 2));
            
            $stmtEv = $db->prepare("
                INSERT INTO market_events (title, content, category, source_type, impact_factor, duration_sec, is_active, expires_at)
                VALUES (:t, :c, 'RANDOM_MACRO', 'SYSTEM_SIM', 0.01, 300, TRUE, CURRENT_TIMESTAMP + INTERVAL '5 minutes')
            ");
            $stmtEv->execute(['t' => $newsTitle, 'c' => $newsContent]);

            DB::commit();
            jsonResponse([
                'bailout_amount' => BANKRUPTCY_BAILOUT_AMOUNT,
                'balance' => $newBal,
                'bailout_debt' => $newDebt,
                'total_assets' => round($realTotalAssets + BANKRUPTCY_BAILOUT_AMOUNT, 2)
            ], sprintf('破产重组救济金申请成功！已发放 ¥%s 元到您的可用现金账户（记为救助欠款，余额达到 ¥%s 时将自动扣还至 ¥%s）。每自然月限领 %d 次。',
                number_format(BANKRUPTCY_BAILOUT_AMOUNT, 2), number_format(BAILOUT_REPAY_TRIGGER, 0), number_format(BAILOUT_REPAY_FLOOR, 0), BAILOUT_MONTHLY_LIMIT));
        } catch (Exception $e) {
            DB::rollBack();
            errorResponse('破产救助申请失败，请稍后重试或联系管理员', 500);
        }
        break;

    case 'newapi_bind':
        // 绑定 NewAPI 账号: 调网关检索接口验证用户名存在 (精确匹配), 通过后保存用户名与数字 ID
        $input = getJsonInput();
        $newapiName = trim((string)($input['newapi_username'] ?? ''));
        if ($newapiName === '' || mb_strlen($newapiName) > 50 || preg_match('/[\x00-\x1F\x7F]/', $newapiName)) {
            errorResponse('请输入有效的 NewAPI 用户名', 400);
        }
        if (NEWAPI_BASE_URL === '' || NEWAPI_EXCHANGE_TOKEN === '') {
            errorResponse('额度兑换服务尚未配置，暂不可绑定', 503);
        }
        $res = newapiRequest('GET', '/api/user/search?keyword=' . rawurlencode($newapiName));
        if (!$res['ok']) {
            errorResponse('NewAPI 服务暂时不可用，请稍后重试', 502);
        }
        $items = $res['json']['data']['items'] ?? [];
        $match = null;
        foreach ($items as $it) {
            // 检索接口为模糊匹配, 必须按 username 精确比对, 防止误绑定他人账号
            if (isset($it['username']) && (string)$it['username'] === $newapiName) {
                $match = $it;
                break;
            }
        }
        if (!$match || empty($match['id'])) {
            errorResponse('未找到该 NewAPI 用户，请确认用户名正确', 404);
        }
        $db->prepare('UPDATE users SET newapi_username = :n, newapi_user_id = :i, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
           ->execute(['n' => $newapiName, 'i' => (int)$match['id'], 'id' => $user['id']]);
        jsonResponse([
            'newapi_username' => $newapiName,
            'newapi_bound'    => true,
        ], 'NewAPI 账号绑定成功');
        break;

    case 'newapi_unbind':
        $db->prepare('UPDATE users SET newapi_username = NULL, newapi_user_id = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
           ->execute(['id' => $user['id']]);
        jsonResponse(['newapi_username' => null, 'newapi_bound' => false], '已解除 NewAPI 账号绑定');
        break;

    case 'quota_history':
        $stmtH = $db->prepare("
            SELECT id, client_req_id, amount_cny, usd_amount, quota_points, newapi_username, status,
                   TO_CHAR(created_at AT TIME ZONE 'Asia/Shanghai', 'YYYY-MM-DD HH24:MI:SS') AS log_time
            FROM quota_exchanges
            WHERE user_id = :uid
            ORDER BY created_at DESC
            LIMIT 30
        ");
        $stmtH->execute(['uid' => $user['id']]);
        $rows = $stmtH->fetchAll();
        jsonResponse([
            'history' => array_map(function ($r) {
                return [
                    'id'             => (int)$r['id'],
                    'amount_cny'     => (float)$r['amount_cny'],
                    'usd_amount'     => (float)$r['usd_amount'],
                    'quota_points'   => (int)$r['quota_points'],
                    'newapi_username'=> $r['newapi_username'],
                    'status'         => $r['status'],
                    'time'           => $r['log_time'],
                ];
            }, $rows),
        ]);
        break;

    case 'quota_exchange':
        // 虚拟资金兑换 NewAPI 额度: 扣款与发放同一事务; 发放失败则整体回滚 (虚拟资金一分不扣)
        $input = getJsonInput();
        $amount = $input['amount'] ?? null;
        $clientReqId = trim((string)($input['client_req_id'] ?? ''));
        if ($clientReqId === '' || strlen($clientReqId) > 64) {
            errorResponse('缺少请求标识 (client_req_id)', 400);
        }
        if (!is_numeric($amount) || !is_finite((float)$amount)) {
            errorResponse('请输入有效的兑换金额', 400);
        }
        $amount = round((float)$amount, 2);
        if ($amount < QUOTA_EXCHANGE_MIN_CNY) {
            errorResponse(sprintf('单笔最低兑换 ¥%s 虚拟资金', number_format(QUOTA_EXCHANGE_MIN_CNY, 0)), 400);
        }
        if ($amount > 1000000000) {
            errorResponse('兑换金额超出允许范围', 400);
        }
        $usdAmount = round($amount / QUOTA_CNY_PER_USD, 6);
        $quotaPoints = (int)round($amount * QUOTA_POINTS_PER_USD / QUOTA_CNY_PER_USD);
        if ($quotaPoints <= 0) {
            errorResponse('兑换金额无效', 400);
        }

        DB::beginTransaction();
        try {
            TxLock::global($db);

            // 幂等: 同一 client_req_id 已成功处理过 → 直接返回原结果, 不重复扣款
            $stmtDup = $db->prepare('SELECT * FROM quota_exchanges WHERE user_id = :uid AND client_req_id = :cid');
            $stmtDup->execute(['uid' => $user['id'], 'cid' => $clientReqId]);
            $dup = $stmtDup->fetch();
            if ($dup) {
                DB::rollBack();
                jsonResponse([
                    'amount_cny'   => (float)$dup['amount_cny'],
                    'usd_amount'   => (float)$dup['usd_amount'],
                    'quota_points' => (int)$dup['quota_points'],
                    'idempotent'   => true,
                ], '该兑换请求已处理完成');
            }

            $stmtU = $db->prepare('SELECT id, balance, locked_margin, newapi_username, newapi_user_id FROM users WHERE id = :id FOR UPDATE');
            $stmtU->execute(['id' => $user['id']]);
            $uRow = $stmtU->fetch();
            if (empty($uRow['newapi_user_id'])) {
                DB::rollBack();
                errorResponse('请先在个人中心绑定 NewAPI 账号', 400);
            }
            if (NEWAPI_BASE_URL === '' || NEWAPI_EXCHANGE_TOKEN === '') {
                DB::rollBack();
                errorResponse('额度兑换服务尚未配置，暂不可兑换', 503);
            }
            $curBal = (float)$uRow['balance'];
            if ($curBal + 0.0001 < $amount) {
                DB::rollBack();
                errorResponse(sprintf('可用余额不足（当前 ¥%s，需 ¥%s）', number_format($curBal, 2), number_format($amount, 2)), 400);
            }

            $newBal = round($curBal - $amount, 4);
            $db->prepare('UPDATE users SET balance = :b, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
               ->execute(['b' => $newBal, 'id' => $user['id']]);

            // 台账: QUOTA_EXCHANGE 为负值 (虚拟资金流出游戏系统), 计入现金守恒公式应计侧减项
            $db->prepare('
                INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, ref_id, description)
                VALUES (:uid, \'QUOTA_EXCHANGE\', :amt, :bal, :lm, \'NEWAPI\', :rid, :desc)
            ')->execute([
                'uid'  => $user['id'],
                'amt'  => -$amount,
                'bal'  => $newBal,
                'lm'   => (float)$uRow['locked_margin'],
                'rid'  => $clientReqId,
                'desc' => sprintf('NewAPI 额度兑换: ¥%s → $%s (%d 额度点), 收款账号 %s',
                    number_format($amount, 2), number_format($usdAmount, 4), $quotaPoints, (string)$uRow['newapi_username']),
            ]);

            $stmtIns = $db->prepare('
                INSERT INTO quota_exchanges (user_id, client_req_id, amount_cny, usd_amount, quota_points, newapi_user_id, newapi_username, status)
                VALUES (:uid, :cid, :amt, :usd, :qp, :nid, :nname, \'SUCCESS\')
                RETURNING id
            ');
            $stmtIns->execute([
                'uid'   => $user['id'],
                'cid'   => $clientReqId,
                'amt'   => $amount,
                'usd'   => $usdAmount,
                'qp'    => $quotaPoints,
                'nid'   => (int)$uRow['newapi_user_id'],
                'nname' => (string)$uRow['newapi_username'],
            ]);
            $exchangeId = (int)$stmtIns->fetchColumn();

            // 调 NewAPI 发放额度 (在事务内; 失败则回滚, 虚拟资金不动)
            // 新版本契约: {"id":X,"action":"add_quota","mode":"add"|"subtract"|"override","value":N}
            $res = newapiRequest('POST', '/api/user/manage', [
                'action' => 'add_quota',
                'id'     => (int)$uRow['newapi_user_id'],
                'mode'   => 'add',
                'value'  => $quotaPoints,
            ]);
            if (!$res['ok']) {
                DB::rollBack();
                error_log(sprintf('[newapi] 兑换发放失败 user=%d amount=%.2f points=%d err=%s', $user['id'], $amount, $quotaPoints, $res['error']));
                errorResponse('额度发放失败，兑换已取消（虚拟资金未扣除）', 502);
            }

            DB::commit();
            jsonResponse([
                'id'           => $exchangeId,
                'amount_cny'   => $amount,
                'usd_amount'   => $usdAmount,
                'quota_points' => $quotaPoints,
                'balance'      => $newBal,
                'idempotent'   => false,
            ], sprintf('兑换成功！¥%s 已兑换为 $%s（%d 额度点），额度已发放到 NewAPI 账号 %s',
                number_format($amount, 2), number_format($usdAmount, 4), $quotaPoints, (string)$uRow['newapi_username']));
        } catch (Throwable $e) {
            DB::rollBack();
            error_log('Quota exchange error: ' . $e->getMessage());
            errorResponse('兑换失败，请稍后重试', 500);
        }
        break;

    case 'my_orders':
        // 本人未成交挂单列表 (供"当前挂单"面板撤单)
        $stmt = $db->prepare("
            SELECT o.id, o.stock_code, COALESCE(s.name, o.stock_code) AS stock_name,
                   o.direction, o.order_type, o.price, o.quantity, o.filled_quantity, o.remaining_quantity,
                   o.status, TO_CHAR(o.created_at, 'YYYY-MM-DD HH24:MI:SS') AS created_time
            FROM orders o LEFT JOIN stocks s ON s.code = o.stock_code
            WHERE o.user_id = :uid AND o.is_system = FALSE
              AND o.status IN ('PENDING','PARTIALLY_FILLED') AND o.remaining_quantity > 0
            ORDER BY o.id DESC LIMIT 50
        ");
        $stmt->execute(['uid' => $user['id']]);
        jsonResponse(['orders' => $stmt->fetchAll()]);
        break;

    default:
        errorResponse('未知的资产请求', 404);
        break;
}

}


// ==============================================================================
// 自动交易策略引擎
// ==============================================================================

/**
 * 自动交易日志保留期清理:
 * 失败记录保留 1 天 (防止重试噪音无限堆积), 成功成交记录保留 30 天
 * 由策略引擎按概率触发 (约每 10 分钟一波), 单条 DELETE 走部分索引, 开销可忽略
 */
function cleanupAutoTradeLogs(PDO $db): void {
    if (mt_rand(1, 240) !== 1) {
        return;
    }
    try {
        $db->exec("DELETE FROM auto_trade_logs WHERE success = FALSE AND created_at < CURRENT_TIMESTAMP - INTERVAL '1 day'");
        $db->exec("DELETE FROM auto_trade_logs WHERE success = TRUE AND created_at < CURRENT_TIMESTAMP - INTERVAL '30 days'");
    } catch (Exception $e) {
        error_log('Auto trade logs cleanup error: ' . $e->getMessage());
    }
}

/**
 * 评估并执行全服所有活跃的自动交易策略 (由 market.php 每个 Tick 调用)
 */
function evaluateAutoStrategies(PDO $db): array {
    cleanupAutoTradeLogs($db);

    // 1. 获取全服所有处于激活状态的策略 (行级锁由单个策略的事务处理)
    $stmt = $db->query('
        SELECT s.*, st.name AS stock_name, st.current_price, st.prev_close, 
               st.status AS stock_status, st.liquidity_depth, st.total_shares, st.unlock_required_users
        FROM auto_strategies s
        JOIN stocks st ON s.stock_code = st.code
        WHERE s.is_active = TRUE
        ORDER BY s.id ASC
        LIMIT 100
    ');
    $strategies = $stmt->fetchAll();
    if (empty($strategies)) {
        return ['evaluated' => 0, 'executed' => 0];
    }

    $playerCount = max(1, (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'user'")->fetchColumn());
    $totalCapital = (float)$db->query("SELECT COALESCE(SUM(balance + locked_margin), 0) FROM users WHERE role <> 'system'")->fetchColumn();
    $capitalMultiplier = max(1.0, 1.0 + ($totalCapital - 2000000.0) / 10000000.0);

    $now = time();
    $executed = 0;

    foreach ($strategies as $strat) {
        $stratId = (int)$strat['id'];
        $userId = (int)$strat['user_id'];
        $code = $strat['stock_code'];
        $direction = strtolower($strat['direction']);
        $condType = $strat['condition_type'];
        $condOp = $strat['condition_operator'];
        $condVal = (float)$strat['condition_value'];
        $qty = (int)$strat['quantity'];
        $curPrice = (float)$strat['current_price'];
        $prevClose = (float)$strat['prev_close'];

        // A. 冷却时间校验
        $cooldown = ($condType === 'time') ? AUTO_TIME_COOLDOWN_SECONDS : AUTO_COOLDOWN_SECONDS;
        if (!empty($strat['last_triggered_at'])) {
            $lastTime = strtotime($strat['last_triggered_at']);
            if (($now - $lastTime) < $cooldown) {
                continue;
            }
        }

        // B. 每日触发上限与总触发次数
        if ((int)$strat['triggered_count'] >= (int)$strat['max_trigger_count']) {
            $stmtOff = $db->prepare('UPDATE auto_strategies SET is_active = FALSE, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
            $stmtOff->execute(['id' => $stratId]);
            continue;
        }

        // C. 股票状态校验
        if ($strat['stock_status'] !== 'TRADING') {
            continue;
        }

        // D. 全服解锁人数校验
        $reqUsers = (int)($strat['unlock_required_users'] ?? 1);
        if ($reqUsers > $playerCount) {
            continue;
        }

        // E. 检查用户状态及风控熔断
        $stmtU = $db->prepare('SELECT id, balance, locked_margin, initial_fund, status FROM users WHERE id = :id');
        $stmtU->execute(['id' => $userId]);
        $uRow = $stmtU->fetch();
        if (!$uRow || $uRow['status'] === 'banned') {
            $stmtOff = $db->prepare('UPDATE auto_strategies SET is_active = FALSE, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
            $stmtOff->execute(['id' => $stratId]);
            continue;
        }

        $initFund = (float)$uRow['initial_fund'];
        $availCash = (float)$uRow['balance'];
        $lockedMargin = (float)$uRow['locked_margin'];

        // 全仓风控熔断：可用资金+保证金总和若严重低于初始资金 (低于 50%)，暂停全部策略
        if ($initFund > 0 && ($availCash + $lockedMargin) < ($initFund * AUTO_DRAWDOWN_HALT)) {
            $stmtHalt = $db->prepare('UPDATE auto_strategies SET is_active = FALSE, updated_at = CURRENT_TIMESTAMP WHERE user_id = :uid AND is_active = TRUE');
            $stmtHalt->execute(['uid' => $userId]);

            $stmtLog = $db->prepare('
                INSERT INTO auto_trade_logs (strategy_id, user_id, stock_code, direction, quantity, price, success, message)
                VALUES (:sid, :uid, :code, :dir, :q, :p, FALSE, :msg)
            ');
            $stmtLog->execute([
                'sid' => $stratId,
                'uid' => $userId,
                'code' => $code,
                'dir' => strtoupper($direction),
                'q' => $qty,
                'p' => $curPrice,
                'msg' => '账户可用资产跌破 50% 熔断线，已自动暂停全部自动交易策略'
            ]);
            continue;
        }

        // F. 评估触发条件
        $shouldTrade = false;
        $changePercent = $prevClose > 0 ? (($curPrice - $prevClose) / $prevClose * 100.0) : 0.0;

        switch ($condType) {
            case 'price':
                if ($condOp === 'above' && $curPrice > $condVal) $shouldTrade = true;
                elseif ($condOp === 'below' && $curPrice < $condVal) $shouldTrade = true;
                elseif ($condOp === 'equal' && abs($curPrice - $condVal) <= 0.01) $shouldTrade = true;
                break;

            case 'percentage':
                if ($condOp === 'above' && $changePercent > $condVal) $shouldTrade = true;
                elseif ($condOp === 'below' && $changePercent < $condVal) $shouldTrade = true;
                elseif ($condOp === 'equal' && abs($changePercent - $condVal) <= 0.05) $shouldTrade = true;
                break;

            case 'profit':
                if ($direction === 'sell') {
                    $stmtPos = $db->prepare('SELECT quantity, avg_cost FROM positions WHERE user_id = :uid AND stock_code = :c AND position_type = \'LONG\'');
                    $stmtPos->execute(['uid' => $userId, 'c' => $code]);
                    $pos = $stmtPos->fetch();
                    if ($pos && (int)$pos['quantity'] > 0) {
                        $pnl = ($curPrice - (float)$pos['avg_cost']) * (int)$pos['quantity'];
                        if ($condOp === 'above' && $pnl >= $condVal) $shouldTrade = true;
                        elseif ($condOp === 'below' && $pnl <= -$condVal) $shouldTrade = true;
                    }
                }
                break;

            case 'time':
                // 定时时间间隔模式：冷却到期即触发
                $shouldTrade = true;
                break;
        }

        // 附加止损止盈检查 (卖出操作)
        if ($direction === 'sell' && !$shouldTrade) {
            $stmtPos = $db->prepare('SELECT quantity, avg_cost FROM positions WHERE user_id = :uid AND stock_code = :c AND position_type = \'LONG\'');
            $stmtPos->execute(['uid' => $userId, 'c' => $code]);
            $pos = $stmtPos->fetch();
            if ($pos && (int)$pos['quantity'] > 0) {
                $pnl = ($curPrice - (float)$pos['avg_cost']) * (int)$pos['quantity'];
                $stopLoss = (float)$strat['stop_loss'];
                $takeProfit = (float)$strat['take_profit'];

                if ($stopLoss > 0 && $pnl <= -abs($stopLoss)) {
                    $shouldTrade = true;
                } elseif ($takeProfit > 0 && $pnl >= abs($takeProfit)) {
                    $shouldTrade = true;
                }
            }
        }

        if (!$shouldTrade) {
            continue;
        }

        // G. 执行策略交易 (使用 PostgreSQL SAVEPOINT 隔离单个策略执行异常)
        $spName = 'sp_auto_' . $stratId;
        $db->exec("SAVEPOINT {$spName}");

        try {
            $res = executeAutoTradeSingle($db, $strat, $capitalMultiplier);
            $db->exec("RELEASE SAVEPOINT {$spName}");
            if ($res['success']) {
                $executed++;
            }
        } catch (Exception $e) {
            $db->exec("ROLLBACK TO SAVEPOINT {$spName}");
            error_log("Auto-trade strategy #{$stratId} error: " . $e->getMessage());

            // 记录失败日志
            $stmtLog = $db->prepare('
                INSERT INTO auto_trade_logs (strategy_id, user_id, stock_code, direction, quantity, price, success, message)
                VALUES (:sid, :uid, :code, :dir, :q, :p, FALSE, :msg)
            ');
            $stmtLog->execute([
                'sid' => $stratId,
                'uid' => $userId,
                'code' => $code,
                'dir' => strtoupper($direction),
                'q' => $qty,
                'p' => $curPrice,
                'msg' => mb_substr('执行异常: ' . $e->getMessage(), 0, 190)
            ]);
        }
    }

    return ['evaluated' => count($strategies), 'executed' => $executed];
}

/**
 * 执行单笔自动交易 (买入或卖出)
 */
function executeAutoTradeSingle(PDO $db, array $strat, float $capitalMultiplier): array {
    $stratId = (int)$strat['id'];
    $userId = (int)$strat['user_id'];
    $code = $strat['stock_code'];
    $direction = strtolower($strat['direction']);
    $qty = (int)$strat['quantity'];
    $priceType = strtoupper($strat['price_type'] ?? 'MARKET');
    $limitPrice = (float)($strat['limit_price'] ?? 0);
    $maxAmount = (float)($strat['max_amount'] ?? 0);

    // 重新锁股票最新数据
    $stmtSt = $db->prepare('SELECT * FROM stocks WHERE code = :c FOR UPDATE');
    $stmtSt->execute(['c' => $code]);
    $stock = $stmtSt->fetch();
    if (!$stock || $stock['status'] !== 'TRADING') {
        return ['success' => false, 'message' => '股票不可交易'];
    }

    $curPrice = (float)$stock['current_price'];
    $prevClose = (float)$stock['prev_close'];
    $depth = max(1000, (int)$stock['liquidity_depth']);

    // 限价校验
    if ($priceType === 'LIMIT' && $limitPrice > 0) {
        if ($direction === 'buy' && $curPrice > $limitPrice) {
            return ['success' => false, 'message' => '现价高于买入限价'];
        }
        if ($direction === 'sell' && $curPrice < $limitPrice) {
            return ['success' => false, 'message' => '现价低于卖出限价'];
        }
    }

    // 最大金额控制 (动态削减买入股数)
    if ($direction === 'buy' && $maxAmount > 0 && ($curPrice * $qty) > $maxAmount) {
        $qty = (int)floor($maxAmount / max(0.01, $curPrice));
        if ($qty <= 0) {
            return ['success' => false, 'message' => '受最大交易金额限制，可买数量为0'];
        }
    }
    // 2.0: 统一走订单簿撮合引擎 (与手动交易、系统做市同一套对手盘)
    $side = ($direction === 'buy') ? 'BUY' : 'SELL';

    // 实现盈亏需在撮合前快照持仓成本 (全部卖出后持仓行会被删除, 事后读会得到 0)
    $costBefore = 0.0;
    if ($side === 'SELL') {
        $stmtP = $db->prepare("SELECT COALESCE(avg_cost, 0) FROM positions WHERE user_id = :u AND stock_code = :c AND position_type = 'LONG'");
        $stmtP->execute(['u' => $userId, 'c' => $code]);
        $costBefore = (float)$stmtP->fetchColumn();
    }

    $reqId = "auto-{$stratId}-" . ((int)$strat['triggered_count'] + 1);
    $res = enginePlacePlayerOrder($db, $userId, $code, $side, $priceType === 'LIMIT' ? 'LIMIT' : 'MARKET', $limitPrice, $qty, $reqId);

    if (!$res['success']) {
        // 失败日志节流: 休市冻结/资金不足等条件下条件持续满足, 避免每 Tick 刷一条 (同策略 60 秒内只记一条)
        $stmtRecent = $db->prepare("
            SELECT COUNT(*) FROM auto_trade_logs
            WHERE strategy_id = :sid AND success = FALSE AND created_at > CURRENT_TIMESTAMP - INTERVAL '60 seconds'
        ");
        $stmtRecent->execute(['sid' => $stratId]);
        if ((int)$stmtRecent->fetchColumn() === 0) {
            recordAutoTradeLog($db, $stratId, $userId, $code, strtoupper($side), $qty, $curPrice, false, '自动' . ($side === 'BUY' ? '买入' : '卖出') . '未成交: ' . $res['message']);
        }
        return ['success' => false, 'message' => $res['message']];
    }

    // 计算实现盈亏 (卖出时)
    $realizedPnl = 0.0;
    if ($side === 'SELL' && $res['filled'] > 0) {
        $realizedPnl = round(($res['avg_price'] - $costBefore) * $res['filled'] - $res['fee'], 2);
    }

    // 更新策略状态
    updateStrategyTriggerState($db, $stratId, (int)$strat['triggered_count'] + 1, (int)$strat['max_trigger_count']);

    // 记录日志
    $logMsg = sprintf('自动%s成功，成交 %d 股 @ 均价 ¥%s，手续费 ¥%s%s',
        $side === 'BUY' ? '买入' : '卖出', $res['filled'], number_format($res['avg_price'], 2),
        number_format($res['fee'], 2), $res['remaining'] > 0 ? "，剩余 {$res['remaining']} 股挂单" : '');
    recordAutoTradeLog($db, $stratId, $userId, $code, strtoupper($side), $res['filled'], $res['avg_price'], true, $logMsg, $realizedPnl);

    return ['success' => true, 'trade_id' => $res['order_id'], 'filled' => $res['filled'], 'avg_price' => $res['avg_price']];
}

function updateStrategyTriggerState(PDO $db, int $stratId, int $newCount, int $maxCount): void {
    $isActive = ($newCount < $maxCount);
    $stmt = $db->prepare('
        UPDATE auto_strategies SET 
            triggered_count = :cnt,
            is_active = :act,
            last_triggered_at = CURRENT_TIMESTAMP,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
    ');
    $stmt->execute(['cnt' => $newCount, 'act' => $isActive ? 'true' : 'false', 'id' => $stratId]);
}

function recordAutoTradeLog(PDO $db, int $stratId, int $userId, string $code, string $direction, int $qty, float $price, bool $success, string $msg, float $pnl = 0.0): void {
    $stmt = $db->prepare('
        INSERT INTO auto_trade_logs (strategy_id, user_id, stock_code, direction, quantity, price, success, message, pnl)
        VALUES (:sid, :uid, :code, :dir, :q, :p, :succ, :msg, :pnl)
    ');
    $stmt->execute([
        'sid' => $stratId,
        'uid' => $userId,
        'code' => $code,
        'dir' => $direction,
        'q' => $qty,
        'p' => $price,
        'succ' => $success ? 'true' : 'false',
        'msg' => mb_substr($msg, 0, 190),
        'pnl' => $pnl
    ]);
}



// ==============================================================================
// HTTP 入口: 自动交易 (旧网址 /api/auto.php → api.php 路由至此)
// ==============================================================================
function autoDispatch(): void {
    $user = requireAuth();
    $db = DB::getConnection();
    $action = $_GET['action'] ?? 'list';
    $input = getJsonInput();

    switch ($action) {
        case 'list':
            $stmt = $db->prepare('
                SELECT s.*, st.name AS stock_name, st.current_price, st.prev_close,
                       TO_CHAR(s.created_at, \'YYYY-MM-DD HH24:MI:SS\') AS created_time,
                       TO_CHAR(s.last_triggered_at, \'YYYY-MM-DD HH24:MI:SS\') AS last_time
                FROM auto_strategies s
                JOIN stocks st ON s.stock_code = st.code
                WHERE s.user_id = :uid
                ORDER BY s.id DESC
            ');
            $stmt->execute(['uid' => $user['id']]);
            $rows = $stmt->fetchAll();

            $strategies = array_map(function($r) {
                return [
                    'id' => (int)$r['id'],
                    'stock_code' => $r['stock_code'],
                    'stock_name' => $r['stock_name'],
                    'name' => $r['name'],
                    'direction' => $r['direction'],
                    'condition_type' => $r['condition_type'],
                    'condition_operator' => $r['condition_operator'],
                    'condition_value' => (float)$r['condition_value'],
                    'quantity' => (int)$r['quantity'],
                    'price_type' => $r['price_type'],
                    'limit_price' => (float)$r['limit_price'],
                    'stop_loss' => (float)$r['stop_loss'],
                    'take_profit' => (float)$r['take_profit'],
                    'max_amount' => (float)$r['max_amount'],
                    'is_active' => filter_var($r['is_active'], FILTER_VALIDATE_BOOLEAN),
                    'max_trigger_count' => (int)$r['max_trigger_count'],
                    'triggered_count' => (int)$r['triggered_count'],
                    'last_triggered_at' => $r['last_time'],
                    'created_at' => $r['created_time'],
                    'current_price' => (float)$r['current_price'],
                    'prev_close' => (float)$r['prev_close']
                ];
            }, $rows);

            $activeCount = count(array_filter($strategies, fn($s) => $s['is_active']));

            jsonResponse([
                'strategies' => $strategies,
                'active_count' => $activeCount,
                'risk_config' => [
                    'max_strategies' => AUTO_MAX_STRATEGIES,
                    'cooldown_seconds' => AUTO_COOLDOWN_SECONDS,
                    'time_cooldown_seconds' => AUTO_TIME_COOLDOWN_SECONDS,
                    'drawdown_halt_ratio' => AUTO_DRAWDOWN_HALT
                ]
            ]);
            break;

        case 'create':
            $stockCode = trim($input['stock_code'] ?? '');
            $direction = strtolower(trim($input['direction'] ?? 'buy'));
            $condType = trim($input['condition_type'] ?? 'price');
            $condOp = trim($input['condition_operator'] ?? 'above');
            $condVal = (float)($input['condition_value'] ?? 0.0);
            $qty = (int)($input['quantity'] ?? 0);
            $priceType = strtoupper(trim($input['price_type'] ?? 'MARKET'));
            $limitPrice = (float)($input['limit_price'] ?? 0.0);
            $stopLoss = max(0.0, (float)($input['stop_loss'] ?? 0.0));
            $takeProfit = max(0.0, (float)($input['take_profit'] ?? 0.0));
            $maxAmount = max(0.0, (float)($input['max_amount'] ?? 0.0));
            $maxTriggers = max(1, min(100, (int)($input['max_trigger_count'] ?? 1)));
            $name = trim($input['name'] ?? '');

            if (empty($stockCode) || $qty <= 0) {
                errorResponse('请提供有效的股票代码与数量 (正整数)');
            }
            if (!in_array($direction, ['buy', 'sell'])) {
                errorResponse('交易方向只能为 buy 或 sell');
            }
            if (!in_array($condType, ['price', 'percentage', 'profit', 'time'])) {
                errorResponse('无效的触发条件类型');
            }
            if (!in_array($condOp, ['above', 'below', 'equal'])) {
                errorResponse('无效的条件比较符');
            }
            if (!in_array($priceType, ['MARKET', 'LIMIT'])) {
                errorResponse('价格类型只能为 MARKET 或 LIMIT');
            }

            // 检查活跃策略上限
            $stmtCnt = $db->prepare('SELECT COUNT(*) FROM auto_strategies WHERE user_id = :uid AND is_active = TRUE');
            $stmtCnt->execute(['uid' => $user['id']]);
            if ((int)$stmtCnt->fetchColumn() >= AUTO_MAX_STRATEGIES) {
                errorResponse('活跃策略数已达上限 (' . AUTO_MAX_STRATEGIES . ' 个)，请先暂停或删除已有策略', 400);
            }

            // 校验股票存在
            $stmtSt = $db->prepare('SELECT code, name FROM stocks WHERE code = :c');
            $stmtSt->execute(['c' => $stockCode]);
            $stRow = $stmtSt->fetch();
            if (!$stRow) {
                errorResponse('指定的股票不存在');
            }
            if (empty($name)) {
                $name = $stRow['name'];
            }

            $stmtIns = $db->prepare('
                INSERT INTO auto_strategies (
                    user_id, stock_code, name, direction, condition_type, condition_operator,
                    condition_value, quantity, price_type, limit_price, stop_loss, take_profit,
                    max_amount, is_active, max_trigger_count, triggered_count
                ) VALUES (
                    :uid, :code, :name, :dir, :ctype, :cop,
                    :cval, :q, :ptype, :lprice, :sloss, :tprofit,
                    :maxamt, TRUE, :maxtrig, 0
                ) RETURNING id
            ');
            $stmtIns->execute([
                'uid' => $user['id'],
                'code' => $stockCode,
                'name' => mb_substr($name, 0, 40),
                'dir' => $direction,
                'ctype' => $condType,
                'cop' => $condOp,
                'cval' => $condVal,
                'q' => $qty,
                'ptype' => $priceType,
                'lprice' => $limitPrice,
                'sloss' => $stopLoss,
                'tprofit' => $takeProfit,
                'maxamt' => $maxAmount,
                'maxtrig' => $maxTriggers
            ]);
            $newId = $stmtIns->fetchColumn();

            jsonResponse(['strategy_id' => (int)$newId], '自动交易策略已添加并生效');
            break;

        case 'toggle':
            $id = (int)($input['id'] ?? 0);
            $isActive = filter_var($input['is_active'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($id <= 0) {
                errorResponse('请提供策略 ID');
            }

            if ($isActive) {
                $stmtCnt = $db->prepare('SELECT COUNT(*) FROM auto_strategies WHERE user_id = :uid AND is_active = TRUE');
                $stmtCnt->execute(['uid' => $user['id']]);
                if ((int)$stmtCnt->fetchColumn() >= AUTO_MAX_STRATEGIES) {
                    errorResponse('活跃策略数已达上限 (' . AUTO_MAX_STRATEGIES . ' 个)，无法启动新策略', 400);
                }
            }

            $stmtUp = $db->prepare('UPDATE auto_strategies SET is_active = :act, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND user_id = :uid');
            $stmtUp->execute(['act' => $isActive ? 'true' : 'false', 'id' => $id, 'uid' => $user['id']]);

            jsonResponse(null, $isActive ? '策略已启动' : '策略已暂停');
            break;

        case 'delete':
            $id = (int)($input['id'] ?? ($_GET['id'] ?? 0));
            if ($id <= 0) {
                errorResponse('请提供策略 ID');
            }

            $stmtDel = $db->prepare('DELETE FROM auto_strategies WHERE id = :id AND user_id = :uid');
            $stmtDel->execute(['id' => $id, 'uid' => $user['id']]);

            jsonResponse(null, '策略已删除');
            break;

        case 'records':
            $limit = max(5, min(AUTO_MAX_LOGS_RETURN, (int)($_GET['limit'] ?? 30)));
            $stratId = (int)($_GET['strategy_id'] ?? 0);

            if ($stratId > 0) {
                $stmt = $db->prepare('
                    SELECT l.*, s.name AS stock_name,
                           TO_CHAR(l.created_at, \'YYYY-MM-DD HH24:MI:SS\') AS time_str
                    FROM auto_trade_logs l
                    LEFT JOIN stocks s ON l.stock_code = s.code
                    WHERE l.user_id = :uid AND l.strategy_id = :sid
                    ORDER BY l.created_at DESC
                    LIMIT :limit
                ');
                $stmt->bindValue(':uid', $user['id'], PDO::PARAM_INT);
                $stmt->bindValue(':sid', $stratId, PDO::PARAM_INT);
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->execute();
            } else {
                $stmt = $db->prepare('
                    SELECT l.*, s.name AS stock_name,
                           TO_CHAR(l.created_at, \'YYYY-MM-DD HH24:MI:SS\') AS time_str
                    FROM auto_trade_logs l
                    LEFT JOIN stocks s ON l.stock_code = s.code
                    WHERE l.user_id = :uid
                    ORDER BY l.created_at DESC
                    LIMIT :limit
                ');
                $stmt->bindValue(':uid', $user['id'], PDO::PARAM_INT);
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->execute();
            }

            $rows = $stmt->fetchAll();
            $records = array_map(function($r) {
                return [
                    'id' => (int)$r['id'],
                    'strategy_id' => (int)$r['strategy_id'],
                    'stock_code' => $r['stock_code'],
                    'stock_name' => $r['stock_name'] ?? $r['stock_code'],
                    'direction' => $r['direction'],
                    'quantity' => (int)$r['quantity'],
                    'price' => (float)$r['price'],
                    'success' => filter_var($r['success'], FILTER_VALIDATE_BOOLEAN),
                    'message' => $r['message'],
                    'pnl' => (float)$r['pnl'],
                    'time' => $r['time_str']
                ];
            }, $rows);

            // 统计总自动交易盈亏与执行次数
            $stmtStat = $db->prepare('SELECT COUNT(*) AS total_count, COALESCE(SUM(pnl), 0) AS total_pnl FROM auto_trade_logs WHERE user_id = :uid AND success = TRUE');
            $stmtStat->execute(['uid' => $user['id']]);
            $stat = $stmtStat->fetch();

            jsonResponse([
                'records' => $records,
                'stats' => [
                    'total_count' => (int)$stat['total_count'],
                    'total_pnl' => (float)$stat['total_pnl']
                ]
            ]);
            break;

        case 'clear_records':
            $stmt = $db->prepare('DELETE FROM auto_trade_logs WHERE user_id = :uid');
            $stmt->execute(['uid' => $user['id']]);
            jsonResponse(null, '自动交易历史记录已清空');
            break;

        case 'reset_config':
            $stmt = $db->prepare('DELETE FROM auto_strategies WHERE user_id = :uid');
            $stmt->execute(['uid' => $user['id']]);
            jsonResponse(null, '自动交易策略配置已重置');
            break;

        default:
            errorResponse('未知的自动交易操作', 404);
            break;
    }
}
