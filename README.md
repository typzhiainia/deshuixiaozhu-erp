# 得水小筑 ERP

得水小筑 ERP｜基于 Laravel 开发的轻量级开源食材供应链管理系统，集在线订货、集中采购、商品管理、配送履约、财务对账、发票管理于一体，适用于生鲜配送、粮油批发、学校食堂及团餐供应链企业。

默认截单时间是送货日前一天 21:00（北京时间），可在 .env 的 ORDER_CUTOFF 中调整。已有订单保留当时的截止时间。单位账号仅能访问本单位的订单和发票。

## 开发路线图

当前版本为 **V1.1**。勾选项表示已实现的功能，后续版本为开发计划。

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

### V1.1 · 进销存管理

- [x] 采购入库、销售出库和库存流水
- [x] 商品损耗、采购退货与库存调整
- [x] 采购成本核算、净损耗统计与毛利润计算
- [x] 商品 Excel/CSV 批量导入导出、进销存导出
- [x] 管理员代客下单、后台撤单与账号自助改密

### V1.2 · 经营管理

- [ ] 经营数据驾驶舱、客户利润分析和商品利润排行
- [ ] 应收应付账款、费用管理和账龄分析

### V2.0 · 分拣、配送与智能识单

- [ ] 智能分拣、微信小程序和电子签收
- [ ] 食品安全溯源、智能定价和 AI 订单识别

### V3.0 · 多门店协作

- [ ] 门店分级权限与数据隔离
- [ ] 跨门店采购汇总、库存调拨和经营报表

## 正式安装

需要 PHP 8.3–8.5、Composer 2、MySQL 8，以及 PHP 的 PDO MySQL、fileinfo、mbstring、XML、ZIP 等扩展。

1. 进入项目目录，执行 `mkdir -p storage/framework/views storage/framework/sessions storage/framework/cache/data storage/logs storage/app/private`。执行 `composer install --no-dev --optimize-autoloader`。
2. 复制 `.env.example` 为 `.env`，填写数据库、正式 HTTPS 地址和截单时间。数据库需要提前建立。如部署在 Nginx / Cloudflare 等 HTTPS 反向代理后并以 HTTP 回源，请设置 `TRUSTED_PROXIES=*`（或指定反代 IP）。
3. 运行 `php artisan key:generate`。首次安装使用独立空库，已有系统升级请保留原密钥和配置，先备份再运行 `php artisan migrate --force`。
4. 将网站根目录指向 `public/`，并给 Web 服务用户授予 `storage/` 和 `bootstrap/cache/` 的写入权限。Nginx 对不存在的路径转交 `index.php`，例如 `try_files $uri $uri/ /index.php?$query_string;`。Apache 可使用随包附带的 `public/.htaccess`。
5. 使用与 PHP 网站进程相同的系统用户运行 `php artisan procurement:install`，命令将执行迁移并显示 15 分钟有效的安装码。通过 HTTPS 打开 `/install`，输入安装码，设置管理员账号与密码。首次创建成功后入口关闭。也可跳过网页向导，直接执行 `php artisan migrate --force` 和 `php artisan procurement:admin admin`。
6. 管理员登录后，在「基础设置」开户并增加商品（支持导出当前商品表、下载 `.xlsx` 模板或通过 `.xlsx`/`.csv` 批量导入新增与改价）。上传 PDF 上限为 10 MB，请将 PHP 的 `upload_max_filesize` 和 `post_max_size` 设为至少 12 MB。

## V1.1 进销存使用说明

从 V1.0 升级时，先运行 `php artisan procurement:backup` 并确认备份可用，再运行 `php artisan migrate --force`。管理员进入「采购与履约 → 进销存」，供应商财务可只读查看并导出报表。

1. **按商品建账**。盘点存货后，在「登记入库、退货或库存调整」选择期初入库，填写数量和单位成本。无期初存货可直接采购入库。采购入库和采购退货须选择供应商；已下架商品禁止采购入库，仍可处理尾货退货或损耗。已有流水的商品不可再次登记期初或修改规格、计量单位。
2. **配送出库**。采用单仓、移动加权平均成本。按实际配送数量扣减，补送单实送时单独扣减。库存不足会撤回整次配送登记。更正减少实送量时按原出库成本比例冲回，增加时按当前均价扣减。未建账商品仍可配送，历史订单不会补扣。
3. **损耗和调整**。盘盈须填写单价，盘亏、损耗及采购退货按当前库存均价冲减。请填写原因或凭证号。采购退货只处理库存，不生成供应商退款或应付凭证。
4. **查看毛利与导出**。库存显示当前结存，流水按登记月筛选并展示入库单价，右上角可导出当前结存与月度流水 Excel。销售毛利按送货月份汇总已完成订单的实送收入减去出库成本，并单独统计当月库存净损耗及扣损耗后参考毛利（未扣其他经营费用）。缺成本或售价的明细不参加汇总，页面单独显示行数。

## V1.0 运维指南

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

启用 PDO SQLite 后，运行 `php tests/ledger.php` 检查月度账款，运行 `php tests/orders.php` 检查订单、补送统计和操作审计。运行 `php tests/backup.php` 检查备份恢复和损坏检测。运行 `php tests/inventory.php` 检查库存和毛利。四项测试均使用内存数据库。

## 许可证

项目代码采用 [GNU AGPL v3.0](LICENSE)。第三方依赖和图片按各自许可使用，图片来源见 [ASSETS.md](ASSETS.md)。
