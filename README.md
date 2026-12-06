# 📋 WhatFUHaveDone — 工作日志与智能助手

一个功能完整的个人工作日志系统，集成了**黄历、八字命理、天气预报**，并搭载**AI 智能助手**（支持 DeepSeek、OpenAI、Anthropic、Ollama 和自定义 OpenAI 兼容接口），帮助你记录任务、分析工作趋势、管理人际关系。

---

## 0. 前置需求

### Ubuntu / Debian

```bash
# PHP 8.1 + 扩展
sudo apt update
sudo apt install -y php8.1 php8.1-cli php8.1-curl php8.1-mysql php8.1-mbstring php8.1-xml

# MySQL 8.0
sudo apt install -y mysql-server
sudo mysql_secure_installation

# Apache
sudo apt install -y apache2
sudo a2enmod rewrite
sudo systemctl enable apache2
```

### macOS

```bash
# 安装 Homebrew（如已安装跳过）
/bin/bash -c "$(curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh)"

# PHP 8.1
brew install php@8.1

# MySQL 8.0
brew install mysql
brew services start mysql

# Nginx（macOS 上更推荐 Nginx）
brew install nginx
brew services start nginx
```

> **macOS 注意**：如果已有系统自带的 Apache，建议改用 Nginx 避免端口冲突。Apache 用户把项目放到 `/Library/WebServer/Documents/` 或修改 `httpd.conf` 指向项目目录。

### 验证安装

```bash
php -v        # PHP 8.1+
mysql --version  # MySQL 8.0+
apache2 -v    # 或 nginx -v
```

---

## Quick Start

### Docker 一键启动（推荐）

```bash
git clone https://github.com/hyphenzhao/WhatFUHaveDone.git
cd WhatFUHaveDone
docker compose up -d
```

访问 `http://localhost:8080`。数据库自动初始化，无需手动配置。

### 手动安装

#### 环境要求

- **PHP 8.1+**（需 curl 扩展）
- **MySQL 8.0+**
- **Apache**（或 Nginx + PHP-FPM）
- **pdftotext**（可选，用于简历 PDF 解析）

### 1. 部署代码

```bash
git clone https://github.com/hyphenzhao/WhatFUHaveDone.git
cd WhatFUHaveDone
```

### 2. 创建数据库与用户

```bash
# 登录 MySQL
mysql -u root -p

# 创建数据库和用户
CREATE DATABASE IF NOT EXISTS worklog CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'worklog'@'localhost' IDENTIFIED BY 'worklog_pass_2024';
GRANT ALL PRIVILEGES ON worklog.* TO 'worklog'@'localhost';
FLUSH PRIVILEGES;
EXIT;

# 导入表结构
mysql -u worklog -pworklog_pass_2024 worklog < schema.sql
```

### 3. 修改配置

编辑 `config.php`：

```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'worklog');
define('DB_USER', 'your_user');
define('DB_PASS', 'your_password');
```

### 4. 配置 Apache

将项目目录指向 Apache 的 DocumentRoot，确保 `.htaccess` 或 vhost 配置正确：

```apache
<VirtualHost *:8080>
    DocumentRoot /path/to/WhatFUHaveDone
    <Directory /path/to/WhatFUHaveDone>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

### 5. 启动

访问 `http://localhost:8080`，进入主页。

---

## AI 智能助手配置

### 选择提供者

| 提供者 | API 基础地址 | 模型填写方式 |
|--------|-------------|-------------|
| DeepSeek | `https://api.deepseek.com/v1` | 保留现有模型或填写服务商提供的 ID |
| OpenAI | `https://api.openai.com/v1` | 填写账户可用的模型 ID |
| Anthropic（Claude） | `https://api.anthropic.com/v1` | 填写账户可用的 Claude 模型 ID |
| OpenAI 兼容接口（自定义） | 按服务商提供的地址填写 | 按服务商提供的模型 ID 填写 |
| Ollama（本地） | `http://localhost:11434/v1` | 填写本机已安装的模型名称 |

