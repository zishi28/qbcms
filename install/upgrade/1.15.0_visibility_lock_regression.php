<?php
/**
 * QBCMS 1.15.0 栏目 lock 语义回归
 *
 * 验证：栏目「仅会员/指定角色 + 未勾统一管控」仍是内容下限，文章只能收紧不能放宽。
 * 用法：php install/upgrade/1.15.0_visibility_lock_regression.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("本脚本仅允许命令行执行（CLI）。\n");
}

$root = dirname(dirname(__DIR__));
require $root . '/config.php';
require_once $root . '/app/Core/Database.php';
require_once $root . '/app/Core/Db/DDL.php';
require_once $root . '/app/Core/Db/ModelSchema.php';
require_once $root . '/app/Core/Visibility.php';
require_once $root . '/app/Core/ContentCapabilities.php';

use qbcms\Core\ContentCapabilities;

$cases = [
    [
        'name' => '栏目仅会员、未锁定，文章公开 -> 游客受限、会员可看',
        'category' => [
            'id' => 9001, 'member_read' => 1, 'member_roles' => '', 'member_restrict' => 'inherit',
            'visibility' => json_encode(['audience' => 'member', 'lock' => false], JSON_UNESCAPED_UNICODE),
        ],
        'article' => ['id' => 1, 'category_id' => 9001, 'member_only' => 0, 'member_roles' => '', 'visibility' => ''],
        'expect' => [0 => true, 1 => false, 2 => false],
    ],
    [
        'name' => '栏目指定角色1、未锁定，文章公开 -> 仅角色1可看',
        'category' => [
            'id' => 9002, 'member_read' => 1, 'member_roles' => '1', 'member_restrict' => 'inherit',
            'visibility' => json_encode(['audience' => 'role', 'roles' => [1], 'lock' => false], JSON_UNESCAPED_UNICODE),
        ],
        'article' => ['id' => 2, 'category_id' => 9002, 'member_only' => 0, 'member_roles' => '', 'visibility' => ''],
        'expect' => [0 => true, 1 => false, 2 => true],
    ],
    [
        'name' => '栏目仅会员、已锁定 -> 文章不能放宽',
        'category' => [
            'id' => 9003, 'member_read' => 1, 'member_roles' => '', 'member_restrict' => 'inherit',
            'visibility' => json_encode(['audience' => 'member', 'lock' => true], JSON_UNESCAPED_UNICODE),
        ],
        'article' => ['id' => 3, 'category_id' => 9003, 'member_only' => 0, 'member_roles' => '', 'visibility' => ''],
        'expect' => [0 => true, 1 => false, 2 => false],
    ],
    [
        'name' => '栏目公开、文章仅会员 -> 游客受限',
        'category' => [
            'id' => 9004, 'member_read' => 0, 'member_roles' => '', 'member_restrict' => 'inherit',
            'visibility' => '',
        ],
        'article' => ['id' => 4, 'category_id' => 9004, 'member_only' => 1, 'member_roles' => '', 'visibility' => ''],
        'expect' => [0 => true, 1 => false, 2 => false],
    ],
    [
        'name' => '无栏目、文章公开 -> 所有人可看',
        'category' => null,
        'article' => ['id' => 5, 'category_id' => 0, 'member_only' => 0, 'member_roles' => '', 'visibility' => ''],
        'expect' => [0 => false, 1 => false, 2 => false],
    ],
];

$pass = 0;
$fail = 0;
$detail = [];
foreach ($cases as $case) {
    $category = $case['category'];
    $article  = $case['article'];
    foreach ($case['expect'] as $roleId => $expected) {
        $actual = ContentCapabilities::articleRestricted($article, $category, $roleId);
        if ($actual === $expected) {
            $pass++;
        } else {
            $fail++;
            $detail[] = $case['name'] . ' / role=' . $roleId
                . ' 期望 ' . ($expected ? '受限' : '公开')
                . ' 实际 ' . ($actual ? '受限' : '公开');
        }
    }
}

echo json_encode([
    'script' => 'install/upgrade/1.15.0_visibility_lock_regression.php',
    'pass'   => $pass,
    'fail'   => $fail,
    'detail' => $detail,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
exit($fail === 0 ? 0 : 1);