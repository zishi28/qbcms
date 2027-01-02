<?php
/**
 * 业务类型列表视图
 *
 * 接收变量：
 * @var array $rows 业务类型表记录
 * @var array $formNames 表单定义 biz_type => 名称
 * @var array $formFields 表单定义 biz_type => 字段数
 * @var array $counts biz_type => 业务记录数
 * @var array $usedQuota biz_type => 占名额用量（待处理+处理中+已完成）
 * @var array $categoryMap 栏目 ID => 名称（展示默认落库栏目）
 * @var array $seed 本次幂等播种报告 ['created'=>[], 'kept'=>[]]
 * @var array $admin 管理员信息
 */
$saved    = (int)input('saved', 0, 'get');
$deleted  = (int)input('deleted', 0, 'get');
$errorMsg = (string)input('error', '', 'get');
$created  = isset($seed['created']) && is_array($seed['created']) ? $seed['created'] : [];
?>

<?php if (!empty($saved)): ?>
<div class="alert alert-success"><strong>保存成功！</strong> 业务类型配置已更新。</div>
<?php endif; ?>
<?php if (!empty($deleted)): ?>
<div class="alert alert-success"><strong>删除成功！</strong> 业务类型已删除。</div>
<?php endif; ?>
<?php if (!empty($created)): ?>
<div class="alert alert-success"><strong>已同步内置业务类型：</strong><?php echo e(implode('、', $created)); ?>。这些类型已写入业务类型表，可在此调整表单绑定与启停。</div>
<?php endif; ?>
<?php if ($errorMsg !== ''): ?>
<div class="alert alert-error"><strong>操作失败：</strong><?php echo e($errorMsg); ?></div>
<?php endif; ?>

<div class="page-header">
    <div class="page-header-left">
        <h2>业务配置</h2>
        <p class="page-desc">业务类型与表单在这里一起配：先建类型、绑定表单并确认「配置状态 = 就绪」，前台才会出现入口。</p>
    </div>
    <div class="page-header-right">
        <a href="<?php echo admin_url('BusinessType', 'form'); ?>" class="btn-primary">+ 新建业务类型</a>
        <?php if (!empty($canForm)): ?>
        <a href="<?php echo admin_url('BusinessForm'); ?>" class="btn-mini" style="margin-left:8px;">表单管理</a>
        <a href="<?php echo admin_url('BusinessForm', 'form'); ?>" class="btn-mini" style="margin-left:8px;">+ 新建表单</a>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($canForm)): ?>
<div class="panel" style="padding:12px 16px;font-size:13px;color:#475569;background:#fafbfd;">
    表单定义在这页下方的「表单管理」里维护：先配字段，再回到本页绑定到业务类型。
    未配表单的类型在「配置状态」列会标红，前台不会出现入口。
</div>
<?php endif; ?>

