# 1Panel 部署与 OpenResty 反向代理指南

本文档面向使用 **1Panel 运维面板** 的部署者，说明赛博多人股市（CyberStock）v2.1.1 及以上的部署、HTTPS 域名绑定、数据持久化、备份恢复、版本升级与常见问题排查。

> 适用版本：v2.1.1+（应用镜像由 GitHub Actions 自动构建并推送至 GHCR，服务器端无需上传源码与本地构建）。

---

## 一、部署前准备

- 一台已安装 Docker 与 1Panel 的服务器；
- 能够访问 `ghcr.io`（GitHub Container Registry）；若服务器网络无法访问，请参见「常见问题排查」中的镜像拉取说明；
- 需要准备的文件（二者缺一不可）：
  - `docker-compose.yml`
  - `.env`（由 `.env.example` 复制后按需修改）

数据库使用 Docker 命名卷 `cyberstock_pgdata` 持久化，位于项目目录之外；项目目录内仅建议保留上述两个文件及备份文件。

---

## 二、通过 1Panel 部署

### 2.1 准备文件

1. 登录 1Panel 管理面板，进入 **【主机】→【文件】**，创建应用目录（示例：`/opt/1panel/apps/cyberstock`）。
2. 从项目仓库下载 `docker-compose.yml` 与 `.env.example` 上传至该目录，并将 `.env.example` 复制为 `.env`。
3. 按需修改 `.env` 中的配置项：

| 变量 | 说明 |
|---|---|
| `WEB_PORT` | 宿主机 Web 端口，默认 `8080`（反向代理的目标端口） |
| `CYBERSTOCK_TAG` | 应用镜像标签，默认 `latest`；发布后建议固定为具体版本，如 `v2.1.1` |
| `DB_NAME` / `DB_USER` / `DB_PASSWORD` | PostgreSQL 数据库名、用户、密码（务必使用复杂密码） |
| `APP_SECRET` | 预留安全密钥（32 位以上随机字符；当前版本未用于会话签名） |
| `INITIAL_FUND` | 新用户初始虚拟资金，默认 `1000000` |
| `DEFAULT_INVITE_CODE` | 注册默认邀请码（正式开放前务必替换） |
| `MCP_API_KEY` | MCP 操盘手端点鉴权密钥；留空则该端点无鉴权（仅限内网调试） |
| `KURUMI_PASSWORD` | 久留美操盘手账号初始密码（仅首次建库时生效） |
| `NEWAPI_BASE_URL` | NewAPI 网关地址（留空则额度兑换功能禁用） |
| `NEWAPI_EXCHANGE_TOKEN` | NewAPI 访问令牌（需具备用户查看与用户编辑权限） |
| `TZ` | 时区，默认 `Asia/Shanghai` |

> **关于 `APP_SECRET`**：该值为预留项，当前版本未用于会话签名（会话令牌由 `random_bytes` 生成并入库校验）。如需强制所有旧会话失效，请修改管理员密码：应用会同步清除该账号在其他设备上的会话。

### 2.2 创建 Compose 编排

1. 进入 **【容器】→【编排】**，点击 **【创建编排】**；
2. 填写名称 `cyberstock`，路径选择 2.1 中创建的目录；
3. 点击 **【确认】** 并启动。

1Panel 会自动拉取 `ghcr.io/ainogenkai/cyberstock` 与 `postgres:16-alpine` 镜像，并启动以下容器：

- `cyberstock-postgres`（状态：Healthy）
- `cyberstock-app`（端口映射：`0.0.0.0:8080->80/tcp`）

数据库表由应用首次连接数据库时自动创建并自愈（建表脚本唯一来源为 `src/api/init.sql`），无需手工执行 SQL。

