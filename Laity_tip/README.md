# Laity_tip 打赏插件

> 在帖子页内打赏帖子。基于 XiunoX v1.1.1 框架规范，Bootstrap 5.3 + Tabler Icons + htmx 4，无 jQuery。

## 目录

- [功能特性](#功能特性)
- [安装与启用](#安装与启用)
- [后台设置](#后台设置)
- [使用说明](#使用说明)
- [路由](#路由)
- [Hooks 注册](#hooks-注册)
- [数据库](#数据库)
- [常见问题](#常见问题)
- [更新日志](#更新日志)

---

## 功能特性

- 帖子页底部互动区：与点赞、收藏按钮同款「打赏」chip
- 点击后异步加载打赏弹窗（htmx 模式）
- 弹窗含：预设金额按钮 + 自定义金额 + 留言 + 余额展示
- 帖子页下方打赏榜卡片：按金额倒序 + 总数统计
- 个人中心「我发出的打赏」「我收到的打赏」两个独立页（侧栏导航）
- 全站「打赏达人榜 / 收赏达人榜」+ 单帖打赏榜
- 被打赏人站内信通知（框架 notify_create）
- 后台一键撤销：自动退款 / 扣回 / 记录标记
- 防刷：冷却时间、每日上限、帖子最小存在时间、用户组白名单
- 完整积分事务：基于 `CreditsService::add/sub` + 失败回滚
- 缓存层使用 `CacheHelper`：打赏榜/达人榜/用户累计

---

## 安装与启用

1. 后台 → 插件管理 → 上传 zip 安装 → 启用
2. 后台 → 插件 → 找到「打赏插件」→ 点击「设置」→ 配置参数
3. 后台 → 权限：管理「打赏记录」入口在「设置」操作列

> 启用后需清理 `tmp/model.min.php`（安装脚本已自动处理）

---

## 后台设置

| 分类 | 配置项 | 说明 |
|---|---|---|
| 基本 | 启用打赏 | 关闭后前台所有打赏 UI 隐藏 |
| 基本 | 使用积分类型 | 对应 `user` 表的字段名，默认 `credits` |
| 基本 | 单次最小 / 最大金额 | 打赏金额限制 |
| 基本 | 每日单用户上限 | `0` 表示不限 |
| 预设 | 预设金额按钮 | 最多 6 个 |
| 留言 | 允许留言 | 关闭后用户无法输入留言 |
| 留言 | 留言最大字符数 | 默认 50 |
| 防刷 | 冷却时间（秒） | 同一用户对同一帖子的最小间隔 |
| 防刷 | 帖子最小存在时间（分钟） | 防止发新帖骗赏 |
| 防刷 | 允许自打赏 | 默认关闭 |
| 权限 | 允许打赏的用户组 | 多选，留空表示不限 |
| 权限 | 允许被打赏的用户组 | 多选，留空表示不限 |
| 展示 | 打赏榜显示条数 | 帖子页打赏榜前 N 条 |
| 展示 | 排行页每页条数 | 达人榜分页 |
| 展示 | 在帖子页显示打赏信息 | 总开关 |
| 展示 | 在帖子页底部互动区显示打赏按钮 | 总开关 |
| 展示 | 启用全站打赏排行页 | 关闭后访问 `laity-tip-rank` 404 |

---

## 使用说明

### 普通用户

1. 进入任意帖子页 → 底部互动区找到「打赏」按钮（带 Tabler coin 图标）
2. 点击后弹出打赏弹窗（含作者头像 / 余额 / 预设金额 / 留言）
3. 选择预设金额或输入自定义金额（限制以后台为准）
4. （可选）输入留言
5. 点击「立即打赏」→ 看到成功提示 → 帖子页自动刷新
6. 个人中心侧栏「我发出的打赏 / 我收到的打赏」可查看历史

### 站长 / 管理员

- 后台 → 插件 → 「打赏插件」→ 设置：调整所有参数
- 后台 → 插件 → 「打赏插件」→ 设置页右上角「打赏记录」可筛选 + 撤销
- 撤销：填写原因 → 自动退款给打赏人、扣回被打赏人、保留审计

---

## 路由

| 路由键 | URL（默认伪静态） | 用途 |
|---|---|---|
| `thread_tip` | `/thread-tip` | 打赏提交（POST） |
| `laity_tip_open` | `/laity-tip-open` | 打赏弹窗 HTML 加载（htmx GET） |
| `laity_tip_sent` | `/laity-tip-sent` | 我发出的打赏 |
| `laity_tip_received` | `/laity-tip-received` | 我收到的打赏 |
| `laity_tip_rank` | `/laity-tip-rank` | 全站打赏榜（默认 sender） |
| `laity_tip_thread_rank` | `/laity-tip-rank-{tid}-{page}` | 单帖打赏榜 |
| `admin: laity_tip_log` | `/admin/laity-tip-log` | 后台记录列表 |
| `admin: laity_tip_revoke` | `/admin/laity-tip-revoke-{id}` | 后台撤销（POST） |

> 路由在 `hook/model_route_table_end.php` 注册，可在路由表统一改写。

---

## Hooks 注册

| Hook | 用途 |
|---|---|
| `model_inc_file.php` | 注册 `LaityTipService` 到 `model.inc.php` |
| `model_route_table_end.php` | 注册前台路由 |
| `model_thread_delete_end.php` | 删帖时清理打赏记录 |
| `model_post_delete_end.php` | 删楼层时清理打赏记录 |
| `index_route_case_end.php` | 前台 route case（`thread-tip` / `laity-tip-*`） |
| `admin_index_route_case_end.php` | 后台 route case（`laity-tip-log` / `laity-tip-revoke`） |
| `lang_zh_cn_bbs.php` | 中文语言包（自动加载到 `$lang['zh-cn']['bbs']`） |
| `thread_message_actions_after.htm` | 帖子页底部互动区「打赏」按钮 |
| `thread_plugin_body.htm` | 帖子页下方打赏榜卡片 |
| `my_sidebar_nav_credits_before.htm` | 我的中心侧栏「我发出的 / 我收到的」导航 |
| `my_sidebar_nav_after.htm` | 侧栏末尾占位 |
| `header_link_after.htm` | 全局 CSS |
| `footer_js_after.htm` | 全局 JS + Modal mount 节点 |

---

## 数据库

表名：`{$tablepre}laity_tip`（默认 `bbs_laity_tip`）

| 字段 | 类型 | 说明 |
|---|---|---|
| id | int unsigned PK | 主键 |
| tid | int unsigned | 帖子 ID |
| pid | int unsigned | 楼层 ID（主帖为 firstpid） |
| from_uid | int unsigned | 打赏人 |
| to_uid | int unsigned | 被打赏人 |
| credits | int unsigned | 金额 |
| credit_type | varchar(32) | 使用的积分类型 |
| message | varchar(255) | 留言 |
| status | tinyint(1) | 1=有效 0=已撤销 |
| create_date | int unsigned | 时间戳 |

索引：`tid`、`from_uid`、`to_uid`、`status_date(status, create_date)`

---

## 常见问题

**Q: 帖子页没有打赏按钮？**  
A: 后台检查「启用打赏」+「在帖子页显示打赏信息」+「在帖子页底部互动区显示打赏按钮」均开启。检查「允许打赏的用户组」白名单（留空=不限）。检查当前用户 gid 是否被禁。

**Q: 打赏失败提示「余额不足」？**  
A: 后台「使用积分类型」填字段名与 user 表一致（默认 `credits`）。需保证 `CreditsService` 已加载（框架默认有）。

**Q: 同一条记录怎么撤销？**  
A: 后台 → 插件设置 → 设置页右上角「操作」按钮 → 列表内点击「撤销」→ 填写原因。

**Q: 修改积分类型后，旧的打赏记录怎么处理？**  
A: 旧记录保留 `credit_type` 字段，撤销时按记录的字段操作，不影响新记录。

**Q: 想支持其他积分字段（如 `golds` / `rmbs`）？**  
A: 后台「使用积分类型」填对应字段名。需要框架 `CreditsService` 已支持该字段（默认 `credits/golds/rmbs` 均支持）。

**Q: 排行榜关闭后访问 `/laity-tip-rank` 怎么办？**  
A: 返回 404。重新开启后台「启用全站打赏排行页」即可。

**Q: 为什么弹窗要 htmx 异步加载？**  
A: 让打赏按钮响应更快、避免在每个帖子页都加载弹窗 HTML 拖慢首屏，符合框架 htmx 纯净架构。

---

## 更新日志

### v1.0.0 (2026-07-18)

#### 新增
- 帖子页底部互动区「打赏」按钮（与点赞/收藏按钮同款 chip 样式）
- 异步加载的打赏弹窗（htmx GET 拉取 HTML 片段）
- 弹窗含预设金额按钮 + 自定义金额 + 留言 + 余额
- 帖子页下方打赏榜卡片（前 N 条 + 总额 + 总数）
- 个人中心侧栏导航（hook: my_sidebar_nav_credits_before）
- 「我发出的打赏」「我收到的打赏」两个独立分页页
- 全站「打赏达人榜 / 收赏达人榜」+ 单帖打赏榜
- 被打赏人站内信通知（notify_create）
- 后台「打赏设置」UI（基于参考版权 UI 改造）
- 后台「打赏记录」列表 + 筛选 + 撤销（自动退款 / 扣回 / 审计）
- 防刷：冷却 / 每日上限 / 帖子最小存在时间 / 用户组白名单
- 完整积分事务（基于 `CreditsService::add/sub`）失败回滚
- 缓存层 `CacheHelper`（打赏榜 / 达人榜 / 用户累计）
- 数据库幂等迁移（`upgrade.php` + `conf.json.version`）
- 适配via浏览器

#### 修复
- v1.0.0: `.htm` hook 文件改用 `<?php` 开头（不再 `<?php exit`）
- v1.0.0: `CreditsService` 使用 `new CreditsService($db, $conf)` 规范构造
- v1.0.0: 通知改用框架 `notify_create($uid, $from_uid, $type, $tid, $pid, $content, $extra)`
- v1.0.0: 路由模式跟随框架 `param(1)` + `is_htmx_request()` + `message()` 三件套

#### 兼容性
- XiunoX v1.1.1+
- PHP 8.0+
- MySQL 5.7+ / MariaDB 10.2+（需 `utf8mb4`）


## 1.0.4 修复
- 修复 `user_nav_end.htm` 使用 `return;` 导致用户主页 Hook 提前中断的问题。
- 按 XIUNOX 插件规范改为条件包裹，不再在 Hook 文件中使用 `return;`。
- 不改变打赏核心功能与用户页打赏记录入口。
