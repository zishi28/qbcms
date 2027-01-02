<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\BizRegistry;
use qbcms\Core\BusinessAudit;
use qbcms\Core\Db\BusinessSchema;
use qbcms\Core\FormService;

/**
 * 业务审核管理控制器（ 后台业务工作台）
 *
 * 职责：把「会员提交的业务」集中到一处办理——按类型/状态/时间筛选、查看字段快照、
 * 处理中 / 通过 / 拒绝；「通过」时经 BusinessAudit 按快照写入内容模型并通知会员。
 *
 * 权限键：business（后台角色权限，超级管理员默认拥有）
 */
class BusinessController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
    }

 /**
 * 权限校验（除 index 外均为写操作）
 */
    private function requirePerm()
    {
        if (!$this->hasPermission('business')) {
            redirect(admin_url('Dashboard'));
        }
    }

 /**
 * 组装筛选条件（供列表与计数共用，避免两处口径不一致）
 *
 * @return array [where, params]
 */
    private function buildFilter($view, $status, $bizType, $handlerId = 0)
    {
        $where  = '1=1';
        $params = [];
        if ($bizType !== '') {
            $where .= ' AND biz_type = ?';
            $params[] = $bizType;
        }
 // 视图口径：待办 = 待处理 + 处理中；全部 = 不限状态；单个状态 = 指定值
        if ($view === 'todo') {
            $where .= ' AND status IN (0, 1)';
        } elseif ($view === 'status' && $status >= 0) {
            $where .= ' AND status = ?';
            $params[] = (int)$status;
        }
 // 指派到人之后，「只看我的」按处理人字段过滤
        if ($handlerId > 0) {
            $where .= ' AND handler_id = ?';
            $params[] = (int)$handlerId;
        }
        return [$where, $params];
    }

 /**
 * 业务列表（待审 / 全部）
 */
    public function index()
    {
        $this->requirePerm();
        $page     = max(1, (int)input('page', 1, 'get'));
        $pageSize = (int)input('pageSize', 20, 'get');
        if (!in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = 20;
        }
        $view    = strtolower(trim((string)input('view', 'todo', 'get')));
        if (!in_array($view, ['todo', 'all', 'status'], true)) {
            $view = 'todo';
        }
        $status  = (int)input('status', 0, 'get');
        if ($view === 'status' && !in_array($status, [0, 1, 2, 3, 4, 5], true)) {
            $status = 0;
        }
        $bizType = trim((string)input('biz_type', '', 'get'));
        $postOnly = (int)input('post', 0, 'get') === 1;
 // 「仅看投稿」：投稿记录在业务工作台办理（文章与非文章模型同一入口），
 // 统一走内部键 contribute 过滤，不依赖业务类型下拉里是否可见。
        if ($postOnly) {
            $bizType = 'contribute';
        }
        $mine    = (int)input('mine', 0, 'get') === 1;
        $meId    = $this->adminId();

        $model = $this->model('Business');
        [$where, $params] = $this->buildFilter($view, $status, $bizType, $mine ? $meId : 0);

        $total = (int)$model->count($where, $params);
        $list  = $model->findAll('*', $where, $params, 'id DESC', $pageSize, ($page - 1) * $pageSize);

 // 各状态数量：与当前类型/处理人筛选同口径，但不叠加状态条件，供顶部视图与状态按钮展示
        $counts = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        try {
            [$cWhere, $cParams] = $this->buildFilter('all', 0, $bizType, $mine ? $meId : 0);
            $cRows = $this->db->fetchAll(
                'SELECT status, COUNT(*) AS c FROM ' . $this->db->table('business')
                . ' WHERE ' . $cWhere . ' GROUP BY status',
                $cParams
            );
            foreach ($cRows as $cRow) {
                $counts[(int)$cRow['status']] = (int)$cRow['c'];
            }
        } catch (\Throwable $e) {
            $counts = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        }
        $todoTotal = $counts[0] + $counts[1];
        $allTotal  = array_sum($counts);

 // 关联会员账号：列表需要显示「谁提交的」，而不是只有会员 ID
        $memberIds = [];
        foreach ($list as $row) {
            $mid = isset($row['member_id']) ? (int)$row['member_id'] : 0;
            if ($mid > 0) {
                $memberIds[$mid] = $mid;
            }
        }
        $memberMap = [];
        if (!empty($memberIds)) {
            $ids     = array_values($memberIds);
            $holders = implode(',', array_fill(0, count($ids), '?'));
            $members = $this->model('Member')->findAll('id, username, display_name', 'id IN (' . $holders . ')', $ids);
            foreach ($members as $m) {
                $memberMap[(int)$m['id']] = $m;
            }
        }

 // 快照解码 + 会员显示名，供列表展开显示
        foreach ($list as &$row) {
            $row['payload_items'] = \model\BusinessModel::decodePayload(isset($row['payload']) ? $row['payload'] : '');

            $mid = isset($row['member_id']) ? (int)$row['member_id'] : 0;
            if ($mid <= 0) {
 // member_id=0：未登录的游客提交
                $row['member_display'] = '游客';
                continue;
            }
            if (!isset($memberMap[$mid])) {
 // 会员记录已被删除，保留 ID 便于追溯
                $row['member_display'] = '会员#' . $mid . '（已删除）';
                continue;
            }
            $username = (string)$memberMap[$mid]['username'];
            $nickname = isset($memberMap[$mid]['display_name']) ? trim((string)$memberMap[$mid]['display_name']) : '';
            $row['member_display'] = ($nickname !== '' && $nickname !== $username)
                ? $username . '（' . $nickname . '）'
                : $username;
        }
        unset($row);

 // 下拉只列出已配置表单的业务类型（没有表单的类型无法提交，选中只会得到空列表）
        $forms  = new FormService();
        $allBiz = BizRegistry::all();
        $bizMap = [];
        foreach ($allBiz as $key => $def) {
 // 内部键（contribute）不作为可筛选的业务类型，但历史筛选值仍保留（见下）
            if (BizRegistry::isInternal($key)) {
                continue;
            }
            if (!empty($forms->fieldsFor(BizRegistry::formKey($key)))) {
                $bizMap[$key] = $def;
            }
        }
 // 当前筛选值即使没有表单也保留，避免历史记录因筛选而看不到
        if ($bizType !== '' && isset($allBiz[$bizType]) && !isset($bizMap[$bizType])) {
            $bizMap[$bizType] = $allBiz[$bizType];
        }

 // 指派到人：取管理员清单映射显示名，供列表「处理人」列与指派下拉共用
        $admins    = [];
        $adminMap  = [];
        try {
 // 处理人显示名与指派下拉共用：昵称优先、空回退用户名
            $adminMap = $this->model('Admin')->displayNameMap();
            foreach ($adminMap as $aid => $aname) {
                $admins[] = ['id' => (int)$aid, 'display_name' => (string)$aname];
            }
        } catch (\Throwable $e) {
            $admins = [];
            $adminMap = [];
        }
        foreach ($list as &$row) {
            $hid = isset($row['handler_id']) ? (int)$row['handler_id'] : 0;
            $row['handler_name'] = $hid > 0
                ? (isset($adminMap[$hid]) ? $adminMap[$hid] : '管理员#' . $hid . '（已删除）')
                : '';
 // 停留时长与超期提示：只对未办结（待处理/处理中）计算，超 48 小时标红
            $ct  = isset($row['create_time']) ? (int)$row['create_time'] : 0;
            $age = $ct > 0 ? max(0, time() - $ct) : 0;
            $row['age_seconds'] = $age;
            $row['age_text']    = $this->formatAge($age);
            $row['overdue']     = (in_array((int)$row['status'], [0, 1], true) && $age >= 48 * 3600);
        }
        unset($row);

 // 环节进度（列表「环节」列）：一次聚合查询，避免逐条 new StageService
        foreach ($list as &$row) {
            $row['stage_done']    = 0;
            $row['stage_total']   = 0;
            $row['stage_current'] = '';
        }
        unset($row);
        $bizIds = [];
        foreach ($list as $row) {
            $bizIds[] = (int)$row['id'];
        }
        if (!empty($bizIds)) {
            $holders = implode(',', array_fill(0, count($bizIds), '?'));
            try {
                $sRows = $this->db->fetchAll(
                    'SELECT business_id, COUNT(*) AS total,'
 // 与 StageService::progressFor 同口径——已完成(2) + 已跳过(4)
 // 才算完成；旧写法 (2,3) 误把「已退回」计入、漏掉「已跳过」，
 // 会导致列表「环节 x/y」与详情弹窗进度不一致。
                    . ' SUM(CASE WHEN status IN ('
                    . \qbcms\Core\StageService::ST_DONE . ',' . \qbcms\Core\StageService::ST_SKIPPED
                    . ') THEN 1 ELSE 0 END) AS done'
                    . ' FROM ' . $this->db->table('business_stage')
                    . ' WHERE business_id IN (' . $holders . ') GROUP BY business_id',
                    $bizIds
                );
                $sMap = [];
                foreach ($sRows as $sr) {
                    $sMap[(int)$sr['business_id']] = $sr;
                }
 // 当前环节：该业务 seq 最小的未完成（未开始/进行中/已退回）环节
                $cRows = $this->db->fetchAll(
                    'SELECT business_id, seq, name FROM ' . $this->db->table('business_stage')
                    . ' WHERE business_id IN (' . $holders . ') AND status IN (0,1,3)'
                    . ' ORDER BY business_id ASC, seq ASC',
                    $bizIds
                );
                $curName = [];
                foreach ($cRows as $cr) {
                    $bid = (int)$cr['business_id'];
                    if (!isset($curName[$bid])) {
                        $curName[$bid] = (string)$cr['name'];
                    }
                }
                foreach ($list as &$row) {
                    $bid = (int)$row['id'];
                    if (isset($sMap[$bid])) {
                        $row['stage_total'] = (int)$sMap[$bid]['total'];
                        $row['stage_done']  = (int)$sMap[$bid]['done'];
                    }
                    if (isset($curName[$bid])) {
                        $row['stage_current'] = $curName[$bid];
                    }
                }
                unset($row);
            } catch (\Throwable $e) {
 // 环节表缺失或查询失败时保持 0/0，不影响列表
            }
        }

 // 落库栏目：审核通过时内容归哪个栏目。
 // 选中优先级：提交快照里的 category_id（投稿类）> 业务类型预声明的默认栏目 > 空（审核时必须选）。
        $catOptions = [];
        foreach ($list as &$row) {
            $bizKey = isset($row['biz_type']) ? (string)$row['biz_type'] : '';
            $def    = isset($allBiz[$bizKey]) ? $allBiz[$bizKey] : null;
            $rowModel = isset($row['model']) && (string)$row['model'] !== ''
                ? (string)$row['model']
                : ($def ? (string)$def['model'] : '');
 // 只有「会写内容」的业务才需要选栏目：交互型业务（如应聘投递）不产出内容，
 // 即便模型表有 category_id 列也不显示下拉，避免让管理员误以为选了会生效。
            $willWrite = $def ? BizRegistry::writesContent($def) : ($rowModel !== '');
            $hasCatCol = ($willWrite && $rowModel !== '') ? $this->modelHasCategoryColumn($rowModel) : false;

            $payloadCat = 0;
            foreach ((array)$row['payload_items'] as $pi) {
                if (isset($pi['name']) && (string)$pi['name'] === 'category_id') {
                    $payloadCat = (int)(isset($pi['value']) ? $pi['value'] : 0);
                    break;
                }
            }
            $defaultCat = $def && isset($def['default_category']) ? (int)$def['default_category'] : 0;

            $row['cat_model']    = $hasCatCol ? $rowModel : '';
            $row['cat_selected'] = $payloadCat > 0 ? $payloadCat : $defaultCat;
            $row['cat_from']     = $payloadCat > 0 ? 'payload' : ($defaultCat > 0 ? 'type' : '');
            if ($hasCatCol && !isset($catOptions[$rowModel])) {
                $catOptions[$rowModel] = $this->categoriesOfModel($rowModel);
            }
        }
        unset($row);

 // 指派给我且尚未办结：未勾选「只看我的」时，工作台顶部也会给出这一提示
        $myAssigned = 0;
        try {
            $myAssigned = $this->model('Business')->countMineOpen($meId);
        } catch (\Throwable $e) {
            $myAssigned = 0;
        }

        $this->adminDisplay('business_index', [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $pageSize > 0 ? (int)ceil($total / $pageSize) : 1,
            'page'       => $page,
            'pageSize'   => $pageSize,
            'view'       => $view,
            'status'     => $status,
            'counts'     => $counts,
            'todoTotal'  => $todoTotal,
            'allTotal'   => $allTotal,
            'bizType'    => $bizType,
            'statusMap'  => BusinessSchema::statusLabels(),
            'bizMap'     => $bizMap,
            'admins'     => $admins,
            'mine'       => $mine,
            'myAssigned' => $myAssigned,
            'postOnly'   => $postOnly,
            'catOptions' => $catOptions,
            'admin'      => $this->getAdmin(),
        ]);
    }

 /**
 * 指派处理人（只指派到人，不引入部门；不改状态）
 */
    public function assign()
    {
        $this->requirePerm();
        $this->writeGuard();
        $id  = (int)input('id', 0, 'get');
        $hid = (int)input('handler_id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Business'));
        }
        $row = $this->model('Business')->findById($id);
        if (!$row) {
            redirect(admin_url('Business') . '&error=' . urlencode('记录不存在'));
        }
        if ($hid > 0) {
            $admin = $this->model('Admin')->findById($hid);
            if (!$admin) {
                redirect(admin_url('Business') . '&error=' . urlencode('指派对象不存在'));
            }
        }
        $this->model('Business')->updateById($id, [
            'handler_id'  => $hid,
            'update_time' => time(),
        ]);
        redirect(admin_url('Business') . '&assigned=1');
    }

 /**
 * 停留时长文案（秒 → 分钟/小时/天）
 *
 * @param int $seconds
 * @return string
 */
 /**
 * 模型是否存在 category_id 列（缓存，供审核时判断是否需要选栏目）
 */
    private function modelHasCategoryColumn($model)
    {
        static $cache = [];
        $model = (string)$model;
        if ($model === '') {
            return false;
        }
        if (isset($cache[$model])) {
            return $cache[$model];
        }
        $has = false;
        try {
            $dm = \qbcms\Core\DynamicModel::of($model);
            $has = $dm ? $dm->hasColumn('category_id') : false;
        } catch (\Throwable $e) {
            $has = false;
        }
        $cache[$model] = $has;
        return $has;
    }

 /**
 * 某模型下的栏目清单（含隐藏栏目：审核时可能需要把内容归到暂未显示的栏目）
 *
 * @return array [{id,name,level_prefix}]
 */
    private function categoriesOfModel($model)
    {
        static $cache = [];
        $model = (string)$model;
        if (isset($cache[$model])) {
            return $cache[$model];
        }
        $out = [];
        try {
            foreach ($this->model('Category')->getTreeByModel($model, 0, 0, false) as $cat) {
                $out[] = [
                    'id'           => (int)$cat['id'],
                    'name'         => (string)$cat['name'],
                    'level_prefix' => (string)(isset($cat['level_prefix']) ? $cat['level_prefix'] : ''),
                ];
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        $cache[$model] = $out;
        return $out;
    }

    private function formatAge($seconds)
    {
        $seconds = (int)$seconds;
        if ($seconds < 60) {
            return '刚刚';
        }
        if ($seconds < 3600) {
            return (int)floor($seconds / 60) . ' 分钟';
        }
        if ($seconds < 86400) {
            return (int)floor($seconds / 3600) . ' 小时';
        }
        return (int)floor($seconds / 86400) . ' 天';
    }

 /**
 * CSV 单元格防公式注入
 *
 * Excel / WPS 会把以 = + - @ 开头的单元格按公式执行；前置单引号强制按文本显示。
 * 同时覆盖前导空白（含制表符、回车）后再接公式字符的情况。
 *
 * @param mixed $value
 * @return string
 */
    private function csvSafe($value)
    {
        $v = (string)$value;
        if ($v === '') {
            return '';
        }
        if (preg_match('/^[\s]*[=+\-@\t\r]/', $v)) {
            return "'" . $v;
        }
        return $v;
    }

 /**
 * 一次性取出一批业务的全部办理环节并按 business_id 分组（两个 CSV 导出共用）
 *
 * 环节表缺失或查询异常时返回空数组，导出降级为「无办理环节」/ 空列，不影响业务清单。
 *
 * @param array $bizIds
 * @return array [business_id => [环节行, ...]]，已按 seq 升序
 */
    private function stageRowsFor(array $bizIds)
    {
        $byBiz = [];
        $ids   = array_values(array_unique(array_map('intval', $bizIds)));
        if (empty($ids)) {
            return $byBiz;
        }
        $holders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $rows = $this->db->fetchAll(
                'SELECT * FROM ' . $this->db->table('business_stage')
                . ' WHERE business_id IN (' . $holders . ') ORDER BY business_id ASC, seq ASC',
                $ids
            );
        } catch (\Throwable $e) {
            return $byBiz;
        }
        foreach ($rows as $sr) {
            $byBiz[(int)$sr['business_id']][] = $sr;
        }
        return $byBiz;
    }

 /**
 * 把某业务的环节明细压成「环节处理人 / 环节办理意见」两列文本，供业务清单 CSV 使用
 *
 * 形如「2.项目受理及初审：张三；3.尽职调查：李四」，只列出确有处理人 / 意见的环节，
 * 避免空环节撑长单元格；环节名与序号一并保留，便于与「导出环节明细 CSV」逐行对照。
 *
 * @param array $stages 该业务的环节行（已按 seq 升序）
 * @param array $adminMap 管理员显示名映射
 * @param string $field handler | note
 * @return string
 */
    private function stageSummary(array $stages, array $adminMap, $field)
    {
        $parts = [];
        foreach ($stages as $st) {
            $seq  = isset($st['seq']) ? (int)$st['seq'] : 0;
            $name = isset($st['name']) ? (string)$st['name'] : '';
            if ($field === 'handler') {
                $hid = isset($st['handler_id']) ? (int)$st['handler_id'] : 0;
                if ($hid <= 0) {
                    continue;
                }
                $val = isset($adminMap[$hid]) ? $adminMap[$hid] : '管理员#' . $hid;
            } else {
                $val = isset($st['note']) ? trim((string)$st['note']) : '';
                if ($val === '') {
                    continue;
                }
            }
            $parts[] = $seq . '.' . $name . '：' . $val;
        }
        return implode('；', $parts);
    }

 /**
 * 按当前筛选导出 CSV（UTF-8 BOM，Excel 直接打开不乱码）
 */
    public function export()
    {
        $this->requirePerm();
        $view    = strtolower(trim((string)input('view', 'todo', 'get')));
        if (!in_array($view, ['todo', 'all', 'status'], true)) {
            $view = 'todo';
        }
        $status   = (int)input('status', 0, 'get');
        $bizType  = trim((string)input('biz_type', '', 'get'));
        $postOnly = (int)input('post', 0, 'get') === 1;
        if ($postOnly) {
            $bizType = 'contribute';
        }
        $mine = (int)input('mine', 0, 'get') === 1;

        [$where, $params] = $this->buildFilter($view, $status, $bizType, $mine ? $this->adminId() : 0);
        $rows = $this->model('Business')->findAll('*', $where, $params, 'id DESC', 5000, 0);

        $bizMap = BizRegistry::all();
        $statusLabels = BusinessSchema::statusLabels();
        $adminMap = [];
        try {
 // 导出给业务人员看，处理人用显示名（昵称优先、空回退用户名）
            $adminMap = $this->model('Admin')->displayNameMap();
        } catch (\Throwable $e) {
            $adminMap = [];
        }

 // 环节级「谁办理 / 什么意见」：一次聚合查询，按业务追加两列，不逐条查库
        $bizIds = [];
        foreach ($rows as $row) {
            $bizIds[] = (int)$row['id'];
        }
        $byBiz = $this->stageRowsFor($bizIds);

        $filename = 'business_' . date('Ymd_His') . '.csv';
 // 屏蔽 PHP 8.5 的弃用提示，避免告警写进 CSV；显式给 escape 参数，避开默认转义已弃用
        $prevErr = error_reporting();
        error_reporting($prevErr & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [
            '受理编号', 'ID', '业务类型', '标题', '状态', '处理人', '会员ID', '创建时间',
            '处理意见', '快照摘要', '环节处理人', '环节办理意见',
        ], ',', '"', '');
        foreach ($rows as $row) {
            $key  = (string)$row['biz_type'];
            $name = isset($bizMap[$key]) && $bizMap[$key]['name'] !== '' ? $bizMap[$key]['name'] : $key;
            $items = \model\BusinessModel::decodePayload(isset($row['payload']) ? (string)$row['payload'] : '');
            $parts = [];
            foreach ($items as $it) {
                $parts[] = (isset($it['label']) ? $it['label'] : '') . '：' . (isset($it['value']) ? $it['value'] : '');
            }
            $hid = isset($row['handler_id']) ? (int)$row['handler_id'] : 0;
            fputcsv($out, [
                $this->csvSafe(\model\BusinessModel::receiptNo($row)),
                (int)$row['id'],
                $this->csvSafe($name),
                $this->csvSafe((string)$row['title']),
                $this->csvSafe(isset($statusLabels[(int)$row['status']]) ? $statusLabels[(int)$row['status']] : (string)$row['status']),
                $this->csvSafe($hid > 0 ? (isset($adminMap[$hid]) ? $adminMap[$hid] : '管理员#' . $hid) : ''),
                (int)$row['member_id'],
                $this->csvSafe(!empty($row['create_time']) ? date('Y-m-d H:i:s', (int)$row['create_time']) : ''),
                $this->csvSafe((string)$row['admin_note']),
                $this->csvSafe(implode(' | ', $parts)),
                $this->csvSafe($this->stageSummary(isset($byBiz[(int)$row['id']]) ? $byBiz[(int)$row['id']] : [], $adminMap, 'handler')),
                $this->csvSafe($this->stageSummary(isset($byBiz[(int)$row['id']]) ? $byBiz[(int)$row['id']] : [], $adminMap, 'note')),
            ], ',', '"', '');
        }
        fclose($out);
        exit;
    }

 /**
 * 导出环节明细 CSV：一行一个办理环节，供办结后追溯「谁、什么意见、什么资料」
 *
 * 定位是「办结后追溯」，默认按全部业务（view=all）导出，不受列表待办视图 / 只看我的限制；
 * 仍可带 biz_type / post 按业务类型收窄。粒度到环节：
 * 受理编号、业务、环节序号与名称、环节状态、处理人、办理意见、附件（含可见性）、完成时间。
 */
    public function exportStages()
    {
        $this->requirePerm();
        $view    = strtolower(trim((string)input('view', 'all', 'get')));
        if (!in_array($view, ['todo', 'all', 'status'], true)) {
            $view = 'todo';
        }
        $status   = (int)input('status', 0, 'get');
        $bizType  = trim((string)input('biz_type', '', 'get'));
        $postOnly = (int)input('post', 0, 'get') === 1;
        if ($postOnly) {
            $bizType = 'contribute';
        }
        $mine = (int)input('mine', 0, 'get') === 1;

        [$where, $params] = $this->buildFilter($view, $status, $bizType, $mine ? $this->adminId() : 0);
        $rows = $this->model('Business')->findAll('*', $where, $params, 'id DESC', 5000, 0);

        $bizMap       = BizRegistry::all();
        $statusLabels = BusinessSchema::statusLabels();
        $stageLabels  = \qbcms\Core\StageService::statusLabels();
        $adminMap     = [];
        try {
            $adminMap = $this->model('Admin')->displayNameMap();
        } catch (\Throwable $e) {
            $adminMap = [];
        }

        $bizIds = [];
        foreach ($rows as $row) {
            $bizIds[] = (int)$row['id'];
        }
        $byBiz = $this->stageRowsFor($bizIds);

        $filename = 'business_stages_' . date('Ymd_His') . '.csv';
        $prevErr  = error_reporting();
        error_reporting($prevErr & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [
            '受理编号', 'ID', '业务类型', '标题', '业务状态',
            '环节序号', '环节名称', '环节状态', '处理人', '办理意见', '附件', '完成时间',
        ], ',', '"', '');
        if (empty($rows)) {
 // 避免「只有表头」被误认为导出失败 / 文件损坏：明确写出原因与可调整项
            fputcsv($out, ['当前筛选条件下没有业务记录（环节明细默认按全部业务导出，可检查业务类型 / 仅看投稿筛选）'], ',', '"', '');
            fclose($out);
            exit;
        }
        foreach ($rows as $row) {
            $bid  = (int)$row['id'];
            $key  = (string)$row['biz_type'];
            $name = isset($bizMap[$key]) && $bizMap[$key]['name'] !== '' ? $bizMap[$key]['name'] : $key;
            $base = [
                $this->csvSafe(\model\BusinessModel::receiptNo($row)),
                $bid,
                $this->csvSafe($name),
                $this->csvSafe((string)$row['title']),
                $this->csvSafe(isset($statusLabels[(int)$row['status']]) ? $statusLabels[(int)$row['status']] : (string)$row['status']),
            ];
            if (empty($byBiz[$bid])) {
 // 无环节模板的业务（单步业务）也给一行，避免导出后找不到该业务
                fputcsv($out, array_merge($base, ['', '', '无办理环节', '', '', '', '']), ',', '"', '');
                continue;
            }
            foreach ($byBiz[$bid] as $st) {
                $shid = isset($st['handler_id']) ? (int)$st['handler_id'] : 0;
                $atts = \qbcms\Core\StageAttachments::normalize(isset($st['attachments']) ? $st['attachments'] : '');
                $attText = [];
                foreach ($atts as $a) {
                    $an = is_array($a) ? (string)($a['name'] ?? '') : '';
                    $av = is_array($a) && (int)($a['visible'] ?? 0) === 1 ? '会员可见' : '仅内部';
                    $attText[] = ($an !== '' ? $an : '附件') . '（' . $av . '）';
                }
                fputcsv($out, array_merge($base, [
                    (int)$st['seq'],
                    $this->csvSafe((string)$st['name']),
                    $this->csvSafe(isset($stageLabels[(int)$st['status']]) ? $stageLabels[(int)$st['status']] : (string)$st['status']),
                    $this->csvSafe($shid > 0 ? (isset($adminMap[$shid]) ? $adminMap[$shid] : '管理员#' . $shid) : ''),
                    $this->csvSafe((string)$st['note']),
                    $this->csvSafe(implode('；', $attText)),
                    $this->csvSafe(!empty($st['finish_time']) ? date('Y-m-d H:i:s', (int)$st['finish_time']) : ''),
                ]), ',', '"', '');
            }
        }
        fclose($out);
        exit;
    }

 /**
 * 批量办理：通过 / 拒绝 / 处理中（逐条走状态机与审核落库，非法迁移自动跳过）
 */
    public function batch()
    {
        $this->requirePerm();
        $this->writeGuard();
        $ids    = isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : [];
        $action = strtolower(trim((string)input('batch_action', '', 'post')));
        $note   = (string)input('note', '', 'post');
        if (!in_array($action, ['approve', 'reject', 'processing'], true) || empty($ids)) {
            redirect(admin_url('Business') . '&error=' . urlencode('请选择记录并指定批量操作'));
        }
        $audit = new BusinessAudit();
 // 批量通过时的落库栏目：只对「目标模型与该栏目一致」的记录生效，其余跳过并在计数里体现
        $catId    = (int)input('category_id', 0, 'post');
        $catModel = '';
        if ($catId > 0) {
            $cat = $this->db->fetch(
                'SELECT id, model FROM ' . $this->db->table('categories') . ' WHERE id = ? LIMIT 1',
                [$catId]
            );
            if (!$cat) {
                redirect(admin_url('Business') . '&error=' . urlencode('所选栏目不存在'));
            }
            $catModel = strtolower(trim((string)$cat['model']));
            if ($catModel === '') {
                $catModel = 'article';
            }
        }
        $ok = 0;
        $skip = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id <= 0) {
                continue;
            }
            if ($action === 'approve') {
                $extra = [];
                if ($catId > 0) {
                    $row = $this->model('Business')->findById($id);
                    $rowModel = $row && (string)$row['model'] !== ''
                        ? strtolower((string)$row['model'])
                        : '';
                    if ($rowModel === '' && $row) {
                        $def = BizRegistry::get((string)$row['biz_type']);
                        $rowModel = $def ? strtolower((string)$def['model']) : '';
                    }
                    if ($rowModel !== $catModel) {
                        $skip++;
                        continue;
                    }
                    $extra = ['category_id' => $catId];
                }
                $res = $audit->approve($id, $this->adminId(), $note, $extra);
            } elseif ($action === 'reject') {
                $res = $audit->reject($id, $this->adminId(), $note);
            } else {
                $res = $audit->processing($id, $this->adminId(), $note);
            }
            if (!empty($res['ok'])) {
                $ok++;
            } else {
                $skip++;
            }
        }
        redirect(admin_url('Business') . '&batch_ok=' . $ok . '&batch_skip=' . $skip);
    }

 /**
 * 处理中
 */
    public function processing()
    {
        $this->requirePerm();
        $this->writeGuard();
        $id   = (int)input('id', 0, 'get');
        $note = (string)input('note', '', 'post');
        if ($id > 0) {
            $res = (new BusinessAudit())->processing($id, $this->adminId(), $note);
            redirect(admin_url('Business') . ($res['ok'] ? '&done=1' : '&error=' . urlencode($res['reason'])));
        }
        redirect(admin_url('Business'));
    }

 /**
 * 审核通过（落内容模型 + 通知）
 */
    public function approve()
    {
        $this->requirePerm();
        $this->writeGuard();
        $id     = (int)input('id', 0, 'get');
        $note   = (string)input('note', '', 'post');
        $catId  = (int)input('category_id', 0, 'post');
        $extra  = $catId > 0 ? ['category_id' => $catId] : [];
        if ($id > 0) {
            $res = (new BusinessAudit())->approve($id, $this->adminId(), $note, $extra);
            if (!empty($res['ok'])) {
 // already_done：重复点击/并发下的安全返回，不重复落内容，提示「已办结」而不是「刚通过」
                $already = (isset($res['reason']) && $res['reason'] === 'already_done') ? 1 : 0;
                redirect(admin_url('Business') . '&approved=1&already=' . $already . '&model_id=' . (int)$res['model_id']);
            }
            redirect(admin_url('Business') . '&error=' . urlencode($this->auditReasonText((string)$res['reason'])));
        }
        redirect(admin_url('Business'));
    }

 /**
 * 拒绝
 */
    public function reject()
    {
        $this->requirePerm();
        $this->writeGuard();
        $id   = (int)input('id', 0, 'get');
        $note = (string)input('note', '', 'post');
        if ($id > 0) {
            $res = (new BusinessAudit())->reject($id, $this->adminId(), $note);
            redirect(admin_url('Business') . ($res['ok'] ? '&rejected=1' : '&error=' . urlencode($res['reason'])));
        }
        redirect(admin_url('Business'));
    }

 /**
 * 快照详情（AJAX）
 */
    public function detail()
    {
        $this->requirePerm();
        $id  = (int)input('id', 0, 'get');
        $row = $id > 0 ? $this->model('Business')->findById($id) : null;
        if (!$row) {
            $this->json(['success' => false, 'message' => '记录不存在'], 404);
            return;
        }
        $row['payload_items'] = \model\BusinessModel::decodePayload(isset($row['payload']) ? $row['payload'] : '');
        $row['status_label']  = \model\BusinessModel::statusLabel($row['status']);

 // 流转历史 + 业务处理人：状态变更/撤回/重提/补资料的处理意见都在这里，admin_note 被覆盖也不丢
        $statusLabels = BusinessSchema::statusLabels();
        $adminMap = [];
        try {
 // 流转记录与指派下拉共用：昵称优先、空回退用户名
            $adminMap = $this->model('Admin')->displayNameMap();
        } catch (\Throwable $e) {
            $adminMap = [];
        }
        $currentHandlerId = (int)($row['handler_id'] ?? 0);
        $row['handler_name'] = $currentHandlerId > 0
            ? (isset($adminMap[$currentHandlerId]) ? (string)$adminMap[$currentHandlerId] : '管理员#' . $currentHandlerId . '（已删除）')
            : '';
        $logs = [];
        try {
            $rows = $this->db->fetchAll(
                'SELECT * FROM ' . $this->db->table(\qbcms\Core\Db\BusinessSchema::TABLE_BUSINESS_LOG)
                . ' WHERE business_id = ? ORDER BY id ASC',
                [(int)$id]
            );
            foreach ($rows as $lg) {
                $hid = (int)$lg['handler_id'];
                $logs[] = [
                    'event'       => (string)$lg['event'],
                    'from_label'  => isset($statusLabels[(int)$lg['from_status']]) ? $statusLabels[(int)$lg['from_status']] : '',
                    'to_label'    => isset($statusLabels[(int)$lg['to_status']]) ? $statusLabels[(int)$lg['to_status']] : '',
                    'handler'     => $hid > 0 ? (isset($adminMap[$hid]) ? $adminMap[$hid] : '管理员#' . $hid) : '',
                    'note'        => (string)$lg['note'],
                    'create_time' => (int)$lg['create_time'],
                    'time_text'   => !empty($lg['create_time']) ? date('Y-m-d H:i', (int)$lg['create_time']) : '',
                ];
            }
        } catch (\Throwable $e) {
            $logs = [];
        }
        $row['logs'] = $logs;
 // 受理编号：与会员回执、CSV 导出同一口径
        $row['receipt_no'] = \model\BusinessModel::receiptNo($row);

 // 业务类型中文名：工作台展示用，避免只看到 guarantee 这类内部键
        $row['biz_type_name'] = '';
        try {
            $bizDef = \qbcms\Core\BizRegistry::get((string)$row['biz_type']);
            if (is_array($bizDef) && !empty($bizDef['name'])) {
                $row['biz_type_name'] = (string)$bizDef['name'];
            }
        } catch (\Throwable $e) {
            $row['biz_type_name'] = '';
        }

 // 申请对象：业务指向的产品/内容名称与前台地址，便于工作人员一眼看出办理对象
        $row['target_title'] = '';
        $row['target_url']   = '';
        $targetModel = isset($row['model']) ? strtolower(trim((string)$row['model'])) : '';
        $targetId    = (int)(isset($row['target_id']) ? $row['target_id'] : 0);
        if ($targetModel !== '' && $targetId > 0) {
            try {
                $targetDm  = new \qbcms\Core\DynamicModel($targetModel);
                $targetRow = $targetDm->find($targetId);
                if (is_array($targetRow)) {
                    $row['target_title'] = (string)(isset($targetRow['title']) ? $targetRow['title'] : '');
                    if (function_exists('content_url')) {
                        $row['target_url'] = (string)content_url($targetModel, $targetId);
                    }
                }
            } catch (\Throwable $e) {
                $row['target_title'] = '';
                $row['target_url']   = '';
            }
        }

 // 交易信息：交易型业务才有，供详情提示收款状态（收款登记在「交易记录」页）
        $row['trade'] = null;
        try {
            $trade = (new \model\TradeModel())->findByBusiness($id);
            if ($trade) {
                $row['trade'] = [
                    'id'          => (int)$trade['id'],
                    'amount'      => (int)$trade['amount'],
                    'amount_text' => \model\TradeModel::yuan((int)$trade['amount']),
                    'amount_pending' => (int)$trade['amount'] > 0 ? 0 : 1,
                    'quantity'    => (int)$trade['quantity'],
                    'pay_status'  => (int)$trade['pay_status'],
                    'pay_label'   => \model\TradeModel::payLabel((int)$trade['pay_status']),
                    'paid'        => (int)$trade['pay_status'] === \qbcms\Core\Db\BusinessSchema::PAY_PAID
                                    && (int)($trade['paid_time'] ?? 0) > 0 ? 1 : 0,
                    'pay_source'  => (string)($trade['pay_source'] ?? ''),
                    'channel_trade_no' => (string)($trade['channel_trade_no'] ?? ''),
                    'note'        => (string)$trade['note'],
                ];
            }
        } catch (\Throwable $e) {
            $row['trade'] = null;
        }

 // 阶段进度：多环节业务的内部办理过程（无阶段模板时为空）
        $row['stages'] = [];
        $row['stage_progress'] = ['total' => 0, 'done' => 0, 'percent' => 0, 'current' => ''];
        try {
            $stageService = new \qbcms\Core\StageService();
            $stageService->ensureForBusiness($row);
            $progress = $stageService->progressFor($id);
            $stageLabels = \qbcms\Core\StageService::statusLabels();
 // 环节定义元数据：收款门槛 / 可跳过 / 需材料，供办理卡与前端按定义收敛选项
            $defMap = [];
            try {
                foreach ($this->db->fetchAll(
                    'SELECT * FROM ' . $this->db->table('stage_def') . ' WHERE biz_type = ?',
                    [(string)$row['biz_type']]
                ) as $d) {
                    $defMap[(string)$d['stage_key']] = $d;
                }
            } catch (\Throwable $e) {
                $defMap = [];
            }
            foreach ($progress['stages'] as $k => $st) {
                $sd = isset($defMap[(string)$st['stage_key']]) ? $defMap[(string)$st['stage_key']] : [];
                $progress['stages'][$k]['pay_gate']      = (int)($sd['pay_gate'] ?? 0);
                $progress['stages'][$k]['allow_skip']    = (int)($sd['allow_skip'] ?? 0);
                $progress['stages'][$k]['need_material'] = (int)($sd['need_material'] ?? 0);
                $progress['stages'][$k]['status_label'] = isset($stageLabels[(int)$st['status']]) ? $stageLabels[(int)$st['status']] : '未知';
 // 统一为附件元数据（路径 / 会员可见 / 原文件名 / 大小），兼容历史纯路径数组
                $progress['stages'][$k]['attachments_list'] = \qbcms\Core\StageAttachments::normalize($st['attachments']);
 // 处理人：与流转记录同口径（displayNameMap，昵称优先），adminMap 在本方法前面已构建
                $shid = isset($st['handler_id']) ? (int)$st['handler_id'] : 0;
                $progress['stages'][$k]['handler_name'] = $shid > 0
                    ? (isset($adminMap[$shid]) ? $adminMap[$shid] : '管理员#' . $shid . '（已删除）')
                    : '';
                $progress['stages'][$k]['finish_text'] = !empty($st['finish_time'])
                    ? date('Y-m-d H:i', (int)$st['finish_time'])
                    : '';
            }
            $current = $stageService->currentStage($id);
            $row['stages'] = $progress['stages'];
            $row['stage_progress'] = [
                'total'   => $progress['total'],
                'done'    => $progress['done'],
                'percent' => $progress['percent'],
                'current' => $current ? (string)$current['name'] : '',
            ];
        } catch (\Throwable $e) {
            $row['stages'] = [];
        }

 // 一处办理面板上下文：动作地址、接手人、审核落库栏目；不注入任何敏感字段
        $row['urls'] = [
            'stage_handle' => admin_url('Business', 'stageHandle'),
            'processing'   => admin_url('Business', 'processing', ['id' => $id]),
            'approve'      => admin_url('Business', 'approve', ['id' => $id]),
            'reject'       => admin_url('Business', 'reject', ['id' => $id]),
            'assign'       => admin_url('Business', 'assign', ['id' => $id]),
            'trade'        => admin_url('BusinessTrade'),
        ];
        $row['admins'] = [];
        foreach ($adminMap as $aid => $aname) {
            $row['admins'][] = ['id' => (int)$aid, 'display_name' => (string)$aname];
        }
        $row['cat_model']    = '';
        $row['cat_selected'] = 0;
        $row['cat_options']  = [];
        try {
            $auditDef = \qbcms\Core\BizRegistry::get((string)$row['biz_type']);
            $auditModel = isset($row['model']) && (string)$row['model'] !== ''
                ? (string)$row['model'] : ($auditDef ? (string)$auditDef['model'] : '');
            $willWrite = $auditDef ? \qbcms\Core\BizRegistry::writesContent($auditDef) : ($auditModel !== '');
            if ($willWrite && $auditModel !== '' && $this->modelHasCategoryColumn($auditModel)) {
                $row['cat_model']   = $auditModel;
                $row['cat_options'] = $this->categoriesOfModel($auditModel);
                foreach ((array)$row['payload_items'] as $pi) {
                    if (isset($pi['name']) && (string)$pi['name'] === 'category_id') {
                        $row['cat_selected'] = (int)(isset($pi['value']) ? $pi['value'] : 0);
                        break;
                    }
                }
                if ($row['cat_selected'] <= 0 && $auditDef && isset($auditDef['default_category'])) {
                    $row['cat_selected'] = (int)$auditDef['default_category'];
                }
            }
        } catch (\Throwable $e) {
 // 栏目选项失败不影响详情展示
        }

        $this->json(['success' => true, 'item' => $row], 200);
    }

 /**
 * 阶段操作（多环节办理）：完成 / 退回 / 跳过 / 终止 / 恢复
 *
 * 退回与终止必须填写意见；退回不改变业务主状态，终止会把业务置为「已拒绝」。
 */
    public function stage()
    {
        $this->requirePerm();
        $this->writeGuard();

        $id      = (int)input('id', 0, 'post');
        $key     = trim((string)input('stage_key', '', 'post'));
        $action  = trim((string)input('action', '', 'post'));
        $note    = trim((string)input('note', '', 'post'));

        if ($id <= 0 || $key === '') {
            redirect(admin_url('Business', 'index', ['error' => '参数不完整']));
        }
        $svc = new \qbcms\Core\StageService();
        $svc->ensureForBusiness((array)(new \model\BusinessModel())->findById($id));
        $res = $this->runStageAction($svc, $id, $key, $action, $note);

        header('Location: ' . admin_url('Business', 'index', ['stage_msg' => $this->stageMsgOf($res)]));
        exit;
    }

 /**
 * 一处办理面板：附件 + 办理结果 + 办理意见 + 接手人，一次提交。
 *
 * 顺序：先落附件（complete 不会抹掉已上传回执），再执行环节动作，最后按需指派接手人。
 * 收款门槛与材料要求的判定仍在 StageService / 环节定义里，本端点只负责聚合与中文提示。
 */
    public function stageHandle()
    {
        $this->requirePerm();
        $this->writeGuard();

        $id          = (int)input('id', 0, 'post');
        $key         = trim((string)input('stage_key', '', 'post'));
        $action      = trim((string)input('action', '', 'post'));
        $note        = trim((string)input('note', '', 'post'));
        $nextHandler = (int)input('handler_id', -1, 'post'); // -1 = 不改动指派
        if ($id <= 0 || $key === '') {
            redirect(admin_url('Business', 'index', ['stage_msg' => '参数不完整']));
        }
        $biz = (new \model\BusinessModel())->findById($id);
        if (!$biz) {
            redirect(admin_url('Business', 'index', ['stage_msg' => '业务记录不存在']));
        }
        $svc = new \qbcms\Core\StageService();
        $svc->ensureForBusiness((array)$biz);
        $stage = $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND stage_key = ? LIMIT 1',
            [$id, $key]
        );
        if (!$stage) {
            redirect(admin_url('Business', 'index', ['stage_msg' => '办理环节不存在']));
        }
        $def = null;
        try {
            $def = $this->db->fetch(
                'SELECT * FROM ' . $this->db->table('stage_def') . ' WHERE biz_type = ? AND stage_key = ? LIMIT 1',
                [(string)$biz['biz_type'], $key]
            );
        } catch (\Throwable $e) {
            $def = null;
        }

 // 1) 附件：有文件就先落盘，失败不带病继续办理
        if (!empty($_FILES['file']) && (int)($_FILES['file']['error'] ?? 4) === 0) {
            $up = $this->handleStageUpload($id, $key, $stage);
            if (empty($up['ok'])) {
                redirect(admin_url('Business', 'index', ['stage_msg' => $this->stageMsgOf(['ok' => false, 'reason' => (string)$up['reason']])]));
            }
        }

 // 2) 材料要求：need_material=1 时，本次上传或历史回执至少有一份
        if ($action === 'complete' && $def && (int)($def['need_material'] ?? 0) === 1) {
            $fresh = $this->db->fetch(
                'SELECT attachments FROM ' . $this->db->table('business_stage') . ' WHERE id = ? LIMIT 1',
                [(int)$stage['id']]
            );
            $atts = \qbcms\Core\StageAttachments::normalize($fresh ? (string)$fresh['attachments'] : '');
            if (!$atts) {
                redirect(admin_url('Business', 'index', ['stage_msg' => $this->stageMsgOf(['ok' => false, 'reason' => 'material_required'])]));
            }
        }

 // 3) 环节动作（与 stage 同一执行体，收款门槛在其中生效）
        $res = $this->runStageAction($svc, $id, $key, $action, $note);

 // 4) 接手人：只有动作成功才改指派，避免失败提交仍换人
        if (!empty($res['ok']) && $nextHandler >= 0) {
            try {
                $this->db->update('business', ['handler_id' => $nextHandler, 'update_time' => time()], 'id = ?', [$id]);
            } catch (\Throwable $e) {
            }
        }

        header('Location: ' . admin_url('Business', 'index', ['stage_msg' => $this->stageMsgOf($res)]));
        exit;
    }

 /**
 * 阶段回执附件上传（尽调报告 / 审批结果 / 合同 / 函件等）
 *
 * 存到 uploads/business/stage/{业务ID}/，路径追加到 business_stage.attachments，
 * 会员端在对应环节可直接下载。
 */
    public function stageUpload()
    {
        $this->requirePerm();
        $this->writeGuard();

        $id  = (int)input('id', 0, 'post');
        $key = trim((string)input('stage_key', '', 'post'));
        if ($id <= 0 || $key === '' || empty($_FILES['file'])) {
            redirect(admin_url('Business', 'index', ['stage_msg' => 'upload_params']));
        }
        $svc = new \qbcms\Core\StageService();
        $svc->ensureForBusiness((array)(new \model\BusinessModel())->findById($id));
        $stage = $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND stage_key = ? LIMIT 1',
            [$id, $key]
        );
        if (!$stage) {
            redirect(admin_url('Business', 'index', ['stage_msg' => '办理环节不存在']));
        }
        $res = $this->handleStageUpload($id, $key, $stage);
        header('Location: ' . admin_url('Business', 'index', ['stage_msg' => $this->stageMsgOf($res)]));
        exit;
    }

 /**
 * 环节附件落盘（stageUpload 与 stageHandle 共用，返回值代替重定向）
 *
 * 存到 uploads/business/stage/{业务ID}/，路径追加到 business_stage.attachments，
 * 会员端在对应环节可直接下载；M-02 的扩展名白名单、MIME 验真与随机文件名保持不变。
 *
 * @return array ['ok'=>bool,'reason'=>string,'path'=>string]
 */
    private function handleStageUpload($id, $key, array $stage)
    {
        $file  = $_FILES['file'];
        $error = (int)(isset($file['error']) ? $file['error'] : 4);
        if ($error !== 0) {
            return ['ok' => false, 'reason' => 'upload_failed'];
        }
        $ext   = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        $allow = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'rar'];
        if (!in_array($ext, $allow, true) || (int)$file['size'] > 20 * 1024 * 1024) {
            return ['ok' => false, 'reason' => 'upload_type'];
        }

 // 扩展名白名单之外再做 MIME 验真，防止改扩展名上传；Office/压缩包允许 octet-stream 兜底
        $mimeMap = [
            'pdf'  => ['application/pdf'],
            'jpg'  => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
            'doc'  => ['application/msword', 'application/CDFV2', 'application/octet-stream'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
            'xls'  => ['application/vnd.ms-excel', 'application/CDFV2', 'application/octet-stream'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
            'zip'  => ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
            'rar'  => ['application/vnd.rar', 'application/x-rar-compressed', 'application/octet-stream'],
        ];
        if (class_exists('finfo')) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = (string)$finfo->file((string)$file['tmp_name']);
            if (!isset($mimeMap[$ext]) || !in_array($detected, $mimeMap[$ext], true)) {
                return ['ok' => false, 'reason' => 'upload_type'];
            }
        }

        $dir = UPLOAD_PATH . '/business/stage/' . $id;
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
 // 文件名用随机串（原 mt_rand 仅 9000 种），阶段键先白名单化防路径穿越
        $safeKey = preg_replace('/[^A-Za-z0-9_\-]/', '_', $key);
        try {
            $rand = bin2hex(random_bytes(8));
        } catch (\Throwable $e) {
            $rand = uniqid('', true);
        }
        $name = $safeKey . '-' . date('YmdHis') . '-' . $rand . '.' . $ext;
        if (!@move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $name)) {
            return ['ok' => false, 'reason' => 'upload_move'];
        }
        $path = '/uploads/business/stage/' . $id . '/' . $name;

 // 会员可见性：默认「仅内部」；勾选后会员中心才显示并可下载
        $memberVisible = ((int)input('member_visible', 0, 'post') === 1)
            ? \qbcms\Core\StageAttachments::VISIBLE_MEMBER
            : \qbcms\Core\StageAttachments::VISIBLE_INTERNAL;

 // 存元数据（路径 + 可见性 + 原始文件名 + 大小 + 上传者），历史字符串数组由 StageAttachments 归一化
        $encoded = \qbcms\Core\StageAttachments::add(
            $stage['attachments'],
            $path,
            $memberVisible,
            (string)$file['name'],
            (int)$file['size'],
            0,
            $this->adminId()
        );
        $this->db->update('business_stage', [
            'attachments' => $encoded,
            'update_time' => time(),
        ], 'id = ?', [(int)$stage['id']]);
        return ['ok' => true, 'reason' => 'upload_ok', 'path' => $path];
    }

 /** 环节动作执行体：stage 与 stageHandle 共用，避免两处口径分叉 */
    private function runStageAction(\qbcms\Core\StageService $svc, $id, $key, $action, $note)
    {
        switch ($action) {
            case 'complete':
                return $svc->complete($id, $key, $this->adminId(), $note);
            case 'rollback':
                return $svc->rollback($id, $key, $this->adminId(), $note);
            case 'skip':
                return $svc->skip($id, $key, $this->adminId(), $note);
            case 'terminate':
                return $svc->terminate($id, $key, $this->adminId(), $note);
            case 'resume':
                return $svc->resume($id, $key, $this->adminId(), $note);
            default:
                return ['ok' => false, 'reason' => 'unknown_action'];
        }
    }

 /** 环节结果 → 管理员可读提示（底层 reason 保留英文机读码供日志排查） */
    private function stageMsgOf(array $res)
    {
        if (!empty($res['ok'])) {
            return 'ok';
        }
        $map = [
            'payment_required'     => '请先到「交易记录」确认线下收款，或等待在线支付结果汇入，再完成涉及收款的环节',
            'payment_gate_no_skip' => '涉及收款的环节不允许跳过，请先确认收款',
            'skip_not_allowed'     => '该环节在环节定义中不允许跳过',
            'material_required'    => '该环节要求上传材料 / 回执后才能完成',
            'stage_not_found'      => '办理环节不存在',
            'stage_not_active'     => '该环节当前不在办理中状态',
            'stage_not_returned'   => '该环节不是已退回状态',
            'note_required'        => '该操作必须填写办理意见',
            'unknown_action'       => '未知的办理动作',
            'upload_params'        => '上传参数不完整',
            'upload_failed'        => '文件上传失败',
            'upload_type'          => '文件类型或大小不符合要求',
            'upload_move'          => '文件保存失败',
            'upload_ok'            => '上传成功',
        ];
        $reason = (string)($res['reason'] ?? 'failed');
        return isset($map[$reason]) ? $map[$reason] : $reason;
    }

 /**
 * 写操作守卫：仅 POST + 已登录（CSRF 由基类 csrf_guard 处理）
 */
    private function writeGuard()
    {
        if (PHP_SAPI !== 'cli' && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('Business'));
        }
    }

 /**
 * 当前管理员 ID
 */
    private function adminId()
    {
        $admin = $this->getAdmin();
        return is_array($admin) && isset($admin['id']) ? (int)$admin['id'] : 0;
    }

 /**
 * 审核失败原因 → 管理员可读文案
 *
 * 底层 reason 保留英文机读码（便于日志与排查），这里只负责页面展示。
 */
    private function auditReasonText($reason)
    {
        $reason = trim((string)$reason);
        $map = [
            'not_found'              => '记录不存在或已被删除',
            'same_status'            => '该业务已是目标状态，无需重复办理',
            'invalid_transition'     => '当前状态不允许该操作（可能已办结或已撤回）',
            'concurrent_changed'     => '该记录刚被其他管理员处理，请刷新后重试',
            'audit_busy'             => '该业务正在被其他管理员审核，请稍后刷新重试',
            'model_write_exception'  => '写入内容模型时发生异常，业务未办结，可查看流转记录后重试',
            'no_writable_field'      => '当前业务没有可写入内容模型的字段，业务未办结',
            'dynamic_model_missing'  => '内容模型组件不可用，业务未办结',
            'model_not_found'        => '业务指向的内容模型不存在，业务未办结',
            'insert_failed'          => '写入内容失败，业务未办结',
            'need_category'          => '该业务审核通过会写入内容，请先选择落库栏目再点通过',
            'invalid_category'       => '所选栏目不存在或不属于该内容模型，请重新选择栏目',
            'not_cancelable'         => '当前状态不可撤回',
            'not_resubmitable'       => '当前状态不可重新提交',
        ];
        if (isset($map[$reason])) {
            return $map[$reason];
        }
 // 带细节的机读码：model_write_failed:xxx / transition_failed:xxx
        if (strpos($reason, 'model_write_failed:') === 0) {
            $sub = substr($reason, strlen('model_write_failed:'));
            return '写入内容模型失败（' . (isset($map[$sub]) ? $map[$sub] : $sub) . '），业务未办结';
        }
        if (strpos($reason, 'transition_failed:') === 0) {
            $sub = substr($reason, strlen('transition_failed:'));
            return '状态更新失败（' . (isset($map[$sub]) ? $map[$sub] : $sub) . '），业务未办结';
        }
        return $reason !== '' ? $reason : '未知错误';
    }
}