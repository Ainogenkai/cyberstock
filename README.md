# 赛博多人股市 (Cyber Stock Simulator)

![Version](https://img.shields.io/badge/version-v2.0.0-blue) ![License](https://img.shields.io/badge/license-MIT-green)

基于开源项目 [Stock-simulator](https://github.com/ljy969/Stock-simulator)（MIT License, Copyright (c) 2026 MOX）改造的**简体中文优先、支持多人同时在线交易的虚拟股票市场**。专供私人社群、群友娱乐与策略对抗。

本项目为上述开源项目的衍生改造作品，遵循 MIT 许可证发布，版权与许可全文见根目录 [LICENSE](LICENSE)。主要改造包括：服务端权威撮合、多人实时交易、融券做空与强平、自动交易策略引擎、成就与自选股系统、AstrBot MCP 操盘手接入等。2.0 新增：真实行情锚定（腾讯/汇率多源）、五档订单簿撮合与系统做市、限价挂单与撤单、钱/股守恒提交前门禁与自动冻结体检、发版门禁与并发折磨测试。

> **v2.0.0** — 真实锚定行情、五档订单簿撮合、系统做市与撤单、钱/股守恒机器门禁全面落地，运行时升级至 PHP 8.5.12。版本变更明细见 [CHANGELOG.md](CHANGELOG.md)；当前版本号见仓库根目录 `VERSION` 文件，容器启动时也会打印版本横幅。

---

## 一、改造背景与项目定位

原版 Stock-simulator 是一个纯前端运行的本地模拟炒股游戏，所有资金、行情和交易数据均保存在玩家浏览器的 LocalStorage 中，每位玩家看到的股票价格是由前端各自随机生成的，无法进行真正的联机互动。

本项目在**最大限度保留原项目经典的界面风格、交互逻辑、Canvas K线图表与全量简体中文文案**的基础上，进行了彻底的架构重构：
1. **服务端权威（Server Authority）：** 所有股票报价、订单撮合、成交记录、K线、持仓和资金均由服务端（PHP + PostgreSQL）统一计算与落库，绝不信任客户端上报的任何金额或持仓。
2. **万人同屏同市：** 玩家 A 买入或做空，玩家 B、C 看到的股票价格、盘口深度与成交明细同步按确定性规则演变。
3. **融券做空机制：** 新增完整的做空交易闭环，支持开空、平空、保证金锁定、维持担保比例监测与连环强制平仓。
4. **社群行为驱动事件：** 真实玩家集中扫货、集体做空或极端暴跌时，系统实时触发全服广播事件并对行情施加影响；同时支持现实经济与科技新闻映射。
5. **群友邀请码与权限隔离：** 采用邀请码防刷注册，配备管理员控制台、操作审计日志与资金账目双向核对。

---

## 二、技术选型与目录结构

- **前端：** 原生 HTML5 + CSS3 + JavaScript (ES6+)，Canvas 2D 自绘 K 线图与成交量柱状图，五档深度盘口。
- **后端：** PHP 8.5.12（轻量、低开销、高并发事务处理、PDO-pgSQL）。
- **数据库：** PostgreSQL 16（ACID 强事务、行级锁 `FOR UPDATE`、高可靠持久化卷）。
- **部署方式：** Docker Compose，深度兼容 1Panel 图形化面板一键管理。
- **反向代理：** OpenResty / Nginx 统一提供 HTTPS 访问与证书管理。

```text
├── docker-compose.yml       # 1Panel 兼容的 Docker Compose 编排文件
├── Dockerfile               # PHP 8.5.12 + Apache + pgsql 运行环境镜像构建
├── .env.example             # 环境变量配置模板
├── docker/
│   └── php.ini              # PHP 性能调优与安全配置
├── src/
│   ├── index.html           # 主页面 (保留原版 UI 布局与多人交互组件)
│   ├── styles.css           # 样式表 (深色/浅色主题、A股红涨绿跌配色)
│   ├── game.js              # 前端核心驱动 (行情轮询、Canvas图表、交易表单)
│   ├── stockData.js         # 股票池元数据定义
│   ├── i18n.js              # 国际化管理器
│   ├── locales/
│   │   ├── zh-CN.js         # 简体中文词典 (100% 覆盖)
│   │   └── en-US.js         # 英文词典
│   └── api/
│       ├── api.php          # 统一入口路由 (旧网址 /api/trade.php 等经改写仍可用)
│       ├── core.php         # 配置/数据库/认证/工具 + 守恒体检引擎 + 单写者锁
│       ├── trading.php      # 订单簿撮合/做市/跳价 + 买卖 + 做空开平/强平
│       ├── account.php      # 注册登录 + 资产组合/签到救助 + 自动交易策略
│       ├── market.php       # 真实锚行情抓取 + 市场 Tick + 新闻事件
│       ├── admin.php        # 邀请码/资金调控/做市概览/系统体检面板
│       ├── worker.php       # 常驻市场引擎 (3 秒 Tick + 10 分钟锚价拉取)
│       └── init.sql         # 建表脚本 (唯一事实源; 应用启动自动自愈建表)
├── tests/
│   ├── test_simulation.py   # 核心数学模型、做空强平与账目一致性验证
│   ├── test_sql.py          # 数据库脚本表结构完整性验证
│   ├── test_php_syntax.py   # 后端接口语法结构测试
│   ├── test_frontend.py     # 前端 DOM 与脚本绑定验证
│   ├── test_acceptance.py   # HTTP 端到端验收 (买卖/做空/门禁/撤单/冻结解冻)
│   └── test_concurrency.py  # 并发折磨测试 (随机乱操作 + 独立 SQL 守恒审计)
├── dev/
│   ├── verify.sh            # 发版门禁: 语法/静态/验收/压力/守恒 全绿才允许打包
│   ├── pack.sh              # 部署打包 (门禁未通过拒绝出包)
│   ├── preview.sh           # 本地免 Docker 一键预览 (见 5.1)
│   ├── router.php           # 预览环境路由 (仿真 Apache 旧网址改写)
│   ├── migrate-2.0.php      # 1.x → 2.0 存量数据迁移脚本
│   └── fix-server-perms.sh  # 服务器端解压权限修复工具
├── mcp_kurumi.py            # AstrBot MCP 操盘手服务 (只读挂载进容器, 随 entrypoint 启动)
├── CHANGELOG.md             # 版本变更明细
├── AUDIT-2.0.md             # 2.0 全面审核报告
├── ASTRBOT_KURUMI_SETUP.md  # AstrBot 操盘手接入指南
└── DEPLOY_1PANEL.md         # 1Panel 部署与 OpenResty 反代实战指南
```

---

## 二·补、2.0 一致性保障 (钱与股票的"不可造假"设计)

2.0 把"钱/股守恒"从人工审查变成机器可验证的硬规则, 三道防线:

1. **提交前门禁**: 每笔写事务提交前自动体检, 现金/股票不平则整笔撤销并自动冻结市场;
2. **周期体检**: 每约 90 秒全身扫描, 异常自动冻结并在管理面板红字告警, 修复后管理员一键解冻;
3. **单写者锁 + 折磨机器人**: 全市场共用一把写锁 (死锁结构性不可能),
   `tests/test_concurrency.py` 以随机并发操作持续攻击系统, `dev/verify.sh` 一条命令全绿才允许打包。

---

## 三、核心交易与金融模型

### 3.1 订单对价格的冲击模型 (Market Impact)
为了使群友交易对股价产生可预测、可复现的影响，同时避免单笔订单恶意操纵股价，系统采用基于市场流动性深度的价格冲击模型：

$$\Delta P = P_t \times \min\left(0.09, \frac{Q}{D_i} \times \lambda\right)$$

- $P_t$：股票当前价格。
- $Q$：交易股数。
- $D_i$：标的基准流动性深度（如 50,000 股）。
- $\lambda$：市场冲击敏感度系数（默认 0.05）。
- **买入与平空：** 施加正向价格推升压力（$+\Delta P$）。
- **卖出与开空：** 施加负向打压价格压力（$-\Delta P$）。
- **边界约束：** 任何成交后的新价格严守涨跌停限制 $[P_{prev} \times 0.90, P_{prev} \times 1.10]$。单 Tick 异常波动超过 5% 时触发临时熔断冷静期。

### 3.2 融券做空与强制平仓规则 (Short Selling & Liquidation)
1. **开仓做空：**
   - 初始保证金比例：$100\%$。即按现价做空 1000 股单价 50 元的股票，需锁定可用资金 $50,000$ 元作为保证金。
   - 用户可用资金减少 $50,000$ 元，`locked_margin` 增加 $50,000$ 元。
2. **盈亏计算：**
   - 浮动盈亏：$(开仓均价 - 当前现价) \times 做空股数$。股价下跌盈利，上涨亏损。
   - 持仓净值（Equity）：$锁定保证金 + 浮动盈亏$。
3. **维持担保比例与强制平仓：**
   - 维持担保比例：$\frac{持仓净值}{当前现价 \times 做空股数}$。
   - 当担保比例低于 **30%** 时，系统判定该仓位出现穿仓风险，自动执行**强制平仓（Liquidation）**：
     - 以市价全额买券平仓，扣除 0.5% 违约惩罚金；
     - 归还剩余保证金至用户可用资金；
     - 平仓产生的买压进一步推高股价，并自动向全服广播**【逼空强平异动】**事件。

### 3.3 玩家行为驱动的事件系统
- **集中扫货（MARKET_SURGE）：** 当 2 分钟内某标的玩家多头买入量突破阈值（>2000股）且显著高于卖单时自动触发。
- **空头围猎（SHORT_SQUEEZE）：** 当大量群友集中开空某标的突破阈值时自动触发，盘面面临空头重压。
- **现实与行业资讯映射（REAL_MAPPING）：** 内置宏观、半导体芯片、新能源电池、白酒消费、创新生物医药等现实产业政策事件池，定期按权重释放，产生产业级漂移因子。

---

## 四、安全与并发设计

1. **防超卖与防负余额（悲观锁）：**
   - 交易时通过 PostgreSQL `SELECT balance FROM users WHERE id = :id FOR UPDATE` 锁定资金；
   - 针对持仓使用 `SELECT ... FROM positions ... FOR UPDATE` 锁定股份，彻底杜绝并发超卖、余额透支或双花问题。
2. **幂等性保障：**
   - 客户端下单自动附带 `client_req_id`，数据库基于用户与请求 ID 唯一性排重，防止弱网环境重复点击扣款。
3. **资金账目流水可追溯：**
   - 任何资金变动均双向记录至 `account_ledger` 表，支持审计对账：期初资金 + 累计流水 = 期末可用资金。
4. **数据库与网络隔离：**
   - PostgreSQL 容器不对公网暴露 5432 端口，仅通过内部 Docker Bridge 网络与 PHP 容器通信。

---

## 五、快速启动 (本地 / 服务器)

```bash
# 1. 复制配置文件
cp .env.example .env

# 2. 启动服务 (后台运行)
docker compose up -d --build

# 3. 检查服务健康状态
docker compose ps
```

启动完成后，通过浏览器访问 `http://服务器IP:8080` 即可畅玩！
默认管理员账号：`admin`，默认密码：**请自行修改**（初始密码见 `src/api/init.sql` 中的种子账户，首次登录后立即在管理后台改掉）。
默认群友注册邀请码：**请自行修改**（初始值见 `src/api/init.sql` 与 `.env.example`，正式开放前务必替换）。
详细 1Panel 部署与 OpenResty 域名 HTTPS 反向代理步骤，请参阅 [DEPLOY_1PANEL.md](./DEPLOY_1PANEL.md)。

### 5.1 本地免 Docker 部署快速预览 (开发调试)

不想构建 Docker 应用镜像、只想本地看看实际效果时，可用一键预览脚本（仅需本机有 docker 与 postgres:15-alpine 镜像，PHP 运行时会自动准备）：

```bash
bash dev/preview.sh start   # 启动预览: http://127.0.0.1:8099
bash dev/preview.sh stop    # 停止预览 (数据库数据保留)
bash dev/preview.sh down    # 停止并清空预览数据
```

- 预览使用 PHP 内置服务器 + 独立临时 PostgreSQL（端口 15432），与生产 Docker Compose 完全隔离。
- 预览数据持久化在命名卷 `cyberstock_preview_pgdata` 中，重启电脑后 `start` 即可恢复。
- 自定义端口：`PREVIEW_PORT=9000 bash dev/preview.sh start`。