> **端口暴露方式（可选收紧）**：默认 `docker-compose.yml` 将 `WEB_PORT` 映射到 `0.0.0.0`，即 `http://服务器IP:8080` 可被公网直连。若仅通过反向代理域名访问，可将 `docker-compose.yml` 中 app 服务的端口配置修改为：
> ```yaml
>    ports:
>      - "127.0.0.1:${WEB_PORT:-8080}:80"
> ```
> 修改后需在编排页面执行更新使配置生效；OpenResty 仍按 `127.0.0.1:8080` 反向代理。注意：若 AstrBot / MCP 客户端通过公网直连 `IP:8080`，收紧后需改走反向代理域名。

> **PHP 运行时版本**：应用镜像固定使用 `php:8.5.14-apache`（精确锁定补丁号）。8.5.14 为 2026-12-17 安全版本，修复 Apache 模块 CVE-2026-151113 / CVE-2026-150630，并包含 CVE-2026-109618 / CVE-2026-109619（php2shell）的修复；PHP 8.2 的官方安全支持已于 2026-12-31 结束，请勿回退到 8.2 镜像。查看运行版本：`docker exec cyberstock-app php -v`。

### 2.3 首次登录与安全事项

1. 浏览器访问 `http://服务器IP:8080`（或反向代理域名）；
2. 内置管理员账号为 `admin`，初始密码为 `src/api/init.sql` 种子账户中定义的值；**首次登录后须立即修改密码**；
3. 默认邀请码定义于 `.env` 的 `DEFAULT_INVITE_CODE` 与 `src/api/init.sql`；正式开放前请替换。

---

## 三、配置 OpenResty 反向代理与 HTTPS

### 3.1 客户端真实 IP（Cloudflare CDN 场景）

在 1Panel 站点设置的 **【客户端真实 IP】** 配置弹窗中（站点接入 Cloudflare CDN 时）：

- 若「IP 来源地址」填写 `127.0.0.1`，OpenResty 仅在收到本机请求时读取 `CF-Connecting-IP`；Cloudflare 回源请求来自边缘节点公网 IP，该配置会导致无法识别真实客户端 IP，日志中全部显示 Cloudflare 节点 IP。
- 推荐配置：**IP 来源地址**填写 `0.0.0.0/0`（启用 IPv6 时另加 `::/0`），**IP Header** 保持 `CF-Connecting-IP`。
- 严谨方案：**IP 来源地址**仅填写 Cloudflare 官方公布的 IP 段（见 Cloudflare 官方文档 https://www.cloudflare.com/ips/）。

### 3.2 创建反向代理站点

1. 进入 **【网站】→【网站】**，点击 **【创建网站】**，类型选择 **【反向代理】**；
2. **主域名**：填写部署域名（示例：`stock.yourdomain.com`）；
3. **代理地址**：`http://127.0.0.1:8080`（与 `.env` 的 `WEB_PORT` 一致）；
4. 点击 **【确认】**。

### 3.3 配置 SSL 证书（HTTPS）

1. 在站点卡片中点击 **【配置】→【HTTPS】**；
2. 使用 1Panel 内置的 Let's Encrypt / ACME 申请证书，或上传已有证书；
3. 勾选 **【HTTP 强转 HTTPS】** 并保存。

### 3.4 反向代理配置优化

在站点 **【配置文件】** 的 `location /` 段落中确认以下配置：

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;

    # 长连接与超时设置
    proxy_http_version 1.1;
    proxy_set_header Connection "";
    proxy_connect_timeout 60s;
    proxy_send_timeout 60s;
    proxy_read_timeout 60s;

    # 禁用缓存以保证实时行情与 MCP 流式响应的准确性
    proxy_buffering off;
    proxy_cache_bypass $http_upgrade;
}
```

> 说明：MCP 的 Streamable HTTP 端点 `/mcp` 由上述 `location /` 一并代理至 8080，无需单独配置。`proxy_buffering off;` 为必需项，否则流式响应可能被缓冲阻塞。保存后 OpenResty 自动重载配置。

---

## 四、数据库持久化、备份与恢复

### 4.1 数据持久化机制

`docker-compose.yml` 中 PostgreSQL 数据目录挂载到 Docker 命名卷：

```yaml
volumes:
  postgres_data:
    name: cyberstock_pgdata
