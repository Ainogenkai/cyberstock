<?php
/**
 * 赛博多人股市 2.0 - 交易域 (订单簿撮合引擎 + 现货买卖 + 融券做空/强平)
 *
 * 包含:
 *  - 订单簿撮合引擎 (市价/限价/系统做市/跳价/逐档外推/K线清理)
 *  - 现货买入与卖出接口 (tradeDispatch)
 *  - 融券做空、平仓与强制平仓引擎 (shortDispatch)
 *
 * 所有撮合函数在调用方事务内执行; 网页入口统一由 api.php 路由。
 */

require_once __DIR__ . '/core.php';


/** 计算手续费 (买卖各 TRADE_FEE_RATE, 最低 TRADE_FEE_MIN) */
function engineFee(float $amount): float {
    if (TRADE_FEE_RATE <= 0) {
        return 0.0;
    }
    return max(TRADE_FEE_MIN, round($amount * TRADE_FEE_RATE, 2));
}

/**
 * 按价格量级返回合适的报价小数位数 (小价格标的如日元需要更多位, 避免档位塌陷)
 *   >= 100  -> 2 位
 *   >= 1    -> 3 位
 *   >= 0.01 -> 4 位
 *   else    -> 6 位
 */
function enginePricePrecision(float $ref): int {
    if ($ref >= 100) return 2;
    if ($ref >= 1)   return 3;
    if ($ref >= 0.01) return 4;
    return 6;
}

/** 按量级自适应舍入报价 */
function engineRoundPrice(float $price, float $ref): float {
    $p = enginePricePrecision($ref);
    return round($price, $p);
}

/** 成交推动现价: 每笔真实成交把现价推到成交价 (同时维护日内高/低价) */
function engineMarkPrice(PDO $db, string $code, float $price): void {
    $db->prepare('UPDATE stocks SET current_price = :p, high_price = GREATEST(high_price, :p), low_price = LEAST(low_price, :p), updated_at = CURRENT_TIMESTAMP WHERE code = :c')
       ->execute(['p' => $price, 'c' => $code]);
}

/** 获取系统做市用户 id (用于系统挂单的 user_id) */
function engineSystemUserId(PDO $db): int {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $id = $db->query("SELECT id FROM users WHERE username = '__MARKET_MAKER__'")->fetchColumn();
    $cached = $id === false ? 0 : (int)$id;
    return $cached;
}

/** 读取系统做市账户 (行锁) */
function engineMarketAccount(PDO $db): array {
    $stmt = $db->query('SELECT * FROM market_account WHERE id = 1 FOR UPDATE');
    $row = $stmt->fetch();
    if (!$row) {
        // 兜底初始化 (理论上 db.php 已建)
        $db->prepare('INSERT INTO market_account (id, cash, initial_cash, initial_stock_value) VALUES (1, 0, 0, 0) ON CONFLICT (id) DO NOTHING')->execute();
        $stmt = $db->query('SELECT * FROM market_account WHERE id = 1 FOR UPDATE');
        $row = $stmt->fetch();
    }
    return $row;
}

/** 查询系统在某股票的库存 (行锁) */
function engineSystemInventory(PDO $db, string $code): int {
    $stmt = $db->prepare('SELECT quantity FROM market_inventory WHERE stock_code = :c FOR UPDATE');
    $stmt->execute(['c' => $code]);
    $q = $stmt->fetchColumn();
    return $q === false ? 0 : (int)$q;
}

