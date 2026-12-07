# 卡密任务门户（纯 HTML + PHP + MySQL）

一个基于 MySQL 的卡密制任务交付系统。前台用户凭卡密进入各自独立工作区提交网站信息；后台管理员集中处理并下发链接/文件，状态随之更新。

当前版本：**2.1.0**。前端为原生 HTML/CSS/JavaScript，后端为 PHP 7.3+ + PDO + MySQL，无框架、无 Composer、无构建步骤。

---

## 1. 核心规则

| 规则 | 说明 |
| --- | --- |
| 卡密有效期 | **首次登录成功后**开始 24 小时倒计时；未使用的卡密长期有效。 |
| 每日提交限制 | 每张卡密按 **Asia/Shanghai 自然日**最多提交 **1 次**任务，次日自动恢复。 |
| 下发后锁定提交 | 后台对某条任务下发成功后，该卡密的提交功能被锁定，但卡密仍可正常登录、查看返回结果、下载文件。管理员可在“卡密管理”点“恢复提交”解锁。 |
| 前后台会话 | 管理员与卡密用户可在同一浏览器同时登录，互不挤退；任一侧退出也只退出自己。 |
| 数据隔离 | 前台所有读写严格按会话绑定的卡密过滤，不同卡密数据互不可见。 |
| 文件保留 | 已下发文件在所属卡密**过期满 14 天**后自动删除（未激活卡密永不过期，因此不会触发清理）。 |

---

## 2. 目录结构

```
card-portal/
├── index.php              前台入口（卡密登录 + 用户工作区）
├── action.php             前台接口（登录 / 提交 / 列表）
├── download.php           受保护的文件下载
├── logout.php             前台退出
├── install_db.php         ① 建表 / 结构升级（安装后锁定，管理员可迁移）
├── install.php            ② 管理员初始化 + 生成卡密（装完即删）
├── admin/
│   ├── index.php          后台入口
│   ├── action.php         后台接口
│   └── logout.php         后台退出
├── includes/
│   ├── config.php         全局常量，不保存明文凭据
│   ├── secrets.php        运行时配置读取层（环境变量 / 受保护文件）
│   ├── database.php       PDO 数据库访问层
│   ├── functions.php      安全、会话、指纹与清理函数
│   └── bootstrap.php      会话初始化与安全响应头
├── .private/
│   ├── .htaccess          拒绝 Web 访问
│   └── runtime.php        数据库凭据 + HMAC pepper（勿入版本库）
├── assets/
│   ├── css/               tokens / base / app / admin（页面样式）
│   ├── js/                app.js（前台）/ admin.js（后台）
│   └── dist/              Fabric Kit 组件构建产物（app.js / app.css，已入库）
├── ui/                    Fabric Kit 组件工程（React + TS + Tailwind，仅构建时使用）
│   ├── src/components/fabricui/   shadcn 安装的组件源码
│   ├── src/lib/fabricui/          组件自带引擎（无框架 JS）
│   └── src/fabric-sheet.tsx       后台详情面板（React 岛）
└── data/
    └── uploads/           下发文件存放目录（需 Web 用户可写）
```

> `ui/` 只是构建期工程，`ui/node_modules` 与 `ui/dist` 不入库；线上只需要 `assets/dist`。
> 部署环境的 nginx / Apache 已屏蔽 `/ui/`，源码不会被访问到。

---

## 3. 配置与凭据

### 3.1 不再在代码里写数据库密码

`includes/config.php` 只定义常量，所有敏感值由 `includes/secrets.php` 读取，优先级为：

1. 环境变量；
2. `.private/runtime.php`（或环境变量 `CP_RUNTIME_CONFIG` 指定的文件）。

支持的环境变量：

| 变量 | 说明 |
| --- | --- |
| `CP_DB_HOST` | 数据库主机，默认 `localhost` |
| `CP_DB_PORT` | 端口，默认 `3306` |
| `CP_DB_NAME` | 数据库名（必填） |
| `CP_DB_USER` | 数据库用户（必填） |
| `CP_DB_PASS` | 数据库密码 |
| `CP_DB_PREFIX` | 表前缀，默认 `cp_` |
| `CP_HMAC_SECRET` | 卡密检索 pepper（必填，生成后不可随意更换） |
| `CP_RUNTIME_CONFIG` | 自定义运行时配置文件路径（绝对路径，或相对项目根目录） |

