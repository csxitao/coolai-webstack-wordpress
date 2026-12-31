<?php
/**
 * Plugin Name: CoolAI Integration
 * Description: CoolAI 导航系统的WordPress集成插件 - Must-Use Plugin版本 (v2.5.4 安全加固版)
 * Version: 2.5.4
 * Author: CoolAI Team
 * Author URI: https://coolai.top
 * 
 * ========================================
 * 核心特性
 * ========================================
 * 
 * ✅ Must-Use Plugin（自动加载，不可停用）
 * ✅ REST API端点（现代化数据同步）
 * ✅ Favicon永久存储（媒体库管理，永不过期）
 * ✅ 完整的安全机制（Nonce、频率限制、数据验证）
 * ✅ 智能冲突解决（时间戳比较 + 数组合并）
 * ✅ 用户数据隔离（每个用户独立存储）
 * ✅ 详细的调试日志
 * 
 * ========================================
 * API端点
 * ========================================
 * 
 * POST /wp-json/coolai/v1/sync            - 保存数据
 * GET  /wp-json/coolai/v1/sync?key=xxx    - 获取数据
 * GET  /wp-json/coolai/v1/sync/status     - 同步状态
 * GET  /wp-json/coolai/v1/sync/all        - 书签、分类和排序
 * GET  /wp-json/coolai/v1/favicon?domain= - Favicon代理（永久存储）
 * POST /wp-json/coolai/v1/favicon/index - 按域名批量查找已有图标
 * POST /wp-json/coolai/v1/favicon/live - 实时获取图标（仅客户端保存）
 * 
 * ========================================
 * 安装方法
 * ========================================
 * 
 * 1. 将此文件放置到 /wp-content/mu-plugins/ 目录
 * 2. 无需激活，WordPress自动加载
 * 3. 访问 /wp-json/coolai/v1/sync/status 测试
 * 
 */

// 防止直接访问
if (!defined('ABSPATH')) {
    exit;
}

/**
 * CoolAI WordPress 集成类
 */
class CoolAI_WordPress_Integration {
    
    /**
     * 单例实例
     */
    private static $instance = null;
    
    /**
     * API命名空间
     */
    const API_NAMESPACE = 'coolai/v1';
    const SYNC_KEYS = array('bookmarks_websites', 'bookmarks_categories', 'categoryOrder');
    // 隔离旧版含偏好信息的状态缓存。
    const STATUS_CACHE_PREFIX = 'coolai_status_core_';
    
    /**
     * 速率限制配置
     */
    const RATE_LIMIT_REQUESTS = 100;  // 每分钟最大请求数
    const RATE_LIMIT_WINDOW = 60;     // 时间窗口（秒）
    
    /**
     * 数据大小限制（1MB）
     */
    const MAX_DATA_SIZE = 1048576;
    
    /**
     * 获取单例实例
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * 构造函数
     */
    private function __construct() {
        $this->init_hooks();
    }
    
    /**
     * 初始化钩子
     */
    private function init_hooks() {
        // 注册REST API端点
        add_action('rest_api_init', array($this, 'register_rest_routes'));
        
        // 在后台显示调试信息（仅管理员可见）
        add_action('admin_notices', array($this, 'show_admin_notices'));
        
        // 添加调试日志
        $this->log('CoolAI Integration 已加载 v2.5.4 (安全加固版)', 'INFO');
    }
    
    /**
     * 注册REST API路由
     */
    public function register_rest_routes() {
        // 保存数据
        register_rest_route(self::API_NAMESPACE, '/sync', array(
            'methods' => 'POST',
            'callback' => array($this, 'save_data'),
            'permission_callback' => array($this, 'check_permission'),
            'args' => array(
                'key' => array(
                    'required' => true,
                    'type' => 'string',
                    'validate_callback' => array($this, 'validate_key'),
                    'sanitize_callback' => 'sanitize_text_field'
                ),
                'data' => array(
                    'required' => true,
                    'type' => 'object'
                ),
                'timestamp' => array(
                    'required' => false,
                    'type' => 'integer'
                ),
                'base_revision' => array(
                    'required' => false,
                    'type' => 'string'
                )
            )
        ));
        
        // 获取单个数据
        register_rest_route(self::API_NAMESPACE, '/sync', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_data'),
            'permission_callback' => array($this, 'check_permission'),
            'args' => array(
                'key' => array(
                    'required' => true,
                    'type' => 'string',
                    'validate_callback' => array($this, 'validate_key')
                )
            )
        ));
        