```

只要不执行 `docker volume rm cyberstock_pgdata`，容器停止、重启、升级或更换镜像均不会丢失玩家账号、资金、持仓、成交与行情数据。该卷位于 Docker 存储目录中，不在项目目录内，删除项目目录文件不会影响数据库。

### 4.2 定时备份（1Panel 计划任务）

在 1Panel **【计划任务】** 中新建「执行脚本」任务，执行周期每天一次，脚本内容：

```bash
BACKUP_DIR="/opt/1panel/backup/cyberstock"
mkdir -p "$BACKUP_DIR"
docker exec -t cyberstock-postgres pg_dump -U cyberstock_user cyberstock | gzip > "$BACKUP_DIR/backup_$(date +%Y%m%d_%H%M%S).sql.gz"
find "$BACKUP_DIR" -name "*.sql.gz" -mtime +14 -delete
```

### 4.3 手动备份与恢复

```bash
# 手动备份
docker exec -t cyberstock-postgres pg_dump -U cyberstock_user cyberstock > backup_manual.sql

# 从备份恢复
cat backup_manual.sql | docker exec -i cyberstock-postgres psql -U cyberstock_user -d cyberstock
```

---

## 五、版本升级与回滚

### 5.1 v2.0 → v2.1 升级

1. 备份 `.env` 与数据库（见第四章）；
2. 将项目目录中的 `docker-compose.yml` 更新为 v2.1.1 版本，并在 `.env` 中追加：
   ```ini
   CYBERSTOCK_TAG=v2.1.1
   NEWAPI_BASE_URL=https://api.example.com
   NEWAPI_EXCHANGE_TOKEN=nap_xxxxxxxx
   ```
   （不使用额度兑换功能时，`NEWAPI_*` 两项可留空。）
3. 进入 **【容器】→【编排】→ `cyberstock`**，执行更新（或执行 `cd 项目目录 && docker compose pull && docker compose up -d`）；
4. 容器启动后首次请求将自动完成数据库 schema 升级（版本 200 → 202，幂等），无需手工执行 SQL 或迁移脚本；
5. 确认管理后台「🩺 系统体检」卡片显示正常。

说明：

- v2.1 起 compose 不再挂载 `./src`、`./mcp_kurumi.py`、`./VERSION`，亦不再使用 `build:`；项目目录内的旧源码文件可以删除，但**不得删除 `.env`**；
- 数据库命名卷 `cyberstock_pgdata` 全程保留，无需任何操作。

### 5.2 后续版本更新（镜像标签）

1. 在 `.env` 中将 `CYBERSTOCK_TAG` 修改为目标版本（如 `v2.2.0`）；
2. 执行 `docker compose pull && docker compose up -d`，或在 1Panel 编排页面执行更新；
3. 打开管理后台确认系统体检正常。

如需回滚：将 `CYBERSTOCK_TAG` 改回旧版本标签并重新执行更新即可。数据库结构升级为向前兼容设计，回滚前建议先备份数据库。

### 5.3 本地自建镜像（不使用 GHCR 时）

```bash
docker build -t ghcr.io/ainogenkai/cyberstock:v2.1.1 .
# 将 .env 中 CYBERSTOCK_TAG 设置为该标签，并执行 docker compose up -d
```

### 5.4 从 1.x 升级到 2.0（历史说明）

> 仅适用于从未升级过的 1.x 数据库。已运行 2.x 的部署无需执行本节内容。

2.0 引入了订单簿撮合、系统做市、真实行情锚与守恒校验，数据库新增多张表与列。升级时需：

1. 更新代码并重启容器，应用会自动执行 schema 自愈（补齐新列、创建 `market_account` / `market_inventory` / `feed_status` 等表与约束，幂等安全）；
2. 将 1.x 遗留的历史资金与持仓差额一次性吸收进守恒基线，在容器内执行迁移脚本：

```bash
docker cp /path/to/cyberstock/dev/migrate-2.0.php cyberstock-app:/tmp/migrate-2.0.php
docker exec -it cyberstock-app php /tmp/migrate-2.0.php
docker exec cyberstock-app rm -f /tmp/migrate-2.0.php
```

脚本幂等：重复执行安全；仅调整系统做市账户的基线数值与系统库存兜底，不改动任何玩家余额与持仓。执行成功时输出：

```text
[3/3] 守恒校验 ...
  现金守恒差额: 0 ✅
  股票守恒差额: 0 股 ✅
