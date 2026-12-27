# AI Industry 项目静态站点

中英双语纯静态站点，无框架运行时、无外部字体、无 CDN 依赖。

## 目录

- `index.html` / `en/index.html`：首页
- `intro.html` / `en/intro.html`：项目介绍
- `features.html` / `en/features.html`：功能特性
- `install.html` / `en/install.html`：安装文档
- `usage.html` / `en/usage.html`：使用说明
- `404.html` / `en/404.html`：404 页面
- `assets/img/zh/` 与 `assets/img/en/`：中英文独立图集（图表、宠物、打赏二维码、OG 图）
- `assets/js/site.js`：导航、搜索、图片弹框缩放、宠物表情切换、返回顶部
- `assets/js/three-bg.js`：首页 three.js 蜂巢与行业包背景（按需加载 `three.module.min.js`）
- `search-index.json`：站内搜索索引（中英双语）
- `sitemap.xml`、`robots.txt`：SEO
- 开源许可：[Apache-2.0](../LICENSE)（站点与仓库共用）

## 性能

- 页面全部预生成；CSS/JS 本地托管
- three.js 只在首页按需 import，`prefers-reduced-motion` 或无 WebGL 时不下载
- 搜索索引只在打开搜索时请求
- 静态文件直出：本地回环 TTFB 约 0.3-0.7ms

## 维护约定

- 中英文页面与图片分开维护：英文页面引用 `assets/img/en/`，中文页面引用 `assets/img/zh/`
- 修改内容后同步更新 `search-index.json` 与 `sitemap.xml` 的日期
- 站点图表 `assets/img/{zh,en}/diagrams/*.svg` 与 `docs/diagrams/` 独立维护；v1.11.1 已更新 `docs/diagrams/` 的 8 张图表版本标签，并同步站点 `architecture.svg`；运维手册（备份/PITR、日志分区、业务关停开关、可观测性、安全、数据生命周期、运行手册、性能与 UAT）位于 `docs/ops/`
- 返回顶部按钮只放宠物图片 `xiaoye-onduty.svg`，不放文字
- 公开站点不发布版本日志/发布历史、开发任务清单、开发功能规划/路线图、内部设计文档链接及内部模块编号；仅保留公开产品介绍、功能特性、安装/使用说明与公开运维入口
