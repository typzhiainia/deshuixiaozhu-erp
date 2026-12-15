# 安装与使用指南

[返回项目介绍](README.md) · [查看更新进度](CHANGELOG.md)

## 正式安装

需要 PHP 8.3–8.5、Composer 2、MySQL 8，以及 PHP 的 PDO MySQL、fileinfo、mbstring、XML、ZIP 等扩展。

1. 进入项目目录，执行 `mkdir -p storage/framework/views storage/framework/sessions storage/framework/cache/data storage/logs storage/app/private`。执行 `composer install --no-dev --optimize-autoloader`。
2. 复制 `.env.example` 为 `.env`，填写数据库、正式 HTTPS 地址和截单时间。数据库需要提前建立。如部署在 Nginx / Cloudflare 等 HTTPS 反向代理后并以 HTTP 回源，请设置 `TRUSTED_PROXIES=*`（或指定反代 IP）。
3. 运行 `php artisan key:generate`。首次安装使用独立空库，已有系统升级请保留原密钥和配置，先备份再运行 `php artisan migrate --force`。
4. 将网站根目录指向 `public/`，并给 Web 服务用户授予 `storage/` 和 `bootstrap/cache/` 的写入权限。Nginx 对不存在的路径转交 `index.php`，例如 `try_files $uri $uri/ /index.php?$query_string;`。Apache 可使用随包附带的 `public/.htaccess`。
5. 使用与 PHP 网站进程相同的系统用户运行 `php artisan procurement:install`，命令将执行迁移并显示 15 分钟有效的安装码。通过 HTTPS 打开 `/install`，输入安装码，设置管理员账号与密码。首次创建成功后入口关闭。也可跳过网页向导，直接执行 `php artisan migrate --force` 和 `php artisan procurement:admin admin`。
6. 管理员登录后，在「基础设置」开户并增加商品（支持导出当前商品表、下载 `.xlsx` 模板或通过 `.xlsx`/`.csv` 批量导入新增与改价）。上传 PDF 上限为 10 MB，请将 PHP 的 `upload_max_filesize` 和 `post_max_size` 设为至少 12 MB。

## 在线升级

管理员从「资源管理 → 版本更新」手动检查更新源的正式版。检查版本不需要密钥，不会自动安装。旧版首次升级到支持在线升级的版本，仍需先备份并手动部署。以下设置只适用于单机 Linux 或 macOS，需支持符号链接、文件锁和 PHP CLI。

### 自建更新中心

后台默认选择官方更新源 `https://data.centos.club`。也可以在「版本更新」选择 GitHub，再点击「检查更新」。系统会从此次选择的来源读取版本说明和下载包。自建部署可通过 `UPDATE_SERVER` 指定其他 HTTPS 根地址。

安装统计默认关闭。只有明确同意后才将 `UPDATE_TELEMETRY=true` 写入 ERP 的 `.env`。调度器每天 03:30 发送一个按站点生成的随机实例标识和当前版本，关闭后停止上报。服务器访问日志可能包含来源 IP。复制安装时应排除 `storage/updates/instance`，否则可能重复使用同一标识。

### 首次启用

1. 准备一个与原安装目录分开的目录，例如 `/srv/deshui-update`，使用实际绝对路径。确认程序、依赖和本地改动可信，保留原始安装目录。PHP 和调度器使用同一系统用户，需有目录读写权限，启用 ZIP 和进程调用。
2. 在原安装的 `.env` 中填写 `UPDATE_ROOT=/srv/deshui-update`。
3. 使用项目默认的文件缓存、文件会话、本地附件目录和数据库配置，不使用 `DB_URL`、配置缓存或自定义存储路径。SQLite 须为可读写的数据库文件。MySQL 需匹配的 `mysql`、`mysqldump` 工具，以及创建和访问 `deshui_*` 独立数据库的权限。每次升级留出一个新库的空间。
4. 在原安装目录执行 `php artisan config:clear` 和 `php artisan procurement:update-init`。后者记录当前代码指纹并创建 `current` 链接。不要为绕过改动提示反复初始化。将服务器网站根目录切换至 `/srv/deshui-update/current/public`，确认 PHP 能解析符号链接，Nginx 传递真实脚本路径。检查网站可用后再提交升级。
5. 将原来的调度任务改为每分钟执行 `cd /srv/deshui-update/current && php artisan schedule:run`，勿同时调度旧目录。生产部署前在副本中演练。自定义代码和额外上传目录需单独迁移。

### 执行与回退