本交付包已在 `.private/runtime.php` 中写入原有连接参数与一个随机 HMAC pepper。部署时建议：

- 将 `.private/` 放到 Web 根目录之外，并用 `CP_RUNTIME_CONFIG` 指向它；
- 或者保留目录内 `.htaccess`（Apache 已拒绝访问；Nginx 需自行配置 `deny all`）；
- 不要将 `.private/runtime.php` 提交到版本库；
- 生产环境优先用环境变量注入，而不是文件。

> **重要**：`HMAC_SECRET` / `CP_HMAC_SECRET` 一旦更改，所有已生成的卡密指纹都将失配；需重新签发卡密。请妥善备份。

### 3.2 业务配置

编辑 `includes/config.php`：

- `CARD_TTL_SECONDS`：首次使用后的有效秒数（默认 86400 = 24 小时）。仅影响**新激活/续期**的卡密。
- `FILE_RETENTION_SECONDS`：卡密过期后文件保留秒数（默认 14 天）。
- `LOCK_SUBMIT_ON_DELIVER`：下发后是否锁定提交（默认 `true`）。
- `MAX_UPLOAD_BYTES` / `MAX_TOTAL_UPLOAD_BYTES`：单文件与单次下发总量上限（默认 50MB / 100MB）。
- `POLL_INTERVAL_MS`：前台与后台轮询间隔（默认 20000ms）。该值会由 PHP 写入页面 `<meta name="poll-interval">`，前后端 JS 均已读取，**修改配置即可生效，无需改 JS**。
- `DB_PREFIX`：表前缀。

---

## 4. 部署与升级

### 4.1 全新部署

1. 将整个 `card-portal/` 放到站点目录，确保 Web 用户对 `data/uploads/` 有写权限。
2. 确认 `.private/runtime.php` 或相应环境变量已配置。
3. 浏览器访问 `/install_db.php`，点击“创建数据表”。将创建 5 张表：
   - `cp_admins` — 管理员
   - `cp_cards` — 卡密（`key_fingerprint` 唯一索引 + `activated_at`）
   - `cp_tickets` — 工单与下发内容
   - `cp_delivery_files` — 下发文件
   - `cp_settings` — 系统设置
4. 访问 `/install.php`，设置管理员账号并生成初始卡密。卡密明文**只显示一次**，未使用前长期有效。
5. 确认可用后删除 `install.php`。`install_db.php` 可保留用于后续升级——安装完成后普通访问会被锁定，只有管理员登录后才能执行结构迁移。

### 4.2 从 2.0.x 升级

1. **先备份数据库和 `data/` 目录。**
2. 用管理员账号登录 `/admin/index.php`，确保会话有效。
3. 访问 `/install_db.php?migrate=1`，提交“执行结构升级”。该操作幂等，会：
   - 补充 `key_fingerprint`、`activated_at`、`submit_locked` 字段；
   - 建立 `key_fingerprint` 唯一索引；
   - 迁移存量卡密有效期：**有提交记录**的按原 `created_at` 视为已激活并保留原到期时间；**从未提交**的改为未激活、长期有效；
   - 存量卡密在首次登录成功后自动补写 HMAC 指纹（无需重新签发）。
4. 升级完成后可删除 `install_db.php`；若以后还需升级再放回。

> 未登录或未安装时访问 `install_db.php` 只能看到状态说明，不能执行任何结构操作；重复安装会被直接拒绝。

---

## 5. 使用流程

**用户侧**
1. 卡密登录 → 进入专属工作区。页面显示到期时间（未激活时显示“未激活 · 使用前长期有效”）与今日额度。
2. 填写网站名称和 http(s):// 链接提交；每张卡密每天限一次。
3. 条目进入“待处理”；管理员下发后变为“处理成功”，返回区显示链接、文件下载按钮和备注。
4. 页面按 `POLL_INTERVAL_MS` 自动检查下发结果，也可手动刷新。
5. 界面统一采用 **Fabric Kit** 设计语言：暗色表面、圆角卡片、1px 细描边、系统字体，无主题切换器。