<div class="panel">
    <div class="panel-header">
        <h3>业务类型列表（共 <?php echo count($rows); ?> 个）</h3>
    </div>
    <div class="panel-body">
        <?php if (empty($rows)): ?>
        <p style="padding:24px;color:var(--admin-text-muted);">暂无业务类型，点击右上角「新建业务类型」创建。</p>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th class="w-120">标识</th>
                    <th class="w-140">名称</th>
                    <th style="width:170px;">绑定表单</th>
                    <th class="w-110">落库模型</th>
                    <th class="w-110">权限键</th>
                    <th class="w-80">业务量</th>
                    <th style="width:96px;">名额</th>
                    <th class="w-120">默认栏目</th>
                    <th class="w-120">收费</th>
                    <th class="w-80">状态</th>
                    <th class="w-110">配置状态</th>
                    <th class="w-60">排序</th>
                    <th style="width:230px;">操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                <?php
                $key     = (string)$r['biz_key'];
                $fkey    = (string)$r['form_key'];
                $enabled = !empty($r['enabled']);
                $isSys   = !empty($r['is_system']);
                $fnum    = isset($formFields[$fkey]) ? (int)$formFields[$fkey] : 0;
                $cap     = isset($r['capacity']) ? max(0, (int)$r['capacity']) : 0;
                $uite    = isset($usedQuota[$key]) ? (int)$usedQuota[$key] : 0;
                ?>
                <tr>
                    <td><code style="font-size:12px;color:var(--admin-primary);background:#f0f4ff;padding:2px 6px;border-radius:var(--admin-radius);"><?php echo e($key); ?></code></td>
                    <td><?php echo e($r['name']); ?></td>
                    <td>
                        <?php if ($fkey === ''): ?>
                        <span class="badge badge-muted">未绑定</span>
                        <?php else: ?>
                        <?php echo e(isset($formNames[$fkey]) ? $formNames[$fkey] : $fkey); ?>
                        <span class="u-muted u-fs-12">（<?php echo $fnum; ?> 字段）</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo $r['model'] !== '' ? e($r['model']) : '<span class="badge badge-muted">不落库</span>'; ?></td>
                    <td><?php echo $r['perm'] !== '' ? e($r['perm']) : '<span class="u-muted">仅需登录</span>'; ?></td>
                    <td><?php echo isset($counts[$key]) ? (int)$counts[$key] : 0; ?></td>
                    <?php /* 单元格顺序必须与表头一致：名额 → 默认栏目（曾错位，导致两列内容互换） */ ?>
                    <td>
                        <?php if ($cap <= 0): ?>
                        <span class="u-muted">不限</span>
                        <?php elseif ($uite >= $cap): ?>
                        <span class="badge badge-warn">已满 <?php echo $uite; ?>/<?php echo $cap; ?></span>
                        <?php else: ?>
                        <span style="color:#475569;"><?php echo $uite; ?>/<?php echo $cap; ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php
                        $dcid = isset($r['default_category_id']) ? (int)$r['default_category_id'] : 0;
                        if ($dcid > 0) {
                            echo e(isset($categoryMap[$dcid]) ? $categoryMap[$dcid] : '栏目#' . $dcid);
                        } else {
                            echo '<span style="color:#b45309;">未预设</span>';
                        }
                        ?>
                    </td>
                    <td>
                        <?php
                        $feeOn  = !empty($r['fee_enabled']);
                        $feeFen = isset($r['fee_amount']) ? (int)$r['fee_amount'] : 0;
                        if (!$feeOn) {
                            echo '<span class="u-muted">不收费</span>';
                        } elseif ($feeFen <= 0) {
                            echo '<span class="badge badge-warn">金额未填</span>';
                        } else {
                            echo '¥' . e(number_format($feeFen / 100, 2, '.', ''));
                            $__feeMethods = array_filter(array_map('trim', explode(',', (string)(isset($r['fee_methods']) ? $r['fee_methods'] : ''))));
                            $__payOn = \model\PaymentModel::enabledMethods();
                            $__usable = empty($__feeMethods) ? $__payOn : array_intersect_key($__payOn, array_flip($__feeMethods));
                            if (empty($__usable)) {
                                echo '<div style="color:#b45309;font-size:12px;margin-top:2px;">渠道未启用，暂不收费</div>';
                            }
                        }
                        ?>
                    </td>
                    <td>
                        <?php if ($enabled): ?>
                        <span class="badge badge-success">启用</span>
                        <?php else: ?>
                        <span class="badge badge-muted">停用</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php
                        $hasForm = ($fkey !== '' && $fnum > 0);
                        if ($enabled && $hasForm) {
                            echo '<span class="badge badge-success">就绪</span>';
                        } elseif (!$enabled) {
                            echo '<span class="badge badge-muted">未启用</span>';
                            if (!$hasForm) {
                                echo ' <span class="badge badge-warn">未配表单</span>';
                            }
                        } else {
                            echo '<span class="badge badge-warn">未配表单</span>';
                        }
                        ?>
                    </td>
                    <td><?php echo (int)$r['sort_order']; ?></td>
                    <td class="td-actions">
                        <a href="<?php echo admin_url('BusinessType', 'form', ['id' => (int)$r['id']]); ?>" class="btn-mini">编辑</a>
                        <?php if ($fkey !== ''): ?>
                        <a href="<?php echo admin_url('BusinessForm', 'form', ['biz_type' => $fkey]); ?>" class="btn-mini">改表单</a>
                        <?php endif; ?>
                        <?php if (!empty($canStage)): ?>
                        <a href="<?php echo admin_url('StageDef', 'index', ['biz_type' => $key]); ?>" class="btn-mini">环节</a>
                        <?php endif; ?>
                        <form method="post" action="<?php echo admin_url('BusinessType', 'toggle'); ?>" style="display:inline;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <button type="submit" class="btn-mini"><?php echo $enabled ? '停用' : '启用'; ?></button>
                        </form>
                        <?php if (!$isSys): ?>
                        <form method="post" action="<?php echo admin_url('BusinessType', 'delete'); ?>" style="display:inline;"
                              onsubmit="return confirm('确定删除业务类型「<?php echo e($r['name']); ?>」吗？');">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                            <button type="submit" class="btn-mini btn-danger-mini">删除</button>
                        </form>
                        <?php else: ?>
                        <span style="color:#bbb;font-size:12px;">内置</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<style>
.page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; }
.page-header .page-desc { font-size: 13px; color: var(--admin-text-muted); }
.page-header-right { display: flex; align-items: center; }

.btn-primary { display: inline-block; padding: 8px 16px; font-size: 14px; border-radius: 4px; text-decoration: none; background: var(--admin-primary); color: var(--admin-surface); }
.btn-mini, .btn-danger-mini { display: inline-block; padding: 3px 10px; font-size: 12px; border-radius: 3px; border: 1px solid var(--admin-border-light); color: var(--admin-text-secondary); background: var(--admin-surface); text-decoration: none; cursor: pointer; margin-right: 4px; }
.btn-mini:hover { border-color: var(--admin-primary); color: var(--admin-primary); }
.btn-danger-mini:hover { background: #fdecea; color: #c0392b; }

.alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; }
.alert-success { background: var(--admin-success-bg); border: 1px solid #b7eb8f; color: #389e0d; }

.panel { background: var(--admin-surface); border: 1px solid var(--admin-border); border-radius: 6px; margin-bottom: 20px; overflow: hidden; }
.panel-header h3 { font-size: 15px; color: var(--admin-text); font-weight: 500; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { background: var(--admin-surface-alt); padding: 10px 12px; text-align: left; font-size: 13px; color: var(--admin-text-secondary); font-weight: 500; border-bottom: 1px solid var(--admin-border); white-space: nowrap; }
.data-table tbody tr:hover { background: #f7f9fc; }

.badge { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; line-height: 1.6; background: var(--admin-surface-alt); color: var(--admin-text-secondary); }
.badge-success { background: var(--admin-success-bg); color: #52c41a; }
.badge-warn { background: #fff7e6; color: #d46b08; }
</style>