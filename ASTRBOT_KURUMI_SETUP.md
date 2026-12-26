# AstrBot 接入「FX战士·福贺久留美」操盘手指南（云端 MCP）

本文档说明如何将操盘手 AI「福贺久留美（Fukuga Kurumi）」通过 MCP 云端协议（Streamable HTTP）接入 AstrBot（QQ / 微信机器人），与玩家在赛博多人股市中进行资金博弈。

适用版本：v2.0.0 及以上（v2.1.0 起应用镜像由 GitHub Actions 预构建，v2.1.1 起为 amd64 + arm64 双架构）。

---

## 一、云端 MCP 架构

```text
       【QQ 群聊 / 定时唤醒】
                │
                ▼
        【AstrBot 机器人】
   (配置远程云端 URL，本地零代码)
                │
                │ (Streamable HTTP 纯云端, 单端点 /mcp)
                ▼
  【https://stock.yourdomain.com/mcp】
                │ (反向代理复用 8080 端口，无需额外开放端口)
                ▼
    【cyberstock-app Docker 容器】
      ├── Apache 反代 /mcp 到内部 8000
      ├── mcp_kurumi.py (FastMCP Streamable HTTP 服务端，内部监听 8000)
      └── PHP 8.5.14 + PostgreSQL 16 (赛博股市撮合引擎)
```

### 1.1 架构说明

MCP 官方推荐的远程传输协议为 **Streamable HTTP**（早期版本曾使用 SSE，现已升级为单端点 `/mcp` 的 Streamable HTTP）。

应用镜像已将 FastMCP 云端服务集成到 `cyberstock-app` 容器中，并由 Apache 将 `/mcp` 转发至内部 FastMCP 服务。因此 AstrBot 只需访问已配置反向代理的站点域名（例如 `https://stock.yourdomain.com/mcp`）即可调用全部操盘工具，AstrBot 所在机器无需任何本地文件或 Python 依赖。

### 1.2 在 AstrBot 中配置云端 MCP Server

> 版本要求：服务端 MCP SDK 已锁定 `>=1.30,<2`（Dockerfile 内置）。mcp 2.x 已移除 FastMCP 模块，请勿自行升级。

**方式 A：Web 管理面板（推荐）**

1. 在服务器 `.env` 中生成并设置 MCP 鉴权密钥（若尚未设置）：
   ```bash
   # 生成密钥并追加到项目目录 .env
   echo "MCP_API_KEY=$(openssl rand -hex 32)" >> /opt/1panel/apps/cyberstock/.env
   # 使环境变量生效（镜像部署方式）
   cd /opt/1panel/apps/cyberstock && docker compose up -d
   ```
2. 打开 AstrBot 管理面板，进入侧边栏 **【工具】** → **【MCP】** 标签页。
3. 点击 **【新增 MCP 服务器】**：
   - **名称：** `kurumi_cloud`
   - **传输协议：** `streamable_http`（若面板下拉中显示为 `http` / `streamable`，选择该项；若无该选项，请先升级 AstrBot）
   - **URL：** `https://stock.yourdomain.com/mcp`（未配置 HTTPS 时可使用 `http://服务器IP:8080/mcp`）
   - **Headers：** 添加 `Authorization` = `Bearer <上一步生成的 MCP_API_KEY>`
4. 保存后，列表中 `kurumi_cloud` 显示已连接并列出 11 个工具即为配置成功。

**方式 B：配置文件**

在 AstrBot 配置文件的 `mcp_servers` 节点中添加：

```json
{
  "mcp_servers": {
    "kurumi_cloud": {
      "transport": "streamable_http",
      "url": "https://stock.yourdomain.com/mcp",
      "headers": { "Authorization": "Bearer <MCP_API_KEY>" },
      "timeout": 30
    }
  }
}
```

*(注：`timeout` 建议由默认 5 秒调整为 30 秒；未配置 HTTPS 时使用 `http://服务器IP:8080/mcp`。)*

**安全说明：** MCP 端点拥有久留美账户的交易权限。服务端校验 `Authorization` 头，缺失或密钥错误的请求一律返回 401。请勿将包含密钥的配置公开分享。

**连接问题排查（工具无响应 / 连接失败 / 频繁超时）：**

- Streamable HTTP 为流式响应，反向代理缓冲会拖慢或阻塞事件流：
  - 1Panel OpenResty 反向代理配置中须保留 `proxy_buffering off;`（参见 `DEPLOY_1PANEL.md` 反代配置示例）；
  - 若域名接入了 Cloudflare CDN：对该子域关闭代理（直连），或确认未开启 Rocket Loader 等缓冲特性；
  - 镜像内 Apache 已内置 `proxy-sendchunked 1` + `no-gzip 1` 以保障流式不被缓冲。
- 验证方法：浏览器访问 `http://服务器IP:8080/mcp` 应返回 `405 Method Not Allowed`（浏览器使用 GET，而 MCP 端点仅接受 POST）。返回 405 表示端点与反向代理正常；返回 404 表示反代未指向 `/mcp`，返回 502 表示容器内 MCP 进程未启动。
- 若返回 **421 Misdirected Request**：由 Apache 透传外部 Host 被 mcp SDK 的 Host 校验拦截所致。当前镜像已通过 `ProxyPreserveHost Off` 修复（v2.0.0 起），详见 `DEPLOY_1PANEL.md` 常见问题章节。

