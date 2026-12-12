## 销售中心 v3.0.2（预发行）

**[下载安装包 six_distribution-3.0.2.zip](https://github.com/006IDC/v10-distribution-public/releases/download/v3.0.2/six_distribution-3.0.2.zip)** · [安装说明](https://github.com/006IDC/v10-distribution-public/blob/v3.0.2/docs/INSTALLATION.md) · [兼容范围](https://github.com/006IDC/v10-distribution-public/blob/v3.0.2/docs/COMPATIBILITY.md)

先停用官方 IdcsmartSale。支持从 3.0.1 原位升级。

将安装 ZIP 的内容解压到 V10 根目录下的 `public/plugins/`，保留包内的 `addon/` 目录。进入后台「应用列表」安装并确认已启用。

入口文件应为 `public/plugins/addon/six_distribution/SixDistribution.php`。

安装包现已包含 `addon/` 目录。请勿再解压到 `public/plugins/addon/`。升级检查已纳入上一个公开版本 3.0.1。

同一插件从 3.0.1 升级时，先备份原目录和数据库，按上面的目录覆盖本插件文件，在后台选择「本地升级」，核对版本和原配置。不要卸载重装或替换整个分类目录。

已在 V10 10.7.5 隔离环境验证新装、启停和从 v3.0.1 本地升级。用附件 `SHA256SUMS.txt` 核对安装 ZIP。GitHub 自动生成的 Source code 仅供查看源码。
