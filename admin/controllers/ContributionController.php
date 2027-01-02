<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 投稿审核管理控制器
 * 查看/审核/编辑/删除会员投稿
 */
class ContributionController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

 /**
 * 投稿列表（分页 + 状态筛选）
 */
    public function index() {
        $articleModel = $this->model('Article');

        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('contribution'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('contribution');
        }

 // 状态筛选：-1=全部, 0=待审核, 1=已发布
        $status = (int)input('status', -1, 'get');

        $result = $articleModel->getContributions($page, $pageSize, $status);

        $this->adminDisplay('contribution_index', [
            'list'       => $result['list'],
            'total'      => $result['total'],
            'totalPages' => $result['totalPages'],
            'page'       => $result['page'],
            'pageSize'   => $result['pageSize'],
            'status'     => $status,
            'health'     => $this->contributionHealth(),
            'admin'      => $this->getAdmin(),
        ]);
    }

 /**
 * 投稿链路体检：4 个 AND 条件通断 + 异常处理入口
 *
 * @return array
 */
    private function contributionHealth()
    {
        $checks = [];
        $modelOk = false;
        try {
            $modelOk = \qbcms\Core\ModelRegistry::instance()->allowsMemberPost('article');
        } catch (\Throwable $e) {
        }
        $checks[] = [
            'label' => '① 文章模型允许前台投稿',
            'ok'    => $modelOk,
            'tip'   => $modelOk ? '已开启' : '未开启，会员端一律无投稿入口',
            'url'   => admin_url('ContentModel'),
            'link'  => '去内容模型',
        ];

        $postableIds = [];
        $permittedRoleIds = [];
        $grantedPairs = [];
        try {
            $db  = \qbcms\Core\Database::getInstance();
            $ddl = new \qbcms\Core\Db\DDL($db);
            $catTable = $db->table('categories');
            $carryCond = $ddl->hasColumn('categories', 'carry_type')
                ? " AND (carry_type IS NULL OR carry_type <> 'channel')" : '';
            $catRows = $db->fetchAll(
                "SELECT id FROM {$catTable} WHERE status = 1 AND member_post = 1 AND (model = '' OR model = 'article')" . $carryCond
            );
            foreach ($catRows as $row) {
                $postableIds[(int)$row['id']] = true;
            }
            $roleTable = $db->table('member_roles');
            $roles = $db->fetchAll("SELECT id, permissions FROM {$roleTable} WHERE status = 1");
            foreach ($roles as $row) {
                $perms = \model\MemberRoleModel::parsePermissions($row['permissions']);
                if (in_array('*', $perms, true) || in_array('contribution', $perms, true)) {
                    $permittedRoleIds[(int)$row['id']] = true;
                }
            }
            if (!empty($permittedRoleIds) && $ddl->hasTable('member_role_categories')) {
                $roleCatTable = $db->table('member_role_categories');
                foreach ($db->fetchAll("SELECT role_id, category_id FROM {$roleCatTable}") as $row) {
                    $grantedPairs[(int)$row['role_id']][(int)$row['category_id']] = true;
                }
            }
        } catch (\Throwable $e) {
            $postableIds = [];
        }

        $checks[] = [
            'label' => '② 存在可投稿文章栏目（已开栏目开关、非频道型）',
            'ok'    => !empty($postableIds),
            'tip'   => !empty($postableIds) ? count($postableIds) . ' 个可投稿栏目' : '无，请在栏目页开启会员投稿，或在会员角色页勾选栏目自动开通',
            'url'   => admin_url('Category'),
            'link'  => '去栏目管理',
        ];
        $checks[] = [
            'label' => '③ 会员角色拥有「允许会员投稿」权限',
            'ok'    => !empty($permittedRoleIds),
            'tip'   => !empty($permittedRoleIds) ? count($permittedRoleIds) . ' 个角色已授权' : '无，请在会员角色页勾选「允许会员投稿」或勾选投稿栏目自动补齐',
            'url'   => admin_url('MemberRole'),
            'link'  => '去会员角色',
        ];

        $effective = 0;
        foreach ($permittedRoleIds as $rid => $_) {
            if (empty($grantedPairs[$rid])) {
                continue;
            }
            foreach ($postableIds as $cid => $_2) {
                if (!empty($grantedPairs[$rid][$cid])) {
                    $effective++;
                    break;
                }
            }
        }
        $checks[] = [
            'label' => '④ 角色被授权到可投稿栏目（投稿下拉非空）',
            'ok'    => $effective > 0,
            'tip'   => $effective > 0 ? $effective . ' 个角色可正常投稿' : '无，角色授权栏目与栏目开关未形成交集，会员端将提示无栏目可投',
            'url'   => admin_url('MemberRole'),
            'link'  => '去授权栏目',
        ];
        return $checks;
    }

 /**
 * 审核通过（发布）
 */
    public function approve() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Contribution'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Contribution'));
        }

        $articleModel = $this->model('Article');
        $articleModel->updateById($id, ['status' => 1, 'publish_time' => time()]);
        redirect(admin_url('Contribution') . '&approved=1');
    }

 /**
 * 取消审核（隐藏）
 */
    public function unapprove() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Contribution'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Contribution'));
        }

        $articleModel = $this->model('Article');
        $articleModel->updateById($id, ['status' => 0]);
        redirect(admin_url('Contribution') . '&unapproved=1');
    }

 /**
 * 编辑投稿（跳转到文章编辑页）
 */
    public function edit() {
        $id = (int)input('id', 0, 'get');
        redirect(admin_url('Article', 'edit', ['id' => $id]));
    }

 /**
 * 删除投稿
 */
    public function delete() {
 // 删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Contribution'));
        }
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Contribution'));
        }

        $articleModel = $this->model('Article');
        $articleModel->deleteById($id);
        redirect(admin_url('Contribution') . '&deleted=1');
    }
}