```

### 5.5 升级后自检

```bash
docker exec cyberstock-app php -v
docker exec cyberstock-postgres psql -U cyberstock_user -d cyberstock -tAc "SELECT version FROM schema_meta"
docker exec cyberstock-app tail -20 /tmp/worker.log
```

- `php -v` 应显示 PHP 8.5.14；
- `schema_meta.version` 应为 202（v2.1.1）；
- worker 日志应出现周期性的「锚价抓取」记录；
- 管理后台 →「🩺 系统体检」应为绿色正常，现金与股份守恒差额均为 0。

---

## 六、NewAPI 额度兑换配置

1. 在 NewAPI 管理面板中创建访问令牌（个人 → 安全与访问 → 访问令牌），权限按最小化原则仅勾选：
   - 管理 · 用户：查看（用于绑定校验）
   - 管理 · 用户：编辑（用于发放额度）
   - 如面板中「充值与订阅管理」为独立资源且发放额度需要，则一并勾选查看与编辑
2. 建议设置令牌过期时间（如 1 年）并配置 IP 白名单为游戏服务器公网 IP；
3. 将令牌与网关地址写入 `.env`：
   ```ini
   NEWAPI_BASE_URL=https://api.example.com
   NEWAPI_EXCHANGE_TOKEN=nap_xxxxxxxx
   ```
4. 执行 `docker compose up -d` 使环境变量生效；
5. 玩家在资产页「AI 额度兑换」卡片中绑定 NewAPI 用户名后即可兑换。兑换比例：¥50,000 = $1 = 500,000 额度点，单笔最低 ¥50,000。

> 令牌仅保存在服务器端 `.env` 中，不会出现在页面或日志中。未配置 `NEWAPI_BASE_URL` / `NEWAPI_EXCHANGE_TOKEN` 时，前端显示「服务尚未配置」，其余功能不受影响。

---

## 七、常见问题排查

### 7.1 无法登录管理员账号

若数据库由旧版本初始化且管理员密码与预期不符，可在宿主机生成新密码哈希并写入数据库：

```bash
# 生成新密码的 bcrypt 哈希
docker exec cyberstock-app php -r "echo password_hash('新密码', PASSWORD_BCRYPT), PHP_EOL;"

# 写入数据库（将 <hash> 替换为上一步输出）
docker exec cyberstock-postgres psql -U cyberstock_user -d cyberstock -c \
  "UPDATE users SET password_hash = '<hash>' WHERE username = 'admin';"
```

### 7.2 MCP 服务（/mcp）无法连接

1. v2.1+ 镜像已内置 `mcp_kurumi.py`，无需挂载；确认容器日志中已启动 MCP 服务：`docker exec cyberstock-app cat /tmp/mcp.log`；
2. 容器内 MCP 访问 Apache 使用 `CYBERSTOCK_URL=http://127.0.0.1:80`（已配置于 docker-compose.yml，请勿改为 8080，后者为宿主机映射端口）；
3. 传输协议为 Streamable HTTP 单端点 `/mcp`，AstrBot 端配置见 `ASTRBOT_KURUMI_SETUP.md`；
4. 浏览器访问 `http://服务器IP:8080/mcp` 应返回 **405 Method Not Allowed**（说明反向代理与内部服务正常）；404 表示反向代理未指向 `/mcp`，502 表示容器内 MCP 进程未启动。

### 7.3 访问 /mcp 返回 421 Misdirected Request

