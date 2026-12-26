# 得水小筑 ERP · Android APK 壳工程

本目录是一个轻量的原生 Android WebView 壳工程，直接加载 `https://erp.centos.club`，支持：
- 调用手机后置摄像头进行**送货单拍照签收**与选择相册/文件上传水单、资质报告；
- 物理/手势返回键自动回退网页历史；
- 全屏无地址栏体验、翡翠绿状态栏配色；
- 后台 `erp.centos.club` 升级后，App 打开**自动就是最新版本**，无需频繁重新打包。

## 构建 APK

### 方式一：GitHub Actions 自动打包（推荐）
已配置 `.github/workflows/android-apk.yml`。推送到 GitHub 后：
1. 进入仓库 **Actions → Build Android APK → Run workflow**，等待约 2–3 分钟即可下载 `deshui-erp-debug.apk`；
2. 推送 `v*` 标签时也会自动构建并挂载到对应 Release 的 Assets。

### 方式二：本地 Android Studio 打开构建
1. 使用 Android Studio 打开本仓库下的 `android/` 目录；
2. 如需替换服务器地址，修改 `app/src/main/java/club/centos/erp/MainActivity.kt` 中的 `SERVER_URL`；
3. 点击 **Build → Build Bundle(s) / APK(s) → Build APK(s)**。
