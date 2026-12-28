# xnx_checkin 签到插件 v1.0.10

## v1.0.10 修复累计签到天数归零/截断
- 累计天数改为查全部签到记录：当月还没签到时不再显示累计 0 天（如每月 1 日签到前、隔月回来），签到成功返回与落库的累计天数也不再只数近 60 天（签满 60 天后不再卡在 61）。连续天数、奖励、排行榜逻辑不变。
- 升级：后台同名上传覆盖，点升级，清站点 tmp/。

## v1.0.9 修复「有时候点击立即签到无反应」
- 根因：签到/心情/日历/排行榜按钮全靠 htmx 属性绑定，心情按钮又是脚本动态生成的、htmx 不会再处理，点下去毫无反应；请求失败时提示代码在 XN 不存在时还会再抛错，失败被静默吞掉；请求无超时，卡住时防重复标志一直占着。
- 修复：全部按钮改 document 级事件委托（只绑一次），局部刷新、切页回来、动态生成的按钮都可点；点击必有反馈（处理中/成功绿色/失败红色中文），失败可重试；请求加 15 秒超时；响应非 JSON 按失败提示；CSRF token 由页面新生成带入，不依赖旧页面 head 里的 meta。
- 同插件日历翻月、排行榜切换、弹窗签到、后台记录搜索一并改委托；动态内容改 DOM 构建。
- 升级：后台同名上传覆盖，点升级，清站点 tmp/。

# xnx_checkin 签到插件 v1.0

## 功能说明
- 每日签到功能：在首页右侧站点信息下方显示签到按钮
- 积分奖励：使用核心积分系统的积分类型
- 连续签到奖励：3/7/15/30天额外奖励
- 每日前三名额外奖励
- 签到日历页面：查看历史签到记录
- 排行榜页面：累计签到榜和连续签到榜
- 后台管理：配置奖励规则、手动补签、查看统计

## 安装方法
1. 将本插件目录 `xnx_checkin` 放入 `plugin` 目录
2. 进入后台 -> 插件管理，找到「签到插件」，点击安装
3. 安装后启用插件

## 目录结构
```
plugin/xnx_checkin/
├── conf.json                      # 插件信息配置
├── install.php                    # 安装脚本
├── uninstall.php                  # 卸载脚本
├── index.php                      # 插件入口
├── api.php                        # API 路由
├── calendar.php                   # 日历页路由
├── rank.php                       # 排行榜页路由
├── admin.php                      # 后台管理路由
├── model/
│   └── CheckinService.php         # 签到服务类
├── hook/
│   ├── index_site_brief_after.htm # 首页签到块钩子
│   ├── lang_zh_cn_bbs.php         # 语言包钩子
│   ├── index_route_case_end.php   # 前台路由钩子
│   └── admin_index_route_case_end.php # 后台路由钩子
├── view/htm/
│   ├── checkin_block.htm          # 签到块模板
│   ├── checkin_calendar.htm       # 日历页模板
│   ├── checkin_rank.htm           # 排行榜页模板
│   └── checkin_admin.htm          # 后台管理模板
├── lang/
│   └── zh-cn.php                  # 中文语言包
└── update.md                      # 更新记录
```

## 数据库
- 表名：`bbs_xnx_checkin_log`
- 字段：logid, uid, checkin_date, checkin_time, continuous_days, total_days, reward_amount, is_top3, top3_rank

## 技术栈
- 前端：Bootstrap 5, Tabler Icons, htmx, Alpine.js
- 后端：PHP, 使用核心积分系统 CreditsService
- 安全：CSRF 防护、唯一索引防重复、3秒请求限制

## 使用说明
1. 用户登录后可在首页右侧看到签到按钮
2. 点击签到获得积分奖励
3. 可查看签到日历和排行榜
4. 后台可配置奖励规则和手动补签

## 更新记录
- v1.1 (2026-06-29)：新增后台「积分类型」选择设置，支持选择签到奖励发放到 credits/golds/rmbs 等不同积分类型；前端签到页面和弹窗动态显示积分类型名称；排行榜和今日签到列表显示对应用户积分余额；补全 zh-tw/en-us 语言包 [配置不同步]
