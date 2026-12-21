# 得水小筑 ERP

[![访问量估计](https://komarev.com/ghpvc/?username=typzhiainia-deshuixiaozhu-erp&label=Views&color=087f8c&style=flat)](https://github.com/antonkomarev/github-profile-views-counter)
[![GitHub Stars](https://img.shields.io/github/stars/typzhiainia/deshuixiaozhu-erp?label=Stars)](https://github.com/typzhiainia/deshuixiaozhu-erp/stargazers)
[![GitHub Forks](https://img.shields.io/github/forks/typzhiainia/deshuixiaozhu-erp?label=Forks)](https://github.com/typzhiainia/deshuixiaozhu-erp/forks)
[![最新 GitHub 发布版本](https://img.shields.io/github/v/release/typzhiainia/deshuixiaozhu-erp?label=Release)](https://github.com/typzhiainia/deshuixiaozhu-erp/releases/latest)
[![GitHub 发布附件累计下载量](https://img.shields.io/github/downloads/typzhiainia/deshuixiaozhu-erp/total?label=Downloads)](https://github.com/typzhiainia/deshuixiaozhu-erp/releases)
[![AGPL-3.0](https://img.shields.io/badge/License-AGPL--3.0-blue)](LICENSE)

面向批发、分销和集采企业的开源订货与进销存系统。客户可以在手机上选品下单，配送员按实际交付数量登记，财务按月对账，管理者可以查看每个客户和商品带来的毛利。

**[查看更新进度与开发计划](CHANGELOG.md)** · [安装与使用指南](GUIDE.md) · [开源许可](LICENSE)

## 主要功能

| 业务环节 | 可以做什么 |
| --- | --- |
| 商品与定价 | 用 Excel 或 CSV 批量维护商品、安全库存与默认供应商，按 SKU 或条码检索。下单按 `生效合同价 > 客户等级折扣价 > 商品基础价` 匹配单价。 |
| 客户订货 | 支持扫码加购、常购清单、采购计划、管理员代客下单与微信文本智能识单（自动填入草稿并提示历史成交价）。可选择随时接单或按指定时间截单，支持自定义企业品牌、主题配色、暗黑模式与 PWA 安装到手机桌面。 |
| 采购与库存 | 自动计算建议采购补货缺口并支持一键转采购入库，登记采购入库、退货、损耗与可视化批量盘点。按实送数量扣减已建账库存，用移动加权平均法计算出库成本。 |
| 配送与交付 | 支持车队配送、快递物流、到仓自提、配送路线排线与周转筐借还台账。可打印仓库汇总分拣配货单、司机装车核对单与 `80×50mm` 热敏标签，支持批量指派配送员与发车、送货单拍照签收、批次效期预警、供应商资质存档及公开扫码溯源页（`/trace/{lot}`）。 |
| 对账与收付款 | 支持客户独立对账或合并结算（拆分含税金额与税额）、回款抹零、售后退货/质量扣款冲减应收、客户上传转账水单与财务一键核销、发票归档、导出单供应商月结对账单，跟踪应收、应付、信用额度超期提醒和账龄。 |
| 经营分析 | 查看销售额、成本、毛利、损耗和费用趋势，按客户或商品比较利润，内置报价倒挂、沉睡客户、滞销库存与进价暴涨风控雷达，并支持企微 / 钉钉 / 飞书 Webhook 预警播报。 |
| 开放生态 | 内置开放 REST API（Bearer Token 管理与 10 个 `/api/v1/*` 端点，支持查询主数据/账款/库存及外部创建订货单），方便对接小程序、BI 看板、n8n 与财务软件。 |

## 适用行业

内置通用商贸批发、生鲜粮油团餐、五金建材工业品、办公劳保集采、日用百货快消五套预设。管理员可按业务调整商品分类、费用科目、价格显示和交付方式。

## 部署与管理

系统基于 Laravel，支持私有化部署。管理员、采购员、配送员、供应商财务和单位财务按角色使用各自的功能。支持操作日志查询、数据库与附件备份、独立目录恢复和[在线升级](GUIDE.md#在线升级)。

## 许可证

项目代码采用 [GNU AGPL v3.0](LICENSE)。第三方依赖和图片按各自许可使用，图片来源见 [ASSETS.md](ASSETS.md)。