成因：mcp SDK 的 DNS-rebinding 防护校验请求 `Host` 头，默认白名单仅包含 `127.0.0.1:*` / `localhost:*` / `[::1]:*`。若 Apache 以 `ProxyPreserveHost On` 透传外部 Host，SDK 将拒绝请求。

当前镜像已通过 `ProxyPreserveHost Off` 修复（将 Host 归一为后端地址 `127.0.0.1:8000`，SDK 防护保持开启）。验证：

```bash
docker exec cyberstock-app grep -i proxy /etc/apache2/sites-available/000-default.conf
```

### 7.4 访问全站 500 且 Apache 日志提示 "AllowOverride not allowed here"

历史版本的 `src/.htaccess` 中误写了 `AllowOverride All`。该指令只允许出现在服务器主配置中，写入 `.htaccess` 会导致全站 500。当前版本已修正，`src/.htaccess` 应保留（其中的敏感文件禁下载规则依赖其生效；镜像内已内置等效规则作为双保险）。

### 7.5 无法拉取 GHCR 镜像

若服务器无法访问 `ghcr.io`：

- 配置 Docker 镜像加速或代理（1Panel → 容器 → 配置 → 镜像加速 / 代理）；
- 或使用本地自建镜像方式（见 5.3 节）并推送至服务器可访问的私有镜像仓库；
- 若 GHCR 包为私有，需先登录：`docker login ghcr.io -u <GitHub 用户名> -p <read:packages 访问令牌>`。

### 7.6 修改久留美操盘手账号密码

```bash
# 1. 生成新哈希
docker exec cyberstock-app php -r "echo password_hash('新密码', PASSWORD_BCRYPT), PHP_EOL;"
# 2. 写入数据库
docker exec cyberstock-postgres psql -U cyberstock_user -d cyberstock -c \
  "UPDATE users SET password_hash='<上一步输出的哈希>' WHERE username = '福贺久留美';"
# 3. 同步修改 .env 的 KURUMI_PASSWORD 并执行 docker compose up -d
```

### 7.7 MCP_API_KEY 相关

- 未设置 `MCP_API_KEY` 时，容器日志会输出无鉴权警告（MCP 仍可运行，仅限内网调试）；
- 设置后，所有 `/mcp` 请求必须携带 `Authorization: Bearer <MCP_API_KEY>`，否则返回 401；
- AstrBot 持续重试 401 时，核对 `.env` 中的值与 AstrBot headers 中 `Bearer ` 后的值是否完全一致（无多余空格）。

### 7.8 系统体检异常（市场自动冻结）

系统体检发现守恒差额或行级不变量异常时会自动冻结市场，并在管理后台「🩺 系统体检」卡片显示冻结原因。处理流程：

1. 查看体检卡片中的差额明细（现金 / 股份 / 行级）；
2. 确认原因后由管理员在后台执行「解除冻结」；
3. 若因历史数据偏差反复冻结，可在评估后由管理员执行守恒基线重校准（见 5.4 节迁移脚本说明；该脚本同时校准现金基线与系统库存，执行前务必备份数据库）。

### 7.9 数据表瘦身与膨胀排查

系统每约 5 分钟自动清理一次：`orders` 系统挂单复用行不堆积，玩家终态订单保留 7 天；`candles` 分钟 K 线保留 2 天；`market_events`、`feed_status` 等按保留期清理。

如需手动检查表大小：

```bash
docker exec cyberstock-postgres psql -U cyberstock_user -d cyberstock -c "
SELECT relname AS table_name, pg_size_pretty(pg_total_relation_size(relid)) AS size, n_live_tup AS rows
FROM pg_stat_user_tables ORDER BY pg_total_relation_size(relid) DESC LIMIT 10;"
```

> `VACUUM FULL` 会短暂锁表，建议在玩家较少时执行。

### 7.10 解压覆盖时提示权限不足（旧版源码部署方式）

v2.0 及更早版本采用源码目录上传与本地构建方式；若解压遇到权限问题，可在服务器执行项目内的 `dev/fix-server-perms.sh` 将文件权限标准化为 644 / 755。v2.1 起不再需要该流程。
