# 得水小筑 ERP

得水小筑 ERP｜基于 Laravel 开发的轻量级开源食材供应链管理系统，集在线订货、集中采购、商品管理、配送履约、财务对账、发票管理于一体，适用于生鲜配送、粮油批发、学校食堂及团餐供应链企业。

默认截单时间是送货日前一天 21:00（北京时间），可在 .env 的 ORDER_CUTOFF 中调整。已有订单保留当时的截止时间。单位账号仅能访问本单位的订单和发票。

## 开发路线图

当前正在开发 **V1.0 社区版**。勾选项表示已实现的功能，后续版本为开发计划。

### V1.0 · 完善开源社区版

- [x] 商品、采购单位、在线订货和订单管理
- [x] 配送、补送、打印和 Excel 导出
- [x] 月度对账、发票管理和回款统计
- [x] 订单提交、修改和撤销审计，补送统计去重
- [ ] 继续排查业务问题，完善角色权限、账期冻结和并发测试
- [ ] 完善操作审计，支持按操作人和业务单号追查变更
- [ ] 自动备份数据库及业务附件，验证恢复流程
- [ ] 优化移动端订货与配送体验
- [ ] 提供在线安装向导

### V1.1 · 进销存管理

- [ ] 采购入库、销售出库和库存流水
- [ ] 商品损耗、退货与库存调整
- [ ] 采购成本核算和毛利润计算

### V1.2 · 经营管理

- [ ] 经营数据驾驶舱、客户利润分析和商品利润排行
- [ ] 应收应付账款、费用管理和账龄分析

### V2.0 · 商业专业版

- [ ] 智能分拣、微信小程序和电子签收
- [ ] 食品安全溯源、智能定价和 AI 订单识别

### V3.0 · 云服务平台

- [ ] 多租户、企业自主注册与企业数据隔离
- [ ] 套餐管理、在线订阅和平台运营后台

## 正式安装

需要 PHP 8.3–8.5、Composer 2、MySQL 8，以及 PHP 的 PDO MySQL、fileinfo、mbstring、XML、ZIP 等扩展。

1. 进入项目目录，执行 `mkdir -p storage/framework/views storage/framework/sessions storage/framework/cache/data storage/logs storage/app/private`。执行 `composer install --no-dev --optimize-autoloader`。
2. 复制 `.env.example` 为 `.env`，填写数据库、正式 HTTPS 地址和截单时间。数据库需要提前建立。
3. 运行 `php artisan key:generate`、`php artisan migrate --force`、`php artisan procurement:admin admin`。按提示设置管理员密码。
4. 将网站根目录指向 `public/`，并给 Web 服务用户授予 `storage/` 和 `bootstrap/cache/` 的写入权限。Nginx 对不存在的路径转交 `index.php`，例如 `try_files $uri $uri/ /index.php?$query_string;`。Apache 可使用随包附带的 `public/.htaccess`。
5. 管理员登录后，在「基础设置」开户并增加商品。上传 PDF 上限为 10 MB，请将 PHP 的 `upload_max_filesize` 和 `post_max_size` 设为至少 12 MB。

## 验证

启用 PDO SQLite 后，运行 `php tests/ledger.php` 检查月度账款，运行 `php tests/orders.php` 检查订单、补送统计和操作审计。两项测试均使用内存数据库。

## 许可证

项目代码采用 [GNU AGPL v3.0](LICENSE)。第三方依赖和图片按各自许可使用，图片来源见 [ASSETS.md](ASSETS.md)。
