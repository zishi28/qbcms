# QBCMS 仓库发布规则

- 生效日期：2026-12-19
- 适用范围：`zishi28/qbcms`（GitHub 公开仓库）与其 Gitee 镜像 `zishi28/qbcms`
- 强制程度：任何提交、标签、Release、Issue、PR 均适用；与本文件冲突的历史做法一律以本文件为准

## 0. 起因

2026-12-18 发布 `v1.11.1` 时，GitHub Release 说明的「校验值」表格写入了官网版包
`QBCMS_official_upgrade_1.11.1.zip` 的文件名、大小、MD5、SHA256。包体本身没有上传
（线上资产仅标准包 `QBCMS_upgrade_1.11.1.zip`），但官网版的存在与校验值已随公开仓库的
Release 说明对外可见。本规则用于彻底切断此类泄漏渠道。

## 1. 两轨定义

| 轨道 | 内容 | 存放位置 | 是否公开 |
| --- | --- | --- | --- |
| 标准版（开源） | 仓库源码树；`QBCMS_upgrade_x.y.z.zip` | 本仓库 + GitHub/Gitee Release | 公开 |
| 官网版（私有） | `qbcms-v*-官网版/` 发布树；`QBCMS_official_upgrade_*.zip`；官网专属模块（统计分析、市场详情面包屑等）；`official_config*.json`；官网部署脚本 | 私有工作区 `E:\wwwroot\qiubei\release`、官网更新服务器私有目录 | 不公开，一律不进仓库 |

## 2. 硬性规则

- **R1 禁止入库的文件与路径**（`tools/check-release-guard.ps1` 会拦截）：
  - `QBCMS_official_*`、`*official_upgrade*`、`*_official.*`
  - `*-官网版/`、`*-官网版.zip`、`*官网版*` 目录或压缩包
  - `official_config*.json`、`official.check.php`、官网版部署/校验脚本
  - `release/`、`backup/`、`dev_archive/`、`.dumate/`（打包产物与私有工作区）
  - 任何 `*.zip`、`*.tar.gz` 发布产物（源码包由平台按 tag 自动生成，无需入库）
- **R2 Release 说明与标签只写标准包**：正文、校验值表格、附件名、截图、变更日志中，
  禁止以任何形式出现官网版包名、文件大小、MD5/SHA256、下载地址。官网版的校验值只写入
  私有归档记录（`release/` 下本地文件），不进入任何公开文本。
- **R3 打包脚本与产物留在私有工作区**：`build_*.py`、`verify_*.py`、打包临时目录不进仓库。
- **R4 提交前自检**：执行 `tools/check-release-guard.ps1`，0 错误才允许提交；发版前同样执行。
- **R5 双远程同步**：同一提交同时推送到 `github` 与 `origin`（Gitee）；tag 只打在标准版提交上。
- **R6 仓库根只保留可公开的运行树与文档**：`admin/ app/ controller/ install/ model/ static/ template/`
  与 `index.php、config.php、README.md、LICENSE` 等运行必需文件。
- **R7 元数据同样按秘密对待**：官网版包哈希、私有下载路径、更新服务器凭据（`stats.query_token`
  等）一旦出现在公开渠道，即视为已泄露，须立即轮换。
- **R8 违规处置流程**（按顺序执行，不可跳步）：
  1. 先把官网版包本体与校验值从远端下回本地私有归档（`release/`），确认哈希一致；
  2. 删除远端官网版资产、改写 Release 说明（去掉官网版行）；
  3. 轮换因此暴露的凭据；
  4. 在本文件末尾「失误登记」追加一条记录。

## 3. 发版前检查清单

- [ ] `tools/check-release-guard.ps1` 输出 `0 错误`
- [ ] Release 说明全文搜索 `official`、`官网版`，只允许出现「统计分析（仅官网版）」这类功能描述，不得出现包名与哈希
- [ ] Release 附件只有标准包（`QBCMS_upgrade_x.y.z.zip`），无官网版资产
- [ ] tag 指向标准版提交，工作树干净（`git status` 无未提交改动）
- [ ] 官网版包已归档到 `E:\wwwroot\qiubei\release`，MD5/SHA256 与私有登记一致
- [ ] Gitee / GitHub 两个远程均已推送同一提交
- [ ] `README.md` 版本号、变更章节与包内容一致

## 4. 自检脚本

```powershell
# 在仓库根目录执行
powershell -ExecutionPolicy Bypass -File tools/check-release-guard.ps1
```

检查三类问题：已跟踪文件名黑名单、未跟踪且未被忽略的文件、已跟踪文本文件中的官网版关键字。

## 5. 官网版允许的存放位置

1. 本地私有归档：`E:\wwwroot\qiubei\release\QBCMS_official_upgrade_*.zip`
2. 官网版完整发布树：`E:\wwwroot\qiubei\release\qbcms-v*-官网版\`
3. 官网更新服务器私有目录（不对公网提供目录索引、不走公开 CDN）

以上位置之外的任何地方出现官网版文件，按 R8 处理。

## 6. 失误登记

| 日期 | 版本 | 事实 | 处理 | 状态 |
| --- | --- | --- | --- | --- |
| 2026-12-18 | v1.11.1 | GitHub Release 说明的校验值表格写入官网版包名、大小、MD5、SHA256；包体未上传 | 本地归档包校验一致（SHA256 `c7149ca9…`）；说明文本待改写，本规则即日起生效 | 待改写说明 |
