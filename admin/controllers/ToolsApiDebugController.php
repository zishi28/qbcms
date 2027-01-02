<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * API 调试台
 * 按网关规范在服务端生成签名材料，可选实发请求并并排展示结果。
 * 签名算法与 app/Core/Api/ApiGateway::stringToSign() 保持一致。
 */
class ToolsApiDebugController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 调试台首页（GET 展示表单；POST 执行调试）
     */
    public function index()
    {
        if (!$this->hasPermission('tools_api_debug')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $apps = $this->loadApps();
        $endpoints = $this->endpoints();
        $result = null;
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            $result = $this->handle($apps);
        }

        $this->adminDisplay('tools_api_debug_index', [
            'admin'     => $this->getAdmin(),
            'apps'      => $apps,
            'endpoints' => $endpoints,
            'result'    => $result,
            'publicApi' => site_config('api_public_read_enabled', '0') === '1',
            'baseUrl'   => rtrim((string)base_url(), '/'),
        ]);
    }

    // ================================================================
    // 数据准备
    // ================================================================

    private function loadApps()
    {
        $out = [];
        try {
            $model = $this->model('ApiApp');
            $rows = (array)$model->getAll();
            foreach ($rows as $row) {
                $out[] = [
                    'id'      => (int)($row['id'] ?? 0),
                    'name'    => (string)($row['name'] ?? ''),
                    'app_key' => (string)($row['app_key'] ?? ''),
                    'status'  => (int)($row['status'] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        return $out;
    }

    private function endpoints()
    {
        return [
            ['公开读', 'GET', '/api/v1/public/ping', '连通性自检，返回 {"pong":true}'],
            ['公开读', 'GET', '/api/v1/public/content/article', '文章列表，支持 ?page=1&page_size=10&category_id='],
            ['公开读', 'GET', '/api/v1/public/content/article/{ident}', '文章详情，ident 可为 ID 或别名'],
            ['公开读', 'GET', '/api/v1/public/content/{model}', '自定义模型内容列表，模型标识填在 {model}'],
            ['公开读', 'GET', '/api/v1/public/categories', '栏目列表'],
            ['公开读', 'GET', '/api/v1/public/categories/{ident}', '栏目详情'],
            ['公开读', 'GET', '/api/v1/public/tags', '标签列表'],
            ['公开读', 'GET', '/api/v1/public/topics', '专题列表'],
            ['公开读', 'GET', '/api/v1/public/pages', '单页列表'],
            ['公开读', 'GET', '/api/v1/public/pages/{ident}', '单页详情'],
            ['会员登录', 'POST', '/api/v1/auth/member/login', '登录换会员 Token，body 传用户名与密码'],
            ['会员登录', 'POST', '/api/v1/auth/member/logout', '注销当前会员 Token'],
            ['会员登录', 'POST', '/api/v1/auth/wechat/login/{channel}', '微信渠道登录回调'],
            ['会员读', 'GET', '/api/v1/me', '当前会员信息，需 Bearer Token'],
            ['会员读', 'GET', '/api/v1/me/access', '当前会员权限，需 Bearer Token'],
            ['写入', 'POST', '/api/v1/guestbook', '提交留言，需签名 + guestbook.write scope'],
            ['写入', 'POST', '/api/v1/forms/{formKey}/submissions', '业务表单提交，需签名 + business.write scope'],
        ];
    }

    // ================================================================
    // 执行调试
    // ================================================================

    private function handle(array $apps)
    {
        $method = strtoupper(trim((string)input('method', 'GET', 'post')));
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $method = 'GET';
        }
        $path = trim((string)input('path', '/api/v1/public/ping', 'post'));
        $query = trim((string)input('query', '', 'post'));
        $body = (string)input('body', '', 'post');
        $appId = (int)input('app_id', 0, 'post');
        $withSign = (string)input('with_sign', '0', 'post') === '1';
        $withKey = (string)input('with_key', '0', 'post') === '1';
        $token = trim((string)input('token', '', 'post'));
        $idem = trim((string)input('idempotency', '', 'post'));
        $doSend = (string)input('send', '0', 'post') === '1';

        if ($path === '') {
            $path = '/api/v1/public/ping';
        }
        if ($path[0] !== '/') {
            $path = '/' . $path;
        }
        if (stripos($path, '/api/v1') !== 0) {
            $path = '/api/v1' . $path;
        }
        if ($query !== '' && $query[0] === '?') {
            $query = substr($query, 1);
        }

        $appKey = '';
        $appSecret = '';
        $appName = '';
        if ($appId > 0) {
            try {
                $model = $this->model('ApiApp');
                $row = $model->findById($appId);
                if ($row) {
                    $row = $model->decryptApp((array)$row);
                    $appKey = (string)($row['app_key'] ?? '');
                    $appSecret = (string)($row['app_secret'] ?? '');
                    $appName = (string)($row['name'] ?? '');
                }
            } catch (\Throwable $e) {
                $appKey = '';
                $appSecret = '';
            }
        }
        if ($withSign && ($appKey === '' || $appSecret === '')) {
            $withSign = false;
        }

        $canonical = $this->canonicalQuery($query);
        $bodyHash = $body === '' ? '' : hash('sha256', $body);
        $timestamp = (string)time();
        $nonce = bin2hex(random_bytes(8));

        $stringToSign = '';
        $signature = '';
        if ($withSign) {
            $stringToSign = implode("\n", [$appKey, $timestamp, $method, $path, $canonical, $bodyHash, $nonce]);
            $signature = hash_hmac('sha256', $stringToSign, $appSecret);
        }

        $headers = [];
        if ($body !== '') {
            $headers['Content-Type'] = 'application/json';
        }
        if ($withKey && $appKey !== '') {
            $headers['X-App-Key'] = $appKey;
        }
        if ($withSign) {
            $headers['X-Timestamp'] = $timestamp;
            $headers['X-Nonce'] = $nonce;
            $headers['X-Sign'] = $signature;
            if ($bodyHash !== '') {
                $headers['X-Body-Sha256'] = $bodyHash;
            }
        }
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        if ($idem !== '' && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $headers['Idempotency-Key'] = $idem;
        }
        $headers['Accept'] = 'application/json';

        $url = rtrim((string)base_url(), '/') . $path . ($query !== '' ? '?' . $query : '');

        $result = [
            'method'      => $method,
            'path'        => $path,
            'query'       => $query,
            'body'        => $body,
            'appName'     => $appName,
            'appKey'      => $appKey,
            'appSecret'   => $appSecret,
            'withSign'    => $withSign,
            'withKey'     => $withKey,
            'canonical'   => $canonical,
            'bodyHash'    => $bodyHash,
            'timestamp'   => $timestamp,
            'nonce'       => $nonce,
            'stringToSign' => $stringToSign,
            'signature'   => $signature,
            'headers'     => $headers,
            'url'         => $url,
            'curl'        => $this->curlCommand($method, $url, $headers, $body),
            'response'    => null,
            'sent'        => false,
        ];

        if ($doSend) {
            $result['response'] = $this->sendRequest($method, $url, $headers, $body);
            $result['sent'] = true;
            try {
                Log::record('tools_api_debug', 'send', 0, $method . ' ' . $path, null, $result['response']['error'] === '' ? 'ok' : 'error');
            } catch (\Throwable $e) {
                // 审计失败不影响调试结果
            }
        }

        return $result;
    }

    /**
     * 与网关 canonicalQuery() 同口径：排除 c 与下划线开头键，数组展开为 k[]=v，按 key 再按整串排序
     */
    private function canonicalQuery($queryString)
    {
        if ($queryString === '') {
            return '';
        }
        parse_str($queryString, $parsed);
        $params = [];
        foreach ((array)$parsed as $k => $v) {
            if (!is_string($k)) {
                continue;
            }
            if (in_array($k, ['c', '_token'], true)) {
                continue;
            }
            if ($k !== '' && $k[0] === '_') {
                continue;
            }
            if (is_array($v)) {
                foreach ($v as $item) {
                    $params[] = $k . '[]=' . (string)$item;
                }
                continue;
            }
            $params[] = $k . '=' . (string)$v;
        }
        usort($params, function ($a, $b) {
            $pa = strpos($a, '=');
            $pb = strpos($b, '=');
            $ka = $pa === false ? $a : substr($a, 0, $pa);
            $kb = $pb === false ? $b : substr($b, 0, $pb);
            if ($ka === $kb) {
                return strcmp($a, $b);
            }
            return strcmp($ka, $kb);
        });
        return implode('&', $params);
    }

    /**
     * 实发请求（服务器侧 curl，与外部调用者同一条链路）
     */
    private function sendRequest($method, $url, array $headers, $body)
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'curl 扩展未安装，无法实发请求；可复制下方 curl 命令在本地执行。', 'length' => 0];
        }
        $hdr = [];
        foreach ($headers as $k => $v) {
            $hdr[] = $k . ': ' . $v;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $hdr,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        if ($body !== '' && !in_array($method, ['GET', 'HEAD'], true)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $err = (string)curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        if ($raw === false) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'error' => $err !== '' ? $err : '请求失败', 'length' => 0];
        }
        $rawHeaders = (string)substr($raw, 0, $headerSize);
        $respBody = (string)substr($raw, $headerSize);
        $headerLines = [];
        foreach (preg_split("/\r?\n/", trim($rawHeaders)) as $line) {
            if (strpos($line, ':') !== false) {
                $headerLines[] = trim($line);
            }
        }
        return [
            'status'  => $status,
            'headers' => $headerLines,
            'body'    => $respBody,
            'error'   => '',
            'length'  => strlen($respBody),
        ];
    }

    private function curlCommand($method, $url, array $headers, $body)
    {
        $cmd = 'curl -i -X ' . $method . ' ' . $url;
        foreach ($headers as $k => $v) {
            $cmd .= "\n  -H '" . $k . ': ' . $v . "'";
        }
        if ($body !== '' && !in_array($method, ['GET', 'HEAD'], true)) {
            $cmd .= "\n  --data-raw '" . str_replace("'", "'\\''", $body) . "'";
        }
        return $cmd;
    }
}