- 在维护窗口停用外部写入和其他后台任务。管理员检查版本、核对说明、输入当前密码并确认。任务由下一次调度执行，等待超过 15 分钟会作废。也可在当前版本目录手动运行 `php artisan procurement:update-run`。下载失败或摘要不匹配不会切换。
- 系统暂停网站访问，备份数据库及私有附件，在独立数据库副本运行迁移，核对业务记录数、部分财务合计及登录页，再切换 `current` 并复检。失败时保留或恢复原入口。切换中断时下次调度会尝试恢复，若新版本无法启动，可从原安装目录执行上述处理命令。不要直接删除切换日志。
- 新版共用原始 `.env` 和 `storage`。实际数据库由各版本的 `bootstrap/release.json` 指定，优先于原配置中的数据库名。备份及检查请从 `current` 运行。旧库、旧版与失败的候选副本不会自动清理，核实当前指向并备份后再人工处理。恢复访问后如已有新订单，直接切回旧库会丢失这段时间的写入。
- 「更新记录」保留最近 100 次结果。未配置升级目录时，可以检查版本，但不能一键安装。默认关闭安装统计。

### 发布者制作更新包

在干净的发布副本中更新 `config/updates.php` 中的版本号，确认代码及资源可公开后执行以下命令。输出目录须不存在。

```bash
composer install --no-dev --optimize-autoloader
php artisan procurement:release-pack /tmp/deshui-dist
```

将生成的版本号更新包（例如 `v1.3.2.zip`） 上传到对应版本的 GitHub 正式 Release。系统使用检查时 GitHub 返回的 SHA-256 摘要核对下载文件，摘要缺失或不一致时停止安装。此方式依赖 GitHub 仓库和发布账号的可信性。GitHub 自动生成的源码包不能直接用于在线升级。

## 进销存使用说明

从 V1.0 升级时，先运行 `php artisan procurement:backup` 并确认备份可用，再运行 `php artisan migrate --force`。管理员进入「采购与履约 → 进销存」，供应商财务可只读查看并导出报表。

1. **按商品建账**。盘点存货后，在「登记入库、退货或库存调整」选择期初入库，填写数量和单位成本。无期初存货可直接采购入库。采购入库和采购退货须选择供应商；已下架商品禁止采购入库，仍可处理尾货退货或损耗。已有流水的商品不可再次登记期初或修改规格、计量单位。
2. **配送出库**。采用单仓、移动加权平均成本。按实际配送数量扣减，补送单实送时单独扣减。库存不足会撤回整次配送登记。更正减少实送量时按原出库成本比例冲回，增加时按当前均价扣减。未建账商品默认可配送，开启严格模式后会被拦截，历史订单不会补扣。
3. **损耗和调整**。盘盈须填写单价，盘亏、损耗及采购退货按当前库存均价冲减。请填写原因或凭证号。采购退货会影响应付核算，不会自动登记退款。
4. **查看毛利与导出**。库存显示当前结存，流水按登记月筛选并展示入库单价，右上角可导出当前结存与月度流水 Excel。销售毛利按送货月份汇总已完成订单的实送收入减去出库成本，并单独统计当月库存净损耗及扣损耗后参考毛利（未扣其他经营费用）。缺成本或售价的明细不参加汇总，页面单独显示行数。

## 经营管理说明

从 V1.1 升级时，先运行 `php artisan procurement:backup`，再运行 `php artisan migrate --force`。

1. **经营驾驶舱**（管理员「概览 → 经营驾驶舱」）：汇总月度配比销售额、出库成本、销售毛利与毛利率、库存净损耗、日常经营费用及月度经营净利，展示近 6 个月趋势、客户利润排行、商品扣损净毛利排行与价格倒挂/亏本明细预警，支持导出四合一经营损益报表 `.xlsx`。
2. **应付、账龄与费用**（管理员与财务「结算中心 → 应付及费用」）：依据采购入库与采购退货自动核算上游应付账款，支持登记/作废供应商付款；按同账期优先＋先进先出（FIFO）冲抵输出下游应收与上游应付 4 档账龄（0–30 / 31–60 / 61–90 / 90 天以上）；支持登记/作废日常经营费用及整表导出。
3. **合同价批量导入**（管理员「合同与追溯 → 单位合同价」）：支持按单位下载预填在售商品的报价模板 `.xlsx`，填写合同价后批量导入生效。

## 全行业通用化说明

从 V1.2 升级时，先运行 `php artisan procurement:backup`，再运行 `php artisan migrate --force`。新安装时可在 `/install` 向导直接选择适用行业模板。

