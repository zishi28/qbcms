# QBCMS v1.1.1 后台控制器权限映射清单

> 生成时间：2026-09-17
> 用途：配合 B1 RBAC 补丁使用，明确每个控制器方法对应的权限标识

## 一、映射总表

| 控制器 | 权限标识 | 敏感方法 | 状态 |
|---|---|---|---|
| AdminAccountController | `admin_account` | save, delete | 新增 |
| AdminRoleController | `admin_role` | save, delete | 新增 |
| ArticleController | `article` | save, delete, batchDelete, batchStatus, batchFlag, status | 新增 |
| CategoryController | `category` | save, delete | 新增 |
| CommentController | `comment` | save, delete, batchDelete | 新增 |
| ContributionController | `contribution` | save, delete, batchStatus | 新增 |
| CustomTagController | `custom_tag` | save, delete | 新增 |
| GuestbookController | `guestbook` | save, delete, batchDelete | 新增 |
| GuestbookCategoryController | `guestbook_category` | save, delete | 新增 |
| LinkController | `link` | save, delete | 新增 |
| LinkGroupController | `link_group` | save, delete | 新增 |
| MemberController | `member` | save, delete | 新增 |
| MemberRoleController | `member_role` | save, delete | 新增 |
| PageController | `page` | save, delete | 新增 |
| RecycleController | `recycle` | restore, delete | 新增 |
| SettingsController | `settings` | save, clearCache | 新增 |
| SliderController | `slider` | save, delete | 新增 |
| StaticHtmlController | `static_html` | generate, clear | 新增 |
| TagController | `tag` | save, delete | 新增 |
| TagGuideController | `tag_guide` | index | 新增 |
| TopicController | `topic` | save, delete | 新增 |
| CacheController | `cache` | index, clear | 原有（保持） |
| DashboardController | `dashboard` | index | 原有（保持） |
| DatabaseBackupController | `database_backup` | index, backup, restore, delete, download | 原有（保持） |
| HookController | `hook` | index, clear | 原有（保持） |
| LogController | `log_view` | index, config, delete, clear | 原有（保持） |
| LoginController | — | index, logout, captcha | 无权限校验（登录页） |
| TemplateController | `template_edit` | index, edit, save, delete | 原有（保持） |
| UploadController | `upload_manage` | index, upload, delete | 原有（保持） |
| UpdateController | `update` | check, install, saveSource | 新增 |

## 二、新增权限校验位置速查

```
AdminAccountController::save()    -> hasPermission('admin_account')
AdminAccountController::delete()   -> hasPermission('admin_account')
AdminRoleController::save()        -> hasPermission('admin_role')
AdminRoleController::delete()      -> hasPermission('admin_role')
ArticleController::save()          -> hasPermission('article')
ArticleController::delete()        -> hasPermission('article')
ArticleController::batchDelete() -> hasPermission('article')
ArticleController::batchStatus() -> hasPermission('article')
ArticleController::batchFlag()   -> hasPermission('article')
ArticleController::status()      -> hasPermission('article')
CategoryController::save()        -> hasPermission('category')
CategoryController::delete()      -> hasPermission('category')
CommentController::save()         -> hasPermission('comment')
CommentController::delete()       -> hasPermission('comment')
CommentController::batchDelete()  -> hasPermission('comment')
ContributionController::save()      -> hasPermission('contribution')
ContributionController::delete()      -> hasPermission('contribution')
ContributionController::batchStatus() -> hasPermission('contribution')
CustomTagController::save()       -> hasPermission('custom_tag')
CustomTagController::delete()     -> hasPermission('custom_tag')
GuestbookController::save()       -> hasPermission('guestbook')
GuestbookController::delete()     -> hasPermission('guestbook')
GuestbookController::batchDelete()-> hasPermission('guestbook')
GuestbookCategoryController::save()   -> hasPermission('guestbook_category')
GuestbookCategoryController::delete() -> hasPermission('guestbook_category')
LinkController::save()            -> hasPermission('link')
LinkController::delete()          -> hasPermission('link')
LinkGroupController::save()       -> hasPermission('link_group')
LinkGroupController::delete()     -> hasPermission('link_group')
MemberController::save()          -> hasPermission('member')
MemberController::delete()        -> hasPermission('member')
MemberRoleController::save()      -> hasPermission('member_role')
MemberRoleController::delete()    -> hasPermission('member_role')
PageController::save()            -> hasPermission('page')
PageController::delete()          -> hasPermission('page')
RecycleController::restore()      -> hasPermission('recycle')
RecycleController::delete()       -> hasPermission('recycle')
SettingsController::save()        -> hasPermission('settings')
SettingsController::clearCache()  -> hasPermission('settings')
SliderController::save()          -> hasPermission('slider')
SliderController::delete()      -> hasPermission('slider')
StaticHtmlController::generate()  -> hasPermission('static_html')
StaticHtmlController::clear()     -> hasPermission('static_html')
TagController::save()             -> hasPermission('tag')
TagController::delete()           -> hasPermission('tag')
TagGuideController::index()       -> hasPermission('tag_guide')
TopicController::save()           -> hasPermission('topic')
TopicController::delete()         -> hasPermission('topic')
```

## 三、基类自动拦截说明

`Controller::checkAdminLogin()` 内部已调用 `checkAdminPermission()`，该逻辑基于 `$_GET['c']`（控制器名）自动计算权限键（snake_case），对全部后台请求生效。本次补丁在此基础上，为每个控制器的**写操作方法**（save/delete/batchDelete/batchStatus/status/generate/clear/clearCache/restore）显式增加 `hasPermission()` 校验，形成双重防护：

1. **基类自动拦截**：无权限者访问控制器即被拒绝
2. **方法级显式校验**：即使绕过基类（如直接 POST 到方法），写操作仍有独立校验

## 四、使用说明

1. 确保管理员角色的 `permissions` 字段包含上述权限标识（如 `admin_account`、`article` 等）
2. 超级管理员角色权限为 `*`，自动拥有所有权限
3. 若访问无权限页面，系统将渲染 `no_permission` 视图
