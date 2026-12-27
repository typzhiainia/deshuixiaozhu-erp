# 更新进度

[返回项目介绍](README.md) · [安装与升级](GUIDE.md) · [GitHub 发行版本](https://github.com/typzhiainia/deshuixiaozhu-erp/releases)

当前开发版本为 **V1.4.6**。

日常修复、功能优化和小幅新增只递增末位版本号，例如 V1.3.1 → V1.3.2 → V1.3.3。重大更新再调整次版本号或主版本号。

## 版本记录

### V1.4.6 · 多仓库管理、仓间调拨与简易加工/拆零（含出成率核算）

- [x] **多仓库平滑升级**：新增 `warehouses` 表并自动初始化默认「主仓」；`stock_movements` 新增 `warehouse_id`（历史数据自动归入主仓）与 `['warehouse_id', 'product_id', 'id']` 复合索引；`orders` 支持可选 `warehouse_id`；`Inventory` 按 `(仓库, 商品)` 独立核算结存数量与移动加权平均成本；进销存页与导出 Excel 支持按单仓筛选或全仓汇总。
- [x] **仓间调拨单（`/admin/warehouses`）**：支持总仓/分仓/冷库/不良品仓管理与多行调拨单；调拨按调出仓当前均价扣减 `transfer_out` 并以等额成本记入调入仓 `transfer_in`（不虚增毛利与损耗）；支持幂等防重与作废反向冲回（调入仓剩余不足时拦截）。
- [x] **简易加工/拆零单与配方（`/admin/processing`）**：支持「毛菜→净菜」加工损耗核算、「整箱→散件」拆零及组合配菜；新增 `process_recipes` 常用配方模板；加工单按 `process_out` 扣减领料成本并叠加附加加工费，按产出数量 × 成本权重精确分摊至各成品 `process_in`（分尾差精确归整到分），自动计算出成率并支持作废反向冲回。
- [x] **升级保护与测试**：`Updater::snapshot()` 纳入 7 张新表；新增 `tests/v146.php` 回归测试并接入 `tests/run.sh`。

### V1.4.5 · 改密/重置密码立即踢出所有旧会话

- [x] **全局会话版本校验（兼容 `file` 会话驱动）**：`users` 表新增 `auth_version` 字段（默认 `1`），`RequireRole` 中间件校验会话与数据库中的 `auth_version` 是否一致；不一致时立即登出并销毁旧会话（网页端跳转 `/login` 并提示「密码已变更，请重新登录。」，JSON 接口返回 `401`）。
- [x] **自助改密保留当前设备**：`SessionController::authenticate()` 登录时写入 `auth_version`；`updatePassword()` 改密时递增 `auth_version` 并同步更新当前会话，使当前设备保持登录、其余旧设备立即失效。
- [x] **全入口重置密码联动**：管理员重置岗位账号（`StaffController`）、重置客户采购账号（`SetupController`，同时补齐清除 `remember_token`）及命令行 `procurement:password` 重置后均同步递增 `auth_version`，立刻踢出目标账号的全部历史会话。
- [x] **停用账号 JSON 响应优化**：`RequireRole` 在停用或无效会话访问 JSON 接口时返回 `401` JSON 而非 `302` 跳转登录页。

### V1.4.4 · 全仓库深度审计修复、死锁与越权加固、PWA/Android 与前端体验完善

- [x] **财务、库存与并发死锁修复**：修复客户报损退货 `return_loss` 重复扣减库存及作废时误用 `return_in` 虚增可售库存的问题；统一 `statements -> payment_proofs` 与 `statements -> return_orders` 加锁顺序消除两处 AB-BA 死锁；退货单归属改取原订单 `orders.billing_entity_id`；历史账龄 `PayablesLedger::aging()` / `agingForSubject()` 补齐回款 `created_at` 截止过滤；`BusinessAnalytics` 补齐 `return_loss` 损耗统计、`restock` 退货成本冲回、`sold_qty` 匹配一致性及 `discount_bp > 0` 倒挂过滤；`Accounts::store()` 拦截超额收款、合并主体零散收款及无原因抹零，`voidReceipt()` 审计保留原 `review_note`；`Statements::reopen()` 提交后清理磁盘孤儿水单文件；`Money::parse()` / `Quantity::parse()` 排除 `bool` 并统一金额字段解析；`FinanceController` 保留有历史欠款/流水的停用供应商；`InventoryController` Excel 导出均价改用 `Inventory::unitCostCents()`。
- [x] **安全、权限、API、升级器与配置加固**：`WebhookNotifier` DNS 解析为空时 fail-closed 并限制显式端口为 `80/443`；`PaymentProofController` 阻断 `unit_finance` 下载 `entity-*` 合并水单、禁止 `entity-*` 错绑子单位、`submit()` 加锁 `statements`；`ContainerController` 补齐司机按归属单位隔离与退还量上限校验；`StaffController::assign()` 拦截已发车/`express`/`pickup` 单、统一锁顺序并清除重置密码后的 `remember_token`；`bootstrap/app.php` 与 `AppServiceProvider` 正式接入 `TRUSTED_PROXIES`（`.env.example` 示例改为 `127.0.0.1,::1`）；加固 `procurement:demo-orders`、`procurement:backup --keep`、`procurement:verify-update` 及 `withoutOverlapping(30)`；`InstallController` 防 `fopen()` 失败 500；`Updater` 补齐 `invoice_orders`/`operation_logs`/`product_favorites` 快照表、`read()` 捕获 `JsonException`、校验 `symlink()`/`rename()`、`appendHistory()` 加锁；`ApiController` 严格校验 `unit_id`、`page` 上限、`distinct` 与 8 位随机单号；`TraceController` 移除未渲染字段并防 `..`；`config/session.php` 读取环境变量。
- [x] **导入、识单、控制器与数据库迁移**：`Supplier` 修复 `importPrices()` 大小写重名静默覆盖、`batch()` 先校验后存盘、`document()` 防路径穿越、`price()` 加锁；`OrderController::revise()` 补齐 `delivery_batches` 拦截；`ProcurementReportController::summaryData()` 改为按 `product_id` 聚合避免重复计算库存与缺口；`DashboardController` 使用 `Money::whereContains()`；`OrderTextParser` 修复 `"A4纸"`/`"502胶水"` 误拆；`SetupController` 统一大小写并清理税率空格；`Pricing::formatDiscount()` 防负数；`ManagementController` 进价暴涨改用加权平均；`CatalogController` 加强路径与参数校验；`Workbook` 改为受限流式读取防 zip 炸弹；修复 `receipts` 回滚迁移漏检 `unit_id IS NULL`，新增 `2026_12_27_000000_v144_hot_indexes.php` 补齐 12 个热查询索引。
- [x] **前端 Blade、PJAX、深色模式与打印 CSS**：将 `#drawer-stock` / `#drawer-stocktake` 与 `#drawer-restock-inbound` 移出 `data-pjax-zone` 并改为事件委托；修复 `upstream.blade.php` 编辑校验失败重置为新建、已交付订单误显示批次增删表单、`manage`/`returns`/`containers`/`order-detail` 抽屉重开与 `old()` 回显；补齐 `viewport-fit=cover`、上移 `.mobile-order-bar` 与 `.update-prompt` 避开底部 Tab；补齐暗黑模式覆盖并同步切换 `theme-color`；修复 PJAX 表单 URL 拼接与 checkbox `"0"`；修正 `delivery-print.css` 列对齐、打印页手机端横向滚动、`label-print` 溢出与 `rawurlencode`；静态资源更新为 `app.css?v=38`、`app.js?v=27`。
- [x] **PWA 与 Android 原生壳加固**：`public/sw.js` 升级至 `deshui-erp-static-v2`，离线未命中返回 `504`，`manifest.webmanifest` 改为 network-first 并移除跨角色 403 快捷方式；`MainActivity.kt` 支持解析 `acceptTypes`（恢复 `.xlsx`/`.csv` 选择）、`clipData` 多选、临时拍照文件清理与状态恢复、`DownloadManager` 下载监听、`shouldOverrideUrlLoading` scheme/host 校验与异常捕获、`SwipeRefreshLayout` 防误刷新；收窄 `file_paths.xml` 至 `camera/`、关闭 `allowBackup`；`build.gradle.kts` 与 `android-apk.yml` 支持 Secrets 正式签名与动态版本号。

### V1.4.3 · 全面审计修复、数据完整性、安全与前端体验加固

- [x] **后端数据完整性与财务口径**：新增 `Money::parse()` 与 `Money::escapeLike()`；库存流水新增 `return_in` / `return_out` / `return_loss` 专属类型（不再污染损耗报表），`Inventory::unitCostCents()` 防整数溢出；进销存总览与采购统计同步扣减未作废退货单；`Statements::reopen()` 拦截存在待核销水单的对账单并记录清理水单审计日志；`FulfillmentController::deliver()` 统一先锁客户/结算主体再锁订单避免死锁；`Supplier::batch()` 限制补送单批次数量上限，`removeBatch()` 提交后清理孤儿 PDF，`editableOrder()` 拦截已交付订单；`StaffController::batchAssign()` 修复 `fulfillment_method` 字段；`DeliveryPrintController` 移除只读 `preview()` 事务锁并返回 `confirm()` 实际更新笔数；`InvoiceController` 支持转义部分票号检索并排除已取消订单；`PurchasePlanController` 补齐 403 守卫并统一交期计算。
- [x] **导入、导出与可配置规则**：`Workbook` 新增 `MAX_COLUMNS = 128` 防 OOM、跳过 `<rPh>` 注音文本、科学计数法展开、UTF-16LE/BE CSV 解码及临时文件异常清理；商品批量导入保留缺失列原值（不误清空单价/不误启停用）、跨键重复检测、大小写不敏感匹配与确定性加锁；合同价导入支持大小写不敏感匹配并记录变更样本；`SystemSettings` 新增 `order_cutoff`（每日截单时刻）与 `batch_lookback_days`（临期批次统计回溯天数）并接入后台设置界面；新增 `operation_logs` 组合与时间索引迁移。
- [x] **安全、API 与升级发布加固**：`WebhookNotifier` 拦截 IPv4 映射 IPv6 / CGNAT / 基准测试网段 / IPv6 ULA 并通过 `CURLOPT_RESOLVE` 绑定解析 IP 防 DNS 重绑定，异常脱敏；开放 API 列表端点全部补齐 `page` / `per_page` 分页及 `meta`；`RequireRole` 与 `public/.htaccess` 增加 `X-Frame-Options`、`Referrer-Policy`、`Permissions-Policy` 安全响应头；`InstallController` 防损坏密钥报错，`install.key` 原子 `0600` 写入；`Release::ROOT_FILES` 纳入 `public/manifest.webmanifest` 与 `public/robots.txt`；`Updater` 校验 file 缓存/会话驱动、扩展跨版本升级快照表范围并修复端口与文件句柄防护；`Backup` 补充 `--default-character-set=utf8mb4`；`release.yml` 增加并发取消防重复打包。
- [x] **前端交互、PJAX、深色模式与模板修复**：修复配送列表批量操作按钮文案被误覆盖的严重 bug，补充 `formmethod="post"` 防连点与空选清理 `submitting`、toast 提示替代 `alert()`、`openDrawer` 兼容 `RadioNodeList`、趋势图 Tooltip 去 `innerHTML` 防 XSS、盘点无效输入清理旧徽章、PJAX 切换后重新同步打印勾选；将 `order-list` / `accounts` / `finance` / `inventory` / `management` / `invoices` 的页头与相关抽屉纳入 `[data-pjax-zone]`；完善深色模式覆盖、修正各主题链接对比度与未作用域祖母绿样式泄漏、排除移动端卡片表格首列 sticky 并设置移动端输入框 `16px` 防 iOS 放大；清理视图内联浅色样式并删除 5 个未引用旧局部模板；补齐抽屉 `old()` 回显与校验失败自动展开、`dashboard` 空趋势与图标兜底、动态 `theme-color`；静态资源更新为 `app.css?v=36`、`app.js?v=25`。
- [x] **PWA 离线缓存、手机端导航与 Android APK**：新增 `public/sw.js` Service Worker 离线缓存与 `public/.well-known/assetlinks.json` 配置，完善 `manifest.webmanifest`；新增手机端底部 Tab 导航栏；新增 `android/` 原生壳工程及 GitHub Actions 自动打包工作流。

### V1.4.2 · 账务口径闭环、安全加固与性能优化

- [x] **退货全链路账务闭环**：月度对账单（预览 / 导出 Excel / 确认冻结 / 微信文案）与经营驾驶舱（趋势、客户与商品利润）同步扣减未作废售后退货单，修复列表与明细金额不一致；修复 `Quantity::show()` 负数格式化异常。
- [x] **开放 API 加固**：`authorizeBearer()` 收口为仅限启用中的管理员账号并节流 `last_used_at` 写入；`POST /api/v1/orders` 补齐已封账月份拦截、待定价商品 422 拦截、`expiry_required` 快照、数量 `decimal:0,2` 校验及事务内幂等防并发 500。
- [x] **Webhook 防 SSRF**：新增目标地址合法性校验（屏蔽 `localhost`、内网/保留/元数据 IP 及 DNS 解析到私网的地址），请求禁用 HTTP 重定向，并在保存设置时即时校验。
- [x] **退货单与转账凭证加固**：退货单将封账校验、订单归属及剩余可退额检查全部移入事务锁内，退货回库改按移动加权平均成本核算并拦截未建账商品；作废退货单开放真实原因输入并拦截已封账账期；转账凭证上传异常自动清理孤儿文件，核销时拦截超额入账，收款作废时同步将关联凭证标为 `voided`。
- [x] **补货入库与体验性能**：补货缺口一键入库增加 `distinct` 去重与 `decimal:0,2` 校验及幂等提示；`CreditCheck` 改为单主体账龄查询（`PayablesLedger::agingForSubject()`）避免全表扫描；补齐财务角色「售后退货」菜单，公开溯源页补充 `throttle:60,1` 限流与过期资质红标预警。

### V1.4.1 · API 鉴权、退货校验与模板加固

- [x] **API 鉴权加固**：签发 Token 的账号被停用后，其 Token 立即返回 `401`。
- [x] **API 下单校验**：`POST /api/v1/orders` 遇到下架或不存在的商品时整单返回 `422`（附 `invalid_product_ids`），不再生成空订单或静默丢弃商品。
- [x] **售后退货单校验**：关联订单必须属于所选客户，扣减金额不得超过该订单已实送金额减去已生效退货后的剩余可退额。
- [x] **微信识单精准匹配**：仅在「商品名包含关键词」时自动填入；关键词仅包含某商品名时（如「大白菜」→「白菜」）只提示疑似商品并要求人工确认。
- [x] **模板加固**：清除全站剩余 9 处内联 `@php(...)` 写法，统一为 `@php ...; @endphp`，避免 Blade 编译异常引发 500。

### V1.4.0 · 微信识单、售后退货、路线排线、食安溯源、凭证核销与开放 API

- [x] **微信文本智能识单**：代客下单页支持直接粘贴客户微信采购文字（如「土豆 10袋，大白菜5箱」），自动按名称 / SKU / 条码匹配并填入数量，未识别行高亮提示。
- [x] **售后退货 / 质量扣款单**：新增 `/admin/returns`，支持「仅质量扣款 / 退回可用库存 / 退回直接报损」，自动冲减对应客户月度应收与跨期账龄；作废退货单自动生成反向库存调整流水。
- [x] **配送路线 / 片区排线与装车核对单**：客户单位支持配置配送路线，新增可打印《司机装车核对单》（`/admin/deliveries/loading-sheet`），按路线分组排序核对装车。
- [x] **供应商资质档案与公开溯源页**：新增 `/admin/certificates`（营业执照、食品经营许可证、农残检测报告等，含 30 天临期/过期预警）；新增免登录公开批次溯源页 `/trace/{lot}`。
- [x] **热敏标签打印**：批次支持直接打印 `80×50mm` 不干胶标签（`/admin/supplier/batches/{id}/label`，含司机订单可见范围鉴权）。
- [x] **经营驾驶舱风控雷达**：自动识别沉睡客户（超 14 天未下单）、滞销库存（近 30 天零出库正库存）及进价暴涨商品（涨幅超 20%）。
- [x] **客户自助上传转账凭证与财务核销**：单位财务可在已确认对账单页上传转账水单照片，供货方财务在对账结算页一键核销并自动生成正式收款记录（幂等防重）。
- [x] **开放 REST API 与 PWA 支持**：新增 `/admin/api-tokens`（Bearer Token SHA-256 哈希存储与吊销），开放 10 个 `/api/v1/*` 端点（含 `GET` 商品/客户/供应商/订单/库存/对账单/退货/周转筐及 `POST /api/v1/orders` 外部下单，已放行 `api/*` CSRF 校验）；新增 `manifest.webmanifest` 支持移动端安装为 PWA。
- [x] **修复与加固**：修复 `supplier.blade.php` 内联 `@php(...)` 引发的 Blade 编译 500；补齐 `portal.blade.php` 的 `<meta name="csrf-token">`；全站静态资源统一为 `app.css?v=35`、`app.js?v=24`。

### V1.3.6.1 · 签收拍照、一键补货入库、Webhook 预警、信用风控与前端升级

- [x] **送货单拍照回传**：订单详情页新增「送货签收凭证」卡片，管理员与配送员支持移动端拍照/上传留证，私有目录存储并走订单权限校验。
- [x] **补货缺口一键转采购入库**：采购汇总缺口单支持一键预填默认供应商与缺口量批量生成采购入库流水（整体事务保护 + 幂等防重 + 在售状态校验）。
- [x] **Webhook 消息推送**：基础设置支持配置企微 / 钉钉 / 飞书群机器人地址与开关，提供连通性测试与一键推送今日经营预警播报。
- [x] **客户信用额度 / 超期提醒**：支持为客户单位配置信用额度与最大授信账期，代客下单时按跨期账龄自动弹出超额/超期风控提醒。
- [x] **前端体验与暗黑模式**：移动端表格固定首列、趋势图悬停 Tooltip、代客下单实时合计条与批量盘点实时差额高亮（均支持 `Enter` 跳行）、顶栏深浅色模式切换（本地持久化防闪烁），并全站统一 `app.css?v=35` / `app.js?v=23`。

### V1.3.6 · 回款抹零、周转筐台账、专属报价单与历史成交价

- [x] **回款抹零**：登记线下收款时支持选填「抹零金额」，月度对账、跨期账龄与微信对账单文案按「实收 + 抹零」自动结清尾差，并在明细与作废审计中单独记录抹零额。
- [x] **周转筐 / 托盘借还台账**：新增 `/admin/containers`（管理员、配送员、财务可用），按客户单位与载具类型统计累计发出、累计收回与当前欠还，支持幂等防重登记流水。
- [x] **客户专属报价单**：单位合同价页面支持一键打印 / 另存为 PDF 客户专属报价单，自动按「合同价 > 客户等级折扣 > 基础价」匹配并标注定价来源与税率。
- [x] **历史成交价参考**：代客下单页自动展示该客户近 180 天内各商品的上次成交价与历史最低价，当前执行价低于历史最低价时标红提醒。

### V1.3.5.1 · 主题配色、微信一键复制与实送提效

- [x] 基础设置新增「后台主题配色」切换（翡翠绿 / 商务深蓝 / 极简炭黑 / 暖棕大地 4 套高对比度预设），支持选择时实时预览，保存后全站侧边栏、登录页与核心按钮即时同步，切换行业模板不覆盖已选配色。
- [x] 版本更新中心推送抽屉新增「先预览弹窗」按钮，发版前可现场预览右下角在线刷新提示卡片效果。
- [x] 采购汇总页新增「复制微信采购单」、月度对账单新增「复制微信对账单」一键纯文本复制按钮，方便直接粘贴至微信群或客户对接。
- [x] 订单详情实送登记新增「一键按订购量填满实送」快捷按钮，自动重置少送处理状态，减少大单逐行核对时间。
- [x] 修复仓库与财务细节：零库存盘盈优先沿用历史入库成本并强化盘点幂等与空日志拦截；总拣配货单排除已送达订单；批量派单跳过已发车及快递/自提订单；工作台与批次台账临期/过期预警收口至近 90 天配送批次；供应商对账单导出自动转义名称中的特殊路径字符。

### V1.3.5 · 智能备货、总拣配货与批量盘点

- [x] 商品支持配置安全库存预警线与默认首选供应商（含后台抽屉维护与 Excel/CSV 批量导入导出），工作台与进销存支持一键筛选低于安全库存的商品。
- [x] 采购汇总页自动核算「当前库存」与「建议采购补货缺口（`待交付需求 + 安全库存 − 当前结存`）」，导出 Excel 升级为《采购分拣总表》《采购补货缺口单》《客户订单明细》三表联动。
- [x] 新增可打印《仓库汇总分拣配货单》（按分类/商品汇总拣货总量并列出各客户/收货点分播明细）；配送管理列表支持勾选多单批量指派配送员与批量一键发车。
- [x] 进销存新增可视化「库存批量盘点」抽屉，支持一次录入多商品实盘数并自动按移动加权均价生成盘盈/盘亏流水与审计日志。
- [x] 应付账款支持展开并导出单供应商月结对账单 `.xlsx`（期初欠款、本月入库/退货、有效付款、期末应付）；批次溯源与工作台新增 30 天内临期及已过期预警筛选。

### V1.3.4 · 界面升级、对账隔离与升级对齐

- [x] 后台与采购门户升级为现代化 SaaS 侧栏与抽屉交互，支持自定义企业名称、企业 Logo 与登录/工作台欢迎语，并同步至送货单、安装页与错误页。
- [x] 版本更新中心同时保留一键原子在线升级（6 项环境自检、密码确认、独立目录回退保护）与已登录浏览器端刷新提示推送，保持运行版本号与提示版本号独立校验。
- [x] 单位财务可从发票页查看和导出本单位月度明细。合并结算时隐藏其他单位订单、集团快照、回款和统一发票。
- [x] 升级失败时核对当前版本和候选目录，尝试清理本次创建的候选文件及 MySQL 副本。补充运行用户检查和 Nginx 部署说明。
- [x] 优化登录限流、合同价格查询和库存均价取整，改进批量打印和配送缺货登记，完善全套自动化测试校验。

### V1.3.3 · 在线升级

- [x] 在管理后台显示当前版本、官方更新源或 GitHub 的最新正式版和更新说明，由管理员确认升级。
- [x] 升级前检查运行环境、磁盘空间、文件权限和本地代码改动，校验更新包的 SHA-256 摘要。
- [x] 暂停写入并备份数据库和附件，保留原有 `.env`、应用密钥、上传文件和历史备份。
- [x] 在独立目录部署新版代码，执行增量迁移，检查订单、库存、对账数据和附件是否完整。
- [x] 显示升级进度并记录结果。迁移失败保留旧版，切换后自检失败自动回到原代码和原库。

### V1.3.1 · 缺陷修复

- [x] 经营报表毛利税口径修正：收入按含税 / 不含税双列，毛利按「不含税收入 − 不含税出库成本」核算，税额不再虚增毛利
- [x] 价格倒挂预警改用不含税售价与不含税库存均价比较，消除按含税价比较导致的漏报
- [x] 单位财务仅可访问本单位及其所属结算主体的对账单与账单明细，消除跨单位越权读取与代确认
- [x] 履约发货状态机收紧：已交付订单不再被改写发货时间，仅允许更正承运商与运单号
- [x] 未建账商品交付留痕（操作日志与提示），并提供「严格模式」开关按需拦截
- [x] 应收账龄待定价按订单行计数，不再按订单去重

### V1.3 · 全行业通用化

- [x] 多行业预设模板（通用商贸 / 生鲜粮油 / 五金建材 / 办公劳保 / 日用百货）与动态分类、费用科目、订货门户配置
- [x] 商品编码（SKU）、条形码（支持扫码枪检索加购）与税率核算（订单及对账单含税 / 不含税 / 税额自动拆分）
- [x] 客户等级折扣价（`专属合同价 > 客户等级折扣价 > 基础批发价`）与采购端实时报价/购物车总价显示开关
- [x] 多元交付方式（自有车队配送 / 快递物流填单号 / 客户到仓自提）、可选截单限制与按商品可选的批次效期管理

### V1.2 · 经营管理

- [x] 经营数据驾驶舱、客户利润分析和商品利润排行
- [x] 应收应付账款、费用管理和账龄分析
- [x] 价格倒挂预警与单位合同价 Excel 批量导入导出

### V1.1.1 · 批量操作与账号管理

- [x] 商品 Excel/CSV 批量导入导出、进销存导出
- [x] 管理员代客下单、后台撤单与账号自助改密
- [x] 备份保留期限与清理

### V1.1 · 进销存管理

- [x] 采购入库、销售出库和库存流水
- [x] 商品损耗、采购退货与库存调整
- [x] 采购成本核算、净损耗统计与毛利润计算

### V1.0 · 基础功能与稳定性

- [x] 商品、采购单位、在线订货和订单管理
- [x] 配送、补送、打印和 Excel 导出
- [x] 月度对账、发票管理和回款统计
- [x] 订单提交、修改和撤销审计，补送统计去重
- [x] 角色及订单可见性、账期冻结与重复提交回归验证
- [x] 操作日志按姓名、账号和业务单号组合筛选
- [x] 数据库与附件定时备份、校验和独立目录恢复
- [x] 手机端订货数量调整、实送登记和缺货处理
- [x] 首次安装向导和一次性管理员设置

## 后续计划

### V2.0 · 分拣、配送与智能识单

- [ ] 智能分拣、微信小程序和电子签收
- [ ] 食品安全/质检溯源、智能定价和 AI 订单识别

### V3.0 · 多门店协作

- [ ] 门店分级权限与数据隔离
- [ ] 跨门店采购汇总、库存调拨和经营报表
