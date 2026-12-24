# Table 2 接入 MIT bridge-engine — 2026-10-13

已在本地完成接入，尚未上传线上网站。

Table 2 现在运行 [Kingston Duffie 的 bridge-engine](https://github.com/kduffie/bridge-engine) 中 BasicCardPlayer 策略的 PHP 适配版。固定版本：aa942930747ab4fda008af492e8b6f61f6e08fd1（上游 package 0.2.0）。原 TypeScript 源码和完整 MIT 许可证保留在 vendor/bridge-engine/。

## 运行方式

- 在已有 PHP 网站服务器直接运行，不需要 Node、Python、新云服务、API 密钥或机器人订阅。
- Table 1 仍使用最基础规则；Table 2 使用 bridge-engine 策略；Tables 3–5 使用现有 DDS。
- 出牌策略只接收当前出牌手的牌、本墩已公开的牌、将牌和实际方位，不接收实际隐藏牌。
- 不使用原项目的叫牌系统。现有 MiniBridge 定约选择、共享桌、计分、复盘与其他功能继续由原网站后端处理。
- BEN 接入文件继续保留在本地，但 Table 2 当前不调用 BEN。

## 出牌规则与适配

首攻随机选择一个持有的花色，再出该花色最小牌；二手低牌；三手需要赢过对方时出高牌；第四手尽量用较小牌赢墩；能识别同伴当前赢墩并考虑将吃。

实际适配修正了三个问题：遵守跟花时只能从合法牌中选择；从明手出牌时按明手实际方位判断同伴；弃牌按真正牌点顺序而不是字符串字母顺序比较。使用已有牌编码避免上游 Card.parse 的荣誉牌解析问题。

这是增加基础打牌战术的练习档，不是保证达到某个固定水平的强 AI。小朋友实际练习后可继续调整。

## 验证

- 8,084 个出牌决定与执行上游 BasicCardPlayer 源码的适配参考一致，包含 40 副完整牌局。
- 实际 PHP 后端连续完成 50 副牌，验证跟花、明手控制、13 墩 / 52 张牌及计分；没有调用远程机器人。
- PHP 语法与原有游戏回归检查通过。
- 22 页 SEO 静态检查通过，FAQ 结构化数据与可见内容一致。
- 练习页和赛事页在 1440、1024、820、390 像素宽度下的布局检查通过。

对照运行的是上游原 BasicCardPlayer 决策代码；参考侧应用与 PHP 适配相同的合法牌、牌点顺序和明手方位修正。并非宣称 PHP 与未经修正的原库逐字相同。

## 上传

使用本次重新生成的 minibridge-seo-update-20261013.zip，解压后按现有目录结构上传至网站根目录，覆盖同名文件。它包含此前 SEO 修改以及本次 Table 2 调整。

本次机器人运行必需的新增文件为 minibridge-bridge-engine.php；需与更新后的 minibridge-room-api.php 一起上传。保留 vendor/bridge-engine/LICENSE 和适配说明。无需上传 BEN 配置、玩家记录或聊天数据。

进入 Table 2 后，机器人应显示 Robot(Bridge-engine)，侧栏显示 Bridge-engine · practice robot。