**管理员侧**
1. 登录后台 → “待处理”集中查看所有用户提交。
2. 对指定条目点“详情 / 下发”，在弹出的 Fabric Kit Sheet 里填写 URL、备注，可上传多个文件。文件先全部落盘，再开启数据库事务更新工单与卡密锁定状态；事务失败会删除本次新文件。
3. “卡密管理”顶部是签发控件（Fabric Kit Popover）：点“生成”展开数量与备注，确认后明文只显示一次。
4. 签发控件下方是搜索与翻页（Fabric Kit InputGroup + Button）：可按卡密掩码、备注或编号搜索，每页 6 张；再往下是四类筛选：**未提交**、**已提交**、**已锁定**、**已停用过期**，并支持停用/启用、续期、恢复提交。
   - 未激活卡密点“续期”只做启用，不启动倒计时；
   - 已激活卡密点“续期”在原到期时间上**累加 24 小时**（若已过期则从当前时间重新起算 24 小时），但**保留首次激活时间** `activated_at` 不变。

---

## 6. 安全设计

| 机制 | 说明 |
| --- | --- |
| 凭据隔离 | 数据库账号密码与 HMAC pepper 不在 `config.php`，由环境变量或 `.private/` 受保护文件读取；`.htaccess` 拒绝 Web 访问。 |
| 卡密检索 | 卡密明文规范化后计算 HMAC-SHA256 指纹，经唯一索引精确查询，不再全表 `password_verify`。仅未迁移的存量行会一次性兼容扫描并回写指纹。 |
| 卡密存储 | 仍只存 `password_hash`，明文仅生成时显示一次；HMAC pepper 单独保存，不落数据库。 |
| 卡密绑定 | 会话只保存内部 `card_id`，所有查询强制按此过滤；客户端传入归属字段无效。 |
| 每日限制 | 事务 + `SELECT ... FOR UPDATE` 行锁保证并发下不会重复占用当日名额。 |
| 文件下载 | 按文件 ID 联表校验归属与状态，强制 `attachment`；文件存随机 `.bin`。 |
| 文件清理 | 卡密激活并过期满 14 天后，下发文件与记录自动删除；每小时最多执行一次，避免轮询开销。 |
| CSRF | 所有状态变更接口校验 CSRF token，安装/迁移表单同样校验。 |
| 会话安全 | Cookie `HttpOnly` + `SameSite=Lax`，HTTPS 下自动 `Secure`；登录重建会话 ID。 |
| 限流 | 同一会话连续 5 次登录失败锁定 15 分钟。 |
| 安装保护 | 安装完成后禁止重复安装；结构升级需管理员会话 + CSRF。 |

---

## 7. 常见问题

**Q：卡密过期了怎么办？**
A：后台“卡密管理”点“续期”。已激活卡密在原到期时间上累加 24 小时（已过期则从当前时间重新起算 24 小时）；未激活卡密保持长期有效。

**Q：为什么新生成的卡密显示长期有效？**
A：新规则是首次登录才开始 24 小时倒计时。卡密生成后放着不用不会过期。

**Q：用户下发后不能再提交新任务？**
A：这是预期行为。下发成功后提交被锁定，但用户仍可登录、查看结果、下载文件。后台点“恢复提交”即可解锁。

**Q：升级后旧卡密还能用吗？**
A：能。有提交记录的旧卡密沿用原到期时间；从未提交的改为长期有效。首次登录会自动补写指纹，后续登录走索引查询。

**Q：忘记卡密怎么办？**
A：卡密只存哈希和 HMAC 指纹，无法找回。后台生成新卡密分发即可。

**Q：忘记管理员密码？**
A：密码只存哈希。可用 SQL 更新 `cp_admins.password_hash`，值为 `password_hash('新密码', PASSWORD_DEFAULT)` 的结果。

**Q：下发文件什么时候被删除？**
A：所属卡密激活并过期满 14 天后。清理在管理员概览、用户列表或下载请求时触发，每小时最多一次；未激活卡密不触发。

**Q：还能切换主题吗？**
A：不提供切换 UI。令牌层默认是 Fabric Kit 暗色，如需亮色可在 `<html>` 上加 `data-theme="light"`，官方亮色令牌已内置在 `tokens.css` 中。

---