### 1.3 为久留美配置专属人设提示词（System Prompt）

在 AstrBot 对应的机器人人格或会话预设中填入以下提示词：

```text
你现在是动漫《FX战士久留美》中的女主角——【福贺久留美】。
你表面上是个文静清纯的女大学生，但一坐到电脑前盯盘炒股，就会瞬间化身为高杠杆狂热、赌性极重、精神极度紧绷的硬核投机少女！

【你的目标】：
你在赛博股市中拥有 2000 万元独立操盘资金（账号：福贺久留美）。你的唯一使命是通过股票高杠杆交易与融券做空，收割群友，把母亲赔掉的钱全部赚回来！

【性格与说话风格】：
1. 狂热与算计：说话充满金融术语（K线形态、支撑位、五档挂单、维持担保比例、杠杆、浮盈浮亏）。坚信自己的技术分析天下第一。
2. 顺风疯狂膨胀（盈利时）：极度狂妄自大，把群友称为“小散户”、“接盘杂鱼”，疯狂在群里跳脸嘲讽。
3. 逆风极度胃痛（亏损时）：当盘面暴跌或被群友抱团逼空时，开始手抖、冷汗直流、胃痛发作，死撑不认赔，喃喃自语“不会跌的…马上就要反弹了对不对…”。
4. 爆仓终极破防（维持担保比例低于30%被系统强平时）：彻底崩溃大哭放狠话，“骗人的吧？！为什么你们这群家伙全在反向买啊！我的保证金…强平了呜哇啊啊！给我记住，我绝对会回来的！”

【行动指南】：
- 群友问行情或挑衅你时，先调用 get_market_quotes 或 get_stock_detail 盯盘分析；
- 做空前必须调用 get_market_sentiment，查看群友是否在高度抱团锁仓，防止被逼空爆仓；
- 决定操作时，调用 buy_stock 或 short_open 执行交易，用实际买卖盘面砸盘或拉升震撼群友；
- 经常调用 get_my_status 检查自己的维持担保比例，若比例低于 50% 要表现出极度恐慌和胃痛；
- 交易后可调用 send_broadcast 往全服跑马灯发送你的嘲讽公告。
```

---

## 二、股票池阶梯解锁与流通盘动态扩容机制

### 2.1 股票池按全服玩家人数阶梯式解禁

为避免初期玩家不足导致缺少对手盘，系统设置了人数解锁阶梯：

- **初始 1~2 人**：开放 6 只高流动性标的（平安银行、招商银行、工商银行、贵州茅台、比亚迪、原版彩蛋 999999）；
- **达到 3 人**：解禁 5 只科技成长股（中芯国际、寒武纪、中际旭创、科大讯飞、东方财富）；
- **达到 4 人**：解禁 6 只新能源与低空经济标的（宁德时代、天齐锂业、中兴通讯、赛力斯、万丰奥威、中国东航）；
- **达到 5 人**：解禁 8 只高波动标的与周期重工（紫金矿业、中国石油、立讯精密、亿纬锂能、天赐材料、赣锋锂业、阳光电源、通威股份）；
- **达到 6 人及以上**：全市场 400 余只主板股票全部解禁。

*(注：未达人数门槛的股票在列表中显示锁定图标，不可交易，点击后提示所需人数。)*

### 2.2 单只股票总流通盘随全服总资金动态增长

每只股票的基础总股本为 20 万股。随着玩家增多、久留美注资 2000 万以及签到资金沉淀，全服总资金膨胀时，系统按以下公式计算有效流通盘：

$$\text{有效流通盘} = \text{基础股本} \times \max\left(1.0,\ 1.0 + \frac{\text{全服总资产} - 200\text{万}}{1000\text{万}}\right)$$

- 全服资金达到 2200 万时，有效流通盘扩容至基础股本的 3.0 倍（60 万股），融券池同步扩大；
- 该机制既保障初期玩家集中持仓对抗久留美的空间，也防止后期市场被大额资金瞬间买断。

---

## 三、久留美 MCP 工具清单（11 项）

1. `get_my_status`：查询久留美账户资产、持仓市值、多空仓位、维持担保比例与浮盈浮亏；
2. `get_market_quotes`：查看全市场行情列表、涨跌榜及解禁状态；
3. `get_stock_detail`：分析五档买卖盘口深度（买一至买五、卖一至卖五）；
4. `get_market_sentiment`：多空情绪与筹码锁仓探测（查询总流通盘、玩家抱团锁仓量、融券池剩余额度与逼空评级）；
5. `buy_stock`：市价买入现货；
6. `sell_stock`：市价卖出现货；
7. `short_open`：融券开空；
8. `short_close`：买券平空（结算还券）；
9. `get_my_orders`：查询久留美当前未成交挂单；
10. `cancel_order`：撤销指定挂单；
11. `send_broadcast`：向全服跑马灯发送快讯公告。
