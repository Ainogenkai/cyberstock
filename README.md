# 赛博多人股市 (Cyber Stock Simulator)

![Version](https://img.shields.io/badge/version-v2.1.1-blue) ![License](https://img.shields.io/badge/license-MIT-green)

**CyberStock（赛博多人股市）** 是基于开源项目 [Stock-simulator](https://github.com/ljy969/Stock-simulator)（MIT License, Copyright (c) 2026 MOX）改造的**简体中文优先、支持多人同时在线交易的虚拟股票市场**，面向私人社群、团队娱乐与策略对抗场景。

本项目为上述开源项目的衍生改造作品，遵循 MIT 许可证发布，版权与许可全文见根目录 [LICENSE](LICENSE)。

> **当前版本 v2.1.1** — 新增 NewAPI 额度兑换与破产救助偿还机制，并完成市场引擎与轮询链路性能优化；应用镜像由 GitHub Actions 自动构建发布（amd64 + arm64 双架构）。版本变更明细见 [CHANGELOG.md](CHANGELOG.md)，当前版本号以根目录 `VERSION` 文件为准。

---

## 目录

1. [项目简介](#一项目简介)
2. [改造背景与项目定位](#二改造背景与项目定位)
3. [技术选型](#三技术选型)
4. [目录结构](#四目录结构)
5. [资金与股份一致性保障](#五资金与股份一致性保障)
6. [核心交易与金融模型](#六核心交易与金融模型)
7. [安全与并发设计](#七安全与并发设计)
8. [快速开始](#八快速开始)
9. [文档索引](#九文档索引)
10. [许可证](#十许可证)

---

## 一、项目简介

CyberStock 在保留原项目经典界面风格、交互逻辑、Canvas K 线图表与简体中文文案的基础上，完成了服务端化与多人化架构重构，核心特性包括：

- **服务端权威（Server Authority）**：股票报价、订单撮合、成交记录、K 线、持仓与资金均由服务端（PHP + PostgreSQL）统一计算并落库，不信任客户端上报的任何金额或持仓数据。
- **真实行情锚定**：A 股锚定价来自腾讯实时行情，汇率来自多源汇率接口，定时同步至游戏市场。
- **订单簿撮合与系统做市**：五档双边阶梯盘口由系统做市商维持，玩家订单与系统盘口、玩家之间按价格优先规则撮合。
- **完整做空体系**：支持开空、平空、保证金锁定、维持担保比例监测与自动强制平仓，借券来源分轨（系统券池 / 玩家出借）。
- **资金与股份守恒**：全服现金与股份总量由数据库不变量约束，每笔写事务提交前自动体检，异常自动冻结。
- **自动交易策略引擎**：支持价格、涨跌幅、盈亏、定时四类触发条件的服务端策略。
- **成就与自选股系统**。
- **NewAPI 额度兑换（2.1）**：玩家可将虚拟资金按比例兑换为 NewAPI 网关的真实额度。
- **AstrBot MCP 操盘手接入**：内置 AI 交易对手服务，支持通过 MCP 协议进行操盘。

---

## 二、改造背景与项目定位

原版 Stock-simulator 为纯前端运行的本地模拟炒股游戏，所有资金、行情与交易数据保存在浏览器 LocalStorage 中，每位玩家看到的股票价格由前端各自随机生成，无法实现真正的联机互动。

本项目在保留原项目交互习惯的基础上进行了彻底的架构重构：

1. **服务端权威（Server Authority）**：所有股票报价、订单撮合、成交记录、K 线、持仓和资金均由服务端（PHP + PostgreSQL）统一计算与落库，绝不信任客户端上报的任何金额或持仓。
2. **多人同屏同市**：任意玩家的交易、做空行为均会通过确定性规则影响全服玩家共同看到的股票价格、盘口深度与成交明细。
3. **融券做空机制**：新增完整的做空交易闭环，支持开空、平空、保证金锁定、维持担保比例监测与连环强制平仓。
4. **玩家行为驱动事件**：真实玩家集中扫货、集体做空或极端暴跌时，系统实时触发全服广播事件并对行情施加影响；同时支持现实经济与科技新闻映射。
5. **邀请码与权限隔离**：采用邀请码注册机制，配备管理员控制台、操作审计日志与资金账目双向核对。

---

## 三、技术选型

- **前端：** 原生 HTML5 + CSS3 + JavaScript (ES6+)，Canvas 2D 自绘 K 线图与成交量柱状图，五档深度盘口。
- **后端：** PHP 8.5.14（PDO-pgSQL，内置 OPcache）。
- **数据库：** PostgreSQL 16（ACID 强事务、行级锁 `FOR UPDATE`、`pg_advisory_xact_lock` 事务级写锁）。
- **部署方式：** Docker Compose + 预构建镜像（GitHub Actions 自动构建并推送 GHCR），兼容 1Panel 图形化面板管理。
- **反向代理：** OpenResty / Nginx 提供 HTTPS 访问与证书管理。

---

## 四、目录结构

```text
├── docker-compose.yml       # Docker Compose 编排文件（应用使用 GHCR 预构建镜像）
├── Dockerfile               # PHP 8.5.14 + Apache + pgsql 运行环境镜像构建（含应用代码）
├── .env.example             # 环境变量配置模板
├── .github/
│   └── workflows/
│       └── release.yml      # GitHub Actions：打标签自动构建并推送 GHCR 镜像
├── docker/
│   ├── php.ini              # PHP 性能调优与安全配置
│   ├── entrypoint.sh        # 容器入口：市场引擎 + MCP 服务 + Apache
│   └── cyberstock.conf      # 服务器配置参考
├── src/
│   ├── index.html           # 主页面
│   ├── styles.css           # 样式表（A 股红涨绿跌配色）
│   ├── game.js              # 前端核心驱动（行情轮询、Canvas 图表、交易表单）
│   ├── stockData.js         # 股票池元数据定义
│   ├── i18n.js              # 国际化管理器
│   ├── locales/
│   │   ├── zh-CN.js         # 简体中文词典
│   │   └── en-US.js         # 英文词典
│   └── api/
│       ├── api.php          # 统一入口路由（旧网址 /api/trade.php 等经改写仍可用）
│       ├── core.php         # 配置 / 数据库 / 认证 / 守恒体检引擎 / 单写者锁
│       ├── trading.php      # 订单簿撮合 / 做市 / 买卖 / 做空开平 / 强平
│       ├── account.php      # 注册登录 / 资产组合 / 签到救助 / 额度兑换 / 自动交易策略
│       ├── market.php       # 真实锚行情抓取 / 市场 Tick / 新闻事件 / 救助自动扣还
│       ├── admin.php        # 邀请码 / 资金调控 / 做市概览 / 系统体检面板
│       ├── worker.php       # 常驻市场引擎（3 秒 Tick + 周期锚价拉取）
│       └── init.sql         # 建表脚本（唯一事实源；应用启动自动自愈建表）
├── tests/
│   ├── test_simulation.py   # 核心数学模型、做空强平与账目一致性验证
│   ├── test_sql.py          # 数据库脚本表结构完整性验证
│   ├── test_php_syntax.py   # 后端接口语法与文件权限测试
│   ├── test_frontend.py     # 前端 DOM 与脚本绑定验证
│   ├── test_acceptance.py   # HTTP 端到端验收
│   └── test_concurrency.py  # 并发压力测试（随机操作 + 独立 SQL 守恒审计）
├── dev/
│   ├── verify.sh            # 发版门禁：语法 / 静态 / 验收 / 压力 / 守恒 全绿
│   ├── pack.sh              # 部署打包工具
│   ├── preview.sh           # 本地免 Docker 一键预览
│   ├── router.php           # 预览环境路由（仿真 Apache 旧网址改写）
│   ├── migrate-2.0.php      # 1.x → 2.0 存量数据迁移脚本
│   └── fix-server-perms.sh  # 服务器端解压权限修复工具
├── mcp_kurumi.py            # AstrBot MCP 操盘手服务（随容器 entrypoint 启动）
├── CHANGELOG.md             # 版本变更明细
├── AUDIT-2.0.md             # 2.0 全面审核报告
├── ASTRBOT_KURUMI_SETUP.md  # AstrBot 操盘手接入指南
└── DEPLOY_1PANEL.md         # 1Panel 部署与 OpenResty 反代指南
```

---

## 五、资金与股份一致性保障

系统将"现金守恒"与"股份守恒"定义为可机器验证的硬性不变量，并通过三道防线强制执行。

### 5.1 守恒不变量

- **现金守恒**：`全服玩家余额与保证金 + 系统做市账户现金 = 初始现金基线 + Σ初始资金 + Σ签到奖励 + Σ破产救助 + 管理员调整（含注销清算） + 额度兑换流出`。
- **股份守恒**：对每个标的，`总股本 = 系统库存 + 玩家多头持仓 + 做空借自系统券池的数量`。

系统初始现金基线（`market_account.initial_cash`）在首次建库或迁移时确定并持久化，不在每次校验时重复计算。

### 5.2 三道防线

1. **提交前门禁**：每笔写事务提交前自动执行全身检（现金、股份、行级不变量）；不平则整笔撤销并自动冻结市场。
2. **周期体检**：市场引擎每 30 个 Tick 执行一次全身扫描，异常自动冻结并在管理面板告警，修复后由管理员解除冻结。
3. **单写者锁 + 并发压力测试**：全市场写操作共用一把 PostgreSQL 事务级咨询锁（`pg_advisory_xact_lock`），锁顺序类死锁在结构上不可能发生；`tests/test_concurrency.py` 以随机并发操作持续压测，`dev/verify.sh` 一条命令完成全部门禁校验。

### 5.3 外部资金流台账

管理员调资、账户注销清算、NewAPI 额度兑换等影响守恒等式的外部资金流，均通过 `account_ledger` 台账显式记录并纳入守恒公式；破产救助自动扣还属于玩家与系统账户之间的内部转移，不改变全服现金总量，同样记录 `BAILOUT_REPAY` 流水备查。

---

## 六、核心交易与金融模型

### 6.1 价格形成机制（真实锚定 + 订单簿撮合 + 系统做市）

- **真实行情锚定**：系统每 10 分钟拉取一次真实行情（A 股实时价来自腾讯行情接口，汇率来自主备双源）。拉取完成后按权重 $W = 0.8$ 计算跳价目标：

  $$P_{target} = P_{cur} + (P_{real} - P_{cur}) \times 0.8$$

  A 股跳价结果被约束在涨跌停区间 $[P_{prev} \times 0.90, P_{prev} \times 1.10]$ 内；汇率标的不设涨跌停。
- **系统做市阶梯**：每个标的每侧挂出 5 档阶梯单，第一档价差 0.2%，第 $i$ 档价差按凸性 $1.5$ 递增（`价差 = base × i^1.5`），单档数量为总股本的 0.5%。档位为消耗型：窗口内被吃掉的档位不补充，仅在被吃一侧按基点向外延伸。
- **撮合规则**：价格优先、时间优先；玩家订单先与对手盘系统挂单撮合，再与玩家限价单撮合。窗口内价格仅由真实成交推动。
- **交易时段**：A 股（6 位数字代码）在北京时间 9:30-11:30、13:00-15:00 开市，其余时间冻结报价与盘口；汇率标的（`USD`、`JPY`）24 小时可交易。

### 6.2 融券做空与强制平仓规则

1. **开仓做空：**
   - 初始保证金比例：$100\%$。按现价做空 1000 股单价 50 元的股票，需锁定可用资金 ¥50,000 元作为保证金。
   - 用户可用资金减少 ¥50,000 元，`locked_margin` 增加 ¥50,000 元。
2. **盈亏计算：**
   - 浮动盈亏：$(\text{开仓均价} - \text{当前现价}) \times \text{做空股数}$。股价下跌盈利，上涨亏损。
   - 持仓净值（Equity）：$\text{锁定保证金} + \text{浮动盈亏}$。
3. **维持担保比例与强制平仓：**
   - 维持担保比例：$\frac{\text{持仓净值}}{\text{当前现价} \times \text{做空股数}}$。
   - 当担保比例低于 **30%** 时，系统判定该仓位出现穿仓风险，自动执行**强制平仓（Liquidation）**：
     - 以市价全额买券平仓，扣除 0.5% 违约惩罚金；
     - 归还剩余保证金至用户可用资金；
     - 平仓产生的买压进一步推高股价，并向全服广播**【逼空强平异动】**事件。

### 6.3 玩家行为驱动的事件系统

- **集中扫货（MARKET_SURGE）**：当 2 分钟内某标的玩家多头买入量突破阈值（>2000 股）且显著高于卖单时自动触发。
- **空头围猎（SHORT_SQUEEZE）**：当大量玩家集中开空某标的突破阈值时自动触发，盘面面临空头重压。
- **现实与行业资讯映射（REAL_MAPPING）**：内置宏观、半导体芯片、新能源电池、白酒消费、创新生物医药等现实产业政策事件池，按权重定期释放，产生产业级漂移因子。

### 6.4 破产救助与偿还（2.1）

- **触发条件**：玩家总资产低于 ¥10,000 元时可申请破产救助，单次发放 ¥200,000 元。
- **频次限制**：每个自然月（北京时间）限领 1 次。
- **偿还机制**：领取救助时记入等额救助欠款；当玩家可用余额达到 ¥250,000 时，市场引擎（每 Tick，约 3 秒）自动扣款用于还债，扣款后保留 ¥50,000 生活底线，欠款归零即止。扣还资金转入系统做市账户。

### 6.5 NewAPI 额度兑换（2.1）

- **账号绑定**：玩家在资产页填写 NewAPI 用户名，服务端调用网关用户检索接口并精确匹配用户名后完成绑定。
- **兑换比例**：¥50,000 虚拟资金 = $1 = 500,000 额度点；单笔最低 ¥50,000；不设月度上限。
- **执行方式**：虚拟资金扣款与 NewAPI 额度发放在同一数据库事务内完成；发放失败则整体回滚，虚拟资金不扣除。同一请求标识（`client_req_id`）幂等去重，重复请求不会重复扣款。
- **配置**：需在 `.env` 中配置 `NEWAPI_BASE_URL` 与 `NEWAPI_EXCHANGE_TOKEN`；留空时兑换功能自动禁用，不影响其他功能。

---

## 七、安全与并发设计

1. **防超卖与防负余额（悲观锁）：**
   - 交易时通过 PostgreSQL `SELECT balance FROM users WHERE id = :id FOR UPDATE` 锁定资金行；
   - 持仓使用 `SELECT ... FROM positions ... FOR UPDATE` 锁定股份行，杜绝并发超卖、余额透支或重复扣款。
2. **幂等性保障：**
   - 客户端下单自动附带 `client_req_id`，数据库基于用户与请求 ID 唯一性排重，防止弱网环境重复点击扣款。
3. **资金账目流水可追溯：**
   - 任何资金变动均双向记录至 `account_ledger` 表，支持审计对账：期初资金 + 累计流水 = 期末可用资金。
4. **数据库与网络隔离：**
   - PostgreSQL 容器不对公网暴露 5432 端口，仅通过内部 Docker Bridge 网络与应用容器通信。
5. **敏感配置管理：**
   - 数据库密码、会话密钥、NewAPI 访问令牌等仅存放于服务器 `.env`，模板见 `.env.example`；`.gitignore` 已排除 `.env` 与本地运维目录。

---

## 八、快速开始

### 8.1 预构建镜像部署（推荐）

应用镜像由 GitHub Actions 在推送 `v*` 标签时自动构建并推送至 GHCR（`ghcr.io/ainogenkai/cyberstock`，支持 `linux/amd64` 与 `linux/arm64` 原生并行构建）。服务器端只需保留 `docker-compose.yml` 与 `.env` 两个文件：

```bash
# 1. 准备环境变量
cp .env.example .env    # 按需填写数据库密码、邀请码、NewAPI 配置等

# 2. 拉取镜像并启动
docker compose pull
docker compose up -d

# 3. 检查服务状态
docker compose ps
```

启动后通过浏览器访问 `http://服务器IP:8080`。首次部署时：

- 默认管理员账号为 `admin`，初始密码见 `src/api/init.sql` 中的种子账户，**首次登录后须立即修改**。
- 默认注册邀请码见 `.env.example` 中的 `DEFAULT_INVITE_CODE`，**正式开放前须替换**。
- 可固定镜像版本：在 `.env` 中设置 `CYBERSTOCK_TAG=v2.1.1`。

### 8.2 本地构建镜像

```bash
docker build -t ghcr.io/ainogenkai/cyberstock:latest .
docker compose up -d
```

### 8.3 本地免 Docker 预览（开发调试）

不构建应用镜像、仅在本机查看界面与功能时，可使用一键预览脚本（需要本机具备 `docker` 与 `postgres:15-alpine` 镜像，PHP 运行时自动准备）：

```bash
bash dev/preview.sh start   # 启动预览: http://127.0.0.1:8099
bash dev/preview.sh stop    # 停止预览（数据库数据保留）
bash dev/preview.sh down    # 停止并清空预览数据
```

- 预览使用 PHP 内置服务器与独立临时 PostgreSQL（端口 15432），与生产 Docker Compose 完全隔离。
- 预览数据持久化在命名卷 `cyberstock_preview_pgdata` 中，重启后执行 `start` 即可恢复。
- 自定义端口：`PREVIEW_PORT=9000 bash dev/preview.sh start`。

更详细的 1Panel 部署与 OpenResty 域名 HTTPS 反向代理配置，请参阅 [DEPLOY_1PANEL.md](./DEPLOY_1PANEL.md)。

---

## 九、文档索引

| 文档 | 说明 |
|---|---|
| [CHANGELOG.md](CHANGELOG.md) | 版本变更明细 |
| [DEPLOY_1PANEL.md](DEPLOY_1PANEL.md) | 1Panel 部署与 OpenResty 反向代理指南 |
| [ASTRBOT_KURUMI_SETUP.md](ASTRBOT_KURUMI_SETUP.md) | AstrBot 操盘手（MCP）接入指南 |
| [AUDIT-2.0.md](AUDIT-2.0.md) | 2.0 全面审核报告 |

---

## 十、许可证

本项目遵循 MIT 许可证，详见 [LICENSE](LICENSE)。原版 Stock-simulator 版权归 Copyright (c) 2026 MOX 所有。