1. **行业配置与订货规则**（管理员「基础设置 → 行业配置与订货规则」）：默认采用「通用商贸批发」预设，支持一键切换「生鲜粮油」「五金建材」「办公劳保」「日用百货」模板，也可自由修改订货端标题、特色标签、商品分类排序、日常经营费用科目、采购端价格可见开关、每日截单开关、默认交付方式及默认税率。
2. **商品编码、条码与税率**（管理员「基础设置 → 商品管理」）：支持维护唯一商品编码（SKU）、条形码、含税单价与税率（0%–100%），商品与合同价 Excel 导入导出全面兼容按 SKU 匹配。采购端支持输入 SKU 或用扫码枪扫条形码回车快速加购；月度对账单及导出 Excel 自动拆分含税合计、不含税金额与税额。
3. **客户等级折扣与多级定价**：客户单位可设置价格折扣率（如 `95` 代表 九五折），系统按 `生效合同价 > 客户等级折扣价 > 商品基础价` 自动匹配执行单价，并在经营驾驶舱对跌破库存移动均价的客户折扣价发出倒挂预警。
4. **多元履约与按需效期**：订单支持「自有车队配送」「快递 / 物流发货（回填承运商与运单号）」「客户到仓自提」三种交付方式；无保质期的工业品与百货在登记批次/序列号时可免填有效期，勾选「必填效期」的食品/医用商品仍强制校验有效期。

## 运维指南

管理员在「合同与追溯 → 操作日志」按姓名或账号、业务对象组合查询。订单以订单号为检索对象，数量变更值按百分之一计量单位存储。

- **修改与重置密码**：所有登录账号均可在页面右上角用户菜单自助修改密码；管理员可在服务器上运行 `php artisan procurement:password 账号名` 交互式重置任意账号密码。
- **代客下单与后台撤单**：管理员可在「配送管理 → 代客下单」跨截单时间录入急单，并在未配送完成的订单详情页填写原因执行后台撤单。

### 每日备份

在部署服务器上为应用用户配置以下 cron 任务，将路径改为实际项目目录。Laravel 调度器每天北京时间 02:00 执行备份。MySQL 环境需安装匹配的 `mysqldump`，确保调度进程能找到该命令。

```cron
* * * * * cd /path/to/deshuixiaozhu-erp && php artisan schedule:run >> storage/logs/scheduler.log 2>&1
```

- 运行 `php artisan schedule:list` 查看计划，运行 `php artisan procurement:backup` 立即备份并输出备份名。
- 备份保存在 `storage/backups/<备份名>/`，包含数据库、`storage/app/private` 下的附件和 SHA-256 清单。数据库和文件分步复制，需要严格一致时先暂停写入。
- 备份含客户数据，未加密。限制目录访问，另存加密异地副本。系统默认在备份后自动清理超过 `BACKUP_KEEP_DAYS`（默认 30 天）的过期备份且至少保留最新 1 份，可设为 `0` 或使用 `--keep=0` 关闭自动清理。另行妥善保管 `.env` 和应用密钥。

### 恢复演练

1. 仅使用可信备份。运行 `php artisan procurement:restore 备份名`，程序校验文件并输出独立恢复目录，原库和附件保持不变。
2. 在隔离环境中，SQLite 可将 `DB_DATABASE` 指向恢复目录内的 `database.sqlite`。MySQL 需先新建空库，再执行 `mysql -u 用户名 -p 新库名 < 恢复目录/database.sql`。
3. 将恢复目录的 `private/`（如有）复制到隔离环境的 `storage/app/private/`，核对订单、对账金额和附件。正式切换前停止写入并保留回退副本。

## 验证

启用 PDO SQLite 后，运行 `php tests/ledger.php` 检查月度账款，运行 `php tests/orders.php` 检查订单、补送统计和操作审计。运行 `php tests/backup.php` 检查备份恢复和损坏检测。运行 `php tests/inventory.php` 检查库存和毛利。运行 `php tests/management.php` 检查经营驾驶舱、应收应付账龄、费用管理和合同价批量导入。运行 `php tests/universal.php` 检查多行业预设、商品 SKU/条码/税率、客户等级折扣、多元交付运单与可选效期批次。运行 `php tests/regression.php` 检查毛利税口径、对账单跨单位越权、未建账商品交付、履约发货状态机与账龄待定价计数。七项测试均使用内存数据库。


运行 `php tests/updates.php` 使用临时项目、独立 SQLite 文件和模拟发行包验证更新包摘要、失败回退、成功迁移及数据保留。测试中会故意触发失败，最终应显示 `Updates OK`。
