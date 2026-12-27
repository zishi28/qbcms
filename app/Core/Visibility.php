<?php
/**
 * Visibility - 内容可见性规则的统一判定层
 *
 * 背景：栏目「仅会员可读」、文章「仅会员阅读」、模型「会员受限字段」三处各有一套列与判定，
 * 字段级只能表达「是否会员专属」，无法精确到角色；且同一概念在模型 / 栏目 / 文章三处
 * 用不同控件表达，配置难以理解。
 *
 * 本类把三者收敛为同构的「可见性规则（policy）」：
 *   [
 *     'audience'   => 'public' | 'member' | 'role',   // 内容级受众
 *     'roles'      => [3, 7],                        // 仅 audience=role 时有意义；空 = 任意登录会员
 *     'fields'     => ['price' => ['audience' => 'role', 'roles' => [3]], ...],
 *     'lock'       => false,                         // 栏目锁定：子内容不可单独设置受众
 *     'fields_off' => false,                         // 栏目关闭字段级策略（忽略模型声明）
 *     'whole'      => false,                         // 整篇受限（未声明具体字段时的兜底）
 *   ]
 *
 * 判定链：record（单条内容） → category（栏目） → model（模型默认） → public。
 * 字段级：record.fields[f] → category.fields[f] → model.fields[f] → 内容级受众。
 *
 * 兼容契约（本阶段零回归的前提）：
 *   fromLegacyCategory() / fromLegacyArticle() 必须能把旧列（member_read / member_roles /
 *   member_restrict / member_only / options.restricted_fields）翻译成等价 policy，
 *   使 decide() 的输出与改造前 ContentCapabilities 的旧判定逐条一致（由等价性脚本证明）。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class Visibility
{
    /** 受众：游客与会员均可 */
    const AUD_PUBLIC = 'public';

    /** 受众：仅登录会员 */
    const AUD_MEMBER = 'member';

    /** 受众：仅指定会员角色（白名单为空时按任意登录会员处理） */
    const AUD_ROLE = 'role';

    /** 受众：无人可见（B 方案下两层角色名单交集为空时的结果） */
    const AUD_NONE = 'none';

    /** 判定结果：放行 */
    const ALLOW = 'allow';

    /** 判定结果：需要登录 */
    const DENY_LOGIN = 'deny_login';

    /** 判定结果：角色不符 */
    const DENY_ROLE = 'deny_role';

    /** 模型 options 中字段级访问配置的键名（新） */
    const OPTION_FIELD_ACCESS = 'field_access';

    /** 单条内容上的规则列名（categories / articles / 自定义内容表通用） */
    const COLUMN = 'visibility';

    /**
     * 规则默认值
     * @return array
     */
    public static function blank()
    {
        return [
            'audience'   => self::AUD_PUBLIC,
            'roles'      => [],
            'fields'     => [],
            'lock'       => false,
            'fields_off' => false,
            'whole'      => false,
        ];
    }

    /**
     * 归一化受众取值
     * @param mixed $value
     * @return string
     */
    public static function normalizeAudience($value)
    {
        $value = is_string($value) ? strtolower(trim($value)) : $value;
        if ($value === self::AUD_NONE) {
            return self::AUD_NONE;
        }
        $value = strtolower(trim((string)$value));
        if ($value === self::AUD_MEMBER || $value === 'member_only') {
            return self::AUD_MEMBER;
        }
        if ($value === self::AUD_ROLE || $value === 'roles') {
            return self::AUD_ROLE;
        }
        return self::AUD_PUBLIC;
    }

    /**
     * 归一化角色 ID 列表（去重、丢弃非正整数）
     * @param mixed $roles 数组或逗号分隔文本
     * @return int[]
     */
    public static function normalizeRoles($roles)
    {
        if ($roles === null || $roles === '') {
            return [];
        }
        if (is_string($roles)) {
            $roles = explode(',', $roles);
        }
        if (!is_array($roles)) {
            return [];
        }
        $out = [];
        foreach ($roles as $rid) {
            $rid = (int)$rid;
            if ($rid > 0 && !in_array($rid, $out, true)) {
                $out[] = $rid;
            }
        }
        return $out;
    }

    /**
     * 过滤字段名（仅接受合法标识符）
     * @param mixed $name
     * @return string
     */
    public static function normalizeField($name)
    {
        $name = (string)$name;
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) ? $name : '';
    }

    /**
     * 解析一条规则（JSON 文本 / 数组 / 空）
     *
     * 空值与非法 JSON 一律回落 blank()（public），保证脏数据不会把内容整体锁死。
     *
     * @param mixed $raw
     * @return array
     */
    public static function parse($raw)
    {
        $policy = self::blank();
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return $policy;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                return $policy;
            }
            $raw = $decoded;
        }
        if (!is_array($raw)) {
            return $policy;
        }

        $policy['audience']   = self::normalizeAudience(isset($raw['audience']) ? $raw['audience'] : self::AUD_PUBLIC);
        $policy['roles']      = self::normalizeRoles(isset($raw['roles']) ? $raw['roles'] : []);
        $policy['lock']       = !empty($raw['lock']);
        $policy['fields_off'] = !empty($raw['fields_off']);
        $policy['whole']      = !empty($raw['whole']);

        if (isset($raw['fields']) && is_array($raw['fields'])) {
            foreach ($raw['fields'] as $fname => $fdef) {
                $fname = self::normalizeField($fname);
                if ($fname === '') {
                    continue;
                }
                if (is_string($fdef)) {
                    $fdef = ['audience' => $fdef];
                }
                if (!is_array($fdef)) {
                    continue;
                }
                $policy['fields'][$fname] = [
                    'audience' => self::normalizeAudience(isset($fdef['audience']) ? $fdef['audience'] : self::AUD_PUBLIC),
                    'roles'    => self::normalizeRoles(isset($fdef['roles']) ? $fdef['roles'] : []),
                ];
            }
        }

        // 受众为 public 时角色白名单无意义，清掉避免脏配置误导后续比较
        if ($policy['audience'] === self::AUD_PUBLIC) {
            $policy['roles'] = [];
        }
        if ($policy['audience'] !== self::AUD_ROLE) {
            $policy['roles'] = [];
        }

        return $policy;
    }

    /**
     * 规则是否为默认值（public、无字段、无锁定），用于「空即默认」的紧凑存储
     * @param array $policy
     * @return bool
     */
    public static function isBlank(array $policy)
    {
        return $policy['audience'] === self::AUD_PUBLIC
            && $policy['roles'] === []
            && $policy['fields'] === []
            && empty($policy['lock'])
            && empty($policy['fields_off'])
            && empty($policy['whole']);
    }

    /**
     * 编码为紧凑 JSON（默认值返回空串，保持列值可读且不占空间）
     * @param array $policy
     * @return string
     */
    public static function encode(array $policy)
    {
        $policy = self::parse($policy);
        if (self::isBlank($policy)) {
            return '';
        }
        $out = [
            'audience' => $policy['audience'],
        ];
        if ($policy['roles'] !== []) {
            $out['roles'] = array_values($policy['roles']);
        }
        if ($policy['fields'] !== []) {
            $out['fields'] = $policy['fields'];
        }
        if (!empty($policy['lock'])) {
            $out['lock'] = true;
        }
        if (!empty($policy['fields_off'])) {
            $out['fields_off'] = true;
        }
        if (!empty($policy['whole'])) {
            $out['whole'] = true;
        }
        $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '' : $json;
    }

    /**
     * 从数据行读取规则列；列不存在或为空时返回 null（表示「未设置」，交给上层继承）
     * @param array  $row    数据行
     * @param string $column 列名
     * @return array|null
     */
    public static function fromRow(array $row, $column = self::COLUMN)
    {
        if (!array_key_exists($column, $row)) {
            return null;
        }
        $raw = $row[$column];
        if (is_array($raw)) {
            $raw = $raw === [] ? '' : $raw;
        } elseif ($raw === null) {
            $raw = '';
        } else {
            $raw = trim((string)$raw);
        }
        if ($raw === '' || $raw === []) {
            return null;
        }
        return self::parse($raw);
    }

    /**
     * 旧栏目列 → 等价规则
     *
     * 旧语义（必须逐条复现）：
     *   1) member_read=1：整篇受限，人群为 member_roles（空 = 任意登录会员），且文章级设置一律不参与；
     *   2) member_read=0 且 member_restrict=off：不做字段级限制；
     *   3) member_read=0 且 member_restrict=on：字段清单取模型声明，模型未声明则为「整篇受限」；
     *   4) member_read=0 且 member_restrict=inherit：模型声明了受限字段才受限，未声明则公开。
     * 注意旧实现的字段级限制与整篇限制共用同一个栏目人群白名单。
     *
     * @param array $category     栏目数据行
     * @param array $modelOptions 模型 options
     * @return array
     */
    public static function fromLegacyCategory(array $category, array $modelOptions = [])
    {
        $policy = self::blank();
        $roles  = self::normalizeRoles(isset($category['member_roles']) ? $category['member_roles'] : '');
        $read   = !empty($category['member_read']);
        $mode   = isset($category['member_restrict'])
            ? strtolower(trim((string)$category['member_restrict'])) : 'inherit';
        if (!in_array($mode, ['inherit', 'on', 'off'], true)) {
            $mode = 'inherit';
        }
        $declared = self::declaredFields($modelOptions);

        if ($read) {
            $policy['audience'] = $roles === [] ? self::AUD_MEMBER : self::AUD_ROLE;
            $policy['roles']    = $roles;
            $policy['lock']     = true;
            // 不置 whole：旧口径下 member_read=1 且模型声明了字段时只藏这些字段、其余正文照常输出，
            // 这里必须保持等价（「整篇」只在没有可藏字段时由 contentState 推出）。
            return $policy;
        }

        if ($mode === 'off') {
            $policy['fields_off'] = true;
            return $policy;
        }

        if ($mode === 'on' && $declared === []) {
            // 本栏目强制启用，但模型未声明具体字段：按整篇受限处理（沿用旧实现）
            $policy['audience'] = $roles === [] ? self::AUD_MEMBER : self::AUD_ROLE;
            $policy['roles']    = $roles;
            $policy['whole']    = true;
            return $policy;
        }

        if ($declared !== []) {
            // 模型给出显式 field_access（可含角色级）时，尊重模型规则；其余字段沿用栏目旧列的人群口径
            $explicit    = (isset($modelOptions['field_access']) && is_array($modelOptions['field_access']))
                ? $modelOptions['field_access'] : [];
            $audience    = $roles === [] ? self::AUD_MEMBER : self::AUD_ROLE;
            foreach ($declared as $fname) {
                if (isset($explicit[$fname])) {
                    continue;
                }
                $policy['fields'][$fname] = ['audience' => $audience, 'roles' => $roles];
            }
        }
        return $policy;
    }

    /**
     * 旧文章列 → 等价规则（member_only=1 → 仅会员 / 指定角色；否则公开）
     * @param array $article 文章数据行
     * @return array
     */
    public static function fromLegacyArticle(array $article)
    {
        $policy = self::blank();
        if (empty($article['member_only'])) {
            return $policy;
        }
        $roles = self::normalizeRoles(isset($article['member_roles']) ? $article['member_roles'] : '');
        $policy['audience'] = $roles === [] ? self::AUD_MEMBER : self::AUD_ROLE;
        $policy['roles']    = $roles;
        return $policy;
    }

    /**
     * 模型声明的受限字段清单（兼容旧键 restricted_fields 与新键 field_access）
     *
     * @param array $modelOptions
     * @return string[]
     */
    public static function declaredFields(array $modelOptions)
    {
        $out = [];
        if (isset($modelOptions[ContentCapabilities::OPTION_RESTRICTED_FIELDS])
            && is_array($modelOptions[ContentCapabilities::OPTION_RESTRICTED_FIELDS])) {
            foreach ($modelOptions[ContentCapabilities::OPTION_RESTRICTED_FIELDS] as $fname) {
                $fname = self::normalizeField($fname);
                if ($fname !== '' && !in_array($fname, $out, true)) {
                    $out[] = $fname;
                }
            }
        }
        if (isset($modelOptions[self::OPTION_FIELD_ACCESS]) && is_array($modelOptions[self::OPTION_FIELD_ACCESS])) {
            foreach ($modelOptions[self::OPTION_FIELD_ACCESS] as $fname => $fdef) {
                $fname = self::normalizeField($fname);
                if ($fname === '' || in_array($fname, $out, true)) {
                    continue;
                }
                $aud = is_array($fdef) && isset($fdef['audience']) ? $fdef['audience'] : $fdef;
                if (self::normalizeAudience($aud) !== self::AUD_PUBLIC) {
                    $out[] = $fname;
                }
            }
        }
        return $out;
    }

    /**
     * 从模型 options 生成「模型默认规则」（字段级访问 + 默认受众）
     *
     * @param array $modelOptions
     * @return array
     */
    public static function fromModel(array $modelOptions)
    {
        $policy = self::blank();
        // 字段级访问（新键优先）
        if (isset($modelOptions[self::OPTION_FIELD_ACCESS]) && is_array($modelOptions[self::OPTION_FIELD_ACCESS])) {
            foreach ($modelOptions[self::OPTION_FIELD_ACCESS] as $fname => $fdef) {
                $fname = self::normalizeField($fname);
                if ($fname === '') {
                    continue;
                }
                if (is_string($fdef)) {
                    $fdef = ['audience' => $fdef];
                }
                if (!is_array($fdef)) {
                    continue;
                }
                $aud = self::normalizeAudience(isset($fdef['audience']) ? $fdef['audience'] : self::AUD_PUBLIC);
                $policy['fields'][$fname] = [
                    'audience' => $aud,
                    'roles'    => $aud === self::AUD_ROLE ? self::normalizeRoles(isset($fdef['roles']) ? $fdef['roles'] : []) : [],
                ];
            }
        }
        // 旧键：restricted_fields 视为「会员专属字段」（新键未覆盖时生效）
        if (isset($modelOptions[ContentCapabilities::OPTION_RESTRICTED_FIELDS])
            && is_array($modelOptions[ContentCapabilities::OPTION_RESTRICTED_FIELDS])) {
            foreach ($modelOptions[ContentCapabilities::OPTION_RESTRICTED_FIELDS] as $fname) {
                $fname = self::normalizeField($fname);
                if ($fname === '' || isset($policy['fields'][$fname])) {
                    continue;
                }
                $policy['fields'][$fname] = ['audience' => self::AUD_MEMBER, 'roles' => []];
            }
        }
        return $policy;
    }

    /**
     * 从后台表单提交（vis[...]）构建规则
     *
     * 字段级规则只在「收紧」时保留：audience=public 的字段视为跟随内容级，直接丢弃，
     * 避免产生一堆无意义的显式 public 条目。
     *
     * @param mixed $raw $_POST['vis'] 或同构数组
     * @return array
     */
    public static function fromInput($raw)
    {
        $policy = self::blank();
        if (!is_array($raw)) {
            return $policy;
        }
        $policy['audience']   = self::normalizeAudience(isset($raw['audience']) ? $raw['audience'] : self::AUD_PUBLIC);
        $policy['roles']      = self::normalizeRoles(isset($raw['roles']) ? $raw['roles'] : []);
        $policy['lock']       = !empty($raw['lock']);
        $policy['fields_off'] = !empty($raw['fields_off']);
        // 内容级受众一旦非公开，默认「整篇受限」：字段级只是在此之上再收紧若干字段，
        // 这样后台「谁可以看：仅登录会员/仅指定角色」才和前台、预览一致。
        $policy['whole']      = !empty($raw['whole'])
            || $policy['audience'] !== self::AUD_PUBLIC;

        if (isset($raw['fields']) && is_array($raw['fields'])) {
            foreach ($raw['fields'] as $fname => $fdef) {
                $fname = self::normalizeField($fname);
                if ($fname === '' || !is_array($fdef)) {
                    continue;
                }
                $aud = self::normalizeAudience(isset($fdef['audience']) ? $fdef['audience'] : self::AUD_PUBLIC);
                if ($aud === self::AUD_PUBLIC) {
                    continue; // 跟随内容级 = 不单独设置
                }
                $policy['fields'][$fname] = [
                    'audience' => $aud,
                    'roles'    => $aud === self::AUD_ROLE ? self::normalizeRoles(isset($fdef['roles']) ? $fdef['roles'] : []) : [],
                ];
            }
        }

        // 受众为 public 时角色名单无意义
        if ($policy['audience'] !== self::AUD_ROLE) {
            $policy['roles'] = [];
        }
        return $policy;
    }

    /**
     * 规则 → 旧列取值（向后兼容：列表筛选、静态化、第三方模板仍读旧列）
     *
     * @param array $policy
     * @return array{member_read:int,member_roles:string,member_restrict:string,member_only:int}
     */
    public static function toLegacy(array $policy)
    {
        $aud   = self::normalizeAudience(isset($policy['audience']) ? $policy['audience'] : self::AUD_PUBLIC);
        $roles = self::normalizeRoles(isset($policy['roles']) ? $policy['roles'] : []);
        $restricted = $aud !== self::AUD_PUBLIC;
        if (!empty($policy['fields_off'])) {
            $mode = 'off';
        } elseif ($restricted || !empty($policy['fields']) || !empty($policy['whole'])) {
            $mode = 'on';
        } else {
            $mode = 'inherit';
        }
        return [
            'member_read'     => $restricted ? 1 : 0,
            'member_roles'    => $restricted && $roles !== [] ? implode(',', $roles) : '',
            'member_restrict' => $mode,
            'member_only'     => $restricted ? 1 : 0,
        ];
    }

    /**
     * 规则的可读描述（后台摘要 / 预览）
     *
     * @param array $policy
     * @return string
     */
    public static function describe(array $policy)
    {
        $aud = self::normalizeAudience(isset($policy['audience']) ? $policy['audience'] : self::AUD_PUBLIC);
        if ($aud === self::AUD_PUBLIC) {
            $text = '所有人可看';
        } elseif ($aud === self::AUD_MEMBER) {
            $text = '仅登录会员可看';
        } elseif ($aud === self::AUD_NONE) {
            // 两层角色名单无交集时的收紧结果：谁都看不到，不能误报成「仅登录会员」
            $text = '所有人不可见';
        } else {
            $roles = self::normalizeRoles(isset($policy['roles']) ? $policy['roles'] : []);
            $text  = $roles === [] ? '仅登录会员可看' : '仅指定角色（' . implode(',', $roles) . '）可看';
        }
        if (!empty($policy['lock'])) {
            $text .= '；本栏目内容统一管控';
        }
        if (!empty($policy['fields_off'])) {
            $text .= '；不做字段级限制';
        }
        if (!empty($policy['fields'])) {
            $names = array_keys($policy['fields']);
            $text .= '；字段级：' . implode('、', $names);
        }
        return $text;
    }

    /**
     * 受众是否放行指定角色
     *
     * @param string $audience public / member / role
     * @param int[]  $roles    角色白名单（仅 role 时有意义；空 = 任意登录会员）
     * @param int    $roleId   访客角色 ID（0 = 游客）
     * @return string ALLOW / DENY_LOGIN / DENY_ROLE
     */
    public static function checkAudience($audience, $roles, $roleId)
    {
        $audience = self::normalizeAudience($audience);
        $roleId   = (int)$roleId;
        if ($audience === self::AUD_NONE) {
            return self::DENY_ROLE;
        }
        if ($audience === self::AUD_PUBLIC) {
            return self::ALLOW;
        }
        if ($roleId <= 0) {
            return self::DENY_LOGIN;
        }
        if ($audience === self::AUD_MEMBER) {
            return self::ALLOW;
        }
        $roles = self::normalizeRoles($roles);
        if ($roles === []) {
            return self::ALLOW; // 白名单为空按任意登录会员，避免误配置把功能整体禁掉
        }
        return in_array($roleId, $roles, true) ? self::ALLOW : self::DENY_ROLE;
    }

    /**
     * 解析判定链下的「内容级有效规则」
     *
     * @param array $chain ['record'=>?policy, 'category'=>?policy, 'model'=>?policy]
     * @param int   $roleId
     * @return array{policy:array, limited:bool, result:string, locked:bool, fields_off:bool}
     */
    public static function contentPolicy(array $chain, $roleId)
    {
        $record   = isset($chain['record']) ? $chain['record'] : null;
        $category = isset($chain['category']) ? $chain['category'] : null;
        $model    = isset($chain['model']) ? $chain['model'] : null;

        $locked = is_array($category) && !empty($category['lock']);
        if (is_array($record) && !$locked) {
            $policy = $record;
            if (is_array($category)) {
                // 栏目内容级受众是下限：记录只能收紧，不能把栏目范围放宽。
                // lock=false 只表示记录层仍可单独设置，不表示栏目规则失效。
                $tight = self::tighten($category, $record);
                $policy['audience'] = $tight['audience'];
                $policy['roles']    = $tight['roles'];
                // 栏目声明的「整篇受限」必须向下传递：记录层只设了字段规则时，
                // 不能因为记录策略自己的 whole=false 就把栏目整篇限制降级成字段限制。
                if (!empty($category['whole'])) {
                    $policy['whole'] = true;
                }
            }
        } elseif (is_array($category)) {
            $policy = $category;
        } elseif (is_array($model)) {
            $policy = $model;
        } else {
            $policy = self::blank();
        }

        $result = self::checkAudience($policy['audience'], $policy['roles'], $roleId);
        return [
            'policy'    => $policy,
            'limited'   => $result !== self::ALLOW,
            'result'    => $result,
            'locked'    => $locked,
            'fields_off' => is_array($category) ? !empty($category['fields_off']) : false,
        ];
    }

    /**
     * 字段级有效规则：record → category → model → 内容级受众
     *
     * 栏目 fields_off 时忽略模型声明（沿用旧 member_restrict=off 语义）。
     *
     * @param array  $chain ['record','category','model']
     * @param string $field 字段名
     * @return array{audience:string, roles:int[]}
     */
    public static function fieldPolicy(array $chain, $field)
    {
        $field    = self::normalizeField($field);
        $record   = isset($chain['record']) ? $chain['record'] : null;
        $category = isset($chain['category']) ? $chain['category'] : null;
        $model    = isset($chain['model']) ? $chain['model'] : null;

        $content = self::contentPolicy($chain, 0);
        $effective = [
            'audience' => $content['policy']['audience'],
            'roles'    => $content['policy']['roles'],
        ];
        if ($field === '') {
            return $effective;
        }

        // 字段级只能更严：以内容级为底，模型声明是下限，栏目与记录只能在它基础上收紧。
        // 逐层取交集（public ⊃ member ⊃ role），任何一层都无法把字段放宽到模型之外。
        $fieldsOff = is_array($category) && !empty($category['fields_off']);
        if (!$fieldsOff && is_array($model) && isset($model['fields'][$field])) {
            $effective = self::tighten($effective, $model['fields'][$field]);
        }
        if (is_array($category) && isset($category['fields'][$field])) {
            $effective = self::tighten($effective, $category['fields'][$field]);
        }
        if (is_array($record) && isset($record['fields'][$field])) {
            $effective = self::tighten($effective, $record['fields'][$field]);
        }
        return $effective;
    }

    /**
     * 两条字段规则取更严的一条（格：public ⊃ member ⊃ role）
     *
     * role 且名单为空 = 任意登录会员（比指定角色宽）；
     * 两个 role 名单取交集，任一方为空则取另一方（空=不限角色）。
     *
     * @param array $a ['audience'=>..,'roles'=>..]
     * @param array $b
     * @return array
     */
    public static function tighten(array $a, array $b)
    {
        $a = self::normalizeRule($a);
        $b = self::normalizeRule($b);
        if ($a['audience'] === self::AUD_NONE || $b['audience'] === self::AUD_NONE) {
            return ['audience' => self::AUD_NONE, 'roles' => []];
        }
        if ($a['audience'] === self::AUD_ROLE || $b['audience'] === self::AUD_ROLE) {
            $rolesA = $a['audience'] === self::AUD_ROLE ? $a['roles'] : null;
            $rolesB = $b['audience'] === self::AUD_ROLE ? $b['roles'] : null;
            $bothRole = ($a['audience'] === self::AUD_ROLE && $b['audience'] === self::AUD_ROLE);
            if ($bothRole && $rolesA !== [] && $rolesB !== []) {
                $inter = array_values(array_intersect($rolesA, $rolesB));
                if ($inter === []) {
                    // 两个名单无交集：谁都不该看到，不能回落成“任意会员”
                    return ['audience' => self::AUD_NONE, 'roles' => []];
                }
                return ['audience' => self::AUD_ROLE, 'roles' => $inter];
            }
            return [
                'audience' => self::AUD_ROLE,
                'roles'    => self::intersectRoles($rolesA, $rolesB),
            ];
        }
        // member 比 public 严
        return $a['audience'] === self::AUD_MEMBER ? $a : $b;
    }

    /**
     * 规则归一化（非 role 时角色名单无意义，统一清空）
     * @param array $rule
     * @return array
     */
    private static function normalizeRule(array $rule)
    {
        $aud   = self::normalizeAudience(isset($rule['audience']) ? $rule['audience'] : self::AUD_PUBLIC);
        $roles = $aud === self::AUD_ROLE ? self::normalizeRoles(isset($rule['roles']) ? $rule['roles'] : []) : [];
        return ['audience' => $aud, 'roles' => $roles];
    }

    /**
     * 角色名单交集：null 表示该层没有 role 限制（更宽）
     * @param int[]|null $a
     * @param int[]|null $b
     * @return int[]
     */
    private static function intersectRoles($a, $b)
    {
        if ($a === null) { return $b === null ? [] : $b; }
        if ($b === null) { return $a; }
        if ($a === []) { return $b; }
        if ($b === []) { return $a; }
        return array_values(array_intersect($a, $b));
    }

    /**
     * 判定某个字段（$field 为 null 时判定整条内容）对指定访客的结果
     *
     * @param array      $chain
     * @param int        $roleId
     * @param string|null $field
     * @return string ALLOW / DENY_LOGIN / DENY_ROLE
     */
    public static function decide(array $chain, $roleId, $field = null)
    {
        if ($field === null) {
            $state = self::contentPolicy($chain, $roleId);
            return $state['result'];
        }
        $fp = self::fieldPolicy($chain, $field);
        return self::checkAudience($fp['audience'], $fp['roles'], $roleId);
    }

    /**
     * 兼容旧消费点的内容状态输出（limited / fields / whole）
     *
     * fields 语义与旧 restrictedFieldsOf() 一致：受限时返回模型声明的字段清单；
     * 清单为空且受限时为整篇受限（whole）。
     *
     * @param array $chain
     * @param int   $roleId
     * @return array{limited:bool,fields:string[],whole:bool}
     */
    public static function contentState(array $chain, $roleId)
    {
        $state    = self::contentPolicy($chain, $roleId);
        $category = isset($chain['category']) ? $chain['category'] : null;
        $model    = isset($chain['model']) ? $chain['model'] : null;

        // 字段清单口径与旧 restrictedFieldsOf() 一致：栏目关闭字段策略时忽略模型声明
        $fields = [];
        if (!$state['fields_off'] && is_array($model)) {
            $fields = array_keys($model['fields']);
        }
        // 记录 / 栏目层单独收紧过的字段也要纳入受限清单（B 方案下它们只会更严）
        foreach (['category', 'record'] as $layer) {
            if (isset($chain[$layer]) && is_array($chain[$layer]) && !empty($chain[$layer]['fields'])) {
                foreach (array_keys($chain[$layer]['fields']) as $fname) {
                    if (!in_array($fname, $fields, true)) {
                        $fields[] = $fname;
                    }
                }
            }
        }
        if (is_array($category) && !empty($category['fields'])) {
            $fields = array_values(array_unique(array_merge($fields, array_keys($category['fields']))));
        }

        $contentDenied  = $state['result'] !== self::ALLOW;
        $anyFieldDenied = false;
        foreach ($fields as $fname) {
            if (self::decide($chain, $roleId, $fname) !== self::ALLOW) {
                $anyFieldDenied = true;
                break;
            }
        }

        // 与旧实现对齐：只要「正文受限」或「任一字段受限」，即视为 limited
        $limited = $contentDenied || $anyFieldDenied;
        // 「整篇受限」两种来源：
        //   1) 内容级受众被拒，且没有可单独隐藏的字段（旧口径）；
        //   2) 规则显式声明 whole（后台统一控件的「内容级非公开」= 整篇，字段级只是额外收紧）。
        // 旧列翻译出来的规则不带 whole，因此存量站点仍保持「只藏声明字段」的原行为。
        $whole = $contentDenied && ($fields === [] || !empty($state['policy']['whole']));
        return [
            'limited' => $limited,
            'fields'  => $limited ? $fields : [],
            'whole'   => $whole,
        ];
    }
}