        // 获取同步状态
        register_rest_route(self::API_NAMESPACE, '/sync/status', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_sync_status'),
            'permission_callback' => array($this, 'check_permission')
        ));
        
        // 获取所有数据
        register_rest_route(self::API_NAMESPACE, '/sync/all', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_all_data'),
            'permission_callback' => array($this, 'check_permission')
        ));
        
        // Favicon代理端点（无需登录）
        register_rest_route(self::API_NAMESPACE, '/favicon', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_favicon_proxy'),
            'permission_callback' => '__return_true',
            'args' => array(
                'domain' => array(
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field'
                ),
                'refresh' => array(
                    'required' => false,
                    'type' => 'boolean',
                    'default' => false
                )
            )
        ));
        
        // 使用独立路径，避免与站点的旧版 favicon 和 warmup 接口重名。
        register_rest_route(self::API_NAMESPACE, '/favicon/index', array(
            'methods' => 'POST',
            'callback' => array($this, 'get_favicon_index'),
            'permission_callback' => '__return_true',
            'args' => array(
                'domains' => array(
                    'required' => true, 'type' => 'array', 'minItems' => 1, 'maxItems' => 100,
                    'items' => array('type' => 'string', 'maxLength' => 253)
                )
            )
        ));

        register_rest_route(self::API_NAMESPACE, '/favicon/live', array(
            'methods' => 'POST',
            'callback' => array($this, 'get_live_favicon'),
            'permission_callback' => '__return_true',
            'args' => array(
                'domain' => array('required' => true, 'type' => 'string')
            )
        ));

        // 获取网页元数据（标题、描述）- 用于添加网站时自动获取信息
        register_rest_route(self::API_NAMESPACE, '/fetch-meta', array(
            'methods' => 'GET',
            'callback' => array($this, 'fetch_page_meta'),
            'permission_callback' => array($this, 'check_permission'),
            'args' => array(
                'url' => array(
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'esc_url_raw'
                )
            )
        ));
        
        $this->log('REST API路由已注册', 'DEBUG');
    }
    
    /**
     * 速率限制检查
     */
    private function check_rate_limit($user_id) {
        $now = time();
        $key = 'coolai_rate_limit_' . $user_id . '_' . intdiv($now, self::RATE_LIMIT_WINDOW);
        $remaining = self::RATE_LIMIT_WINDOW - ($now % self::RATE_LIMIT_WINDOW);
        $limit = max(10, min(1000, (int) get_option('coolai_rate_limit', self::RATE_LIMIT_REQUESTS)));
        $count = get_transient($key) ?: 0;
        
        if ($count >= $limit) {
            $this->log("速率限制触发：用户={$user_id}, 请求数={$count}", 'WARNING');
            return new WP_Error(
                'coolai_rate_limit',
                '请求过于频繁，请稍后再试',
                array('status' => 429, 'retry_after' => $remaining)
            );
        }
        
        set_transient($key, $count + 1, $remaining);
        return true;
    }
    
    /**
     * 权限检查（已修复：强制登录验证）
     */
    public function check_permission($request) {
        // REST API请求中的用户验证
        $user_id = get_current_user_id();
        
        // 安全加固：未登录用户必须先登录才能访问数据API
        if ($user_id === 0) {
            $this->log('权限检查失败：用户未登录', 'WARNING');
            return new WP_Error(
                'coolai_not_logged_in',
                '请先登录后再访问此功能',
                array('status' => 401)
            );
        }
        
        if (strpos($request->get_route(), '/' . self::API_NAMESPACE . '/sync') === 0
            && !get_option('coolai_enable_api', true)) {
            return new WP_Error('coolai_sync_disabled', '管理员已关闭云同步', array('status' => 403));
        }

        // 频率限制检查
        $rate_check = $this->check_rate_limit($user_id);
        if (is_wp_error($rate_check)) {
            $this->log("频率限制：用户 {$user_id} 请求过于频繁", 'WARNING');
            return $rate_check;
        }
        
        return true;
    }
    
    /**
     * 验证数据键名
     */
    public function validate_key($key, $request, $param) {
        if (!in_array($key, self::SYNC_KEYS, true)) {
            return new WP_Error('coolai_invalid_key', '只允许同步书签、分类和排序', array('status' => 400));
        }
        return true;
    }

    /**
     * 保存数据
     */
    public function save_data($request) {
        $user_id = get_current_user_id();
        
        $key = $request->get_param('key');
        $valid = $this->validate_key($key, $request, 'key');
        if (is_wp_error($valid)) return $valid;
        $data = $request->get_param('data');
        if (!is_array($data)) {
            return new WP_Error('coolai_invalid_data', '数据格式错误', array('status' => 400));
        }

        // 数据大小限制
        $json_data = wp_json_encode($data);
        if ($json_data === false) {
            return new WP_Error('coolai_invalid_data', '无法编码同步数据', array('status' => 400));
        }
        if (strlen($json_data) > self::MAX_DATA_SIZE) {
            return new WP_Error(
                'coolai_data_too_large',
                '数据过大（最大1MB）',
                array('status' => 413)
            );
        }
        
        $meta_key = 'coolai_' . $key;
        $old_data = get_user_meta($user_id, $meta_key, true);
        $base = $request->get_param('base_revision');
        if ($base !== null && $base !== $this->data_revision($old_data)) {
            return new WP_Error('coolai_conflict', '云端已更新，请选择同步方式', array('status' => 409));
        }

        $save_data = array(
            'data' => $data,
            'timestamp' => time(),
            'client_timestamp' => intval($request->get_param('timestamp')),
            'revision' => wp_generate_uuid4(),
            'version' => '2.5.4',
            'user_id' => $user_id
        );
        // 用原值作为更新条件，防止并发写入覆盖其他设备的新数据。
        $result = $old_data
            ? update_user_meta($user_id, $meta_key, wp_slash($save_data), $old_data)
            : add_user_meta($user_id, $meta_key, wp_slash($save_data), true);
        if ($result === false) {
            if (get_user_meta($user_id, $meta_key, true) !== $old_data) {
                return new WP_Error('coolai_conflict', '云端已更新，请选择同步方式', array('status' => 409));
            }
            global $wpdb;
            $db_error = $wpdb->last_error;
            $this->log("保存失败：用户={$user_id}, 键={$key}, 错误={$db_error}", 'ERROR');
            
            // 生产环境隐藏详细错误，开发环境显示
            $error_message = '数据保存失败，请稍后重试';
            if (defined('WP_DEBUG') && WP_DEBUG && $db_error) {
                $error_message .= '：' . $db_error;
            }
            
            return new WP_Error(
                'coolai_save_failed',
                $error_message,
                array('status' => 500, 'user_id' => $user_id, 'key' => $key)
            );
        }
        
        $this->log("保存成功：用户={$user_id}, 键={$key}, 大小=" . strlen($json_data), 'INFO');
        
        wp_cache_delete(self::STATUS_CACHE_PREFIX . $user_id, 'coolai_status');
        // 记录同步统计
        $this->record_sync_stat($user_id, $key);
        
        // 返回成功响应
        return array(
            'success' => true,
            'key' => $key,
            'timestamp' => $save_data['timestamp'],
            'revision' => $save_data['revision'],
            'merged' => false,
            'size' => strlen($json_data)
        );
    }
    
    private function data_revision($record) {
        if (!$record) {
            return '';
        }
        // 旧版记录也要能检测到变化。
        return $record['revision'] ?? 'legacy-' . hash('sha256', serialize($record));
    }

    /**
     * 记录同步统计
     */
    private function record_sync_stat($user_id, $key) {
        $today = date('Y-m-d');
        $week = date('Y') . '-W' . date('W');
        
        // 今日统计
        $today_key = 'coolai_sync_today_' . $today;
        $today_count = get_transient($today_key) ?: 0;
        set_transient($today_key, $today_count + 1, DAY_IN_SECONDS);
        
        // 本周统计
        $week_key = 'coolai_sync_week_' . $week;
        $week_count = get_transient($week_key) ?: 0;
        set_transient($week_key, $week_count + 1, WEEK_IN_SECONDS);
        
        // 用户维度统计（可选）
        $user_today_key = 'coolai_sync_user_' . $user_id . '_' . $today;
        $user_today_count = get_transient($user_today_key) ?: 0;
        set_transient($user_today_key, $user_today_count + 1, DAY_IN_SECONDS);
        
        $this->log("同步统计已记录：用户={$user_id}, 键={$key}, 今日={$today_count}, 本周={$week_count}");
    }
    
    /**
     * 获取数据
     */
    public function get_data($request) {
        $user_id = get_current_user_id();
        $key = $request->get_param('key');
        $valid = $this->validate_key($key, $request, 'key');
        if (is_wp_error($valid)) return $valid;
        
        $this->log("获取数据请求：用户={$user_id}, 键={$key}");
        
        // 从WordPress用户元数据获取
        $meta_key = 'coolai_' . $key;
        $data = get_user_meta($user_id, $meta_key, true);
        
        if (empty($data)) {
            $this->log("数据不存在：用户={$user_id}, 键={$key}");
            return array(
                'success' => true,
                'key' => $key,
                'data' => null,
                'revision' => '',
                'timestamp' => 0
            );
        }
        
        if (!isset($data['data']) || !is_array($data['data'])) {
            return new WP_Error('coolai_invalid_data', '云端数据格式错误', array('status' => 500));
        }
        $this->log("获取成功：用户={$user_id}, 键={$key}");
        
        return array(
            'success' => true,
            'key' => $key,
            'data' => $data['data'],
            'timestamp' => $data['timestamp'] ?? 0,
            'revision' => $this->data_revision($data),
            'version' => $data['version'] ?? ''
        );
    }
    
    /**
     * 获取同步状态
     */
    public function get_sync_status($request) {
        $user_id = get_current_user_id();
        
        $this->log("获取状态请求：用户={$user_id}");
        
        // 检查缓存
        $cache_key = self::STATUS_CACHE_PREFIX . $user_id;
        $cached = wp_cache_get($cache_key, 'coolai_status');
        if ($cached !== false) {
            return $cached;
        }
        
        $status = array();
        foreach (self::SYNC_KEYS as $key) {
            $data = get_user_meta($user_id, 'coolai_' . $key, true);
            if (!is_array($data) || !isset($data['data'])) {
                continue;
            }
            $status[$key] = array(
                'timestamp' => isset($data['timestamp']) ? intval($data['timestamp']) : 0,
                'version' => isset($data['version']) ? sanitize_text_field($data['version']) : 'unknown',
                'size' => strlen(json_encode($data))
            );
        }
        
        $result = array(
            'success' => true,
            'user_id' => $user_id,
            'status' => $status,
            'server_time' => current_time('mysql')
        );
        
        // 缓存5分钟
        wp_cache_set($cache_key, $result, 'coolai_status', 5 * MINUTE_IN_SECONDS);
        
        return $result;
    }
    
    /**
     * 获取所有数据
     */
    public function get_all_data($request) {
        $user_id = get_current_user_id();
        
        $this->log("获取所有数据请求：用户={$user_id}");
        
        // 明确按键读取，保留以前的云端设置记录，但不再下发给客户端。
        $all_data = array();
        foreach (self::SYNC_KEYS as $key) {
            $data = get_user_meta($user_id, 'coolai_' . $key, true);
            if (is_array($data) && isset($data['data'])) {
                $all_data[$key] = array(
                    'data' => $data['data'],
                    'timestamp' => isset($data['timestamp']) ? intval($data['timestamp']) : 0,
                    'version' => isset($data['version']) ? sanitize_text_field($data['version']) : 'unknown'
                );
            }
        }
        
        return array(
            'success' => true,
            'user_id' => $user_id,
            'data' => $all_data,
            'count' => count($all_data)
        );
    }
    
    /**
     * 智能合并数组数据（书签、文件夹）
     */
    private function merge_array_data($server_data, $client_data) {
        // 如果不是数组，直接返回客户端数据
        if (!is_array($server_data) || !is_array($client_data)) {
            return $client_data;
        }
        
        // 合并数组，保留客户端修改
        $merged = $server_data;
        
        foreach ($client_data as $key => $value) {
            if (is_array($value) && isset($merged[$key]) && is_array($merged[$key])) {
                // 递归合并
                $merged[$key] = $this->merge_array_data($merged[$key], $value);
            } else {
                // 直接覆盖
                $merged[$key] = $value;
            }
        }
        
        return $merged;
    }
    
    /**
     * 增强型 Favicon 代理：本地化存储版
     * 逻辑：检查本地 -> (无) -> 抓取并保存 -> 返回本地 URL
     */
    public function get_favicon_proxy($request) {
        $domain = $request->get_param('domain');
        $refresh = $request->get_param('refresh');
        if ($refresh && !current_user_can('manage_options')) {
            return new WP_Error('coolai_forbidden', '仅管理员可刷新共享图标', array('status' => rest_authorization_required_code()));
        }
        
        // 清理域名
        $domain = preg_replace('/^https?:\/\//', '', $domain);
        $domain = preg_replace('/\/.*$/', '', $domain);
        $domain = strtolower(trim($domain));
        
        if (empty($domain) || strlen($domain) > 253 ||
            !preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)*$/i', $domain)) {
            return $this->favicon_unavailable($request, $domain);
        }
        
        // 检查缓存（内存缓存优先）
        $ttl = max(1, min(168, (int) get_option('coolai_cache_duration', 12))) * HOUR_IN_SECONDS;
        $cache_key = 'coolai_favicon_' . md5($domain);
        if (!$refresh) {
            $cached = wp_cache_get($cache_key, 'coolai_favicons');
            if (is_string($cached) && $cached !== '') {
                $this->redirect_favicon($cached, $request);
            }
        }
        
        // 2. 定义本地存储路径（使用安全的文件名）
        $upload_dir = wp_upload_dir();
        $base_dir = $upload_dir['basedir'] . '/coolai_favicons';
        $base_url = $upload_dir['baseurl'] . '/coolai_favicons';
        $existing = $this->find_local_favicon($domain, $base_dir, $base_url);
        if (!$existing && strpos($domain, 'www.') === 0) {
            $existing = $this->find_local_favicon(substr($domain, 4), $base_dir, $base_url);
            // 主域名的图标由主域名缓存管理，避免 www 副本一直指向旧文件。
            if ($existing && !$refresh) {
                $this->redirect_favicon($existing['url'], $request);
            }
        }
        if ($existing && (!$refresh || $existing['manual'])) {
            $url = $existing['url'];
            if ($refresh) {
                return array('success' => true, 'url' => $url, 'manual' => true);
            }
            wp_cache_set($cache_key, $url, 'coolai_favicons', $ttl);
            $this->redirect_favicon($url, $request);
        }
        // 初次抓取沿用普通 PNG，刷新已有文件时保留旧文件，优先使用自动副本。
        $stem = sanitize_file_name($domain);
        $safe_filename = $stem . ($existing ? '.auto.png' : '.png');
        $file_path = $base_dir . '/' . $safe_filename;
        $file_url = $base_url . '/' . $safe_filename;

        // 确保目录存在（增加安全检查）
        if (!file_exists($base_dir)) {
            if (!wp_mkdir_p($base_dir)) {
                $this->log('创建favicon目录失败');
                return $this->favicon_unavailable($request, $domain);
            }
            // 创建 .htaccess 保护文件
            $htaccess = $base_dir . '/.htaccess';
            if (!file_exists($htaccess)) {
                file_put_contents($htaccess, "<FilesMatch \"\\.(png|jpg|ico|svg|gif|webp)$\">
    Allow from all
</FilesMatch>
Deny from all");
            }
        }

        // 常规加载和后台刷新仍按原有顺序抓取，仅此路径保存共享图片。
        $download = $this->fetch_favicon_from_services($domain);
        $image_data = $download['data'] ?? false;

        // 4. 保存并服务
        if ($image_data) {
            // 下载期间管理员可能刚上传图标，写入前再核对一次。
            $manual = get_option('coolai_manual_icon_' . md5($domain), '');
            if ($manual && basename($manual) === $manual && is_file($base_dir . '/' . $manual)) {
                $url = $base_url . '/' . $manual;
                if ($refresh) {
                    return array('success' => true, 'url' => $url, 'manual' => true);
                }
                $this->redirect_favicon($url, $request);
            }
            // 安全保存到本地
            $temp = tempnam($base_dir, 'coolai-');
            $bytes_written = $temp ? file_put_contents($temp, $image_data, LOCK_EX) : false;
            if ($bytes_written === strlen($image_data) && rename($temp, $file_path)) {
                // 设置文件权限（只读）
                @chmod($file_path, 0644);
                update_option('coolai_auto_icon_' . md5($domain), $safe_filename, false);
                if ($refresh) {
                    $file_url = add_query_arg('t', (string) round(microtime(true) * 1000), $file_url);
                } else {
                    // 首次生成后避开先前同路径可能缓存的 404。
                    $file_url = add_query_arg('t', filemtime($file_path), $file_url);
                }
                wp_cache_set($cache_key, $file_url, 'coolai_favicons', $ttl);
                if ($refresh) {
                    return array('success' => true, 'url' => $file_url);
                }
                // 重定向到新保存的本地文件
                $this->redirect_favicon($file_url, $request);
            } else {
                if ($temp && file_exists($temp)) {
                    wp_delete_file($temp);
                }
                $this->log("Favicon保存失败: {$domain}");
            }
        }
        
        if ($refresh) {
            return new WP_Error('coolai_refresh_failed', '获取失败，已保留原图标', array('status' => 502));
        }
        // 如果本地有旧文件，即使刷新失败也继续使用。
        if (file_exists($file_path)) {
            $this->redirect_favicon($file_url, $request);
        }
        
        return $this->favicon_unavailable($request, $domain);
    }

    private function redirect_favicon($url, $request) {
        // 兼容旧版前台携带的时间戳。
        $stamp = $request->get_param('t');
        if ($request->get_param('fallback') === 'client' && is_string($stamp) && preg_match('/^\d{13}$/D', $stamp)) {
            $url = add_query_arg('t', $stamp, $url);
        }
        wp_redirect($url);
        exit;
    }

    private function favicon_unavailable($request, $domain) {
        // 导航页自行显示网站首字母，其他旧调用方仍可直接使用 SVG。
        if ($request->get_param('refresh') || $request->get_param('fallback') === 'client' || $request->get_param('icon_rev')) {
            return new WP_Error('coolai_favicon_unavailable', '未找到网站图标', array('status' => 404));
        }
        $letter = strtoupper(substr($domain, 0, 1));
        return $this->get_default_favicon_svg($letter);
    }
    
    // 只查请求中的域名。无远程下载、目录扫描、图标写入或站点书签读取。
    public function get_favicon_index($request) {
        global $wpdb;
        $domains = $request->get_param('domains');
        if (!is_array($domains) || !$domains || count($domains) > 100) {
            return new WP_Error('coolai_bad_domains', '每批需要 1 至 100 个域名', array('status' => 400));
        }
        $hosts = array();
        foreach ($domains as $domain) {
            if (!is_string($domain) || !$this->is_favicon_domain($domain)) {
                return new WP_Error('coolai_bad_domain', '无效的图标域名', array('status' => 400));
            }
            $domain = strtolower($domain);
            $hosts[$domain] = $domain;
            if (strpos($domain, 'www.') === 0) {
                $hosts[substr($domain, 4)] = substr($domain, 4);
            }
        }

        $uploads = wp_upload_dir(null, false);
        $dir = $uploads['basedir'] . '/coolai_favicons';
        $base = $uploads['baseurl'] . '/coolai_favicons';
        if (function_exists('wp_prime_option_caches')) {
            wp_prime_option_caches(array_values(array_map(function ($host) {
                return 'coolai_manual_icon_' . md5($host);
            }, $hosts)));
        }
        // 旧版使用媒体库保存图标。只进行一次批量匹配，避免每个书签一次 SQL。
        $placeholders = implode(',', array_fill(0, count($hosts), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT m.meta_value AS domain, m.post_id FROM {$wpdb->postmeta} m
             INNER JOIN {$wpdb->posts} p ON p.ID=m.post_id
             WHERE m.meta_key IN ('coolai_favicon_domain', '_coolai_favicon_domain')
             AND m.meta_value IN ($placeholders) AND p.post_type='attachment'
             AND p.post_status IN ('inherit','publish') ORDER BY m.post_id DESC",
            array_values($hosts)
        ));
        $attachments = array();
        if ($rows && function_exists('_prime_post_caches')) {
            _prime_post_caches(wp_list_pluck($rows, 'post_id'), false, true);
        }
        foreach ((array) $rows as $row) {
            $host = strtolower($row->domain);
            if (!isset($attachments[$host])) {
                $url = wp_get_attachment_url($row->post_id);
                if ($url) $attachments[$host] = array('url' => $url);
            }
        }

        $files = array();
        foreach ($hosts as $host) {
            $files[$host] = $this->find_local_favicon($host, $dir, $base, $attachments);
        }
        $icons = array();
        foreach ($domains as $domain) {
            $domain = strtolower($domain);
            $file = $files[$domain];
            if (!$file && strpos($domain, 'www.') === 0) {
                $file = $files[substr($domain, 4)];
            }
            $icons[$domain] = $file ? $file['url'] : null;
        }
        return array('icons' => $icons);
    }

    private function find_local_favicon($domain, $dir, $base_url, $attachments = null) {
        $manual = get_option('coolai_manual_icon_' . md5($domain), '');
        if ($manual && basename($manual) === $manual && is_file($dir . '/' . $manual)) {
            $url = add_query_arg('t', filemtime($dir . '/' . $manual), $base_url . '/' . $manual);
            return array('url' => $url, 'manual' => true);
        }
        $attachment = $attachments === null ? $this->get_saved_favicon($domain) : ($attachments[$domain] ?? null);
        if ($attachment) {
            return array('url' => $attachment['url'], 'manual' => true);
        }
        $url = self::static_favicon_url($domain, $dir, $base_url);
        return $url ? array('url' => $url, 'manual' => false) : null;
    }

    // 后台书签列表与代理共用静态文件顺序，避免普通 PNG 遮住刷新后的副本。
    public static function static_favicon_url($domain, $dir, $base_url) {
        if (!$domain || !preg_match('/^[a-z0-9-]+(?:[.][a-z0-9-]+)*$/iD', $domain)) {
            return '';
        }
        $domain = strtolower($domain);
        $stem = sanitize_file_name($domain);
        // 兼容不同 WordPress 版本对中间扩展名的处理（例如 cloud.comfy_.org）。
        $legacy = preg_replace('/\.([a-z]{2,5}\d?)(?=\.)/', '.$1_', $domain);
        $stems = array_unique(array($stem, $domain, $legacy));
        foreach (array('.auto.png', '.png') as $suffix) {
            foreach ($stems as $candidate) {
                $name = $candidate . $suffix;
                if (is_file($dir . '/' . $name)) {
                    return add_query_arg('t', filemtime($dir . '/' . $name), $base_url . '/' . $name);
                }
            }
        }
        return '';
    }

    /**
     * 删除已存储的 favicon（用于强制刷新）
     */
    private function delete_stored_favicon($domain) {
        global $wpdb;
        
        // 查找对应的附件ID
        $attachment_id = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} 
            WHERE meta_key IN ('coolai_favicon_domain', '_coolai_favicon_domain')
            AND meta_value = %s 
            LIMIT 1",
            $domain
        ));
        
        if ($attachment_id) {
            // 物理删除附件（包括文件）
            $result = wp_delete_attachment($attachment_id, true);
            if ($result) {
                $this->log("已删除旧Favicon附件: {$domain} (ID: {$attachment_id})");
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * 从数据库检查是否已保存favicon
     */
    private function get_saved_favicon($domain) {
        global $wpdb;
        
        $attachment_id = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} 
            WHERE meta_key IN ('coolai_favicon_domain', '_coolai_favicon_domain')
            AND meta_value = %s 
            LIMIT 1",
            $domain
        ));
        
        if ($attachment_id) {
            $url = wp_get_attachment_url($attachment_id);
            if ($url) {
                $this->log("Favicon从媒体库加载: {$domain}");
                return array(
                    'id' => $attachment_id,
                    'url' => $url
                );
            }
        }
        
        return false;
    }
    
    // 限流与同步、图标缓存相互独立，只记录最近一分钟的请求。
    private function check_live_icon_limit($domain) {
        $uid = get_current_user_id();
        $identity = $uid ? 'user:' . $uid : 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? '');
        $key = 'coolai_live_' . md5($identity);
        $domain_key = md5($domain);
        $lock = $key . '_lock';
        $now = time();

        // 序列化同一访客的计数操作，在发起外部请求前释放锁。
        $expires = (int) get_option($lock, 0);
        if ($expires && $expires <= $now) {
            delete_option($lock);
        }
        if (!add_option($lock, $now + 5, '', false)) {
            return new WP_Error('coolai_live_busy', '请求处理中，请稍后重试', array('status' => 429, 'retry_after' => 1));
        }
        try {
            $recent = get_transient($key) ?: array();
            $retry = 0;
            foreach ($recent as $i => $hit) {
                $age = $now - $hit[0];
                if ($age >= 60) {
                    unset($recent[$i]);
                } elseif ($hit[1] === $domain_key) {
                    $retry = max($retry, 10 - $age);
                }
            }
            if (count($recent) >= 20) {
                $retry = max($retry, reset($recent)[0] + 60 - $now);
            }
            if ($retry > 0) {
                return new WP_Error('coolai_live_limit', '刷新过于频繁', array('status' => 429, 'retry_after' => $retry));
            }
            $recent[] = array($now, $domain_key);
            if (!set_transient($key, array_values($recent), 60)) {
                return new WP_Error('coolai_live_unavailable', '暂时无法刷新图标', array('status' => 503));
            }
            return true;
        } finally {
            delete_option($lock);
        }
    }

    private function is_favicon_domain($domain) {
        return strlen($domain) <= 253 &&
            preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $domain) &&
            !preg_match('/\.(?:localhost|local|internal|lan|home|arpa)$/iD', $domain);
    }

    // 前台主动刷新只返回图片字节，不读取或更新共享图标、媒体库、书签。
    public function get_live_favicon($request) {
        $domain = strtolower(trim($request->get_param('domain')));
        if (!$this->is_favicon_domain($domain)) {
            return new WP_Error('coolai_invalid_domain', '请提供有效的公开网站域名', array('status' => 400));
        }

        $allowed = $this->check_live_icon_limit($domain);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        $image = $this->fetch_favicon_from_services($domain, true);
        if (!$image) {
            return new WP_Error('coolai_live_failed', '未能获取可用图标', array('status' => 502));
        }

        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . $image['mime']);
        echo $image['data'];
        exit;
    }

    // 只有前三个来源都没有可用图片时才解析站点首页，不影响已命中的图标。
    private function favicon_sources($domain, $live, $headers) {
        $origin = 'https://' . $domain . '/favicon.ico';
        $google = 'https://www.google.com/s2/favicons?domain=' . urlencode($domain) . '&sz=128';
        $duck = 'https://icons.duckduckgo.com/ip3/' . urlencode($domain) . '.ico';
        $sources = $live ? array($origin, $google, $duck) : array($google, $duck, $origin);
        yield from $sources;

        if (!$this->is_favicon_domain($domain)) return;
        $base = 'https://' . $domain . '/';
        $response = wp_safe_remote_get($base, array(
            'timeout' => 3, 'redirection' => 2, 'sslverify' => true,
            'limit_response_size' => 128 * 1024, 'headers' => $headers
        ));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200 ||
            stripos((string) wp_remote_retrieve_header($response, 'content-type'), 'text/html') === false) {
            return;
        }
        if (isset($response['http_response']) && method_exists($response['http_response'], 'get_response_object')) {
            $base = $response['http_response']->get_response_object()->url ?? $base;
        }
        $html = wp_remote_retrieve_body($response);
        if (!$html) return;
        $links = array();
        if (class_exists('WP_HTML_Tag_Processor')) {
            $tags = new WP_HTML_Tag_Processor($html);
            while ($tags->next_tag('LINK') && count($links) < 64) {
                $links[] = array($tags->get_attribute('rel'), $tags->get_attribute('href'));
            }
        } elseif (class_exists('DOMDocument')) {
            $doc = new DOMDocument();
            if (!@$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return;
            foreach ($doc->getElementsByTagName('link') as $link) {
                $links[] = array($link->getAttribute('rel'), $link->getAttribute('href'));
                if (count($links) >= 64) break;
            }
        }
        foreach ($links as list($rel, $href)) {
            if (!is_string($rel) || !is_string($href) || strlen($href) > 2048 ||
                !preg_match('/(?:^|\s)(?:icon|apple-touch-icon(?:-precomposed)?)(?:\s|$)/i', $rel)) continue;
            $href = trim($href);
            if (!$href || preg_match('/[\x00-\x20\\\\]|\.svg(?:[?#]|$)/i', $href)) continue;
            $url = WP_Http::make_absolute_url($href, $base);
            $parts = wp_parse_url($url);
            if (($parts['scheme'] ?? '') !== 'https' || !$this->is_favicon_domain($parts['host'] ?? '') ||
                isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) ||
                in_array($url, $sources, true)) continue;
            $sources[] = $url;
            yield $url;
            if (count($sources) >= 5) break;
        }
    }

    private function fetch_favicon_from_services($domain, $live = false) {
        $headers = array('User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
        if ($live) {
            $headers['Cache-Control'] = 'no-cache, no-store';
            $headers['Pragma'] = 'no-cache';
        }

        $max_size = 512 * 1024;
        foreach ($this->favicon_sources($domain, $live, $headers) as $source) {
            $response = wp_safe_remote_get($source, array(
                'timeout' => 5,
                'limit_response_size' => $max_size,
                'sslverify' => true,
                'redirection' => 3,
                'headers' => $headers
            ));
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                continue;
            }

            $content_type = strtolower((string) wp_remote_retrieve_header($response, 'content-type'));
            $body = wp_remote_retrieve_body($response);
            if (strlen($body) >= $max_size || !$body ||
                (strpos($content_type, 'image/') === false && strpos($content_type, 'application/octet-stream') === false)) {
                continue;
            }
            $info = @getimagesizefromstring($body);
            $mime = class_exists('finfo') ? (new finfo(FILEINFO_MIME_TYPE))->buffer($body) : ($info['mime'] ?? '');
            // 对普通图片和实时图片执行相同的内容、尺寸及 ICO 目录检查。
            if (substr($body, 0, 4) === "\x00\x00\x01\x00" && strlen($body) >= 22) {
                $ico = unpack('vcount/x8/Vsize/Voffset', substr($body, 4, 18));
                if (!$ico['count'] || !$ico['size'] || $ico['offset'] < 6 + 16 * $ico['count'] ||
                    $ico['offset'] + $ico['size'] > strlen($body)) {
                    continue;
                }
                $mime = 'image/x-icon';
            } elseif (!in_array($mime, array('image/png', 'image/jpeg', 'image/gif', 'image/webp'), true) ||
                !$info || $info[0] > 2048 || $info[1] > 2048) {
                continue;
            }
            return array('data' => $body, 'mime' => $mime);
        }
        return false;
    }

    /**
     * 保存favicon到WordPress媒体库（永久存储）
     */
    private function save_favicon_to_media($domain, $image_data) {
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/media.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        
        // 确定文件扩展名
        $extension = 'png';
        if (strpos($image_data['mime'], 'jpeg') !== false || strpos($image_data['mime'], 'jpg') !== false) {
            $extension = 'jpg';
        } elseif (strpos($image_data['mime'], 'gif') !== false) {
            $extension = 'gif';
        } elseif (strpos($image_data['mime'], 'svg') !== false) {
            $extension = 'svg';
        } elseif (strpos($image_data['mime'], 'x-icon') !== false || strpos($image_data['mime'], 'vnd.microsoft.icon') !== false) {
            $extension = 'ico';
        } elseif (strpos($image_data['mime'], 'webp') !== false) {
            $extension = 'webp';
        }
        
        // 生成唯一文件名
        $filename = 'favicon-' . sanitize_file_name($domain) . '.' . $extension;
        
        // 创建临时文件
        $upload_dir = wp_upload_dir();
        $temp_file = $upload_dir['path'] . '/' . $filename;
        
        if (file_put_contents($temp_file, $image_data['data']) === false) {
            $this->log("Favicon保存失败: 无法写入临时文件");
            return false;
        }
        
        // 准备附件数据
        $attachment = array(
            'post_mime_type' => $image_data['mime'],
            'post_title' => 'Favicon: ' . $domain,
            'post_content' => '',
            'post_status' => 'inherit'
        );
        
        // 插入到媒体库
        $attachment_id = wp_insert_attachment($attachment, $temp_file);
        
        if (is_wp_error($attachment_id)) {
            @unlink($temp_file);
            $this->log("Favicon保存失败: wp_insert_attachment错误");
            return false;
        }
        
        // 生成缩略图元数据
        $attach_data = wp_generate_attachment_metadata($attachment_id, $temp_file);
        wp_update_attachment_metadata($attachment_id, $attach_data);
        
        // 保存域名关联（用于查询）
        update_post_meta($attachment_id, 'coolai_favicon_domain', $domain);
        update_post_meta($attachment_id, 'coolai_favicon_saved_time', time());
        
        // 获取URL
        $url = wp_get_attachment_url($attachment_id);
        
        $this->log("Favicon已保存到媒体库: {$domain} -> {$url}");
        
        return $url;
    }
    
    /**
     * 获取网页元数据（标题、描述）
     * 用于添加网站时自动获取信息
     */
    public function fetch_page_meta($request) {
        $url = $request->get_param('url');
        
        if (empty($url)) {
            return new WP_Error('missing_url', '缺少URL参数', array('status' => 400));
        }
        
        // 规范化 URL
        if (!preg_match('/^https?:\\/\\//i', $url)) {
            $url = 'https://' . $url;
        }
        
        // 验证URL格式
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return new WP_Error('invalid_url', '无效的 URL', array('status' => 400));
        }
        
        $domain = parse_url($url, PHP_URL_HOST);
        if (!$domain) {
            return new WP_Error('invalid_domain', '无法解析域名', array('status' => 400));
        }
        
        // 抓取网页
        $response = wp_safe_remote_get($url, array(
            'timeout' => 10,
            'limit_response_size' => 2 * MB_IN_BYTES,
            'sslverify' => true,
            'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'headers' => array(
                'Accept' => 'text/html,application/xhtml+xml',
                'Accept-Language' => 'zh-CN,zh;q=0.9,en;q=0.8'
            )
        ));
        
        if (is_wp_error($response)) {
            // 抓取失败时返回基于域名的默认值
            return rest_ensure_response(array(
                'success' => true,
                'data' => array(
                    'title' => $this->domain_to_title($domain),
                    'description' => '',
                    'icon_url' => '',
                    'fallback' => true
                )
            ));
        }
        
        $html = wp_remote_retrieve_body($response);
        
        // 检测编码并转换
        $encoding = function_exists('mb_detect_encoding') ? mb_detect_encoding($html, array('UTF-8', 'GBK', 'GB2312', 'BIG5', 'ISO-8859-1'), true) : false;
        if ($encoding && $encoding !== 'UTF-8') {
            $html = mb_convert_encoding($html, 'UTF-8', $encoding);
        }
        
        // 提取标题
        $title = '';
        if (preg_match('/<title[^>]*>([^<]+)<\\/title>/i', $html, $matches)) {
            $title = trim(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'));
        }
        
        // 提取 og:title 作为备选
        if (empty($title) && preg_match('/<meta[^>]+property=["\']og:title["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $matches)) {
            $title = trim(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'));
        }
        
        // 如果还是没有标题，使用域名
        if (empty($title)) {
            $title = $this->domain_to_title($domain);
        }
        
        // 清理标题（移除常见后缀）
        $title = $this->clean_page_title($title);
        
        // 提取描述
        $description = '';
        if (preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $matches)) {
            $description = trim(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'));
        }
        if (empty($description) && preg_match('/<meta[^>]+property=["\']og:description["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $matches)) {
            $description = trim(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'));
        }
        
        // 限制描述长度
        if (function_exists('mb_strlen') && mb_strlen($description) > 200) {
            $description = mb_substr($description, 0, 200) . '...';
        }
        
        // 获取 favicon URL
        $upload_dir = wp_upload_dir();
        $favicon_dir = $upload_dir['basedir'] . '/coolai_favicons';
        $favicon_url_base = $upload_dir['baseurl'] . '/coolai_favicons';
        $domain_lower = strtolower($domain);
        $icon = $this->find_local_favicon($domain_lower, $favicon_dir, $favicon_url_base);
        $icon_url = $icon['url'] ?? '';
        
        // 检查是否已有缓存
        foreach (array('ico', 'jpg', 'svg') as $ext) {
            if (!$icon_url && file_exists($favicon_dir . '/' . $domain_lower . '.' . $ext)) {
                $icon_url = $favicon_url_base . '/' . $domain_lower . '.' . $ext;
                break;
            }
        }
        
        return rest_ensure_response(array(
            'success' => true,
            'data' => array(
                'title' => $title,
                'description' => $description,
                'icon_url' => $icon_url,
                'domain' => $domain
            )
        ));
    }
    
    /**
     * 域名转标题（美化显示）
     */
    private function domain_to_title($domain) {
        // 移除 www. 前缀
        $domain = preg_replace('/^www\\./', '', $domain);
        // 取第一个点之前的部分
        $parts = explode('.', $domain);
        $name = $parts[0];
        // 首字母大写
        return ucfirst($name);
    }
    
    /**
     * 清理页面标题（移除常见后缀）
     */
    private function clean_page_title($title) {
        // 移除常见后缀分隔符及其后内容
        $separators = array(' - ', ' | ', ' – ', ' — ', ' :: ', ' · ', ' > ');
        foreach ($separators as $sep) {
            if (strpos($title, $sep) !== false) {
                $parts = explode($sep, $title);
                // 如果分隔后第一部分太短，保留原标题
                if ((function_exists('mb_strlen') ? mb_strlen($parts[0]) : strlen($parts[0])) >= 3) {
                    $title = trim($parts[0]);
                    break;
                }
            }
        }
        return $title;
    }
    
    /**
     * 输出图片
     */
    private function output_image($mime_type, $base64_data) {
        header('Content-Type: ' . $mime_type);
        header('Cache-Control: public, max-age=2592000'); // 30天
        header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 2592000) . ' GMT');
        echo base64_decode($base64_data);
    }
    
    /**
     * 生成默认SVG图标
     */
    private function get_default_favicon_svg($letter) {
        $letter = strtoupper(substr($letter, 0, 1));
        if (!preg_match('/[A-Z0-9]/', $letter)) {
            $letter = '?';
        }
        
        // 根据字母生成颜色
        $colors = array(
            '#667eea', '#764ba2', '#f093fb', '#4facfe', '#43e97b',
            '#fa709a', '#fee140', '#30cfd0', '#a8edea', '#fed6e3'
        );
        $color_index = ord($letter) % count($colors);
        $color = $colors[$color_index];
        
        $svg = '<?xml version="1.0" encoding="UTF-8"?>
<svg width="64" height="64" xmlns="http://www.w3.org/2000/svg">
    <defs>
        <linearGradient id="grad' . $color_index . '" x1="0%" y1="0%" x2="100%" y2="100%">
            <stop offset="0%" style="stop-color:' . $color . ';stop-opacity:1" />
            <stop offset="100%" style="stop-color:' . $this->adjust_color($color, -20) . ';stop-opacity:1" />
        </linearGradient>
    </defs>
    <rect width="64" height="64" rx="12" fill="url(#grad' . $color_index . ')"/>
    <text x="32" y="44" font-family="Arial, sans-serif" font-size="32" font-weight="bold" fill="white" text-anchor="middle">' . htmlspecialchars($letter) . '</text>
</svg>';
        
        header('Content-Type: image/svg+xml');
        header('Cache-Control: public, max-age=86400'); // 1天
        echo $svg;
        exit;
    }
    
    /**
     * 调整颜色亮度
     */
    private function adjust_color($hex, $steps) {
        $hex = str_replace('#', '', $hex);
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
        
        $r = max(0, min(255, $r + $steps));
        $g = max(0, min(255, $g + $steps));
        $b = max(0, min(255, $b + $steps));
        
        return '#' . str_pad(dechex($r), 2, '0', STR_PAD_LEFT)
                  . str_pad(dechex($g), 2, '0', STR_PAD_LEFT)
                  . str_pad(dechex($b), 2, '0', STR_PAD_LEFT);
    }
    
    /**
     * 日志记录（支持日志级别过滤）
     */
    private function log($message, $level = 'INFO') {
        if (!get_option('coolai_debug_mode', false) && !in_array($level, array('WARNING', 'ERROR'), true)) {
            return;
        }

        $timestamp = current_time('Y-m-d H:i:s');
        error_log("[CoolAI][{$level}][{$timestamp}] {$message}");
    }
    
    /**
     * 后台通知（仅管理员）
     */
    public function show_admin_notices() {
        if (!current_user_can('manage_options')) {
            return;
        }
        
        // 检查API端点是否可访问
        $rest_url = rest_url(self::API_NAMESPACE . '/sync/status');
        
        echo '<div class="notice notice-info is-dismissible">';
        echo '<p><strong>CoolAI Integration v2.5.4</strong> 已激活 (性能优化版)</p>';
        echo '<p>✅ 对象缓存 | ✅ 速率限制 | ✅ 日志分级 | ✅ 同步统计</p>';
        echo '<p>REST API端点: <code>' . esc_html($rest_url) . '</code></p>';
        echo '<p><a href="' . esc_url(add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), $rest_url)) . '" target="_blank">测试API</a></p>';
        echo '</div>';
    }
}

// 初始化插件
CoolAI_WordPress_Integration::get_instance();
