# 更新日志

## v1.0.4
- 安全扫描整改：后台保存按钮 loading/恢复改保存原按钮子节点、createElement 构建 spinner、文案走文本节点、恢复原节点；全插件不安全 DOM 写入清零，功能不变。

## v1.0.3
- 修复访客头像被放大：旧版 install.php 安装时把 thread_postlist_before.htm 覆盖成无尺寸约束的 avatar-3 旧模板（核心无此头像类，图片按原图大小显示）。现移除覆盖逻辑，访客头像改用核心帖子楼层同一头像组件 md 档（40x40），并加作用域尺寸兜底防主题 img{width:100%} 撑大。
- 设置键统一为 Laity_viewlog（旧 setting.php 误写连字符 Laity-viewlog 导致后台设置不生效），读写兼容旧键。
- 卸载脚本改名 unstall.php → uninstall.php，不再删除 hook 文件；删除 Discuz 残留 thread_plugin_after.htm1 与 img 残留。
- install/upgrade 防御式、保留已有设置；后台保存成功不再跳转、就地绿色提示；后台图标换核心 Tabler 子集内图标。
