# 得水小筑 ERP

得水小筑 ERP｜基于 Laravel 开发的轻量级开源食材供应链管理系统，集在线订货、集中采购、商品管理、配送履约、财务对账、发票管理于一体，适用于生鲜配送、粮油批发、学校食堂及团餐供应链企业。

默认截单时间是送货日前一天 21:00（北京时间），可在 .env 的 ORDER_CUTOFF 中调整。已有订单保留当时的截止时间。单位账号仅能访问本单位的订单和发票。

## 正式安装

需要 PHP 8.3–8.5、Composer 2、MySQL 8，以及 PHP 的 PDO MySQL、fileinfo、mbstring、XML、ZIP 等扩展。

1. 进入项目目录，执行 `mkdir -p storage/framework/views storage/framework/sessions storage/framework/cache/data storage/logs storage/app/private`。执行 `composer install --no-dev --optimize-autoloader`。
2. 复制 `.env.example` 为 `.env`，填写数据库、正式 HTTPS 地址和截单时间。数据库需要提前建立。
3. 运行 `php artisan key:generate`、`php artisan migrate --force`、`php artisan procurement:admin admin`。按提示设置管理员密码。
4. 将网站根目录指向 `public/`，并给 Web 服务用户授予 `storage/` 和 `bootstrap/cache/` 的写入权限。Nginx 对不存在的路径转交 `index.php`，例如 `try_files $uri $uri/ /index.php?$query_string;`。Apache 可使用随包附带的 `public/.htaccess`。
5. 管理员登录后，在「基础设置」开户并增加商品。上传 PDF 上限为 10 MB，请将 PHP 的 `upload_max_filesize` 和 `post_max_size` 设为至少 12 MB。

## 验证

运行 `php tests/ledger.php`，使用内存 SQLite 检查月度账款，需启用 PDO SQLite。

## 许可证

项目代码采用 [GNU AGPL v3.0](LICENSE)。第三方依赖和图片按各自许可使用，图片来源见 [ASSETS.md](ASSETS.md)。
