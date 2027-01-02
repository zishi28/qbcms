<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;
use model\MemberRoleModel;
use model\MemberModel;

/**
 * 会员角色管理控制器
 * 创建、编辑、删除会员角色，指定前台权限
 */
class MemberRoleController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

 /**
 * 会员角色列表
 */
    public function index() {
        $error = input('error', '', 'get');
        $success = input('success', 0, 'get');

        $roleModel = new MemberRoleModel();
        $roles = $roleModel->getAllRoles();

 // 为每个角色附加会员数量
        $memberModel = new MemberModel();
        foreach ($roles as &$role) {
            $role['member_count'] = $memberModel->count('role_id = ?', [$role['id']]);
            $role['perm_list'] = MemberRoleModel::parsePermissions($role['permissions']);
        }
unset($role);

 // 注册默认角色取自系统设置（与「内置角色 id=1」是两个概念，前者可随时改选）
        $defaultRoleId = (int)site_config('member_register_default_role', 1);

        $this->adminDisplay('member_role_index', [
            'roles'         => $roles,
            'defaultRoleId' => $defaultRoleId,
            'error'         => $error,
            'success'       => $success,
            'admin'         => $this->getAdmin(),
        ]);
    }

 /**
 * 创建/编辑会员角色表单
 */
    public function form() {
        $id = (int)input('id', 0, 'get');
        $roleModel = new MemberRoleModel();
        $permMap = MemberRoleModel::getPermissionMap();

        $role = null;
        $selectedPerms = [];
        $isSuper = false;
        $selectedPostCats = [];

        if ($id > 0) {
            $role = $roleModel->getById($id);
            if (!$role) {
                redirect(admin_url('MemberRole'));
            }
            $selectedPerms = MemberRoleModel::parsePermissions($role['permissions']);
            $isSuper = in_array('*', $selectedPerms);
            $memberModel = new MemberModel();
            $selectedPostCats = $memberModel->getCategoriesByRole($id);
        }

 // 可授权栏目（文章类勾选即开通；自定义模型维持 4 层与门）
        $catModel = $this->model('Category');
        $grantableCats = $this->grantableCategories($catModel);
        $grantableIds = [];
        foreach ($grantableCats as $c) {
            $grantableIds[(int)$c['id']] = true;
        }
        $activeRows = $catModel->findAll('*', 'status = 1', [], 'sort_order ASC, id ASC');
        $childrenMap = [];
        foreach ($activeRows as $r) {
            $childrenMap[(int)(isset($r['parent_id']) ? $r['parent_id'] : 0)][] = (int)$r['id'];
        }

 // 全栏目树（含不可授权栏目），供表单弹窗展示「父栏目 > 子栏目」结构；
 // 勾选父栏目连带授权其下全部可授权子栏目；频道型父栏目作为级联入口可勾选。
        $catTree = [];
        $stack = [];
        foreach ($catModel->getTree(0, 0, false) as $cat) {
            $level = (int)$cat['level'];
            $stack[$level] = (string)$cat['name'];
            $pathParts = [];
            for ($i = 0; $i <= $level; $i++) {
                if (isset($stack[$i])) {
                    $pathParts[] = $stack[$i];
                }
            }
            $id         = (int)$cat['id'];
            $statusOn   = (int)(isset($cat['status']) ? $cat['status'] : 1) === 1;
            $memberPost = (int)(isset($cat['member_post']) ? $cat['member_post'] : 0) === 1;
            $modelKey   = strtolower(trim((string)(isset($cat['model']) ? $cat['model'] : 'article')));
            $isChannel  = !category_accepts_content($cat);
            $postable   = isset($grantableIds[$id]);
            $descendants = $this->collectDescendants($id, $childrenMap);
            $cascadeIds = [];
            foreach ($descendants as $did) {
                if (isset($grantableIds[$did])) {
                    $cascadeIds[] = $did;
                }
            }
 // 频道型父栏目：不作为直接可投稿栏目（不进结果卡片），但作为级联授权入口可勾选
            $cascadeEntry = $isChannel && !empty($cascadeIds);
            $reason    = '';
            if (!$postable && !$cascadeEntry) {
                if (!$statusOn) {
                    $reason = '栏目已停用';
                } elseif ($isChannel) {
                    $reason = '频道型不承载内容';
                } elseif (!$this->modelAllowsMemberPost($modelKey)) {
                    $reason = '所属模型不允许前台投稿';
                } elseif ($modelKey !== 'article' && !$memberPost) {
                    $reason = '未开启会员投稿';
                } else {
                    $reason = '不可投稿';
                }
            }
            $catTree[] = [
                'id'            => $id,
                'name'          => (string)$cat['name'],
                'level'         => $level,
                'path'          => implode(' / ', $pathParts),
                'postable'      => $postable,
                'cascade_entry' => $cascadeEntry,
                'cascade_ids'   => $cascadeIds,
                'cascade_count' => count($cascadeIds),
                'is_channel'    => $isChannel,
                'reason'        => $reason,
            ];
        }

        $cascadeMap = [];
        foreach ($catTree as $c) {
            $cascadeMap[$c['id']] = $c['cascade_ids'];
        }

$this->adminDisplay('member_role_form', [
            'role'            => $role,
            'permMap'         => $permMap,
            'selectedPerms'   => $selectedPerms,
            'isSuper'         => $isSuper,
            'postableCats'    => $grantableCats,
            'catTree'         => $catTree,
            'cascadeMap'      => $cascadeMap,
            'selectedPostCats'=> $selectedPostCats,
            'defaultRoleId'  => (int)site_config('member_register_default_role', 1),
            'admin'         => $this->getAdmin(),
        ]);
    }

 /**
 * 保存会员角色（创建或更新）
 */
    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('MemberRole'));
        }

        $id = (int)input('id', 0, 'post');
        $name = trim(input('name', '', 'post'));
        $description = trim(input('description', '', 'post'));
        $perms = input('perms', [], 'post');
        $isSuper = (int)input('is_super', 0, 'post');
        $status = (int)input('status', 1, 'post');

        if (empty($name)) {
            redirect(admin_url('MemberRole', 'form', ['id' => $id > 0 ? $id : 0, 'error' => ('角色名称不能为空')]));
        }

 // 角色投稿栏目授权 = 勾选即开通（级联展开 + 脏 ID 过滤 + 排除频道型）
        $catModel = $this->model('Category');
        $postCats = input('post_cats', [], 'post');
        if (!is_array($postCats)) $postCats = [];
        $postCats = $this->expandAndFilterGrantableCategoryIds($catModel, $postCats);

 // 勾选了可投稿栏目时自动补 contribution 权限（文章类一处开通）；
 // 保留栏目 member_post 作为紧急总闸，须由管理员手动关闭。
        if (!empty($postCats) && !in_array('*', (array)$perms, true) && !in_array('contribution', (array)$perms, true)) {
            $perms[] = 'contribution';
        }

 // 处理权限：内置角色不强制全部权限（权限集合可配置）
        if ($isSuper == 1) {
            $permissions = '*';
        } else {
            $permissions = MemberRoleModel::encodePermissions($perms);
        }

        $roleModel = new MemberRoleModel();

        $data = [
            'name'        => $name,
            'description' => $description,
            'permissions' => $permissions,
            'status'      => $status,
        ];

 // 文章类栏目由角色授权自动同步 member_post=1（跳过频道型；自定义模型不动）
        if (!empty($postCats)) {
            $this->syncArticleMemberPost($catModel, $postCats);
        }

        if ($id > 0) {
 // 编辑：内置角色（id=1）保护名称与启用状态（权限集合可自由配置）；
 // 注册默认角色由系统设置的 member_register_default_role 决定，与此保护逻辑无关
            if ($id == 1) {
                $data['name'] = '普通会员';
                $data['status'] = 1;
            }
            $roleModel->updateRole($id, $data);
            $this->db->exec('UPDATE ' . $this->db->table('member_roles') . ' SET auth_version = auth_version + 1 WHERE id = ?', [$id]);
            member_security_epoch_bump();
            (new MemberModel())->setRoleCategories($id, $postCats);
            Log::record('member_role', 'edit', $id, $name);
            redirect(admin_url('MemberRole') . '&success=1');
        } else {
            $data['create_time'] = time();
            $newId = $roleModel->createRole($data);
            (new MemberModel())->setRoleCategories($newId, $postCats);
            Log::record('member_role', 'add', $newId, $name);
            redirect(admin_url('MemberRole') . '&success=2');
        }
    }

 /**
 * 可授权栏目清单（「勾选即开通」口径）
 *
 * 文章类栏目：状态启用 + 可承载（非频道型）+ 模型允许前台投稿即可勾选，
 * 保存时自动同步 member_post=1（手动关闭 member_post 仍是紧急总闸，角色授权不丢）；
 * 自定义模型维持原 4 层与门，仍要求栏目 member_post=1。
 *
 * @param mixed $catModel
 * @return array
 */
    private function grantableCategories($catModel)
    {
        $rows = $catModel->findAll('*', 'status = 1', [], 'sort_order ASC, id ASC');
        $out  = [];
        foreach ($rows as $row) {
            if (!category_accepts_content($row)) {
                continue;
            }
            $model = strtolower(trim((string)(isset($row['model']) ? $row['model'] : 'article')));
            if (!$this->modelAllowsMemberPost($model)) {
                continue;
            }
            if ($model !== 'article' && (int)(isset($row['member_post']) ? $row['member_post'] : 0) !== 1) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

 /**
 * 可投稿栏目清单（实际可写：可授权 ∧ member_post=1）
 *
 * @param mixed $catModel
 * @return array
 */
    private function postableCategories($catModel)
    {
        $out = [];
        foreach ($this->grantableCategories($catModel) as $row) {
            if ((int)(isset($row['member_post']) ? $row['member_post'] : 0) === 1) {
                $out[] = $row;
            }
        }
        return $out;
    }

 /**
 * 模型是否允许前台投稿（异常时按 article 默认口径兜底）
 */
    private function modelAllowsMemberPost($model)
    {
        try {
            return \qbcms\Core\ModelRegistry::instance()->allowsMemberPost((string)$model);
        } catch (\Throwable $e) {
            return ((string)$model === 'article');
        }
    }

 /**
 * 递归取某栏目下全部后代 ID（防环）
 */
    private function collectDescendants($parentId, array $childrenMap)
    {
        $out   = [];
        $queue = isset($childrenMap[$parentId]) ? $childrenMap[$parentId] : [];
        $seen  = [$parentId => true];
        while (!empty($queue)) {
            $id = array_shift($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = $id;
            if (!empty($childrenMap[$id])) {
                foreach ($childrenMap[$id] as $childId) {
                    $queue[] = $childId;
                }
            }
        }
        return $out;
    }

 /**
 * 展开并过滤提交的栏目 ID：
 * 勾选父栏目连带其下全部可授权子栏目；频道型父栏目仅作级联入口（自身不入库）。
 *
 * @param mixed $catModel
 * @param array $categoryIds
 * @return array
 */
    private function expandAndFilterGrantableCategoryIds($catModel, array $categoryIds)
    {
        $all = $catModel->findAll('*', 'status = 1', [], 'sort_order ASC, id ASC');
        $byId = [];
        $childrenMap = [];
        foreach ($all as $row) {
            $id = (int)$row['id'];
            $byId[$id] = $row;
            $childrenMap[(int)(isset($row['parent_id']) ? $row['parent_id'] : 0)][] = $id;
        }
        $grantableIds = [];
        foreach ($this->grantableCategories($catModel) as $row) {
            $grantableIds[(int)$row['id']] = true;
        }

        $result = [];
        foreach ($categoryIds as $raw) {
            $id = (int)$raw;
            if ($id <= 0 || !isset($byId[$id])) {
                continue;
            }
            if (category_accepts_content($byId[$id]) && isset($grantableIds[$id])) {
                $result[$id] = true;
            }
            foreach ($this->collectDescendants($id, $childrenMap) as $did) {
                if (isset($grantableIds[$did])) {
                    $result[$did] = true;
                }
            }
        }
        return array_keys($result);
    }

 /**
 * 同步文章类栏目 member_post=1（与角色授权联动；跳过频道型与自定义模型）
 *
 * @param mixed $catModel
 * @param array $categoryIds
 * @return void
 */
    private function syncArticleMemberPost($catModel, array $categoryIds)
    {
        if (empty($categoryIds)) {
            return;
        }
        try {
            $db = \qbcms\Core\Database::getInstance();
            $table = $db->table('categories');
            $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
            $rows = $db->fetchAll("SELECT id, model, carry_type, member_post FROM {$table} WHERE id IN ({$placeholders})", $categoryIds);
            foreach ($rows as $row) {
                $model = strtolower(trim((string)(isset($row['model']) ? $row['model'] : 'article')));
                if ($model === 'article' && category_accepts_content($row) && (int)(isset($row['member_post']) ? $row['member_post'] : 0) !== 1) {
                    $db->query("UPDATE {$table} SET member_post = 1 WHERE id = ?", [(int)$row['id']]);
                }
            }
        } catch (\Throwable $e) {
            error_log('[qbcms] syncArticleMemberPost failed: ' . $e->getMessage());
        }
    }

 /**
 * 删除会员角色
 */
    public function delete() {
 // 删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('MemberRole'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('MemberRole'));
        }

        if ($id == 1) {
            redirect(admin_url('MemberRole', 'index', ['error' => ('内置角色不可删除（如需调整注册默认角色，请在系统设置中改选）')]));
        }

        $roleModel = new MemberRoleModel();
        $role = $roleModel->getById($id);
        $result = $roleModel->deleteRole($id);

        if ($result === false) {
            redirect(admin_url('MemberRole', 'index', ['error' => ('该角色下仍有会员，无法删除')]));
        }

        member_security_epoch_bump();
        Log::record('member_role', 'delete', $id, $role['name'] ?? '');
        redirect(admin_url('MemberRole') . '&success=3');
    }
}
