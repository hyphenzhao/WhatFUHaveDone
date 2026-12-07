# 📋 WhatFUHaveDone — 工作日志与智能助手

一个功能完整的个人工作日志系统，集成了**黄历、八字命理、天气预报**，并搭载**AI 智能助手**（支持 DeepSeek / Ollama），帮助你记录任务、分析工作趋势、管理人际关系。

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

- **PHP 8.0+**（需 curl 扩展）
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

## AI 智能助手配置（推荐 DeepSeek）

### 为什么选 DeepSeek？

| 对比 | DeepSeek | Ollama |
|------|----------|--------|
| 部署 | 无需 GPU，云端调用 | 需本地 GPU |
| 速度 | 快（云端算力） | 取决于本地硬件 |
| 费用 | 极低（¥2/百万 token） | 免费（电费） |
| 推荐模型 | `deepseek-chat` (V3) | `qwen2.5:7b` 或 `llama3.1:8b` |

> 💡 **建议**：追求效果和速度选 DeepSeek；追求隐私和免费选 Ollama。

### 配置 DeepSeek

1. 访问 DeepSeek 官网 [platform.deepseek.com](https://platform.deepseek.com) 注册并获取 **API Key**
   - 新用户通常有免费额度

2. 打开你的 WorkLog → 左侧导航 → **🤖 AI 配置**

3. 填写：
   | 字段 | 值 |
   |------|-----|
   | AI 提供者 | `DeepSeek (云端)` |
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
   | AI 提供者 | `Ollama (本地)` |
   | API 地址 | `http://localhost:11434/v1` |
   | API Key | （留空） |
   | 模型名称 | `qwen2.5:7b` |

3. 测试连接 → 保存

---

## 功能概览

### 数据复盘

日程和基础复盘统计不需要额外 Skill。启用四柱 × 曲曲 AI 复盘时，部署端需自行提供获准使用的曲曲 Skill，入口文件为 `skills/ququ-perspective-main/SKILL.md`。缺少时，AI 复盘会提示配置，基础复盘仍可使用。

### 🗓️ 智能日程

左栏「智能日程」支持用一句中文录入会议或待办，核对双时区确认卡片后保存。默认按美国太平洋时间录入，写明「北京时间」时以中国当地日期解读。视图按美西日期组织，重复以录入时区的当地时刻为准。支持每天、每周、每月重复；编辑和删除应用到整组。原有任务计划不迁移、不改动。

也可粘贴带「日期／时间／主题」或 `Date / Time / Subject` 行的通知或邀请邮件。明确字段优先于正文，无法识别的标题、日期或时间需在确认卡片里补全。保存的日程会按「时区设置」显示在首页月历的日期格中；点击时间块打开该日程。

会议地点可以是会议室、地址或 HTTP(S) 链接；如果是混合会议，可同时填写线下地点和单独的线上会议链接。地点会随 `.ics` 导出与 Google Calendar 会议同步。

支持单条和全部 `.ics` 导出。导入是一次性的，目标日历可能不保留提醒，且不会跟随网站自动改期或删除。

WorkLog 不直接发送通知、短信或邮件。已同步的会议由 Google Calendar 通过日历弹窗提醒；导入 `.ics` 时，是否提醒取决于目标日历是否保留提醒及设备权限。

**启用 Google Calendar（可选）**

1. 在 Google Cloud 项目中启用 [Google Calendar API](https://developers.google.com/workspace/calendar/api/auth)，配置 OAuth 同意屏幕，创建类型为「Web 应用」的 [OAuth 客户端](https://developers.google.com/identity/protocols/oauth2/web-server)。授权重定向 URI 填入 `http://127.0.0.1:8080/api/schedule_calendar/callback`（本机）或受保护网站上同一路径的 HTTPS URL。测试模式请先添加自己的 Google 账号为测试用户；[外部测试应用的刷新令牌可能约 7 天过期](https://developers.google.com/identity/protocols/oauth2#expiration)。
2. 给 PHP 服务进程配置以下环境变量并重启。凭据从部署的密钥管理器或**Web 根目录之外**的私有环境文件注入。不要放入仓库、页面、日志或聊天。

   | 变量 | 内容 |
   | --- | --- |
   | `WORKLOG_GOOGLE_CLIENT_ID` | OAuth 客户端 ID |
   | `WORKLOG_GOOGLE_CLIENT_SECRET` | OAuth 客户端密钥 |
   | `WORKLOG_GOOGLE_REDIRECT_URI` | 与 Google Cloud 完全一致的回调 URI，也决定访问地址 |
   | `WORKLOG_CALENDAR_TOKEN_KEY` | 独立的 32 字节 Base64 密钥（可使用 `openssl rand -base64 32` 在私密终端生成并保存在密钥管理器） |
   | `WORKLOG_CALENDAR_OWNER` | 仅非本机部署必填；与 Web 服务器验证并设置的 `REMOTE_USER` 完全一致 |

   Web 和后台脚本须使用同一套变量。支持本机回环或 HTTPS + 可信单用户服务器认证（不要将客户端请求头映射成 `REMOTE_USER`，也不要直接把现有个人站点暴露到公网）。PHP 需要 cURL 和 OpenSSL。数据库中的刷新令牌使用 AES-256-GCM 加密；妥善保留密钥，更换后须重新连接。
3. 在智能日程页点击「连接 Google Calendar」并用本人账号授权。WorkLog 只请求创建和管理它自己日历的权限。点击「同步待处理变更」可将之前保存的会议同步过去；待办留在网站内。之后新增、改期以及删除会议会在本地保存后尝试同步。请在手机上选中「WorkLog · 智能日程」并开启日历应用通知。未指定提醒时默认提前 30 和 5 分钟；录入时指定的提醒优先。
4. 如需在网页关闭后重试尚未同步的变更，在**运行网站的服务器**用 cron / launchd 周期运行 `php scripts/schedule-sync.php`，确保脚本使用同一环境变量。同步成功后提醒由 Google Calendar 发出，不需要网站、Mac 或浏览器继续运行。WorkLog → Google 为单向同步，请在 WorkLog 中改期或删除。断开连接只清除 WorkLog 中的令牌，不会删除 Google 里的日历或会议；可在 Google 账号里另外撤销授权。

可用 `php tests/schedule.php` 运行本地单元测试；加 `--db` 验证数据库同步队列（测试事务回滚，不接触 Google）。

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

### 🌤️ 天气预报

- 基于 Open-Meteo 免费 API，无需密钥
- 自动获取今日天气，手动获取往日/未来天气
- 天气主题渐变背景 + 大号 emoji
- 点击城市名可搜索切换城市

---

## 页面导航

| 路径 | 功能 |
|------|------|
| `/` | 主页（日历 + 黄历 + 任务 + AI） |
| `/people` | 人物管理 |
| `/tasks` | 任务管理 |
| `/results` | 成果管理 |
| `/tags` | 标签管理 |
| `/relationships` | 人际关系图谱 |
| `/profile` | 个人侧写（八字/紫微/简历） |
| `/skills` | AI 技能管理 |
| `/calendar-admin` | 日历数据更新 |
| `/ai-admin` | AI 模型配置 |

---

## 数据库表

| 表 | 说明 |
|------|------|
| `people` / `tags` / `results` | 人物、标签、成果 |
| `tasks` / `task_people` / `task_tags` | 任务及关联 |
| `work_logs` / `result_logs` / `plans` | 每日记录 |
| `worklog_notes` | 工作量备注 |
| `calendar_meta` | 农历/节气/节假日缓存 |
| `weather_cache` | 天气缓存 |
| `user_profile` | 个人侧写（八字/目标/简历） |
| `ai_config` / `ai_skills` / `ai_conversations` | AI 配置与对话 |
| `bazi_analysis` | 八字 AI 解析缓存 |

---

## 技术栈

| 层级 | 技术 |
|------|------|
| 后端 | PHP 8.0+（无框架） |
| 数据库 | MySQL 8.0 |
| 前端 | Vanilla JS + CSS3 Grid/Flexbox |
| AI | DeepSeek / Ollama（OpenAI 兼容 API） |
| 命理引擎 | lunar-javascript（6tail） |
| 天气 | Open-Meteo API |
| 节日 | chinese-days CDN |

## License

MIT