- 进入“系统管理 → AI 配置”，选择提供者、填写密钥和模型，先测试，再保存。测试草稿不会切换当前使用的 AI；保存后统一供聊天、邮件分析、用户侧写、对话摘要和周期报告使用。
- 原有 DeepSeek 配置不需迁移。密钥留空会保留同一提供者、同一地址的已保存密钥；切换提供者或地址后需重新填写，避免将旧密钥发往新服务。表单中的密钥不会写入浏览器本地存储。
- 地址可填基础地址或完整的 `/chat/completions`、`/messages` 请求地址。OpenAI 提供者使用 Chat Completions 的 `max_completion_tokens`；DeepSeek、Ollama 和自定义兼容接口继续使用原有 `max_tokens` 与采样参数。
- Anthropic 使用原生 Messages API，自动转换系统提示、工具定义、工具调用和工具结果，并保留工具回合中的签名思考块。写入任务、发送邮件等操作继续要求用户确认。支持自定义代理地址，但代理需实现所选协议。
- 接口参考：[OpenAI 官方文档](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create)、[Anthropic 官方文档](https://platform.claude.com/docs/en/api/messages/create)。
- 验证：`php scripts/test_ai_client.php`（协议与密钥规则）和 `php scripts/test_ai_providers.php`（本地模拟接口、聊天工具确认及邮件正文/附件分析；不调用付费接口、不修改已有用户配置）。

### 配置 DeepSeek

1. 访问 DeepSeek 官网 [platform.deepseek.com](https://platform.deepseek.com) 注册并获取 **API Key**

2. 打开你的 WorkLog → 左侧导航 → **🤖 AI 配置**

3. 填写：
   | 字段 | 值 |
   |------|-----|
   | AI 提供者 | `DeepSeek` |
   | API 地址 | `https://api.deepseek.com/v1` |
   | API Key | `sk-xxxxxxxxxxxxxxxx` |
   | 模型名称 | `deepseek-chat` |

4. 点击 **🔍 测试连接** → 看到 ✅ 即为成功 → 点击 **💾 保存配置**

5. 回到主页，右侧面板切换到 **🤖 智能助手** Tab，开始对话

### 配置 Ollama（本地）

1. 安装 [Ollama](https://ollama.com/) 并拉取模型：

   ```bash
   ollama pull qwen2.5:7b
   ```

2. 在 **🤖 AI 配置** 页面填写：

   | 字段 | 值 |
   |------|-----|
   | AI 提供者 | `Ollama（本地）` |
   | API 地址 | `http://localhost:11434/v1` |
   | API Key | （留空） |
   | 模型名称 | `qwen2.5:7b` |

3. 测试连接 → 保存

---

## 功能概览

### 🏠 主页

```
┌ 当日状态 ────────────────────────────────────┐
│ ┌天气┐ ┌ 黄历 ┐ ┌ 任务列表 ───────────────┐ │
│ │☀️28°│ │阳历   │ │ 🔄 进行中              │ │
│ │ 晴  │ │农历   │ │ ✅ 阶段性完成           │ │
│ │     │ │干支   │ │ 🎉 已完成              │ │
│ └────┘ │ 📆流日│ │ ❌ 失败/放弃           │ │
│        └──────┘ └─────────────────────────┘ │
├──────────────────────────────────────────────┤
│ 📅 日历（含农历、节气、节假日标注、周末着色）  │
├──────────────────────────────────────────────┤
│ 🔮 八字大运流年（可折叠，AI 解析）              │
├──────────────────────────────────────────────┤
│ 💪 工作量排行 ｜ 🏆 成果排行（点击查看详情）    │
└──────────────────────────────────────────────┘
```

### 🔮 八字命理系统

- **黄历**：阳历 + 农历 + 天干地支（五行着色）+ 节气
- **大运/流年/流月/流日**：基于用户八字实时计算，AI 一键解析
- **个人侧写**（`/profile`）：上传八字文件、紫微命盘，AI 据此个性化分析
- **技能系统**（`/skills`）：内置八字、紫微、奇门遁甲、倪海厦等 6 个知识库

### 🤖 AI 智能助手

- **Plan-then-Execute** 工作流：先规划、再拉取数据、最后综合分析
- **工具调用**：AI 可直接读取/操作系统中的任务、人员、标签等数据
- **写入需确认**：所有创建/修改/删除操作需用户二次确认
- **对话历史**：自动保存、可切换和删除历史对话
- **上下文感知**：自动携带当前查看日期的黄历信息

### 📅 日历功能

- 农历日期 + 节气标注 + 节假日标注（蓝色【假期】）
- 周末着色（周六蓝、周日红）+ 调休【班】标记
- 任务工作量标记点（彩色圆点）
- 手动更新日历数据（`/calendar-admin`）
- 完成计划后保留原日期和时间，日历格中的计划条用标签色的浅色底、同色系深色文字及对号显示；上方当日状态卡片保留原有底色。同一任务当天的多个计划分别保存完成状态。
- 旧版只留下“已按计划执行”备注的记录，也会在执行当天显示已完成计划条；无时间信息时不推测时间。已有完成计划时不重复显示，展示过程不新增工作量或计划记录。
- 点击完成会保留原计划及起止时间，并在执行备注中保存时间段；日历将时间单独显示，任务标题过长时仅截断标题。旧版未保留时间的记录会在提示中说明。
- 旧部署执行 `migrations/012_plan_completion.sql`。完成接口为 `POST /api/plans/{id}/complete`，重复调用不会重建工作量或覆盖备注。

### 会议任务

- 新建或编辑任务可选择“会议”，任务列表支持按分类筛选。AI 的创建、修改和查询任务工具也支持 `task_type: "meeting"`，修改仍需用户确认；一般任务默认 `general`。
- 主页任务列表仅将进行中的会议单列为“会议”，阶段性完成、已完成和失败/放弃的会议与一般任务归入对应状态组。初次打开只展开“进行中”，其他组默认折叠；本页手动调整的展开状态会在日期切换和列表更新时保留。沉浸模式也仅将进行中的会议单独分组并默认折叠。
- 会议计划到达结束时间后自动完成，并保留原计划日期、起止时间和工作日志。没有结束时间时在次日 00:00 完成；结束时间早于开始时间表示跨午夜的会议。
- 同一任务有多场会议时逐场完成，最后一场结束才将任务阶段设为“已完成”；再添加会议计划会重新进入“进行中”。归档或失败/放弃的任务不自动处理。
- 自动处理从开启会议分类的当天起生效，避免将更早的普通计划补记为已执行。换回“一般任务”可停止自动处理。外部只读 API 可读取 `task_type` 和 `meeting_auto_from`。
- 旧部署先执行 `migrations/013_meeting_tasks.sql`，再为运行网站的服务器用户添加下列定时任务（按实际路径调整）。网站打开时也每分钟检查一次状态，但后台定时任务保证关闭网站后仍能完成。

```cron
* * * * * /usr/bin/php /Volumes/Storage/Workspace/WhatFUHaveDone/scripts/meeting_worker.php >> /home/haifeng/meeting_worker.log 2>&1
```

验证：`php scripts/test_meetings.php`（使用合成用户和记录并清理，不改用户现有会议）。

### 常规性任务

- 新建或编辑任务可选择“常规性任务”（`task_type: "routine"`），任务列表与 AI 工具均支持按分类筛选和创建/修改。
- 主页任务列表和沉浸模式仅将“进行中”的常规性任务单列在“进行中”下方（默认折叠），阶段性完成、已完成和失败/放弃的常规性任务归入对应状态组。
- 常规性任务可不设周期（仅归类，不触发提醒），也可设置每天（固定时间）、每周（多选周几 + 固定时间）或每月（1–31 日 + 固定时间，小月自动对齐月末）。
- 到达固定提醒时间后，“常规性任务”分组标题旁出现红色圆形数字徽标表示当前待处理数量，对应任务标题旁出现【延期】和【忽略】按钮：
  - **延期**：弹窗按“天 + 小时”推后本次提醒（不影响后续固定周期），确认后红点减一（归零则消失），到达延期时间后再提醒。
  - **忽略**：跳过本次提醒并进入下一个固定周期，红点立即减一（归零则消失）。
  - **完成本次**：在卡片上点击 `+1`（记录工作量）自动视为本次已处理并消除红点；若误点后在下次提醒前取消同日 `+1`，提醒自动恢复。
- 旧部署执行 `migrations/015_routine_tasks.sql`（新安装的 `schema.sql` 已包含字段）。验证：`php scripts/test_routine.php`、`node scripts/test_routine.cjs`。

### 人际关系图

- `/relationships` 支持自然展开、防碰撞的 SVG 布局；拖动人物或空白处、滚轮/双指缩放、适应画面和重新排列。
- 可按工作量/成果切换节点大小，按姓名或关系搜索、按关系标签筛选；图与人物列表联动，选中后查看共同记录和人物评分。
- 键盘 Tab 选择节点，Enter 查看详情，方向键调整位置，Esc 取消选择。手机详情排到图下方。
- 布局稳定后自动停止，后台页面暂停；系统偏好减少动态时默认静态显示，可手动开启动态。拖动仅影响当前视图。
- 连线依据真实任务人物关联，统计保留归档任务历史，不将多人的共同记录相加为个人总量。
- 检查：`node scripts/test_graph.cjs`、`php scripts/test_relationships.php`（后者使用临时用户验证 HTTP，并在结束后清理）。

### 🌤️ 天气预报

- 基于 Open-Meteo 免费 API，无需密钥
- 自动获取今日天气，手动获取往日/未来天气
- 天气主题渐变背景 + 大号 emoji
- 点击城市名可搜索切换城市

---

## 📖 工作日记

- 主页日历下方可按选中日期逐条记录文字，支持多行、编辑和确认删除；点击日历可查看或补记其他日期。
- 每条显示原始记录时间，修改后标注“已编辑”。Ctrl / ⌘ + Enter 可快速保存一条。
- 未提交文字和编辑草稿在当前页面切换日期时保留，刷新或关闭页面前请先保存。近期日期使用内存缓存，面板“刷新”可重新读取。
- 日记独立保存，不依赖任务，也不会自动增加工作量。重复保存请求不会新增副本，多页面编辑冲突会保留输入并要求查看最新记录。
- 新安装的 `schema.sql` 已包含日记表；已有安装在项目根目录执行一次：

```bash
php -r 'require "includes/db.php"; get_db()->exec(file_get_contents("migrations/014_work_diary.sql"));'
```

- 接口：`GET /api/diary?date=YYYY-MM-DD` 返回当天记录；`POST /api/diary` 接收 `entry_date`、`content` 和用于重试去重的 `client_token`（16–64 位字母、数字、连字符）；`PUT /api/diary/{id}` 接收 `content`、`version`；`DELETE /api/diary/{id}` 接收 `version`。读写均按当前登录用户隔离。
- 验证：`php scripts/test_work_diary.php` 检查日期、权限、重复提交和编辑冲突；`node scripts/test_work_diary.cjs` 检查草稿、缓存和异步日期切换。均使用独立测试数据。

## 📧 邮箱功能配置

邮箱功能通过 IMAP 收信、SMTP 发信，邮件与附件同步到本地数据库，由 AI 逐封分析（简明标题、摘要、优先级、相关度、需准备的材料），并在主页「今日邮件」面板按相关度/优先级展示。

### 1. 服务器依赖

```bash
sudo apt install -y php8.1-imap && sudo systemctl restart apache2   # IMAP 收信
# 生成邮箱密码加密密钥（config.local.php 已在 .gitignore；首次调用时也会尝试自动生成）
php -r "echo '<?php', PHP_EOL, 'define(\"MAIL_SECRET_KEY\", \"', base64_encode(random_bytes(32)), '\");', PHP_EOL;" > config.local.php
chmod 0644 config.local.php
# 附件目录需同时允许 Apache（www-data）和 cron 用户写入
sudo chown -R <cron用户>:www-data uploads && sudo chmod -R 2775 uploads
```

### 2. 数据库迁移（已有安装）

```bash
mysqldump -uworklog -p --single-transaction worklog > ~/worklog_backup_$(date +%F_%H%M).sql
mysql -uworklog -p worklog < migrations/002_mail_profile.sql
```

### 3. 定时任务（crontab -e）

```
*/5 * * * * cd /path/to/WhatFUHaveDone && /usr/bin/php scripts/mail_worker.php sync --budget=240 >> ~/mail_worker.log 2>&1
0 9 * * *   cd /path/to/WhatFUHaveDone && /usr/bin/php scripts/mail_worker.php analyze --today >> ~/mail_worker.log 2>&1
```

`sync` 每几分钟增量收取（全文件夹、全量历史逐步回填）；`analyze --today` 每天早上对当天新邮件做一轮 AI 分析，之后可在页面手动点“分析”。`php scripts/mail_worker.php status` 查看同步状态。

### 4. 添加邮箱

左侧导航 **系统管理 → 📮 邮箱管理** → 添加邮箱（QQ / 163 / Gmail / Outlook 有预设；需使用**授权码 / 应用专用密码**）→ 测试连接 → 保存后自动首次收取。

每个邮箱可在“编辑 → 邮件签名”中保存独立的纯文本签名，并选择是否自动使用。写信、回复、全部回复和转发的撰写窗口支持临时修改/关闭签名；发送顺序为正文、签名、原邮件引用。切换发件账户会切换签名，不改动正文。已有安装先执行 `mysql -uworklog -p worklog < migrations/010_mail_signatures.sql`；新安装的 `schema.sql` 已包含这些字段。

“全部回复”包含原发件人和其他 To 收件人，原 CC 保留在抄送栏；地址不分大小写去重，并排除当前用户已配置的邮箱。只使用邮件实际保存的 To/CC，不推断密送人。回归检查：`php scripts/test_mail_compose.php`、`node scripts/test_mail_compose.cjs`。

### 5. 用户侧写

**系统管理 → 👤 个人侧写** 上传简历等 PDF/DOCX 作为**身份文档（权威来源）**，AI 据此判断邮件相关度；AI 在对话中会静默记录职称、职位、工作重心等**印象（次级来源）**，可在同一页查看、编辑、删除。

---

## 页面导航

任务归档只控制主页任务分类中的显示。已记录的工作量、成果、计划、日志、附件及历史统计继续保留，历史卡片显示“已归档”；永久删除任务才级联清理其工作记录、成果记录、计划和关联。归档/恢复/删除回归检查：`php scripts/test_task_archive.php`（使用临时测试用户，结束后清理）。

外部 Codex / MCP 接入：在「系统管理 → 外部 AI 接入」创建只读密钥，使用概览、检索、批量详情三个工具。配置、权限、分页和版本缓存说明见 [外部 AI API 文档](docs/external-api.md)。已有部署需执行 `migrations/011_external_api.sql`；可用 `php scripts/test_external_api.php --http` 验证接入。

| 路径 | 功能 |
|------|------|
| `/` | 主页（日历 + 黄历 + 任务 + 今日邮件 + AI） |
| `/mail` | 邮箱（三栏：账户/文件夹、邮件列表、阅读与 AI 分析，右侧智能助手） |
| `/mail-admin` | 邮箱账户管理（IMAP/SMTP、测试连接、同步） |
| `/people` | 人物管理 |
| `/tasks` | 任务管理 |
| `/results` | 成果管理 |
| `/tags` | 标签管理 |
| `/relationships` | 人际关系图谱 |
| `/profile` | 个人侧写（八字/紫微/简历） |
| `/skills` | AI 技能管理 |
| `/calendar-admin` | 日历数据更新 |
| `/ai-admin` | AI 模型配置 |
| `/external-access` | 外部 AI 只读密钥、权限与 Codex MCP 配置 |

---

## 数据库表

| 表 | 说明 |
|------|------|
| `people` / `tags` / `results` | 人物、标签、成果 |
| `tasks` / `task_people` / `task_tags` | 任务及关联 |
| `work_logs` / `result_logs` / `plans` | 每日记录 |
| `worklog_notes` | 工作量备注 |
| `work_diary_entries` | 按用户和日期保存的独立工作日记 |
| `calendar_meta` | 农历/节气/节假日缓存 |
| `weather_cache` | 天气缓存 |
| `user_profile` | 个人侧写（八字/目标/简历） |
| `ai_config` / `ai_skills` / `ai_conversations` | AI 配置与对话（`is_active` = 全系统共享的当前对话） |
| `bazi_analysis` | 八字 AI 解析缓存 |
| `attachments` | 附件（含邮件附件，`entity_type='mail_message'`） |
| `mail_accounts` / `mail_folders` / `mail_messages` | 邮箱账户、文件夹（UID 水位）、邮件 |
| `mail_analysis` | 邮件 AI 分析（标题/摘要/优先级/相关度/行动） |
| `profile_documents` / `profile_impressions` | 身份文档（权威）与 AI 印象（次级） |

---

## 技术栈

| 层级 | 技术 |
|------|------|
| 后端 | PHP 8.1+（无框架） |
| 数据库 | MySQL 8.0 |
| 前端 | Vanilla JS + CSS3 Grid/Flexbox |
| AI | DeepSeek / Ollama（OpenAI 兼容 API） |
| 命理引擎 | lunar-javascript（6tail） |
| 天气 | Open-Meteo API |
| 节日 | chinese-days CDN |

## License

MIT