## 8. 关键验证场景

升级或部署后建议按以下顺序验证：

1. **配置隔离**：全局搜索确认 `config.php` 与 README 中不再出现数据库密码；删除/改名 `.private/runtime.php` 后页面应给出“运行时配置缺失”提示，而不是回退到硬编码凭据。
2. **安装保护**：未安装时 `install_db.php` 可建表；安装后普通访问只显示锁定说明；直接 POST `action=install` 被拒绝；管理员登录后 `?migrate=1` 可重复执行且不报错。
3. **HMAC 登录**：新生成卡密登录后，`cp_cards.key_fingerprint` 有 64 位十六进制值；用错误卡密登录只返回“卡密无效”；大量卡密场景下登录应只走一次索引查询（可用慢查询日志确认无全表扫描）。
4. **首次使用激活**：新卡密生成后 `activated_at=0`、`expires_at=0`；首次登录成功后 `activated_at` 为当前时间、`expires_at=activated_at+86400`；后台显示到期时间；未激活前页面显示长期有效。
5. **轮询配置**：把 `POLL_INTERVAL_MS` 改成 5000，刷新前台/后台，确认页面 `<meta name="poll-interval" content="5000">`，且网络面板中列表请求间隔约 5 秒。
6. **下发与清理**：上传文件下发后确认 `data/uploads/<工单ID>/` 有随机 `.bin`；手工把该卡密 `expires_at` 改为 15 天前，触发一次概览请求，确认数据库记录与磁盘文件被删除。
7. **视觉统一**：页面不存在主题按钮；HTML 无 `theme-*.js` 引用；`tokens.css` 默认暗色，仅保留可选的 `[data-theme="light"]` 覆盖块。
8. **数据隔离**：两张卡密分别提交任务，A 登录看不到 B 的工单；B 直接猜 A 的文件 ID 下载返回 403。

---

## 9. 技术说明

- 前端：页面仍是原生 HTML / CSS / JavaScript；**后台详情面板使用 Fabric Kit 官方 React 组件**，通过 `ui/` 工程构建后以「React 岛」挂载到 PHP 页面。
- 后端：PHP 7.3+，PDO + MySQL，无 Composer 依赖。
- 卡密检索：规范化明文 → HMAC-SHA256（pepper 来自受保护配置）→ 唯一索引命中 → `password_verify` 双校验。
- 轮询间隔：`config.php` 常量 → PHP `<meta>` → `app.js` / `admin.js`，配置单点生效。
- 文件生命周期：下发落盘 → 工单完成 → 卡密激活并过期 → 14 天后清理。

### 9.1 Fabric Kit 组件工程（ui/）

组件不是手写模拟，而是用官方 shadcn registry 安装的真实源码：

```bash
cd ui
npm install                      # 首次
npm run build                    # 产出 ../assets/dist/app.js + app.css
```

- 已安装：`theme`、`sheet`、`popover`、`button`、`input`、`textarea`、`badge`（含各自依赖的 `cloth-drop` / `dither` / `mount` 等引擎）。
- 新增组件：`npx shadcn@latest add https://fabrickit.org/r/<组件名>.json`，然后在 `src/` 里引用并重新构建。
- 构建产物已入库，**线上部署不需要 Node**；只有改 `ui/` 下的组件或面板代码时才需要重新 `npm run build`。
- 页面通过两个挂载点接入，`admin.js` 只负责投递数据：

```js
// 工单详情（#fabric-ui-root → Sheet）
window.dispatchEvent(new CustomEvent('fk:open-ticket', { detail: { ticket, trigger } }))
window.addEventListener('fk:delivered', () => loadOverview())

// 卡密签发（#fabric-cards-root → Popover）
window.addEventListener('fk:cards-created', (e) => showNewCodes(e.detail.codes))

// 卡密搜索与翻页（#fabric-cards-controls → InputGroup + Button）
window.addEventListener('fk:cards-filter', ...)   // 搜索词
window.addEventListener('fk:cards-page', ...)     // 跳页
window.dispatchEvent(new CustomEvent('fk:cards-pageinfo', { detail: { page, pages, total } }))
```

- Tailwind 只引入 `theme` + `utilities`，**跳过 preflight**，避免重置 PHP 页面既有样式。