/** 调整系统库存 (正=系统增加, 负=系统减少) */
function engineAdjustInventory(PDO $db, string $code, int $delta): void {
    $db->prepare('
        INSERT INTO market_inventory (stock_code, quantity, updated_at)
        VALUES (:c, GREATEST(0, :d), CURRENT_TIMESTAMP)
        ON CONFLICT (stock_code) DO UPDATE
        SET quantity = GREATEST(0, market_inventory.quantity + :d), updated_at = CURRENT_TIMESTAMP
    ')->execute(['c' => $code, 'd' => $delta]);
}

/**
 * 将一笔真实成交累加进当前分钟 K 线 (成交量/成交额; K线价格由行情 Tick 维护)
 */
function engineAccumulateCandle(PDO $db, string $code, int $qty, float $amount): void {
    try {
        $bucket = date('Y-m-d H:i:00');
        $db->prepare('
            INSERT INTO candles (stock_code, period, candle_time, open, high, low, close, volume, amount)
            VALUES (:c, \'1m\', :t, 0, 0, 0, 0, :v, :a)
            ON CONFLICT (stock_code, period, candle_time) DO UPDATE SET
                volume = candles.volume + EXCLUDED.volume,
                amount = candles.amount + EXCLUDED.amount
        ')->execute(['c' => $code, 't' => $bucket, 'v' => $qty, 'a' => $amount]);
    } catch (Exception $e) {
        error_log('engineAccumulateCandle error: ' . $e->getMessage());
    }
}

/**
 * 记录一笔成交 (trades) 并返回 trade id
 */
function engineRecordTrade(PDO $db, ?int $orderId, int $userId, string $code, string $direction, float $price, int $qty, float $fee, float $pnl = 0.0): int {
    $amount = round($price * $qty, 2);
    $stmt = $db->prepare('
        INSERT INTO trades (order_id, user_id, stock_code, direction, price, quantity, amount, fee, pnl)
        VALUES (:oid, :uid, :c, :dir, :p, :q, :amt, :fee, :pnl) RETURNING id
    ');
    $stmt->execute([
        'oid' => $orderId, 'uid' => $userId, 'c' => $code, 'dir' => $direction,
        'p' => $price, 'q' => $qty, 'amt' => $amount, 'fee' => $fee, 'pnl' => $pnl,
    ]);
    // 同步累加该分钟 K 线成交量/额
    engineAccumulateCandle($db, $code, $qty, $amount);
    return (int)$stmt->fetchColumn();
}

/** 记录玩家资金流水 */
function engineLedger(PDO $db, int $userId, string $type, float $amount, float $bal, float $locked, string $refType, string $refId, string $desc): void {    $db->prepare('
        INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, ref_id, description)
        VALUES (:uid, :t, :amt, :bal, :lm, :rt, :rid, :d)
    ')->execute([
        'uid' => $userId, 't' => $type, 'amt' => $amount, 'bal' => $bal, 'lm' => $locked,
        'rt' => $refType, 'rid' => $refId, 'd' => mb_substr($desc, 0, 200),
    ]);
}

/**
 * 撮合与结算核心: 系统按 price 卖给 userId 数量 qty 的股票 (玩家买 / 系统卖)
 * 系统现金增加, 库存减少; 玩家现金减少, 持仓增加; 手续费归系统。
 */
function engineSystemSellTo(PDO $db, int $userId, string $code, float $price, int $qty, ?int $playerOrderId = null): array {
    TxLock::stock($db, $code);
    $gross = round($price * $qty, 2);
    $fee = engineFee($gross);
    $totalCost = round($gross + $fee, 2);

    // 锁玩家资金
    $stmt = $db->prepare('SELECT balance, locked_margin FROM users WHERE id = :id FOR UPDATE');
    $stmt->execute(['id' => $userId]);
    $u = $stmt->fetch();
    $balance = (float)$u['balance'];
    if ($balance < $totalCost) {
        return ['success' => false, 'message' => '资金不足'];
    }
    // 统一锁序: users → market_account → market_inventory → positions
    $db->query('SELECT id FROM market_account WHERE id = 1 FOR UPDATE');
    // 锁系统库存 (行锁): 系统不能卖出超过自身持有的券, 否则凭空产生股票破坏守恒
    $inv = engineSystemInventory($db, $code);
    if ($inv < $qty) {
        return ['success' => false, 'message' => '系统库存不足'];
    }
    $newBal = round($balance - $totalCost, 4);
    $db->prepare('UPDATE users SET balance = :b, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
       ->execute(['b' => $newBal, 'id' => $userId]);

    // 玩家持仓增加 (加权成本只含成交金额, 不含手续费)
    $stmt = $db->prepare("SELECT id, quantity, available_quantity, avg_cost FROM positions WHERE user_id = :u AND stock_code = :c AND position_type = 'LONG' FOR UPDATE");
    $stmt->execute(['u' => $userId, 'c' => $code]);
    $pos = $stmt->fetch();
    if ($pos) {
        $oldQ = (int)$pos['quantity']; $oldCost = (float)$pos['avg_cost']; $newQ = $oldQ + $qty;
        $newCost = round(($oldQ * $oldCost + $gross) / $newQ, 4);
        $db->prepare('UPDATE positions SET quantity = :q, available_quantity = available_quantity + :aq, avg_cost = :c, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
           ->execute(['q' => $newQ, 'aq' => $qty, 'c' => $newCost, 'id' => $pos['id']]);
    } else {
        $db->prepare("INSERT INTO positions (user_id, stock_code, position_type, quantity, available_quantity, avg_cost, locked_margin) VALUES (:u, :c, 'LONG', :q, :q, :cst, 0)")
           ->execute(['u' => $userId, 'c' => $code, 'q' => $qty, 'cst' => $price]);
    }

    // 系统账户: 现金增加, 库存减少, 手续费收入
    $db->prepare('UPDATE market_account SET cash = cash + :amt + :fee, fee_income = fee_income + :fee, updated_at = CURRENT_TIMESTAMP WHERE id = 1')
       ->execute(['amt' => $gross, 'fee' => $fee]);
    engineAdjustInventory($db, $code, -$qty);
    engineMarkPrice($db, $code, $price);

    $tradeId = engineRecordTrade($db, $playerOrderId, $userId, $code, 'BUY', $price, $qty, $fee, 0.0);
    engineLedger($db, $userId, 'BUY_STOCK', -$totalCost, $newBal, (float)$u['locked_margin'], 'TRADE', (string)$tradeId,
        sprintf('撮合成交 买入 %s %d 股 @ ¥%s (含手续费 ¥%s)', $code, $qty, number_format($price, 2), number_format($fee, 2)));

    return ['success' => true, 'trade_id' => $tradeId, 'filled' => $qty, 'price' => $price, 'fee' => $fee];
}

/**
 * 撮合与结算核心: 系统从 userId 按 price 买入数量 qty 的股票 (玩家卖 / 系统买)
 * 系统现金减少, 库存增加; 玩家现金增加, 持仓减少; 手续费归系统。
 */
function engineSystemBuyFrom(PDO $db, int $userId, string $code, float $price, int $qty, ?int $playerOrderId = null): array {
    TxLock::stock($db, $code);
    // 统一锁序 (users → market_account → market_inventory → positions), 避免与 engineSystemSellTo 等并发死锁
    $stmt = $db->prepare('SELECT balance, locked_margin FROM users WHERE id = :id FOR UPDATE');
    $stmt->execute(['id' => $userId]);
    $u = $stmt->fetch();
    if (!$u) {
        return ['success' => false, 'message' => '账户不存在'];
    }
    $db->query('SELECT id FROM market_account WHERE id = 1 FOR UPDATE');
    engineSystemInventory($db, $code); // 行锁 market_inventory

    $stmt = $db->prepare("SELECT id, quantity, available_quantity, avg_cost FROM positions WHERE user_id = :u AND stock_code = :c AND position_type = 'LONG' FOR UPDATE");
    $stmt->execute(['u' => $userId, 'c' => $code]);
    $pos = $stmt->fetch();
    if (!$pos || (int)$pos['quantity'] < $qty) {
        return ['success' => false, 'message' => '持仓不足'];
    }
    $gross = round($price * $qty, 2);
    $fee = engineFee($gross);
    $netIncome = round($gross - $fee, 2);
    $avgCost = (float)$pos['avg_cost'];
    $realizedPnl = round(($price - $avgCost) * $qty - $fee, 2);

    // 更新持仓
    $remQ = (int)$pos['quantity'] - $qty;
    $remAvail = max(0, (int)$pos['available_quantity'] - $qty);
    if ($remQ > 0) {
        $db->prepare('UPDATE positions SET quantity = :q, available_quantity = :aq, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
           ->execute(['q' => $remQ, 'aq' => $remAvail, 'id' => $pos['id']]);
    } else {
        $db->prepare('DELETE FROM positions WHERE id = :id')->execute(['id' => $pos['id']]);
    }

    // 玩家入账
    $newBal = round((float)$u['balance'] + $netIncome, 4);
    $db->prepare('UPDATE users SET balance = :b, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
       ->execute(['b' => $newBal, 'id' => $userId]);

    // 系统账户: 现金减少, 库存增加, 手续费收入
    $db->prepare('UPDATE market_account SET cash = cash - :amt + :fee, fee_income = fee_income + :fee, updated_at = CURRENT_TIMESTAMP WHERE id = 1')
       ->execute(['amt' => $gross, 'fee' => $fee]);
    engineAdjustInventory($db, $code, +$qty);
    engineMarkPrice($db, $code, $price);

    $tradeId = engineRecordTrade($db, $playerOrderId, $userId, $code, 'SELL', $price, $qty, $fee, $realizedPnl);
    engineLedger($db, $userId, 'SELL_STOCK', $netIncome, $newBal, (float)$u['locked_margin'], 'TRADE', (string)$tradeId,
        sprintf('撮合成交 卖出 %s %d 股 @ ¥%s，实现盈亏 ¥%s (含手续费 ¥%s)', $code, $qty, number_format($price, 2), number_format($realizedPnl, 2), number_format($fee, 2)));

    return ['success' => true, 'trade_id' => $tradeId, 'filled' => $qty, 'price' => $price, 'fee' => $fee, 'realized_pnl' => $realizedPnl];
}

/**
 * 玩家↔玩家成交结算 (对手方持有的挂单被吃掉)
 * $side: 'BUY' 表示吃单方是买入方 (对手是卖方挂单)
 */
function enginePlayerMatch(PDO $db, array $taker, array $maker, string $code, float $price, int $qty): array {
    TxLock::stock($db, $code);
    // taker/maker: ['user_id','order_id','side']
    $buyer  = ($taker['side'] === 'BUY') ? $taker : $maker;
    $seller = ($taker['side'] === 'BUY') ? $maker : $taker;

    // 自成交护栏: 同一账户不能与自己成交 (否则两次余额写入相互覆盖, 造成资金凭空消失)
    if ((int)$buyer['user_id'] === (int)$seller['user_id']) {
        return ['success' => false, 'message' => '自成交已拦截'];
    }

    $gross = round($price * $qty, 2);
    $fee = engineFee($gross);

    // 统一锁序 (users → market_account → positions): 先按 id 升序锁买卖双方 users 行, 防 ABBA 死锁
    $ids = [$buyer['user_id'], $seller['user_id']];
    sort($ids);
    $usersLocked = [];
    foreach ($ids as $uid) {
        $stmt = $db->prepare('SELECT balance, locked_margin FROM users WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $uid]);
        $usersLocked[$uid] = $stmt->fetch();
    }
    $bu = $usersLocked[$buyer['user_id']];
    $su = $usersLocked[$seller['user_id']];
    $db->query('SELECT id FROM market_account WHERE id = 1 FOR UPDATE');

    // 卖方持仓校验
    $stmt = $db->prepare("SELECT id, quantity, avg_cost, available_quantity FROM positions WHERE user_id = :u AND stock_code = :c AND position_type = 'LONG' FOR UPDATE");
    $stmt->execute(['u' => $seller['user_id'], 'c' => $code]);
    $spos = $stmt->fetch();
    if (!$spos || (int)$spos['quantity'] < $qty) {
        return ['success' => false, 'message' => '卖方持仓不足'];
    }
    $sellNet = round($gross - $fee, 2);
    $sellerPnl = round(($price - (float)$spos['avg_cost']) * $qty - $fee, 2);

    // 买方资金校验
    $buyTotal = round($gross + $fee, 2);
    if ((float)$bu['balance'] < $buyTotal) {
        return ['success' => false, 'message' => '买方资金不足'];
    }

    // 结算: 卖方
    $remQ = (int)$spos['quantity'] - $qty;
    if ($remQ > 0) {
        $db->prepare('UPDATE positions SET quantity = :q, available_quantity = GREATEST(0, available_quantity - :aq), updated_at = CURRENT_TIMESTAMP WHERE id = :id')
           ->execute(['q' => $remQ, 'aq' => $qty, 'id' => $spos['id']]);
    } else {
        $db->prepare('DELETE FROM positions WHERE id = :id')->execute(['id' => $spos['id']]);
    }
    $sellNewBal = round((float)$su['balance'] + $sellNet, 4);
    $db->prepare('UPDATE users SET balance = :b, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
       ->execute(['b' => $sellNewBal, 'id' => $seller['user_id']]);

    // 结算: 买方
    $buyNewBal = round((float)$bu['balance'] - $buyTotal, 4);
    $db->prepare('UPDATE users SET balance = :b, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
       ->execute(['b' => $buyNewBal, 'id' => $buyer['user_id']]);
    $stmt = $db->prepare("SELECT id, quantity, available_quantity, avg_cost FROM positions WHERE user_id = :u AND stock_code = :c AND position_type = 'LONG' FOR UPDATE");
    $stmt->execute(['u' => $buyer['user_id'], 'c' => $code]);
    $bpos = $stmt->fetch();
    if ($bpos) {
        $oldQ = (int)$bpos['quantity']; $newQ = $oldQ + $qty;
        $newCost = round(($oldQ * (float)$bpos['avg_cost'] + $gross) / $newQ, 4);
        $db->prepare('UPDATE positions SET quantity = :q, available_quantity = available_quantity + :aq, avg_cost = :c, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
           ->execute(['q' => $newQ, 'aq' => $qty, 'c' => $newCost, 'id' => $bpos['id']]);
    } else {
        $db->prepare("INSERT INTO positions (user_id, stock_code, position_type, quantity, available_quantity, avg_cost, locked_margin) VALUES (:u, :c, 'LONG', :q, :q, :cst, 0)")
           ->execute(['u' => $buyer['user_id'], 'c' => $code, 'q' => $qty, 'cst' => $price]);
    }

    // 手续费归系统: 买卖双方各付一份 (买方加价 + 卖方减价 已按各一份计), 市场应收 2×fee
    $feeBoth = round($fee * 2, 2);
    $db->prepare('UPDATE market_account SET cash = cash + :fee, fee_income = fee_income + :fee, updated_at = CURRENT_TIMESTAMP WHERE id = 1')
       ->execute(['fee' => $feeBoth]);
    engineMarkPrice($db, $code, $price);

    $buyTradeId = engineRecordTrade($db, $buyer['order_id'] ?? null, $buyer['user_id'], $code, 'BUY', $price, $qty, $fee, 0.0);
    $sellTradeId = engineRecordTrade($db, $seller['order_id'] ?? null, $seller['user_id'], $code, 'SELL', $price, $qty, $fee, $sellerPnl);
    engineLedger($db, $buyer['user_id'], 'BUY_STOCK', -$buyTotal, $buyNewBal, (float)$bu['locked_margin'], 'TRADE', (string)$buyTradeId,
        sprintf('撮合成交 买入 %s %d 股 @ ¥%s (含手续费 ¥%s)', $code, $qty, number_format($price, 2), number_format($fee, 2)));
    engineLedger($db, $seller['user_id'], 'SELL_STOCK', $sellNet, $sellNewBal, (float)$su['locked_margin'], 'TRADE', (string)$sellTradeId,
        sprintf('撮合成交 卖出 %s %d 股 @ ¥%s，实现盈亏 ¥%s', $code, $qty, number_format($price, 2), number_format($sellerPnl, 2)));

    return ['success' => true, 'buy_trade_id' => $buyTradeId, 'sell_trade_id' => $sellTradeId, 'price' => $price, 'filled' => $qty, 'buyer_pnl' => $sellerPnl];
}

/**
 * 在订单簿中为某股票重新挂出系统双边报价 (围绕系统报价价, 价格优先)
 * 买单挂在下侧, 卖单挂在上侧; 已有系统挂单先撤销重建。
 */
function engineRefreshSystemQuotes(PDO $db, string $code): int {
    TxLock::stock($db, $code);
    // 行锁序列化 (与撮合流程锁序一致: 先 stocks 行后 orders), 防止重摆与并发撮合交错导致钱货错配
    $db->prepare('SELECT code FROM stocks WHERE code = :c FOR UPDATE')->execute(['c' => $code]);

    // 撤销该系统股票旧的系统挂单 (同时清零剩余量: 撤单后该档已不存在,
    // 若保留 remaining 则该行永远不满足"终态可复用"条件, 导致系统单无限膨胀)
    $db->prepare("UPDATE orders SET status = 'CANCELLED', remaining_quantity = 0, updated_at = CURRENT_TIMESTAMP WHERE stock_code = :c AND is_system = TRUE AND status IN ('PENDING','PARTIALLY_FILLED')")
       ->execute(['c' => $code]);

    $stmt = $db->prepare('SELECT current_price, prev_close, total_shares FROM stocks WHERE code = :c');
    $stmt->execute(['c' => $code]);
    $s = $stmt->fetch();
    if (!$s) {
        return 0;
    }
    $ref = (float)$s['current_price'];
    $isAshare = (bool)preg_match('/^\d{6}$/', $code);
    // 方案A: 汇率等非 A 股标的无涨跌停限制
    if ($isAshare) {
        $limitUp = round((float)$s['prev_close'] * (1.0 + PRICE_LIMIT_RATE), 2);
        $limitDown = round((float)$s['prev_close'] * (1.0 - PRICE_LIMIT_RATE), 2);
    } else {
        $limitUp = INF;
        $limitDown = -INF;
    }

    // 自适应精度: 保证相邻档位不因舍入而塌陷成同价
    $prec = enginePricePrecision($ref);
    $minStep = pow(10, -$prec);              // 最小价格步长
    $baseStep = max($ref * MM_LEVEL_SPREAD_RATE, $minStep * 2);
    // 记录重摆基点 (窗口内凸性外推的基准; 每次联系现实的重摆都会刷新)
    $db->prepare('UPDATE stocks SET mm_base_price = :b WHERE code = :c')
       ->execute(['b' => $ref, 'c' => $code]);
    // 每档数量按流通盘体量缩放 (单边 5 档合计约 2.5% 流通盘), 消耗型: 被吃不补充
    $levelQty = max(1, (int)floor((float)$s['total_shares'] * MM_LEVEL_DEPTH_RATIO));

    $inventory = engineSystemInventory($db, $code);
    $sysUserId = engineSystemUserId($db);
    $placed = 0;
    for ($i = 1; $i <= MM_LEVELS_PER_SIDE; $i++) {
        // 凸性价差: 第 i 档 = base × i^1.5, 越外档越贵 (大单必付递增滑点)
        $spread = $baseStep * pow((float)$i, MM_SPREAD_CONVEXITY);
        // 卖档: 现价 + 价差, 夹在涨停内 (汇率标的无涨停)
        $askP = round($ref + $spread, $prec);
        $askP = min($limitUp, max($ref + $minStep, $askP));
        if ($inventory >= $levelQty) {
            enginePlaceSystemLevel($db, $sysUserId, $code, 'SELL', $askP, $levelQty);
            $inventory -= $levelQty; // 每挂一档消耗一份库存额度, 避免超卖
            $placed++;
        }
        // 买档: 现价 - 价差, 夹在跌停内 (汇率标的无跌停)
        $bidP = round($ref - $spread, $prec);
        $bidP = max($limitDown, min($ref - $minStep, $bidP));
        enginePlaceSystemLevel($db, $sysUserId, $code, 'BUY', $bidP, $levelQty);
        $placed++;
    }
    return $placed;
}

/**
 * 拉取点跳价 (2.0 回归模型核心):
 * 每 10 分钟拉取现实价后调用, 目标 = 现价 + (现实-现价) × ANCHOR_JUMP_WEIGHT。
 * 跳价过程真金白银走订单簿:
 *   - 向上跳: 撤掉系统低价卖档, 并把路上"玩家的卖单"全部买走 (钱付给玩家)
 *   - 向下跳: 撤掉系统高价买档, 并把路上"玩家的买单"全部卖给它们 (收玩家的钱)
 * 然后围绕新价重挂消耗型双边阶梯。
 * 调用方负责事务。
 */
function engineRepriceToAnchor(PDO $db, string $code, float $target): array {
    TxLock::stock($db, $code);
    $stmt = $db->prepare('SELECT current_price, prev_close FROM stocks WHERE code = :c FOR UPDATE');
    $stmt->execute(['c' => $code]);
    $s = $stmt->fetch();
    if (!$s) {
        return ['success' => false, 'message' => '标的不存在'];
    }
    $cur = (float)$s['current_price'];
    $isAshare = (bool)preg_match('/^\d{6}$/', $code);

    // A 股跳价目标仍夹在涨跌停内 (昨收为游戏内上一收盘, 已由日切维护)
    if ($isAshare) {
        $limitUp = round((float)$s['prev_close'] * (1.0 + PRICE_LIMIT_RATE), 2);
        $limitDown = round((float)$s['prev_close'] * (1.0 - PRICE_LIMIT_RATE), 2);
        $target = max($limitDown, min($limitUp, $target));
    }
    $prec = enginePricePrecision(max($cur, $target));
    $target = round($target, $prec);

    // 1. 撤掉全部系统旧档 (窗口消耗型: 旧档不带入新价; 清零剩余量以便行可复用)
    $db->prepare("UPDATE orders SET status = 'CANCELLED', remaining_quantity = 0, updated_at = CURRENT_TIMESTAMP WHERE stock_code = :c AND is_system = TRUE AND status IN ('PENDING','PARTIALLY_FILLED')")
       ->execute(['c' => $code]);

    $walkedAsk = 0; $walkedBid = 0; $walkCost = 0.0; $walkIncome = 0.0;

    // 2. 向上跳: 吃掉价格低于目标的玩家卖单 (系统付钱买回, 玩家按其挂价成交)
    if ($target > $cur) {
        $ma = engineMarketAccount($db); // 行锁系统账户
        $cash = (float)$ma['cash'];
        $stmtA = $db->prepare("
            SELECT id, user_id, price, remaining_quantity FROM orders
            WHERE stock_code = :c AND direction = 'SELL' AND is_system = FALSE
              AND status IN ('PENDING','PARTIALLY_FILLED') AND remaining_quantity > 0 AND price < :t
            ORDER BY price ASC, id ASC FOR UPDATE
        ");
        $stmtA->execute(['c' => $code, 't' => $target]);
        foreach ($stmtA->fetchAll() as $ask) {
            $take = (int)$ask['remaining_quantity'];
            $cost = (float)$ask['price'] * $take * (1.0 + TRADE_FEE_RATE);
            if ($cash < $cost) {
                break; // 系统现金不足, 尽力而为
            }
            $r = engineSystemBuyFrom($db, (int)$ask['user_id'], $code, (float)$ask['price'], $take, null);
            if (!$r['success']) {
                // 卖方持仓已不在 (挂单失效), 撤单清理
                $db->prepare("UPDATE orders SET status = 'CANCELLED', updated_at = CURRENT_TIMESTAMP WHERE id = :id")
                   ->execute(['id' => $ask['id']]);
                continue;
            }
            $db->prepare("UPDATE orders SET remaining_quantity = 0, filled_quantity = quantity, status = 'FILLED', updated_at = CURRENT_TIMESTAMP WHERE id = :id")
               ->execute(['id' => $ask['id']]);
            $walkedAsk += $take;
            $walkCost += (float)$ask['price'] * $take;
            $cash -= $cost;
        }
    }

    // 3. 向下跳: 把价格高于目标的玩家买单全部卖给它们 (系统收钱, 受库存上限约束)
    if ($target < $cur) {
        $inv = engineSystemInventory($db, $code);
        $stmtB = $db->prepare("
            SELECT id, user_id, price, remaining_quantity FROM orders
            WHERE stock_code = :c AND direction = 'BUY' AND is_system = FALSE
              AND status IN ('PENDING','PARTIALLY_FILLED') AND remaining_quantity > 0 AND price > :t
            ORDER BY price DESC, id ASC FOR UPDATE
        ");
        $stmtB->execute(['c' => $code, 't' => $target]);
        foreach ($stmtB->fetchAll() as $bid) {
            if ($inv <= 0) {
                break; // 系统库存耗尽
            }
            $take = min((int)$bid['remaining_quantity'], $inv);
            $r = engineSystemSellTo($db, (int)$bid['user_id'], $code, (float)$bid['price'], $take, null);
            if (!$r['success']) {
                $db->prepare("UPDATE orders SET status = 'CANCELLED', updated_at = CURRENT_TIMESTAMP WHERE id = :id")
                   ->execute(['id' => $bid['id']]);
                continue;
            }
            $db->prepare("
                UPDATE orders SET remaining_quantity = remaining_quantity - :tk,
                       filled_quantity = quantity - (remaining_quantity - :tk), status = 'PARTIALLY_FILLED', updated_at = CURRENT_TIMESTAMP
                WHERE id = :id
            ")->execute(['tk' => $take, 'id' => $bid['id']]);
            // 全部成交则置 FILLED
            $db->prepare("UPDATE orders SET status = 'FILLED', remaining_quantity = 0 WHERE id = :id AND remaining_quantity <= 0")
               ->execute(['id' => $bid['id']]);
            $walkedBid += $take;
            $walkIncome += (float)$bid['price'] * $take;
            $inv -= $take;
        }
    }

    // 4. 现价落到目标价
    engineMarkPrice($db, $code, $target);

    // 5. 围绕新价重挂消耗型双边阶梯
    $placed = engineRefreshSystemQuotes($db, $code);

    return [
        'success' => true,
        'from' => $cur, 'to' => $target,
        'walked_ask_qty' => $walkedAsk, 'walked_bid_qty' => $walkedBid,
        'walk_cost' => round($walkCost, 2), 'walk_income' => round($walkIncome, 2),
        'levels_placed' => $placed,
    ];
}

/**
 * 写入/复用一个系统做市档位 (避免系统单无限插行导致表膨胀):
 *  - 优先复用同标的同方向的"可复用行" (终态 CANCELLED/FILLED/PARTIALLY_FILLED, 或本侧超额旧档),
 *    直接 UPDATE 成新的价格与数量, 而不是每次 CANCELLED + INSERT;
 *  - 无可用行时才 INSERT。
 * 系统单不需要历史记录 (只承载当前盘口), 复用后 orders 表长期只保留每标的少量行。
 * 返回该档 order_id。调用方负责事务。
 */
function enginePlaceSystemLevel(PDO $db, int $sysUserId, string $code, string $direction, float $price, int $qty): int {
    // 找一条可复用行: 同标的同方向、is_system, 且必须是"已终结"行
    // (CANCELLED/FILLED 且 remaining<=0), 绝不能复用仍有剩余量的活档 (否则会篡改在建盘口)
    $stmt = $db->prepare("
        SELECT id FROM orders
        WHERE stock_code = :c AND is_system = TRUE AND direction = :d
          AND status IN ('CANCELLED','FILLED') AND remaining_quantity <= 0
        ORDER BY id ASC
        LIMIT 1 FOR UPDATE
    ");
    $stmt->execute(['c' => $code, 'd' => $direction]);
    $reuseId = $stmt->fetchColumn();

    if ($reuseId === false) {
        $ins = $db->prepare("
            INSERT INTO orders (user_id, stock_code, direction, order_type, price, quantity, remaining_quantity, filled_quantity, status, is_system)
            VALUES (:uid, :c, :d, 'LIMIT', :p, :q, :q, 0, 'PENDING', TRUE) RETURNING id
        ");
        $ins->execute(['uid' => $sysUserId, 'c' => $code, 'd' => $direction, 'p' => $price, 'q' => $qty]);
        $newId = (int)$ins->fetchColumn();
        enginePruneSystemRows($db, $code, $direction);
        return $newId;
    }

    $db->prepare("
        UPDATE orders SET price = :p, quantity = :q, remaining_quantity = :q, filled_quantity = 0,
               status = 'PENDING', updated_at = CURRENT_TIMESTAMP
        WHERE id = :id
    ")->execute(['p' => $price, 'q' => $qty, 'id' => (int)$reuseId]);

    enginePruneSystemRows($db, $code, $direction);
    return (int)$reuseId;
}

/**
 * 修剪同标的同方向的多余系统行 (活跃 + 终态), 只保留 MM_LEVELS_PER_SIDE + 2 行。
 * 背景: 系统档位被吃光/重摆后, 高频交易下系统挂单会远超设计深度 (每侧 5 档),
 * 而低频清理每 ~100 tick 才跑一次, 中间 orders 表阶段性膨胀。
 * 这里在每次补档后即时收口: 保留最新的若干行 (最外档), 删掉更内层的历史档。
 * 成交记录以 trades.order_id 外键 ON DELETE SET NULL 关联, 删行不会丢失成交。
 */
function enginePruneSystemRows(PDO $db, string $code, string $direction): int {
    $limit = MM_LEVELS_PER_SIDE + 2;
    $db->prepare("
        DELETE FROM orders
        WHERE id IN (
            SELECT id FROM (
                SELECT id, ROW_NUMBER() OVER (
                    ORDER BY (status IN ('PENDING','PARTIALLY_FILLED')) DESC, id DESC
                ) AS rn
                FROM orders
                WHERE stock_code = :c AND is_system = TRUE AND direction = :d
            ) t WHERE t.rn > :lim
        )
    ")->execute(['c' => $code, 'd' => $direction, 'lim' => $limit]);
    return 0;
}

/**
 * 在指定侧最外档追加一档系统报价 (窗口内"吃光即补"的原子操作):
 *  - 卖侧只往更高 / 买侧只往更低, 凸性曲线以 mm_base_price 为基点 (联系现实时刷新);
 *  - 被吃光的价格档永不复活; 对侧不受影响 (不向中间补货);
 *  - 护栏: A股涨跌停 / 系统库存 (卖侧) / 系统现金名义额 (买侧) / 舍入塌陷外推。
 * 成功返回 ['order_id','price','qty'], 无法补返回 null。调用方负责事务。
 */
function engineAppendSystemLevel(PDO $db, array $stock, string $direction): ?array {
    TxLock::stock($db, $stock['code']);
    $code = $stock['code'];
    // 行锁序列化 (与撮合流程锁序一致: 先 stocks 行后 orders, 防止 tick 外推与下单并发双补)
    $db->prepare('SELECT code FROM stocks WHERE code = :c FOR UPDATE')->execute(['c' => $code]);
    // 加锁后重新读取最新行情字段, 避免使用调用方的旧快照 (并发跳价后按旧价补档)
    $fresh = $db->prepare('SELECT current_price, prev_close, total_shares, mm_base_price FROM stocks WHERE code = :c');
    $fresh->execute(['c' => $code]);
    $fr = $fresh->fetch();
    if ($fr) {
        $stock = array_merge($stock, $fr);
    }
    $ref = (float)$stock['current_price'];
    if ($ref <= 0) {
        return null;
    }
    $base = (float)($stock['mm_base_price'] ?? 0);
    if ($base <= 0) {
        $base = $ref;
    }
    $prec = enginePricePrecision($ref);
    $minStep = pow(10, -$prec);
    $baseStep = max($base * MM_LEVEL_SPREAD_RATE, $minStep * 2);
    $levelQty = max(1, (int)floor((float)$stock['total_shares'] * MM_LEVEL_DEPTH_RATIO));
    $isAshare = (bool)preg_match('/^\d{6}$/', $code);
    $limitUp = $isAshare ? round((float)$stock['prev_close'] * (1.0 + PRICE_LIMIT_RATE), 2) : INF;
    $limitDown = $isAshare ? round((float)$stock['prev_close'] * (1.0 - PRICE_LIMIT_RATE), 2) : -INF;

    // 该侧最外活档价 (现查, 反推凸性序号 i = ((P-base)/baseStep)^(2/3))
    // 卖侧最外 = 最高价 (MAX); 买侧最外 = 最低价 (MIN) —— 用错聚合会导致同价重复补档
    $agg = ($direction === 'SELL') ? 'MAX' : 'MIN';
    $stmtEdge = $db->prepare("
        SELECT COALESCE($agg(price), 0) FROM orders
        WHERE stock_code = :c AND is_system = TRUE AND direction = :d
          AND status IN ('PENDING','PARTIALLY_FILLED') AND remaining_quantity > 0
    ");
    $stmtEdge->execute(['c' => $code, 'd' => $direction]);
    $edge = (float)$stmtEdge->fetchColumn();

    $sysUserId = engineSystemUserId($db);

    if ($direction === 'SELL') {
        if (engineSystemInventory($db, $code) < $levelQty) {
            return null; // 库存耗尽
        }
        $k = $edge > 0
            ? (int)round(pow(max(0.0, ($edge - $base) / $baseStep), 2.0 / 3.0))
            : (int)floor(pow(max(0.0, ($ref - $base) / $baseStep), 2.0 / 3.0));
        $floor = ($edge > 0 ? $edge : $ref) + $minStep;
        $guard = 0;
        do {
            $k++;
            $p = engineRoundPrice($base + $baseStep * pow((float)$k, MM_SPREAD_CONVEXITY), $ref);
            if (++$guard > 50) {
                return null;
            }
        } while ($p <= $floor);
        if ($p > $limitUp) {
            return null; // 超过涨停不再挂
        }
        $oid = enginePlaceSystemLevel($db, $sysUserId, $code, 'SELL', $p, $levelQty);
        return ['order_id' => $oid, 'price' => $p, 'qty' => $levelQty];
    }

    // BUY: 镜像往下, 现金护栏
    $sysCash = (float)$db->query('SELECT cash FROM market_account WHERE id = 1')->fetchColumn();
    $bidNotional = (float)$db->query("
        SELECT COALESCE(SUM(price * remaining_quantity), 0) FROM orders
        WHERE is_system = TRUE AND direction = 'BUY' AND status IN ('PENDING','PARTIALLY_FILLED')
    ")->fetchColumn();
    $k = $edge > 0
        ? (int)round(pow(max(0.0, ($base - $edge) / $baseStep), 2.0 / 3.0))
        : (int)floor(pow(max(0.0, ($base - $ref) / $baseStep), 2.0 / 3.0));
    $ceil = ($edge > 0 ? $edge : $ref) - $minStep;
    $guard = 0;
    do {
        $k++;
        $p = engineRoundPrice($base - $baseStep * pow((float)$k, MM_SPREAD_CONVEXITY), $ref);
        if (++$guard > 50) {
            return null;
        }
    } while ($p >= $ceil);
    if ($p < $limitDown || $p <= 0) {
        return null; // 低于跌停/价格非正不再挂
    }
    if ($bidNotional + $p * $levelQty > $sysCash) {
        return null; // 系统现金护栏
    }
    $oid = enginePlaceSystemLevel($db, $sysUserId, $code, 'BUY', $p, $levelQty);
    return ['order_id' => $oid, 'price' => $p, 'qty' => $levelQty];
}

/**
 * 窗口内外侧补档 (每 Tick 调用): 某侧活档不足 MM_LEVELS_PER_SIDE 时,
 * 通过 engineAppendSystemLevel 在该侧最外侧追加, 直到补满或触发护栏。
 * 休市冻结/熔断/停牌标的自动跳过。返回本轮补档数。
 */
function engineExtendSystemLadder(PDO $db): int {
    TxLock::global($db); // 全市场逐档外推 (tick 内已持全局锁时为 no-op)
    $rows = $db->query("
        SELECT s.code, s.current_price, s.prev_close, s.total_shares, s.mm_base_price,
               COALESCE(a.n, 0) AS live_asks, COALESCE(b.n, 0) AS live_bids
        FROM stocks s
        LEFT JOIN (
            SELECT stock_code, COUNT(*) AS n FROM orders
            WHERE is_system = TRUE AND direction = 'SELL'
              AND status IN ('PENDING','PARTIALLY_FILLED') AND remaining_quantity > 0
            GROUP BY stock_code
        ) a ON a.stock_code = s.code
        LEFT JOIN (
            SELECT stock_code, COUNT(*) AS n FROM orders
            WHERE is_system = TRUE AND direction = 'BUY'
              AND status IN ('PENDING','PARTIALLY_FILLED') AND remaining_quantity > 0
            GROUP BY stock_code
        ) b ON b.stock_code = s.code
        WHERE s.status = 'TRADING' AND (s.code !~ '^[0-9]{6}$' OR s.is_frozen = FALSE)
    ")->fetchAll();
    if (!$rows) {
        return 0;
    }

    $total = 0;
    foreach ($rows as $row) {
        $deficitA = MM_LEVELS_PER_SIDE - (int)$row['live_asks'];
        $deficitB = MM_LEVELS_PER_SIDE - (int)$row['live_bids'];
        if ($deficitA <= 0 && $deficitB <= 0) {
            continue;
        }
        $placed = 0;
        for ($i = 0; $i < $deficitA; $i++) {
            if (engineAppendSystemLevel($db, $row, 'SELL') === null) {
                break;
            }
            $placed++;
        }
        for ($i = 0; $i < $deficitB; $i++) {
            if (engineAppendSystemLevel($db, $row, 'BUY') === null) {
                break;
            }
            $placed++;
        }
        $total += $placed;
    }
    return $total;
}

/**
 * 表膨胀治理 (每 ~5 分钟低频调用一次):
 *  - orders 系统做市单: 只承载当前盘口, 复用机制下正常不堆积, 超出档数的终态冗余行兜底清除;
 *  - orders 玩家单: 终态 (FILLED/CANCELLED/REJECTED) 保留 7 天供查询, 之后清除;
 *  - candles 分钟 K 线: 保留最近 2 天 (前端只画最近 60 根, 2 天绰绰有余), 之后清除。
 * 返回删除行数。
 */
function engineCleanupTables(PDO $db): int {
    TxLock::global($db);
    $deleted = 0;
    try {
        // 1. 系统单: 每标的每方向最多保留 (MM_LEVELS_PER_SIDE + 2) 行, 其余终态行清除
        $deleted += (int)$db->exec("
            DELETE FROM orders o
            USING (
                SELECT id FROM (
                    SELECT id, ROW_NUMBER() OVER (
                        PARTITION BY stock_code, direction ORDER BY (status IN ('PENDING','PARTIALLY_FILLED')) DESC, id DESC
                    ) AS rn
                    FROM orders WHERE is_system = TRUE
                ) t WHERE t.rn > " . (MM_LEVELS_PER_SIDE + 2) . "
            ) x WHERE o.id = x.id
        ");

        // 2. 玩家单: 终态且超过 7 天
        $stmt = $db->prepare("
            DELETE FROM orders
            WHERE is_system = FALSE
              AND status IN ('FILLED','CANCELLED','REJECTED')
              AND updated_at < CURRENT_TIMESTAMP - INTERVAL '7 days'
        ");
        $stmt->execute();
        $deleted += $stmt->rowCount();

        // 3. 分钟 K 线: 仅保留最近 2 天
        $stmtC = $db->prepare("
            DELETE FROM candles
            WHERE period = '1m'
              AND candle_time < CURRENT_TIMESTAMP - INTERVAL '2 days'
        ");
        $stmtC->execute();
        $deleted += $stmtC->rowCount();

        // 4. 行情源健康记录: 保留 7 天
        $deleted += (int)$db->exec("DELETE FROM feed_status WHERE checked_at < CURRENT_TIMESTAMP - INTERVAL '7 days'");

        // 5. 管理日志: 保留 90 天
        $deleted += (int)$db->exec("DELETE FROM admin_logs WHERE created_at < CURRENT_TIMESTAMP - INTERVAL '90 days'");
    } catch (Exception $e) {
        error_log('Table cleanup error: ' . $e->getMessage());
    }
    return $deleted;
}

/**
 * 玩家下单主入口 (现货买卖)
 *  - 市价单 (MARKET): 立即按订单簿最优价成交, 剩余无法成交部分丢弃
 *  - 限价单 (LIMIT): 先撮合可成交部分, 剩余挂入订单簿等待
 * 撮合优先级: 先吃更优价的挂单 (价格优先), 同价先挂先成交 (时间优先)
 * 系统做市单与其他玩家挂单都在同一订单簿中竞争。
 *
 * @return array {success, filled, avg_price, fee, remaining, order_id, message}
 */
function enginePlacePlayerOrder(PDO $db, int $userId, string $code, string $side, string $orderType, float $limitPrice, int $qty, string $clientReqId = ''): array {
    TxLock::stock($db, $code);
    $side = strtoupper($side);          // BUY / SELL
    $orderType = strtoupper($orderType); // MARKET / LIMIT
    if (!in_array($side, ['BUY', 'SELL'], true)) {
        return ['success' => false, 'message' => '无效的交易方向'];
    }
    if ($qty <= 0) {
        return ['success' => false, 'message' => '数量必须为正整数'];
    }

    // 锁股票
    $stmt = $db->prepare('SELECT * FROM stocks WHERE code = :c FOR UPDATE');
    $stmt->execute(['c' => $code]);
    $stock = $stmt->fetch();
    if (!$stock) {
        return ['success' => false, 'message' => '股票不存在'];
    }
    if ($stock['status'] === 'HALTED') {
        return ['success' => false, 'message' => '该标的已停牌'];
    }
    if (!empty($stock['is_frozen'])) {
        return ['success' => false, 'message' => '该标的当前休市冻结，无法交易'];
    }

    // 幂等
    if ($clientReqId !== '') {
        $chk = $db->prepare('SELECT id FROM orders WHERE client_req_id = :r AND user_id = :u');
        $chk->execute(['r' => $clientReqId, 'u' => $userId]);
        if ($chk->fetch()) {
            return ['success' => false, 'message' => '请勿重复提交同一笔订单'];
        }
    }

    $opposite = ($side === 'BUY') ? 'SELL' : 'BUY';
    $filledQty = 0;
    $costSum = 0.0;  // 买方: 累计成交金额; 卖方: 累计成交金额
    $feeSum = 0.0;
    $lastPrice = 0.0;

    // 取对手方挂单: 价格优先 (买方找最低卖价, 卖方找最高买价), 时间优先
    // 注: 休市冻结的标的已在上方拦截 (含市价与限价), 此处仅处理可交易标的
    $orderDir = ($side === 'BUY') ? 'ASC' : 'DESC';
    $priceCond = '';
    if ($orderType === 'LIMIT' && $limitPrice > 0) {
        $priceCond = ($side === 'BUY') ? ' AND price <= :limitp' : ' AND price >= :limitp';
    }
    $sql = "SELECT id, user_id, price, remaining_quantity, is_system
            FROM orders
            WHERE stock_code = :c AND direction = :d AND status IN ('PENDING','PARTIALLY_FILLED')
              AND remaining_quantity > 0 AND (is_system = TRUE OR user_id <> :uid)$priceCond
            ORDER BY price $orderDir, id ASC
            FOR UPDATE";
    $stmt = $db->prepare($sql);
    $params = ['c' => $code, 'd' => $opposite, 'uid' => $userId];
    if ($priceCond !== '') {
        $params['limitp'] = $limitPrice;
    }
    $stmt->execute($params);
    $book = $stmt->fetchAll();

    $remaining = $qty;
    $cursor = 0;
    $extCount = 0;
    // 市价单"吃光即补": 订单簿耗尽时当场外推补档继续吃 (限价单不外推, 剩余转挂单)
    $canExtend = ($orderType === 'MARKET');
    while ($remaining > 0) {
        $rest = null;
        while ($cursor < count($book)) {
            $cand = $book[$cursor];
            if ((int)$cand['remaining_quantity'] > 0) {
                $rest = $cand;
                break;
            }
            $cursor++;
        }

        if ($rest === null) {
            // 对手盘耗尽: 市价单当场补一档 (凸性外推, 价格继续沿曲线走) 并继续撮合
            if ($canExtend && $extCount < 300) {
                $lvl = engineAppendSystemLevel($db, $stock, $opposite);
                if ($lvl === null) {
                    break; // 护栏触发 (涨跌停/库存/现金耗尽), 尽力而为
                }
                $extCount++;
                $restPrice = (float)$lvl['price'];
                $restRemain = (int)$lvl['qty'];
                $take = min($remaining, $restRemain);
                if ($side === 'BUY') {
                    $r = engineSystemSellTo($db, $userId, $code, $restPrice, $take, null);
                } else {
                    $r = engineSystemBuyFrom($db, $userId, $code, $restPrice, $take, null);
                }
                if (!$r['success']) {
                    break;
                }
                $feeSum += (float)$r['fee'];
                // 补出的系统档被本次吃掉的部分置状态
                if ($take >= $restRemain) {
                    $db->prepare("UPDATE orders SET remaining_quantity = 0, filled_quantity = quantity, status = 'FILLED', updated_at = CURRENT_TIMESTAMP WHERE id = :id")
                       ->execute(['id' => $lvl['order_id']]);
                } else {
                    $db->prepare("UPDATE orders SET remaining_quantity = :rr, filled_quantity = quantity - :rr, status = 'PARTIALLY_FILLED', updated_at = CURRENT_TIMESTAMP WHERE id = :id")
                       ->execute(['rr' => $restRemain - $take, 'id' => $lvl['order_id']]);
                }
                $filledQty += $take;
                $costSum += $restPrice * $take;
                $lastPrice = $restPrice;
                $remaining -= $take;
                continue;
            }
            break;
        }

        $cursor++;
        $restPrice = (float)$rest['price'];
        $restRemain = (int)$rest['remaining_quantity'];
        $take = min($remaining, $restRemain);
        if ($take <= 0) {
            continue;
        }

        if ((int)$rest['is_system'] === 1) {
            // 吃系统单: 系统作为对手方结算
            if ($side === 'BUY') {
                $r = engineSystemSellTo($db, $userId, $code, $restPrice, $take, null);
            } else {
                $r = engineSystemBuyFrom($db, $userId, $code, $restPrice, $take, null);
            }
            if (!$r['success']) {
                // 系统侧失败(资金/持仓不足): 跳过该档
                continue;
            }
            $feeSum += (float)$r['fee'];
        } else {
            // 吃玩家单: 玩家之间结算
            $taker = ['user_id' => $userId, 'order_id' => null, 'side' => $side];
            $maker = ['user_id' => (int)$rest['user_id'], 'order_id' => (int)$rest['id'], 'side' => $opposite];
            $r = enginePlayerMatch($db, $taker, $maker, $code, $restPrice, $take);
            if (!$r['success']) {
                continue;
            }
            $feeSum += engineFee(round($restPrice * $take, 2));
        }

        // 更新对手挂单剩余量
        $newRestRemain = $restRemain - $take;
        if ($newRestRemain <= 0) {
            $db->prepare("UPDATE orders SET remaining_quantity = 0, filled_quantity = quantity, status = 'FILLED', updated_at = CURRENT_TIMESTAMP WHERE id = :id")
               ->execute(['id' => $rest['id']]);
        } else {
            $db->prepare("UPDATE orders SET remaining_quantity = :rr, filled_quantity = quantity - :rr, status = 'PARTIALLY_FILLED', updated_at = CURRENT_TIMESTAMP WHERE id = :id")
               ->execute(['rr' => $newRestRemain, 'id' => $rest['id']]);
        }

        $filledQty += $take;
        $costSum += $restPrice * $take;
        $lastPrice = $restPrice;
        $remaining -= $take;
    }

    $avgPrice = $filledQty > 0 ? round($costSum / $filledQty, 4) : 0.0;

    // 玩家自身的挂单记录 (记录本次下单)
    $recPrice = $filledQty > 0 ? $avgPrice : ($limitPrice > 0 ? $limitPrice : (float)$stock['current_price']);
    $status = 'FILLED';
    $restQty = 0;
    if ($remaining > 0 && $orderType === 'LIMIT') {
        $status = ($filledQty > 0) ? 'PARTIALLY_FILLED' : 'PENDING';
        $restQty = $remaining;
    } elseif ($remaining > 0) {
        $status = ($filledQty > 0) ? 'PARTIALLY_FILLED' : 'REJECTED';
    }

    // 卖单超挂防护: 挂单剩余量 + 该用户已有在挂卖单剩余量 不得超过可用持仓, 否则可能超卖
    $recQty = $qty;
    if ($restQty > 0 && $side === 'SELL') {
        $stmtRest = $db->prepare("
            SELECT COALESCE(SUM(remaining_quantity), 0) FROM orders
            WHERE user_id = :u AND stock_code = :c AND direction = 'SELL' AND is_system = FALSE
              AND status IN ('PENDING','PARTIALLY_FILLED') AND remaining_quantity > 0
        ");
        $stmtRest->execute(['u' => $userId, 'c' => $code]);
        $alreadyResting = (int)$stmtRest->fetchColumn();
        $stmtAvail = $db->prepare("SELECT COALESCE(available_quantity, 0) FROM positions WHERE user_id = :u AND stock_code = :c AND position_type = 'LONG' FOR UPDATE");
        $stmtAvail->execute(['u' => $userId, 'c' => $code]);
        $avail = (int)$stmtAvail->fetchColumn();
        if ($avail < $restQty + $alreadyResting) {
            if ($filledQty <= 0) {
                return ['success' => false, 'message' => '可用持仓不足：已挂卖单 ' . $alreadyResting . ' 股，本次可挂 ' . max(0, $avail - $alreadyResting) . ' 股'];
            }
            $restQty = max(0, $avail - $alreadyResting);
            $status = $restQty > 0 ? 'PARTIALLY_FILLED' : 'FILLED';
            // 未挂出的部分视为未受理, 订单量同步为"实际受理量" (filled + remaining), 保证订单账目自洽
            $recQty = $filledQty + $restQty;
        }
    }

    $ins = $db->prepare("
        INSERT INTO orders (user_id, stock_code, direction, order_type, price, quantity, remaining_quantity, filled_quantity, status, client_req_id, is_system)
        VALUES (:uid, :c, :dir, :ot, :p, :q, :rq, :fq, :st, :req, FALSE) RETURNING id
    ");
    $ins->execute([
        'uid' => $userId, 'c' => $code, 'dir' => $side, 'ot' => $orderType,
        'p' => $recPrice, 'q' => $recQty, 'rq' => $restQty, 'fq' => $filledQty,
        'st' => $status, 'req' => ($clientReqId !== '' ? $clientReqId : null),
    ]);
    $playerOrderId = (int)$ins->fetchColumn();

    $msg = $filledQty > 0
        ? sprintf('成交 %d 股 @ 均价 ¥%s，手续费 ¥%s%s', $filledQty, number_format($avgPrice, 2), number_format($feeSum, 2),
            $restQty > 0 ? "，剩余 {$restQty} 股挂单等待" : '')
        : ($status === 'PENDING' ? '已挂单等待成交' : '无对手盘可成交，订单未成交');

    return [
        'success'      => ($filledQty > 0 || $status === 'PENDING'),
        'filled'       => $filledQty,
        'avg_price'    => $avgPrice,
        'fee'          => round($feeSum, 2),
        'remaining'    => $restQty,
        'order_id'     => $playerOrderId,
        'message'      => $msg,
    ];
}

// ==============================================================================
// 融券做空引擎 (借券双轨 / 平仓 / 强制平仓巡检)
// ==============================================================================

/**
 * 维持保证金巡检与自动强制平仓
 * 供 market.php 每个 Tick 或交易前后调用
 */
function executeLiquidationCheck(PDO $db): array {
    TxLock::global($db); // 全市场空头巡检 (tick 内已持全局锁时为 no-op)
    $stmtPos = $db->query('
        SELECT p.id, p.user_id, p.stock_code, p.quantity, p.avg_cost, p.locked_margin,
               p.borrowed_system, p.borrowed_player,
               s.name AS stock_name, s.current_price, s.prev_close, s.liquidity_depth
        FROM positions p
        JOIN stocks s ON p.stock_code = s.code
        WHERE p.position_type = \'SHORT\' AND p.quantity > 0
        FOR UPDATE OF p
    ');
    $shortPositions = $stmtPos->fetchAll();
    $liquidated = [];

    foreach ($shortPositions as $pos) {
        $posId = (int)$pos['id'];
        $userId = (int)$pos['user_id'];
        $code = $pos['stock_code'];
        $qty = (int)$pos['quantity'];
        $avgCost = (float)$pos['avg_cost'];
        $lockedMargin = (float)$pos['locked_margin'];
        $curPrice = (float)$pos['current_price'];
        $depth = max(1000, (int)$pos['liquidity_depth']);

        // 浮动盈亏 = (开仓均价 - 现价) * 数量
        $floatingPnl = round(($avgCost - $curPrice) * $qty, 2);
        // 当前持仓净值 = 锁定保证金 + 浮动盈亏
        $equity = $lockedMargin + $floatingPnl;
        $notionalValue = round($curPrice * $qty, 2);

        // 维持保证金比例 = 净值 / 名义市值
        $marginRatio = ($notionalValue > 0) ? ($equity / $notionalValue) : 1.0;

        // 如果保证金比例低于维持保证金阈值 (默认 30%)，触发强制平仓！
        if ($marginRatio < MAINTENANCE_MARGIN_RATE) {
            // 锁定用户资金行
            $stmtU = $db->prepare('SELECT balance, locked_margin FROM users WHERE id = :id FOR UPDATE');
            $stmtU->execute(['id' => $userId]);
            $userRow = $stmtU->fetch();

            $penaltyFee = round($notionalValue * 0.005, 2); // 0.5% 强平惩罚违约金
            $returnFund = max(0.0, round($equity - $penaltyFee, 2));

            // 守恒: 玩家总变化 = 退回资金 - 释放的锁定保证金 (亏损以锁定保证金为上限)
            // 系统按用户净变化反向记账, 亏损超过保证金时不得多吞 (否则现金守恒被破坏)
            $userDelta       = round($returnFund - $lockedMargin, 2);
            $marketDelta     = -$userDelta;
            $realizedPnlPart = round($marketDelta - $penaltyFee, 2);

            $newBal = round((float)$userRow['balance'] + $returnFund, 4);
            $newLock = max(0.0, round((float)$userRow['locked_margin'] - $lockedMargin, 4));

            // 更新用户资金
            $stmtUpU = $db->prepare('UPDATE users SET balance = :b, locked_margin = :lm, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
            $stmtUpU->execute(['b' => $newBal, 'lm' => $newLock, 'id' => $userId]);

            // 借系统券池的存量在强平时归还库存 (股票守恒; 借玩家券为合成头寸, 无需归还)
            if ((int)$pos['borrowed_system'] > 0) {
                $db->prepare('UPDATE market_inventory SET quantity = quantity + :q, updated_at = CURRENT_TIMESTAMP WHERE stock_code = :c')
                   ->execute(['q' => (int)$pos['borrowed_system'], 'c' => $code]);
            }

            // 删除该空头持仓
            $stmtDel = $db->prepare('DELETE FROM positions WHERE id = :id');
            $stmtDel->execute(['id' => $posId]);

            // 写入成交记录 (方向为 LIQUIDATION)
            $stmtTr = $db->prepare('
                INSERT INTO trades (user_id, stock_code, direction, price, quantity, amount, fee, pnl)
                VALUES (:uid, :code, \'LIQUIDATION\', :p, :q, :amt, :fee, :pnl) RETURNING id
            ');
            $stmtTr->execute([
                'uid' => $userId,
                'code' => $code,
                'p' => $curPrice,
                'q' => $qty,
                'amt' => $notionalValue,
                'fee' => $penaltyFee,
                'pnl' => $userDelta
            ]);
            $trId = $stmtTr->fetchColumn();

            // 写入账目流水
            $stmtLedger = $db->prepare('
                INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, ref_id, description)
                VALUES (:uid, \'LIQUIDATION\', :amt, :bal, :lm, \'LIQUIDATION\', :ref, :desc)
            ');
            $stmtLedger->execute([
                'uid' => $userId,
                'amt' => $returnFund,
                'bal' => $newBal,
                'lm' => $newLock,
                'ref' => (string)$trId,
                'desc' => sprintf('【系统强制平仓】空头持仓 %s (%s) 维持担保比例跌破 30%% (当前 %.2f%%)，按现价 ¥%s 强平 %d 股，退回剩余保证金 ¥%s', 
                    $pos['stock_name'], $code, $marginRatio * 100, $curPrice, $qty, $returnFund)
            ]);

            // 系统作为空头对手方吸收净盈亏, 并收取强平违约金 (守恒: 玩家净变化 userDelta, 系统严格反向)
            $db->prepare('UPDATE market_account SET cash = cash + :md, short_fee_income = short_fee_income + :pen, realized_pnl = realized_pnl + :rp, updated_at = CURRENT_TIMESTAMP WHERE id = 1')
               ->execute(['md' => $marketDelta, 'pen' => $penaltyFee, 'rp' => $realizedPnlPart]);

            // 强平买券平仓产生的推高买压
            $pressure = min(0.09, ($qty / $depth) * MARKET_SENSITIVITY);
            $newPrice = round($curPrice * (1.0 + $pressure), 2);
            $limitUp = round((float)$pos['prev_close'] * (1.0 + PRICE_LIMIT_RATE), 2);
            $finalPrice = min($limitUp, $newPrice);

            $stmtUpSt = $db->prepare('UPDATE stocks SET current_price = :p, volume = volume + :v, updated_at = CURRENT_TIMESTAMP WHERE code = :c');
            $stmtUpSt->execute(['p' => $finalPrice, 'v' => $qty, 'c' => $code]);

            // 自动发布逼空/强平市场事件
            $stmtEv = $db->prepare('
                INSERT INTO market_events (title, content, category, source_type, stock_code, impact_factor, duration_sec, expires_at)
                VALUES (:t, :c, \'SHORT_SQUEEZE\', \'PLAYER_ACTION\', :code, 0.03, 180, CURRENT_TIMESTAMP + INTERVAL \'180 seconds\')
            ');
            $stmtEv->execute([
                't' => sprintf('市场异动：【%s】触发空头逼空强制平仓！', $pos['stock_name']),
                'c' => sprintf('股票 %s (%s) 因价格快速冲高，空头维持保证金比例不足引发系统连环强平买入，推动股价进一步反弹！', $pos['stock_name'], $code),
                'code' => $code
            ]);

            $liquidated[] = [
                'user_id' => $userId,
                'stock_code' => $code,
                'quantity' => $qty,
                'price' => $curPrice,
                'loss' => -$floatingPnl
            ];
        }
    }

    return $liquidated;
}



// ==============================================================================
// HTTP 入口: 现货买卖 (旧网址 /api/trade.php → api.php 路由至此)
// ==============================================================================
function tradeDispatch(): void {
$action = $_GET['action'] ?? '';
$user = requireAuth();
$db = DB::getConnection();
$input = getJsonInput();

switch ($action) {
    case 'buy':
        $stockCode = trim($input['stock_code'] ?? '');
        $quantity = (int)($input['quantity'] ?? 0);
        $clientReqId = trim($input['client_req_id'] ?? '');
        $orderType = strtoupper(trim($input['order_type'] ?? 'MARKET'));
        $limitPrice = (float)($input['limit_price'] ?? 0);

        if (empty($stockCode) || $quantity <= 0) {
            errorResponse('请输入合法的股票代码和买入数量 (正整数)');
        }
        if (!in_array($orderType, ['MARKET', 'LIMIT'], true)) {
            errorResponse('无效的订单类型，仅支持 MARKET 或 LIMIT');
        }
        if ($orderType === 'LIMIT' && (!is_finite($limitPrice) || $limitPrice <= 0)) {
            errorResponse('限价单请提供有效的委托价格 (大于 0)');
        }

        assertMarketOpen($db);

        DB::beginTransaction();
        try {
            // 2.0 架构：走订单簿撮合引擎 (系统单 + 玩家单)
            $res = enginePlacePlayerOrder($db, (int)$user['id'], $stockCode, 'BUY', $orderType, $limitPrice, $quantity, $clientReqId);

            if (!$res['success']) {
                DB::rollBack();
                errorResponse($res['message']);
            }

            // 成交后重新查询用户可用余额与股票最新现价
            $stmtBal = $db->prepare('SELECT balance FROM users WHERE id = :id');
            $stmtBal->execute(['id' => $user['id']]);
            $newBalance = round((float)$stmtBal->fetchColumn(), 4);

            $stmtStock = $db->prepare('SELECT name, current_price FROM stocks WHERE code = :code');
            $stmtStock->execute(['code' => $stockCode]);
            $stockRow = $stmtStock->fetch();
            $stockName = $stockRow ? $stockRow['name'] : $stockCode;
            $newMarketPrice = $stockRow ? (float)$stockRow['current_price'] : 0.0;

            DB::commit();

            jsonResponse([
                'trade_id' => (int)$res['order_id'],
                'order_id' => (int)$res['order_id'],
                'stock_code' => $stockCode,
                'stock_name' => $stockName,
                'direction' => 'BUY',
                'executed_price' => round((float)$res['avg_price'], 2),
                'new_market_price' => $newMarketPrice,
                'quantity' => (int)$res['filled'],
                'trade_amount' => round((float)$res['avg_price'] * (int)$res['filled'], 2),
                'fee' => (float)$res['fee'],
                'balance' => $newBalance,
                'remaining_quantity' => 0,
                'remaining' => (int)$res['remaining']
            ], $res['message']);

        } catch (Exception $e) {
            DB::rollBack();
            error_log('Buy error: ' . $e->getMessage());
            errorResponse('买入交易失败，请稍后重试或联系管理员', 500);
        }
        break;

    case 'sell':
        $stockCode = trim($input['stock_code'] ?? '');
        $quantity = (int)($input['quantity'] ?? 0);
        $clientReqId = trim($input['client_req_id'] ?? '');
        $orderType = strtoupper(trim($input['order_type'] ?? 'MARKET'));
        $limitPrice = (float)($input['limit_price'] ?? 0);

        if (empty($stockCode) || $quantity <= 0) {
            errorResponse('请输入合法的股票代码和卖出数量 (正整数)');
        }
        if (!in_array($orderType, ['MARKET', 'LIMIT'], true)) {
            errorResponse('无效的订单类型，仅支持 MARKET 或 LIMIT');
        }
        if ($orderType === 'LIMIT' && (!is_finite($limitPrice) || $limitPrice <= 0)) {
            errorResponse('限价单请提供有效的委托价格 (大于 0)');
        }

        assertMarketOpen($db);

        DB::beginTransaction();
        try {
            // 先取持仓均价 (全部卖出后持仓行会被删除, 实现盈亏需要事前快照)
            $stmtCost = $db->prepare("SELECT COALESCE(avg_cost, 0) FROM positions WHERE user_id = :uid AND stock_code = :code AND position_type = 'LONG'");
            $stmtCost->execute(['uid' => $user['id'], 'code' => $stockCode]);
            $avgCostBefore = (float)$stmtCost->fetchColumn();

            // 2.0 架构：走订单簿撮合引擎 (系统单 + 玩家单)
            $res = enginePlacePlayerOrder($db, (int)$user['id'], $stockCode, 'SELL', $orderType, $limitPrice, $quantity, $clientReqId);

            if (!$res['success']) {
                DB::rollBack();
                errorResponse($res['message']);
            }

            // 成交后重新查询用户可用余额、股票最新现价与剩余持仓
            $stmtBal = $db->prepare('SELECT balance FROM users WHERE id = :id');
            $stmtBal->execute(['id' => $user['id']]);
            $newBalance = round((float)$stmtBal->fetchColumn(), 4);

            $stmtStock = $db->prepare('SELECT name, current_price FROM stocks WHERE code = :code');
            $stmtStock->execute(['code' => $stockCode]);
            $stockRow = $stmtStock->fetch();
            $stockName = $stockRow ? $stockRow['name'] : $stockCode;
            $newMarketPrice = $stockRow ? (float)$stockRow['current_price'] : 0.0;

            $stmtPos = $db->prepare("SELECT COALESCE(quantity, 0) FROM positions WHERE user_id = :uid AND stock_code = :code AND position_type = 'LONG'");
            $stmtPos->execute(['uid' => $user['id'], 'code' => $stockCode]);
            $remainingQty = (int)$stmtPos->fetchColumn();

            // 实现盈亏 = (成交均价 - 持仓成本) × 成交量 - 手续费 (供 MCP sell_stock 等消费)
            $realizedPnl = round(((float)$res['avg_price'] - $avgCostBefore) * (int)$res['filled'] - (float)$res['fee'], 2);

            DB::commit();

            jsonResponse([
                'trade_id' => (int)$res['order_id'],
                'order_id' => (int)$res['order_id'],
                'stock_code' => $stockCode,
                'stock_name' => $stockName,
                'direction' => 'SELL',
                'executed_price' => round((float)$res['avg_price'], 2),
                'new_market_price' => $newMarketPrice,
                'quantity' => (int)$res['filled'],
                'trade_amount' => round((float)$res['avg_price'] * (int)$res['filled'], 2),
                'fee' => (float)$res['fee'],
                'realized_pnl' => $realizedPnl,
                'balance' => $newBalance,
                'remaining_quantity' => $remainingQty,
                'remaining' => (int)$res['remaining']
            ], $res['message']);

        } catch (Exception $e) {
            DB::rollBack();
            error_log('Sell error: ' . $e->getMessage());
            errorResponse('卖出交易失败，请稍后重试或联系管理员', 500);
        }
        break;

    case 'cancel_order':
        // 撤销本人未成交挂单 (限价单; 撤单后不再占用"在挂量"额度)
        $orderId = (int)($input['order_id'] ?? 0);
        if ($orderId <= 0) {
            errorResponse('请提供合法的订单号');
        }
        assertMarketOpen($db);

        DB::beginTransaction();
        try {
            $stmtOrd = $db->prepare('SELECT id, stock_code, status FROM orders WHERE id = :id AND user_id = :uid AND is_system = FALSE');
            $stmtOrd->execute(['id' => $orderId, 'uid' => $user['id']]);
            $ord = $stmtOrd->fetch();
            if (!$ord) {
                DB::rollBack();
                errorResponse('订单不存在或无权操作');
            }
            TxLock::stock($db, $ord['stock_code']);

            $stmtOrd = $db->prepare("SELECT id, stock_code, direction, price, remaining_quantity, status FROM orders WHERE id = :id AND user_id = :uid AND is_system = FALSE FOR UPDATE");
            $stmtOrd->execute(['id' => $orderId, 'uid' => $user['id']]);
            $ord = $stmtOrd->fetch();
            if (!$ord || !in_array($ord['status'], ['PENDING', 'PARTIALLY_FILLED'], true)) {
                DB::rollBack();
                errorResponse('该订单当前状态不可撤销');
            }
            $db->prepare("UPDATE orders SET status = 'CANCELLED', updated_at = CURRENT_TIMESTAMP WHERE id = :id AND status IN ('PENDING','PARTIALLY_FILLED')")
               ->execute(['id' => $orderId]);
            DB::commit();
            jsonResponse([
                'order_id' => $orderId,
                'stock_code' => $ord['stock_code'],
                'direction' => $ord['direction'],
                'cancelled_quantity' => (int)$ord['remaining_quantity'],
            ], '撤单成功');
        } catch (Exception $e) {
            DB::rollBack();
            error_log('Cancel order error: ' . $e->getMessage());
            errorResponse('撤单失败，请稍后重试', 500);
        }
        break;

    default:
        errorResponse('未知的交易操作', 404);
        break;
}

}


// ==============================================================================
// HTTP 入口: 融券做空 (旧网址 /api/short.php → api.php 路由至此)
// ==============================================================================
function shortDispatch(): void {
    $user = requireAuth();
    $db = DB::getConnection();
    $action = $_GET['action'] ?? '';
    $input = getJsonInput();

    switch ($action) {
        case 'open':
            // 开仓做空 (融券卖出)
            $stockCode = trim($input['stock_code'] ?? '');
            $quantity = (int)($input['quantity'] ?? 0);
            $clientReqId = trim($input['client_req_id'] ?? '');
            // 借券来源: PLAYER=借玩家券 (费率低, 收益归出借玩家), SYSTEM=借系统券 (默认)
            $borrowSource = strtoupper(trim($input['borrow_source'] ?? 'SYSTEM'));
            if (!in_array($borrowSource, ['PLAYER', 'SYSTEM'], true)) {
                $borrowSource = 'SYSTEM';
            }

            if (empty($stockCode) || $quantity <= 0) {
                errorResponse('请输入合法的股票代码和做空股数 (正整数)');
            }

            assertMarketOpen($db);

            DB::beginTransaction();
            TxLock::stock($db, $stockCode);
            try {
                if (!empty($clientReqId)) {
                    $stmtReq = $db->prepare('SELECT id FROM orders WHERE client_req_id = :req AND user_id = :uid');
                    $stmtReq->execute(['req' => $clientReqId, 'uid' => $user['id']]);
                    if ($stmtReq->fetch()) {
                        DB::rollBack();
                        errorResponse('请勿重复提交同一笔做空订单');
                    }
                }

                $stmtStock = $db->prepare('SELECT * FROM stocks WHERE code = :code FOR UPDATE');
                $stmtStock->execute(['code' => $stockCode]);
                $stock = $stmtStock->fetch();

                if (!$stock) {
                    DB::rollBack();
                    errorResponse('股票不存在: ' . htmlspecialchars($stockCode));
                }
                if ($stock['status'] !== 'TRADING') {
                    DB::rollBack();
                    errorResponse('该股票目前不可交易 (状态: ' . $stock['status'] . ')');
                }
                if (!empty($stock['is_frozen'])) {
                    DB::rollBack();
                    errorResponse('该标的当前休市冻结，无法做空');
                }

                $curPrice = (float)$stock['current_price'];
                $prevClose = (float)$stock['prev_close'];
                $depth = max(1000, (int)$stock['liquidity_depth']);

                // 2.3 阶梯解锁校验：检查全服玩家人数是否达到解禁门槛
                $playerCount = max(1, (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'user'")->fetchColumn());
                $requiredUsers = (int)($stock['unlock_required_users'] ?? 1);
                if ($requiredUsers > $playerCount) {
                    DB::rollBack();
                    errorResponse(sprintf('【尚未解禁】当前全服玩家仅 %d 人，该股票需全服满 %d 人方可解禁做空！快叫群友注册进场解锁！', $playerCount, $requiredUsers), 400);
                }

                // 2.5 融券借券池额度校验：券池容量随全服总资金动态扩容
                $totalCapital = (float)$db->query("SELECT COALESCE(SUM(balance + locked_margin), 0) FROM users WHERE role <> 'system'")->fetchColumn();
                $capitalMultiplier = max(1.0, 1.0 + ($totalCapital - 2000000.0) / 10000000.0);
                $maxShortShares = (int)(($stock['max_short_shares'] ?? 60000) * $capitalMultiplier);
                $stmtShortHeld = $db->prepare("SELECT COALESCE(SUM(quantity), 0) FROM positions WHERE stock_code = :code AND position_type = 'SHORT'");
                $stmtShortHeld->execute(['code' => $stockCode]);
                $totalBorrowedShort = (int)$stmtShortHeld->fetchColumn();

                $availableShortShares = max(0, $maxShortShares - $totalBorrowedShort);
                if ($quantity > $availableShortShares) {
                    DB::rollBack();
                    errorResponse(sprintf('【融券池已枯竭】%s(%s) 全服融券池借券上限为 %s 股，已被做空借出 %s 股，剩余可融券额度仅剩 %s 股！无法继续做空 %d 股。',
                        $stock['name'], $stockCode, number_format($maxShortShares), number_format($totalBorrowedShort), number_format($availableShortShares), $quantity), 400, [
                        'available_short_shares' => $availableShortShares,
                        'max_short_shares' => $maxShortShares,
                        'borrowed_short_shares' => $totalBorrowedShort
                    ]);
                }

                // 初始保证金需求 = 现价 * 数量 * 保证金率 (100%)
                $notional = round($curPrice * $quantity, 2);
                $requiredMargin = round($notional * SHORT_MARGIN_RATE, 2);
                $fee = SELL_FEE_RATE > 0 ? max(5.0, round($notional * SELL_FEE_RATE, 2)) : 0.0;

                // ----------------------------------------------------------
                // 2.0 借券来源解析 (PLAYER=借玩家券 / SYSTEM=借系统券)
                // 借券费: 按天一次性计提, 名义金额 × 对应费率
                // ----------------------------------------------------------
                $lenders = [];        // 借玩家券时: [['user_id','available'], ...]
                $borrowFee = 0.0;
                $borrowedFromPlayer = 0; // 实际向玩家借到的券量

                if ($borrowSource === 'PLAYER') {
                    // 汇总除自己外其它玩家的 LONG 可借持仓 (available_quantity)
                    $stmtLend = $db->prepare('
                        SELECT p.user_id, p.available_quantity
                        FROM positions p
                        JOIN users u ON u.id = p.user_id
                        WHERE p.stock_code = :c AND p.position_type = \'LONG\'
                          AND p.user_id <> :uid AND p.available_quantity > 0 AND u.role = \'user\'
                        ORDER BY p.available_quantity DESC
                        FOR UPDATE OF p
                    ');
                    $stmtLend->execute(['c' => $stockCode, 'uid' => $user['id']]);
                    $lenderRows = $stmtLend->fetchAll();

                    $totalLendable = 0;
                    foreach ($lenderRows as $lr) {
                        $totalLendable += (int)$lr['available_quantity'];
                    }
                    // 可借玩家券不足请求量: 转为借系统券
                    if ($totalLendable < $quantity) {
                        $borrowSource = 'SYSTEM';
                    } else {
                        // 按请求量在出借人之间顺序分配借券额度
                        $need = $quantity;
                        foreach ($lenderRows as $lr) {
                            if ($need <= 0) {
                                break;
                            }
                            $take = min($need, (int)$lr['available_quantity']);
                            $lenders[] = ['user_id' => (int)$lr['user_id'], 'available' => $take];
                            $need -= $take;
                        }
                        $borrowedFromPlayer = $quantity;
                    }
                }

                if ($borrowSource === 'SYSTEM') {
                    // 从系统券池扣减, 券池不足则拒绝
                    $stmtInv = $db->prepare('SELECT quantity FROM market_inventory WHERE stock_code = :c FOR UPDATE');
                    $stmtInv->execute(['c' => $stockCode]);
                    $invQty = $stmtInv->fetchColumn();
                    $invQty = $invQty === false ? 0 : (int)$invQty;
                    if ($invQty < $quantity) {
                        DB::rollBack();
                        errorResponse(sprintf('系统券池不足：%s(%s) 当前仅剩 %s 股可借，无法做空 %d 股。',
                            $stock['name'], $stockCode, number_format($invQty), $quantity), 400, [
                            'available_system_shares' => $invQty
                        ]);
                    }
                    $borrowFee = round($notional * SHORT_BORROW_FEE_SYSTEM, 2);
                } else {
                    // 借玩家券: 费率低, 收益归出借玩家
                    $borrowFee = round($notional * SHORT_BORROW_FEE_PLAYER, 2);
                }

                $totalLock = round($requiredMargin + $fee + $borrowFee, 2);

                $stmtU = $db->prepare('SELECT balance, locked_margin FROM users WHERE id = :id FOR UPDATE');
                $stmtU->execute(['id' => $user['id']]);
                $uBal = $stmtU->fetch();
                $availBalance = (float)$uBal['balance'];

                if ($availBalance < $totalLock) {
                    DB::rollBack();
                    errorResponse(sprintf('做空可用保证金不足。需要: ¥%s (含手续费 ¥%s, 借券费 ¥%s)，当前可用: ¥%s',
                        number_format($totalLock, 2), number_format($fee, 2), number_format($borrowFee, 2), number_format($availBalance, 2)));
                }

                // 扣减可用资金 (保证金 + 手续费 + 借券费)，保证金转入锁定
                $newBal = round($availBalance - $totalLock, 4);
                $newLock = round((float)$uBal['locked_margin'] + $requiredMargin, 4);

                $stmtUpU = $db->prepare('UPDATE users SET balance = :b, locked_margin = :lm, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
                $stmtUpU->execute(['b' => $newBal, 'lm' => $newLock, 'id' => $user['id']]);

                // 更新/建立空头持仓 (同时登记借券来源计数: 股票守恒依赖 borrowed_system)
                $addSystem = $borrowSource === 'SYSTEM' ? $quantity : 0;
                $addPlayer = $borrowSource === 'PLAYER' ? $quantity : 0;

                $stmtPos = $db->prepare('
                    SELECT id, quantity, avg_cost, locked_margin 
                    FROM positions 
                    WHERE user_id = :uid AND stock_code = :c AND position_type = \'SHORT\' 
                    FOR UPDATE
                ');
                $stmtPos->execute(['uid' => $user['id'], 'c' => $stockCode]);
                $shortPos = $stmtPos->fetch();

                if ($shortPos) {
                    $oldQty = (int)$shortPos['quantity'];
                    $oldCost = (float)$shortPos['avg_cost'];
                    $oldMargin = (float)$shortPos['locked_margin'];
                    $newQty = $oldQty + $quantity;
                    $newCost = round(($oldQty * $oldCost + $notional) / $newQty, 4);
                    $newPosMargin = round($oldMargin + $requiredMargin, 2);

                    $stmtUpP = $db->prepare('
                        UPDATE positions SET 
                            quantity = :q, 
                            available_quantity = :q, 
                            avg_cost = :c, 
                            locked_margin = :lm,
                            borrowed_system = borrowed_system + :bs,
                            borrowed_player = borrowed_player + :bp,
                            updated_at = CURRENT_TIMESTAMP 
                        WHERE id = :id
                    ');
                    $stmtUpP->execute(['q' => $newQty, 'c' => $newCost, 'lm' => $newPosMargin, 'bs' => $addSystem, 'bp' => $addPlayer, 'id' => $shortPos['id']]);
                } else {
                    $newQty = $quantity;
                    $newCost = $curPrice;
                    $newPosMargin = $requiredMargin;

                    $stmtInsP = $db->prepare('
                        INSERT INTO positions (user_id, stock_code, position_type, quantity, available_quantity, avg_cost, locked_margin, borrowed_system, borrowed_player)
                        VALUES (:uid, :c, \'SHORT\', :q, :q, :cost, :lm, :bs, :bp)
                    ');
                    $stmtInsP->execute([
                        'uid' => $user['id'],
                        'c' => $stockCode,
                        'q' => $newQty,
                        'cost' => $newCost,
                        'lm' => $newPosMargin,
                        'bs' => $addSystem,
                        'bp' => $addPlayer
                    ]);
                }

                // 写入订单与成交 (记录借券来源)
                $stmtOrd = $db->prepare('
                    INSERT INTO orders (user_id, stock_code, direction, order_type, price, quantity, filled_quantity, status, client_req_id, borrow_source)
                    VALUES (:uid, :code, \'SHORT_OPEN\', \'MARKET\', :p, :q, :fq, \'FILLED\', :req, :bs) RETURNING id
                ');
                $stmtOrd->execute([
                    'uid' => $user['id'],
                    'code' => $stockCode,
                    'p' => $curPrice,
                    'q' => $quantity,
                    'fq' => $quantity,
                    'req' => $clientReqId ?: null,
                    'bs' => $borrowSource
                ]);
                $ordId = $stmtOrd->fetchColumn();

                $stmtTr = $db->prepare('
                    INSERT INTO trades (order_id, user_id, stock_code, direction, price, quantity, amount, fee, pnl)
                    VALUES (:oid, :uid, :code, \'SHORT_OPEN\', :p, :q, :amt, :fee, 0) RETURNING id
                ');
                $stmtTr->execute([
                    'oid' => $ordId,
                    'uid' => $user['id'],
                    'code' => $stockCode,
                    'p' => $curPrice,
                    'q' => $quantity,
                    'amt' => $notional,
                    'fee' => $fee
                ]);
                $trId = $stmtTr->fetchColumn();

                // 记账流水
                $stmtLedger = $db->prepare('
                    INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, ref_id, description)
                    VALUES (:uid, \'SHORT_MARGIN_LOCK\', :amt, :bal, :lm, \'TRADE\', :ref, :desc)
                ');
                $stmtLedger->execute([
                    'uid' => $user['id'],
                    'amt' => -$totalLock,
                    'bal' => $newBal,
                    'lm' => $newLock,
                    'ref' => (string)$trId,
                    'desc' => sprintf('开仓做空 %s (%s) %d 股 @ ¥%s，锁定保证金 ¥%s，手续费 ¥%s，借券费 ¥%s (来源: %s)',
                        $stock['name'], $stockCode, $quantity, $curPrice, $requiredMargin, $fee, $borrowFee,
                        $borrowSource === 'PLAYER' ? '玩家券' : '系统券')
                ]);

                // ----------------------------------------------------------
                // 借券费结算: 系统券归系统账户 / 玩家券按出借比例分给各出借玩家
                // ----------------------------------------------------------
                if ($borrowFee > 0) {
                    if ($borrowSource === 'SYSTEM') {
                        // 系统券池扣减 + 借券费归系统账户
                        $stmtUpInv = $db->prepare('UPDATE market_inventory SET quantity = quantity - :q, updated_at = CURRENT_TIMESTAMP WHERE stock_code = :c');
                        $stmtUpInv->execute(['q' => $quantity, 'c' => $stockCode]);

                        $db->prepare('UPDATE market_account SET cash = cash + :fee, short_fee_income = short_fee_income + :fee, updated_at = CURRENT_TIMESTAMP WHERE id = 1')
                           ->execute(['fee' => $borrowFee]);
                    } else {
                        // 借玩家券: 按各出借人借出比例分配借券费, 直接入其可用余额
                        // 守恒: 分配取剩余额递减 (末位吸收舍入差), 尾声零星余额归系统账户, 不得凭空增减
                        // 锁序: 先按分配顺序算份额, 再按 user_id 升序加锁入账 (跨标的并发时锁序一致, 杜绝 ABBA)
                        $remaining = round($borrowFee, 2);
                        $lenderCount = count($lenders);
                        $shareMap = [];   // user_id => ['share' => x, 'available' => n]
                        foreach ($lenders as $idx => $lender) {
                            if ($idx === $lenderCount - 1) {
                                $share = $remaining;
                            } else {
                                $share = min(round($borrowFee * ($lender['available'] / $borrowedFromPlayer), 2), $remaining);
                            }
                            if ($share <= 0) {
                                continue;
                            }
                            $remaining = round($remaining - $share, 2);
                            $shareMap[(int)$lender['user_id']] = [
                                'share' => $share,
                                'available' => (int)$lender['available'],
                            ];
                        }
                        ksort($shareMap);

                        foreach ($shareMap as $lenderId => $entry) {
                            $share = $entry['share'];

                            $stmtLU = $db->prepare('SELECT balance, locked_margin FROM users WHERE id = :id FOR UPDATE');
                            $stmtLU->execute(['id' => $lenderId]);
                            $lenderU = $stmtLU->fetch();
                            $lenderNewBal = round((float)$lenderU['balance'] + $share, 4);
                            $db->prepare('UPDATE users SET balance = :b, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
                               ->execute(['b' => $lenderNewBal, 'id' => $lenderId]);

                            $stmtLLedger = $db->prepare('
                                INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, ref_id, description)
                                VALUES (:uid, \'BORROW_INCOME\', :amt, :bal, :lm, \'TRADE\', :ref, :desc)
                            ');
                            $stmtLLedger->execute([
                                'uid' => $lenderId,
                                'amt' => $share,
                                'bal' => $lenderNewBal,
                                'lm' => (float)$lenderU['locked_margin'],
                                'ref' => (string)$trId,
                                'desc' => sprintf('出借 %s (%s) %d 股给玩家做空，获得借券费 ¥%s',
                                    $stock['name'], $stockCode, $entry['available'], $share)
                            ]);
                        }
                        if ($remaining > 0) {
                            $db->prepare('UPDATE market_account SET cash = cash + :fee, short_fee_income = short_fee_income + :fee, updated_at = CURRENT_TIMESTAMP WHERE id = 1')
                               ->execute(['fee' => $remaining]);
                        }
                    }
                }

                // 开空操作手续费归系统账户 (守恒: 玩家已扣, 系统须入账)
                if ($fee > 0) {
                    $db->prepare('UPDATE market_account SET cash = cash + :fee, fee_income = fee_income + :fee, updated_at = CURRENT_TIMESTAMP WHERE id = 1')
                       ->execute(['fee' => $fee]);
                }

                // 做空施加卖出打压价格冲击
                $pressure = min(0.09, ($quantity / $depth) * MARKET_SENSITIVITY);
                $impactPrice = round($curPrice * (1.0 - $pressure), 2);
                $limitDown = round($prevClose * (1.0 - PRICE_LIMIT_RATE), 2);
                $finalPrice = max($limitDown, $impactPrice);

                $stmtUpSt = $db->prepare('UPDATE stocks SET current_price = :p, volume = volume + :v, amount = amount + :amt, updated_at = CURRENT_TIMESTAMP WHERE code = :c');
                $stmtUpSt->execute(['p' => $finalPrice, 'v' => $quantity, 'amt' => $notional, 'c' => $stockCode]);

                DB::commit();

                jsonResponse([
                    'trade_id' => (int)$trId,
                    'stock_code' => $stockCode,
                    'stock_name' => $stock['name'],
                    'direction' => 'SHORT_OPEN',
                    'price' => $curPrice,
                    'quantity' => $quantity,
                    'locked_margin' => $requiredMargin,
                    'balance' => $newBal,
                    'total_locked_margin' => $newLock,
                    'short_quantity' => $newQty,
                    'avg_cost' => $newCost,
                    'borrow_source' => $borrowSource,
                    'borrow_fee' => $borrowFee
                ], sprintf('做空开仓成功！以 ¥%s 开空 %d 股 (借%s券)，锁定保证金 ¥%s',
                    number_format($curPrice, 2), $quantity, $borrowSource === 'PLAYER' ? '玩家' : '系统',
                    number_format($requiredMargin, 2)));

            } catch (Exception $e) {
                DB::rollBack();
                error_log('Short open error: ' . $e->getMessage());
                errorResponse('做空开仓失败，请稍后重试或联系管理员', 500);
            }
            break;

        case 'close':
            // 平仓买还 (买券平仓)
            $stockCode = trim($input['stock_code'] ?? '');
            $quantity = (int)($input['quantity'] ?? 0);
            $clientReqId = trim($input['client_req_id'] ?? '');

            if (empty($stockCode) || $quantity <= 0) {
                errorResponse('请输入合法的股票代码和平仓数量 (正整数)');
            }

            assertMarketOpen($db);

            DB::beginTransaction();
            TxLock::stock($db, $stockCode);
            try {
                if (!empty($clientReqId)) {
                    $stmtReq = $db->prepare('SELECT id FROM orders WHERE client_req_id = :req AND user_id = :uid');
                    $stmtReq->execute(['req' => $clientReqId, 'uid' => $user['id']]);
                    if ($stmtReq->fetch()) {
                        DB::rollBack();
                        errorResponse('请勿重复提交同一笔平仓订单');
                    }
                }

                $stmtPos = $db->prepare('
                    SELECT id, quantity, avg_cost, locked_margin, borrowed_system, borrowed_player 
                    FROM positions 
                    WHERE user_id = :uid AND stock_code = :c AND position_type = \'SHORT\' 
                    FOR UPDATE
                ');
                $stmtPos->execute(['uid' => $user['id'], 'c' => $stockCode]);
                $shortPos = $stmtPos->fetch();

                if (!$shortPos || (int)$shortPos['quantity'] < $quantity) {
                    DB::rollBack();
                    $curQty = $shortPos ? (int)$shortPos['quantity'] : 0;
                    errorResponse(sprintf('空头持仓不足。当前持有空单 %d 股，拟平仓 %d 股', $curQty, $quantity));
                }

                $stmtStock = $db->prepare('SELECT * FROM stocks WHERE code = :code FOR UPDATE');
                $stmtStock->execute(['code' => $stockCode]);
                $stock = $stmtStock->fetch();

                if (!$stock) {
                    DB::rollBack();
                    errorResponse('股票不存在: ' . htmlspecialchars($stockCode));
                }
                if (!empty($stock['is_frozen'])) {
                    DB::rollBack();
                    errorResponse('该标的当前休市冻结，无法平空');
                }

                $curPrice = (float)$stock['current_price'];
                $prevClose = (float)$stock['prev_close'];
                $depth = max(1000, (int)$stock['liquidity_depth']);

                $posQty = (int)$shortPos['quantity'];
                $avgCost = (float)$shortPos['avg_cost'];
                $posMargin = (float)$shortPos['locked_margin'];

                // 2.0 借券来源拆分: 按持仓登记的借券计数平仓 (优先归还系统券, 使券池尽早回补)
                // 不再按"最近一笔订单来源"猜测 —— 混合来源持仓时旧逻辑会造成股票守恒漂移
                $borrowSystemQty = (int)$shortPos['borrowed_system'];
                $borrowPlayerQty = (int)$shortPos['borrowed_player'];
                $closeSystemQty = min($quantity, $borrowSystemQty);            // 归还系统券池的部分
                $closePlayerQty = $quantity - $closeSystemQty;                 // 释放玩家券的部分
                $systemAfter = $borrowSystemQty - $closeSystemQty;
                $playerAfter = $borrowPlayerQty - $closePlayerQty;

                // 平仓比例
                $ratio = $quantity / (float)$posQty;
                $releasedMargin = round($posMargin * $ratio, 2);

                // 实现盈亏 = (开仓均价 - 平仓现价) * 平仓数量 (零佣金免税)
                $grossPnl = round(($avgCost - $curPrice) * $quantity, 2);
                $fee = BUY_FEE_RATE > 0 ? max(5.0, round($curPrice * $quantity * BUY_FEE_RATE, 2)) : 0.0;
                $netPnl = round($grossPnl - $fee, 2);

                // 守恒: 玩家总变化 = 释放保证金 + 净盈亏, 亏损以本次释放保证金为上限
                // (极端行情下净亏损可能超过保证金, 超出部分不得由系统吞掉)
                $userDelta = max($netPnl, -$releasedMargin);
                $marketDelta = -$userDelta;
                $realizedPnlPart = round($marketDelta - $fee, 2);

                // 更新用户资金账户
                $stmtU = $db->prepare('SELECT balance, locked_margin FROM users WHERE id = :id FOR UPDATE');
                $stmtU->execute(['id' => $user['id']]);
                $uBal = $stmtU->fetch();

                $newBal = round((float)$uBal['balance'] + $releasedMargin + $userDelta, 4);
                $newLock = max(0.0, round((float)$uBal['locked_margin'] - $releasedMargin, 4));

                $stmtUpU = $db->prepare('UPDATE users SET balance = :b, locked_margin = :lm, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
                $stmtUpU->execute(['b' => $newBal, 'lm' => $newLock, 'id' => $user['id']]);

                // 更新空头持仓 (同步借券计数)
                $remQty = $posQty - $quantity;
                $remMargin = round($posMargin - $releasedMargin, 2);

                if ($remQty > 0) {
                    $stmtUpP = $db->prepare('
                        UPDATE positions SET 
                            quantity = :q, 
                            available_quantity = :q, 
                            locked_margin = :lm,
                            borrowed_system = :bs,
                            borrowed_player = :bp,
                            updated_at = CURRENT_TIMESTAMP 
                        WHERE id = :id
                    ');
                    $stmtUpP->execute(['q' => $remQty, 'lm' => $remMargin, 'bs' => $systemAfter, 'bp' => $playerAfter, 'id' => $shortPos['id']]);
                } else {
                    $stmtDelP = $db->prepare('DELETE FROM positions WHERE id = :id');
                    $stmtDelP->execute(['id' => $shortPos['id']]);
                }

                // 记录订单与成交
                $stmtOrd = $db->prepare('
                    INSERT INTO orders (user_id, stock_code, direction, order_type, price, quantity, filled_quantity, status, client_req_id)
                    VALUES (:uid, :code, \'SHORT_CLOSE\', \'MARKET\', :p, :q, :fq, \'FILLED\', :req) RETURNING id
                ');
                $stmtOrd->execute([
                    'uid' => $user['id'],
                    'code' => $stockCode,
                    'p' => $curPrice,
                    'q' => $quantity,
                    'fq' => $quantity,
                    'req' => $clientReqId ?: null
                ]);
                $ordId = $stmtOrd->fetchColumn();

                $stmtTr = $db->prepare('
                    INSERT INTO trades (order_id, user_id, stock_code, direction, price, quantity, amount, fee, pnl)
                    VALUES (:oid, :uid, :code, \'SHORT_CLOSE\', :p, :q, :amt, :fee, :pnl) RETURNING id
                ');
                $stmtTr->execute([
                    'oid' => $ordId,
                    'uid' => $user['id'],
                    'code' => $stockCode,
                    'p' => $curPrice,
                    'q' => $quantity,
                    'amt' => round($curPrice * $quantity, 2),
                    'fee' => $fee,
                    'pnl' => $userDelta
                ]);
                $trId = $stmtTr->fetchColumn();

                // 记账流水
                $stmtLedger = $db->prepare('
                    INSERT INTO account_ledger (user_id, change_type, amount, balance_after, locked_margin_after, ref_type, ref_id, description)
                    VALUES (:uid, \'SHORT_MARGIN_RELEASE\', :amt, :bal, :lm, \'TRADE\', :ref, :desc)
                ');
                $stmtLedger->execute([
                    'uid' => $user['id'],
                    'amt' => $releasedMargin + $userDelta,
                    'bal' => $newBal,
                    'lm' => $newLock,
                    'ref' => (string)$trId,
                    'desc' => sprintf('平仓空头 %s (%s) %d 股 @ ¥%s，释放保证金 ¥%s，实现盈亏 ¥%s，手续费 ¥%s (归还系统券 %d 股 / 玩家券 %d 股)',
                        $stock['name'], $stockCode, $quantity, $curPrice, $releasedMargin, $userDelta, $fee, $closeSystemQty, $closePlayerQty)
                ]);

                // ----------------------------------------------------------
                // 2.0 券归还与系统手续费归集
                //  - 借系统券部分: 按持仓登记计数归还系统券池 (股票守恒)
                //  - 借玩家券部分: 合成头寸, 无需归还库存
                //  - 平空手续费 (BUY_FEE_RATE) 归系统账户 fee_income
                // ----------------------------------------------------------
                if ($closeSystemQty > 0) {
                    $db->prepare('UPDATE market_inventory SET quantity = quantity + :q, updated_at = CURRENT_TIMESTAMP WHERE stock_code = :c')
                       ->execute(['q' => $closeSystemQty, 'c' => $stockCode]);
                }
                // 系统作为空头对手方吸收净盈亏, 并收取平仓手续费 (守恒: 玩家净变化 userDelta, 系统严格反向)
                $db->prepare('UPDATE market_account SET cash = cash + :md, fee_income = fee_income + :fee, realized_pnl = realized_pnl + :rp, updated_at = CURRENT_TIMESTAMP WHERE id = 1')
                   ->execute(['md' => $marketDelta, 'fee' => $fee, 'rp' => $realizedPnlPart]);

                // 平仓买还推高价格
                $pressure = min(0.09, ($quantity / $depth) * MARKET_SENSITIVITY);
                $impactPrice = round($curPrice * (1.0 + $pressure), 2);
                $limitUp = round($prevClose * (1.0 + PRICE_LIMIT_RATE), 2);
                $finalPrice = min($limitUp, $impactPrice);

                $stmtUpSt = $db->prepare('UPDATE stocks SET current_price = :p, volume = volume + :v, updated_at = CURRENT_TIMESTAMP WHERE code = :c');
                $stmtUpSt->execute(['p' => $finalPrice, 'v' => $quantity, 'c' => $stockCode]);

                DB::commit();

                jsonResponse([
                    'trade_id' => (int)$trId,
                    'stock_code' => $stockCode,
                    'stock_name' => $stock['name'],
                    'direction' => 'SHORT_CLOSE',
                    'price' => $curPrice,
                    'quantity' => $quantity,
                    'realized_pnl' => $userDelta,
                    'returned_cash' => round($releasedMargin + $userDelta, 2),
                    'balance' => $newBal,
                    'remaining_short_quantity' => $remQty,
                    'closed_system_shares' => $closeSystemQty,
                    'closed_player_shares' => $closePlayerQty
                ], sprintf('平仓成功！以 ¥%s 买还 %d 股，实现盈亏 ¥%s，返还可用资金 ¥%s', 
                    number_format($curPrice, 2), $quantity, number_format($userDelta, 2), number_format($releasedMargin + $userDelta, 2)));

            } catch (Exception $e) {
                DB::rollBack();
                error_log('Short close error: ' . $e->getMessage());
                errorResponse('平仓失败，请稍后重试或联系管理员', 500);
            }
            break;

        case 'positions':
            // 查询当前用户的空头持仓
            $stmt = $db->prepare('
                SELECT p.id, p.stock_code, s.name AS stock_name, s.industry, s.current_price, 
                       p.quantity, p.avg_cost, p.locked_margin,
                       ROUND(((p.avg_cost - s.current_price) * p.quantity), 2) AS floating_pnl,
                       ROUND(((p.avg_cost - s.current_price) / p.avg_cost * 100.0), 2) AS floating_pnl_percent,
                       ROUND(((p.locked_margin + (p.avg_cost - s.current_price) * p.quantity) / (s.current_price * p.quantity) * 100.0), 2) AS margin_ratio_percent,
                       ROUND((p.avg_cost + (p.locked_margin / p.quantity) * (1.0 - ' . MAINTENANCE_MARGIN_RATE . ')), 2) AS est_liquidation_price
                FROM positions p
                JOIN stocks s ON p.stock_code = s.code
                WHERE p.user_id = :uid AND p.position_type = \'SHORT\' AND p.quantity > 0
                ORDER BY p.updated_at DESC
            ');
            $stmt->execute(['uid' => $user['id']]);
            $rows = $stmt->fetchAll();

            $formatted = array_map(function($r) {
                return [
                    'id' => (int)$r['id'],
                    'stock_code' => $r['stock_code'],
                    'stock_name' => $r['stock_name'],
                    'industry' => $r['industry'],
                    'current_price' => (float)$r['current_price'],
                    'quantity' => (int)$r['quantity'],
                    'avg_cost' => (float)$r['avg_cost'],
                    'locked_margin' => (float)$r['locked_margin'],
                    'floating_pnl' => (float)$r['floating_pnl'],
                    'floating_pnl_percent' => (float)$r['floating_pnl_percent'],
                    'margin_ratio_percent' => (float)$r['margin_ratio_percent'],
                    'est_liquidation_price' => (float)$r['est_liquidation_price'],
                    'is_danger' => ((float)$r['margin_ratio_percent'] <= 50.0)
                ];
            }, $rows);

            jsonResponse(['short_positions' => $formatted]);
            break;

        default:
            errorResponse('未知的做空操作', 404);
            break;
    }
}
