<?php
/**
 * QBCMS 1.15.0 等价性测试：旧列判定 vs 统一可见性层
 *
 * 目的：证明「旧列 → 规则翻译（fromLegacy*）→ 统一判定」与改造前的输出逐条一致，
 * 使升级可以在不改前台行为的前提下进行；任何不一致直接以失败退出，便于回归拦截。
 *
 * 覆盖矩阵：
 * - 栏目：member_read ∈ {0,1} × member_restrict ∈ {inherit,on,off} × member_roles ∈ {"", "3"}
 * - 文章：member_only ∈ {0,1} × member_roles ∈ {"", "3"}
 * - 访客：roleId ∈ {0 游客, 1 普通会员, 3 白名单角色}
 * - 模型：声明字段 {"", price}（字段级口径）
 *
 * 用法：php install/upgrade/1.15.0_visibility_equivalence.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("本脚本仅允许命令行执行（CLI）。\n");
}

$root   = dirname(dirname(__DIR__));
$config = $root . '/config.php';
require $config;
require_once $root . '/app/Core/Database.php';
require_once $root . '/app/Core/Db/DDL.php';
require_once $root . '/app/Core/Db/ModelSchema.php';
require_once $root . '/app/Core/ContentCapabilities.php';
require_once $root . '/app/Core/Visibility.php';

use qbcms\Core\Visibility;
use qbcms\Core\ContentCapabilities;

$fail = 0;
$pass = 0;
$rows = [];

/**
 * 旧实现：栏目口徑（改造前 ContentController::detail 的判定）
 */
function legacyCategoryState(array $cat, array $opts, $roleId)
{
    $read   = !empty($cat['member_read']);
    $roles  = array_values(array_filter(array_map('intval', explode(',', (string)($cat['member_roles'] ?? '')))));
    $mode   = (string)($cat['member_restrict'] ?? 'inherit');
    $decl   = isset($opts['restricted_fields']) && is_array($opts['restricted_fields'])
        ? $opts['restricted_fields'] : [];
    $check  = function ($aud, $rs) use ($roleId) {
        if ($aud === 'public') {
            return true;
        }
        if ($roleId <= 0) {
            return false;
        }
        if ($aud === 'member') {
            return true;
        }
        return $rs === [] ? true : in_array($roleId, $rs, true);
    };
    if ($read) {
        return [
            'limited' => !$check($roles === [] ? 'member' : 'role', $roles),
            'fields'  => $decl,
        ];
    }
    if ($mode === 'off') {
        return ['limited' => false, 'fields' => []];
    }
    if ($mode === 'on' && $decl === []) {
        return ['limited' => !$check($roles === [] ? 'member' : 'role', $roles), 'fields' => []];
    }
    $limited = false;
    foreach ($decl as $f) {
        if (!$check($roles === [] ? 'member' : 'role', $roles)) {
            $limited = true;
            break;
        }
    }
    return ['limited' => $limited, 'fields' => $decl];
}

function cmpSet($a, $b)
{
    $a = array_values(array_unique((array)$a));
    $b = array_values(array_unique((array)$b));
    sort($a);
    sort($b);
    return $a === $b;
}

foreach ([0, 1] as $read) {
    foreach (['inherit', 'on', 'off'] as $mode) {
        foreach (['', '3'] as $rolesRaw) {
            foreach ([[''], ['price']] as $decl) {
                $opts = $decl === [''] ? [] : ['restricted_fields' => $decl];
                $cat  = ['member_read' => $read, 'member_restrict' => $mode, 'member_roles' => $rolesRaw];
                foreach ([0, 1, 3] as $roleId) {
                    $old = legacyCategoryState($cat, $opts, $roleId);
                    $new = ContentCapabilities::restrictedFieldsOf($cat, $opts, $roleId);
 // 字段清单只在「已受限」时才有意义：旧实现不受限时也回传声明清单，
 // 新实现不受限时返回空数组，两者等价，不能按字面比较。
                    $ok  = ($old['limited'] === (bool)$new['limited'])
                        && (!$old['limited'] || cmpSet($old['fields'], $new['fields']));
                    $label = "栏目 read={$read} mode={$mode} roles='{$rolesRaw}' decl=" . implode(',', $decl) . " role={$roleId}";
                    if ($ok) {
                        $pass++;
                    } else {
                        $fail++;
                        $rows[] = 'FAIL ' . $label . ' | old=' . json_encode($old, JSON_UNESCAPED_UNICODE)
                            . ' new=' . json_encode($new, JSON_UNESCAPED_UNICODE);
                    }
                }
            }
        }
    }
}

