# MiniBridge 搜索与 AI 搜索优化 — 2026-10-13

本地修改已完成并通过验证；尚未上传线上服务器。

## 本次修改

- 练习页：以 MiniBridge Practice Online 为主标题，统一搜索摘要与分享摘要，新增规则和 9 个可见问答，FAQ 结构化数据与正文一致。
- 新增 2026 年 12 月 WBF U14 MiniBridge 赛事指南，注明官方来源、核实日期、报名入口及赛前练习路径。
- 首页与桥牌教学页增加练习页和赛事指南的文字链接。
- 更新 sitemap、llms.txt、llms-full.txt，修正过时的四桌描述，说明 Table 5 的特殊庄家训练模式。
- robots.txt 保持搜索及 AI 爬虫可访问公开内容；排除账户、历史与内部服务端接口。玩家管理页使用 noindex，不进入站点地图。
- 玩家姓名和实时桌面状态标记 data-nosnippet，避免成为 Google 搜索摘要内容。
- 维护脚本保留现有练习功能和问答，刷新元数据不会恢复旧内容。
- 后续调整：按用户最新选择，Table 2 使用 MIT 许可 bridge-engine 的 BasicCardPlayer 策略的 PHP 适配版，直接在现有后端运行。它会二手低牌、三手需要时高牌、第四手尽量用较小牌赢墩。Table 1 为基础机器人，Tables 3–5 使用 DDS。旧 Table 2 的 DDS / BEN 标记不会覆盖新的 bridge-engine 规则。BEN 文件保留在本地，当前不用于 Table 2。

## 赛事来源

- [用户提供的 WBF 官方赛事页](https://championships.worldbridge.org/under-14)
- [WBF 9 月公布的 12 月赛事通知](https://www.worldbridge.org/2026/09/under-14-online-minibridge-next-event-on-12-december/)
- [WBF MiniBridge 规则说明](https://championships.worldbridge.org/under-14/learn-bridge)

核实信息：2026-12-12 14:00 CET，即 13:00 UTC、多伦多 / Barrie 08:00 EST；2026-10-15 开放报名；2013-01-01 或之后出生的选手可参加；免费；在 RealBridge 上打 10 副牌，使用 matchpoints 计分。部分官方子页面仍显示 6 月场次，赛事日期采用最新的 12 月公告。

本网站提供独立练习与教学；官方赛事报名及比赛由 WBF 负责。

## 验证结果

- 22 个 HTML 页面的元数据、canonical、JSON-LD、站点地图与 AI 参考文件检查通过。
- 公开页面的分析脚本使用模拟请求验证；不发送真实统计事件。
- 练习页及赛事指南在 1440、1024、820、390 像素宽度下通过布局检查。
- 桌面首屏可看到第一张练习桌入口；无横向溢出。
- 关闭 JavaScript 后可读取比赛日期、正文及官方来源链接。
- 元数据刷新脚本在临时副本上验证，保留新内容、赛事数据和账户页面的 noindex。
- 本地页面链接、锚点及多伦多时区换算检查通过。
- PHP 测试验证：Table 2 不调用现有四家牌 DDS 出牌服务，遵守跟花规则，并兼容原先保存的 DDS 座位设置。
- BEN 接口测试验证：首攻不发送明手牌；明手回合由庄家控制；使用原始 13 张牌和按出牌时间排列的历史；更换隐藏防守牌不改变发送给 BEN 的资料；非法结果使用备用机器人。
- Python 服务 5 项本地测试通过，涵盖鉴权、请求合法性、配置与 MiniBridge 采样修改。使用模拟 BEN 返回，尚未构建完整 BEN 容器、验证真实引擎或测定实际难度。
- bridge-engine 当前接入验证：8,084 个出牌决定与上游策略的适配参考一致，涵盖 40 副完整牌局；实际 PHP 后端另外连续完成 50 副牌。修正跟花约束、明手实际方位及牌点排序问题。无需新增 Node / Render 服务。

## 上传文件

将 minibridge-seo-update-20261013.zip 内以下文件按说明上传至现有网站根目录，覆盖同名文件：

1. bridge-practice.html
2. wbf-u14-minibridge-championships-2026.html（新增）
3. minibridge-seo.css（新增）
4. index.html
5. bridge-coaching.html
6. minibridge-players.html
7. llms.txt
8. llms-full.txt
9. sitemap.xml
10. robots.txt
11. minibridge-room-api.php（Table 2 机器人调整所必需）
12. minibridge-bridge-engine.php（Table 2 的 PHP 出牌策略，需与第 11 项一起上传）
13. mini-bridge-robots.html（显示 Bridge-engine 机器人状态）
14. vendor/bridge-engine/（上游源代码、MIT 许可证与适配说明）

这是增量文件包，需要现有网站的 CSS、图片、JavaScript 与 PHP 服务；不是整个网站备份。维护脚本和测试仅在本地更新，不必上传。文件包不包含玩家数据、聊天记录或私密配置。Table 2 无需新增配置或外部机器人服务。

BEN 独立服务源码位于 ben-service/，另提供 ben-service-source-20261013.zip，仅保留供未来使用。用户决定暂不创建 Render 付费服务；Table 2 当前本地代码已改用 bridge-engine 的 PHP 适配版。具体练习难度仍需小朋友实际体验后调整。bridge-engine 适配说明位于 vendor/bridge-engine/README.integration.md。

上传后，在已验证所有权的 Google Search Console / Bing Webmaster Tools 提交 sitemap.xml，并请求重新抓取练习页和新赛事页。本次未提交这些账户操作。

## 搜索效果的范围

本次改善可抓取性、内容准确性、内部链接和机器可理解的信息。llms 文件作为已有的补充参考保持同步，不保证 AI 平台使用。搜索收录、排名或 AI 引用由平台决定；不能承诺即时提升。相关依据：[Google AI 搜索官方指引](https://developers.google.com/search/docs/appearance/ai-features)。

赛事结束或 WBF 更改信息后，应同步更新可见正文、搜索摘要、JSON-LD、llms 文件及站点地图日期。