foreach ([0, 1] as $memberOnly) {
    foreach (['', '3'] as $rolesRaw) {
        $article = ['member_only' => $memberOnly, 'member_roles' => $rolesRaw];
        foreach ([0, 1, 3] as $roleId) {
            $old = $memberOnly === 1 && !($roleId > 0 && ($rolesRaw === '' || in_array($roleId, [3], true)));
            $new = ContentCapabilities::articleRestricted($article, null, $roleId);
            if ($old === (bool)$new) {
                $pass++;
            } else {
                $fail++;
                $rows[] = "FAIL 文章 member_only={$memberOnly} roles='{$rolesRaw}' role={$roleId} | old={$old} new={$new}";
            }
        }
    }
}

// 记录级口径：记录 audience=role 且栏目公开 → 游客/非白名单受限，白名单放行
$record = ['visibility' => Visibility::encode(['audience' => 'role', 'roles' => [3]])];
$openCat = ['member_read' => 0, 'member_restrict' => 'inherit', 'member_roles' => ''];
foreach ([0 => true, 1 => true, 3 => false] as $roleId => $expectDenied) {
    $state = ContentCapabilities::restrictedFieldsOf($openCat, [], $roleId, $record);
    $denied = (bool)$state['limited'];
    if ($denied === $expectDenied) {
        $pass++;
    } else {
        $fail++;
        $rows[] = "FAIL 记录级 role={$roleId} 期望受限=" . ($expectDenied ? '1' : '0')
            . " 实际=" . ($denied ? '1' : '0');
    }
}

// record × model（B：字段级只能更严，含交集为空 = 无人可见）
$modelOpts = ['field_access' => ['salary' => ['audience' => 'role', 'roles' => [3]]]];
$recordCases = [
    '未设置'  => null,
    '公开'    => ['audience' => 'public'],
    '仅会员'  => ['audience' => 'member'],
    '角色2+3' => ['audience' => 'role', 'roles' => [2, 3]],
    '角色2'   => ['audience' => 'role', 'roles' => [2]],
    '角色3'   => ['audience' => 'role', 'roles' => [3]],
];
foreach ($recordCases as $label => $rule) {
    $record = $rule === null ? [] : ['visibility' => Visibility::encode([
        'audience' => $rule['audience'],
        'roles'    => isset($rule['roles']) ? $rule['roles'] : [],
        'fields'   => ['salary' => ['audience' => $rule['audience'], 'roles' => isset($rule['roles']) ? $rule['roles'] : []]],
    ])];
    $chain = [
        'record'   => Visibility::fromRow($record, 'visibility'),
        'category' => null,
        'model'    => Visibility::fromModel($modelOpts),
    ];
 // 期望值用独立算法：模型 role[3] 与记录规则取交集（public/member 不改变模型；交集为空=无人可见）
    foreach ([0 => '游客', 1 => '无角色会员', 2 => '普通会员', 3 => '高级会员'] as $roleId => $who) {
        if ($rule === null || $rule['audience'] === 'public' || $rule['audience'] === 'member') {
            $expect = ($roleId === 3);
        } else {
            $roles = $rule['roles'];
            $allow = (!in_array(3, $roles, true)) ? false : true;      // 模型只放行角色 3
            $allow = $allow && ($roles === [] || in_array(3, $roles, true));
            $allow = $allow && (in_array($roleId, [3], true));
            $expect = $allow;
        }
        $actual = Visibility::decide($chain, $roleId, 'salary') === Visibility::ALLOW;
        if ($actual === $expect) {
            $pass++;
        } else {
            $fail++;
            $rows[] = "FAIL record×model {$label} / {$who} 期望=" . ($expect ? 'allow' : 'deny')
                . " 实际=" . ($actual ? 'allow' : 'deny');
        }
    }
}

echo json_encode([
    'script' => 'install/upgrade/1.15.0_visibility_equivalence.php',
    'pass'   => $pass,
    'fail'   => $fail,
    'detail' => $rows,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
exit($fail > 0 ? 1 : 0);