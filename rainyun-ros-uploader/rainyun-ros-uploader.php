<?php
/**
 * Plugin Name: 雨云对象存储(ROS)上传
 * Plugin URI: https://github.com/OOIUa/rainyun-ros-upload-wp
 * Description: 自动将WordPress媒体库图片上传到雨云对象存储(ROS)，支持S3协议
 * Version: 1.0.3
 * Author: OOIU!
 * Author URI: https://im.ooiu.cn
 * License: GPL v2 or later
 * Text Domain: rainyun-ros-uploader
 */

if (!defined('ABSPATH')) {
    exit;
}

// 插件加载确认 - 在后台添加一个提示
add_action('admin_notices', function() {
    if (get_transient('rainyun_ros_activated')) {
        delete_transient('rainyun_ros_activated');
        echo '<div class="notice notice-success is-dismissible"><p><strong>雨云对象存储插件</strong>已激活！请前往 <a href="options-general.php?page=rainyun-ros-uploader">设置页面</a> 进行配置。</p></div>';
    }
});

// 记录插件加载
add_action('init', function() {
    if (is_admin() && !get_transient('rainyun_ros_loaded')) {
        set_transient('rainyun_ros_loaded', true, MINUTE_IN_SECONDS);
    }
});

// 插件激活钩子
register_activation_hook(__FILE__, function() {
    set_transient('rainyun_ros_activated', true, 30);
    // 初始化一个测试日志
    $logs = [['time' => current_time('H:i:s'), 'message' => '插件已激活，等待上传测试...', 'data' => []]];
    set_transient('rainyun_ros_debug_log', $logs, HOUR_IN_SECONDS);
});

class RainyunROSUploader
{
    private $options;
    private $option_name = 'rainyun_ros_options';
    private $uploading_files = []; // 临时存储正在上传的文件信息
    private $uploaded_to_ros = []; // 已上传到ROS的文件
    private $debug_log = []; // 调试日志

    public function __construct()
    {
        $this->options = get_option($this->option_name, []);

        // 后台菜单
        add_action('admin_menu', [$this, 'add_admin_menu']);

        // 注册设置
        add_action('admin_init', [$this, 'register_settings']);

        // 使用更高优先级的钩子拦截上传
        add_filter('wp_handle_upload_prefilter', [$this, 'intercept_upload'], 1, 1);
        
        // 处理上传后的文件信息 - 主要上传处理点
        add_filter('wp_handle_upload', [$this, 'handle_upload'], 1, 2);
        
        // 备用钩子 - 确保文件被处理
        add_action('add_attachment', [$this, 'on_add_attachment'], 1, 1);
        
        // 保存附件时存储ROS key
        add_action('add_attachment', [$this, 'save_ros_key']);
        
        // 处理缩略图上传 - 使用较晚的优先级确保元数据已生成
        add_filter('wp_generate_attachment_metadata', [$this, 'handle_thumbnails'], 100, 2);

        // 添加设置链接
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'add_plugin_action_links']);

        // 删除附件时同步删除
        add_action('delete_attachment', [$this, 'delete_from_ros']);
        
        // 替换媒体URL
        add_filter('wp_get_attachment_url', [$this, 'replace_attachment_url'], 10, 2);
        add_filter('wp_get_attachment_src', [$this, 'replace_attachment_src'], 10, 4);
    }

    /**
     * 记录调试日志
     */
    private function log($message, $data = [])
    {
        // 检查调试是否开启
        $debug_enabled = get_option('rainyun_ros_debug_enabled', false);
        if (!$debug_enabled) {
            return;
        }
        
        $entry = [
            'time' => current_time('H:i:s'),
            'message' => $message,
            'data' => $data
        ];
        
        // 写入WordPress调试日志
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[Rainyun ROS] ' . $message . ' | ' . json_encode($data, JSON_UNESCAPED_UNICODE));
        }
        
        // 保存到临时选项中
        $logs = get_transient('rainyun_ros_debug_log') ?: [];
        array_unshift($logs, $entry);
        $logs = array_slice($logs, 0, 30); // 只保留最近30条
        set_transient('rainyun_ros_debug_log', $logs, HOUR_IN_SECONDS * 6);
    }

    /**
     * 添加后台菜单
     */
    public function add_admin_menu()
    {
        add_options_page(
            '雨云对象存储设置',
            '雨云对象存储',
            'manage_options',
            'rainyun-ros-uploader',
            [$this, 'settings_page']
        );
    }

    /**
     * 注册设置
     */
    public function register_settings()
    {
        register_setting($this->option_name, $this->option_name, [
            'sanitize_callback' => [$this, 'sanitize_options']
        ]);

        // 基本设置
        add_settings_section(
            'rainyun_ros_main',
            '基本设置',
            null,
            'rainyun-ros-uploader'
        );

        // 字段
        $fields = [
            'endpoint' => 'Endpoint地址',
            'access_key' => 'Access Key',
            'secret_key' => 'Secret Key',
            'bucket_name' => '存储桶名称',
            'auto_upload' => '自动上传',
            'delete_local' => '删除本地文件',
            'url_prefix' => '访问URL前缀',
            'custom_folder' => '自定义文件夹',
            'rename_rule' => '文件重命名',
        ];

        foreach ($fields as $field => $label) {
            add_settings_field(
                $field,
                $label,
                [$this, 'render_field'],
                'rainyun-ros-uploader',
                'rainyun_ros_main',
                ['field' => $field]
            );
        }
    }

    /**
     * 渲染字段
     */
    public function render_field($args)
    {
        $field = $args['field'];
        $value = isset($this->options[$field]) ? $this->options[$field] : '';

        if ($field === 'auto_upload' || $field === 'delete_local') {
            $checked = checked('1', $value, false);
            echo '<label><input type="checkbox" name="' . esc_attr($this->option_name) . '[' . esc_attr($field) . ']" value="1" ' . $checked . '> 启用</label>';
        } elseif ($field === 'rename_rule') {
            $options = [
                '' => '保持原文件名',
                'random' => '随机字符串 (如: a1b2c3d4.png)',
                'date' => '日期时间 (如: 20260302193045.png)',
                'hash' => '文件哈希 (如: d41d8cd9.png)',
                'sequence' => '序号 (如: 00001.png)',
            ];
            echo '<select name="' . esc_attr($this->option_name) . '[' . esc_attr($field) . ']">';
            foreach ($options as $key => $label) {
                $selected = selected($value, $key, false);
                echo '<option value="' . esc_attr($key) . '" ' . $selected . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
        } elseif ($field === 'custom_folder') {
            echo '<input type="text" name="' . esc_attr($this->option_name) . '[' . esc_attr($field) . ']" value="' . esc_attr($value) . '" class="regular-text" placeholder="如: images 或 uploads/2026">';
            echo '<p class="description">留空则使用WordPress默认的 年/月 结构。支持变量: {year}, {month}, {day}, {y}, {m}, {d}</p>';
        } elseif ($field === 'secret_key') {
            echo '<input type="password" name="' . esc_attr($this->option_name) . '[' . esc_attr($field) . ']" value="' . esc_attr($value) . '" class="regular-text">';
        } else {
            echo '<input type="text" name="' . esc_attr($this->option_name) . '[' . esc_attr($field) . ']" value="' . esc_attr($value) . '" class="regular-text">';
        }

        // 提示信息
        $hints = [
            'endpoint' => '如: https://cn-sy1.rains3.com',
            'access_key' => '在雨云ROS控制台获取',
            'secret_key' => '在雨云ROS控制台获取',
            'bucket_name' => '存储桶名称',
            'auto_upload' => '上传媒体时自动同步到对象存储',
            'delete_local' => '上传成功后删除本地文件(节省空间)',
            'url_prefix' => '自定义访问域名，如: https://cdn.yourdomain.com',
        ];

        if (isset($hints[$field])) {
            echo '<p class="description">' . esc_html($hints[$field]) . '</p>';
        }
    }

    /**
     * 清理选项
     */
    public function sanitize_options($input)
    {
        $sanitized = [];
        
        $text_fields = ['endpoint', 'access_key', 'secret_key', 'bucket_name', 'url_prefix', 'custom_folder'];
        foreach ($text_fields as $field) {
            if (isset($input[$field])) {
                $sanitized[$field] = sanitize_text_field($input[$field]);
            }
        }

        $checkbox_fields = ['auto_upload', 'delete_local'];
        foreach ($checkbox_fields as $field) {
            $sanitized[$field] = isset($input[$field]) ? '1' : '0';
        }
        
        // 重命名规则
        $allowed_rename = ['', 'random', 'date', 'hash', 'sequence'];
        if (isset($input['rename_rule']) && in_array($input['rename_rule'], $allowed_rename)) {
            $sanitized['rename_rule'] = $input['rename_rule'];
        } else {
            $sanitized['rename_rule'] = '';
        }

        return $sanitized;
    }
    
    /**
     * 生成对象存储路径
     */
    private function generate_object_key($original_filename, $file_content = '')
    {
        $ext = pathinfo($original_filename, PATHINFO_EXTENSION);
        $ext = $ext ? '.' . strtolower($ext) : '';
        
        // 获取文件夹路径
        $folder = $this->get_custom_folder();
        
        // 生成文件名
        $filename = $this->generate_filename($original_filename, $file_content, $ext);
        
        // 组合路径
        if ($folder) {
            return $folder . '/' . $filename;
        }
        
        // 默认使用 年/月 结构
        return date('Y/m') . '/' . $filename;
    }
    
    /**
     * 获取自定义文件夹
     */
    private function get_custom_folder()
    {
        $folder = isset($this->options['custom_folder']) ? trim($this->options['custom_folder'], '/\\') : '';
        
        if (empty($folder)) {
            return '';
        }
        
        // 替换变量
        $replacements = [
            '{year}' => date('Y'),
            '{month}' => date('m'),
            '{day}' => date('d'),
            '{y}' => date('y'),
            '{m}' => date('m'),
            '{d}' => date('d'),
        ];
        
        $folder = str_replace(array_keys($replacements), array_values($replacements), $folder);
        
        return $folder;
    }
    
    /**
     * 生成文件名
     */
    private function generate_filename($original_filename, $file_content = '', $ext = '')
    {
        $rename_rule = isset($this->options['rename_rule']) ? $this->options['rename_rule'] : '';
        
        switch ($rename_rule) {
            case 'random':
                // 随机字符串
                $name = strtolower(substr(md5(uniqid(mt_rand(), true)), 0, 12));
                break;
                
            case 'date':
                // 日期时间
                $name = date('YmdHis') . sprintf('%03d', mt_rand(0, 999));
                break;
                
            case 'hash':
                // 文件内容哈希
                if ($file_content) {
                    $name = substr(md5($file_content), 0, 12);
                } else {
                    $name = strtolower(substr(md5(uniqid(mt_rand(), true)), 0, 12));
                }
                break;
                
            case 'sequence':
                // 序号
                $counter = get_option('rainyun_ros_sequence', 0) + 1;
                update_option('rainyun_ros_sequence', $counter);
                $name = sprintf('%05d', $counter);
                break;
                
            default:
                // 保持原文件名，但转换为安全的ASCII名称
                $name = $this->sanitize_filename($original_filename);
                break;
        }
        
        return $name . $ext;
    }
    
    /**
     * 清理文件名 - 移除或转换非ASCII字符
     */
    private function sanitize_filename($filename)
    {
        // 移除扩展名
        $name = pathinfo($filename, PATHINFO_FILENAME);
        
        // 转换为拼音或ASCII（这里简单处理：转小写，替换特殊字符）
        // 将中文和其他非ASCII字符转换为安全的替代
        $name = preg_replace('/[^a-zA-Z0-9._-]/', '_', $name);
        
        // 移除连续下划线
        $name = preg_replace('/_+/', '_', $name);
        
        // 移除首尾下划线
        $name = trim($name, '_');
        
        // 如果处理后为空，使用随机名
        if (empty($name)) {
            $name = 'file_' . substr(md5(time()), 0, 8);
        }
        
        // 限制长度
        if (strlen($name) > 100) {
            $name = substr($name, 0, 100);
        }
        
        return $name;
    }

    /**
     * 设置页面
     */
    public function settings_page()
    {
        // 处理调试开关
        if (isset($_POST['toggle_debug']) && check_admin_referer('rainyun_toggle_debug')) {
            $current = get_option('rainyun_ros_debug_enabled', false);
            update_option('rainyun_ros_debug_enabled', !$current);
            echo '<meta http-equiv="refresh" content="0">';
            return;
        }
        
        // 清除日志
        if (isset($_POST['clear_log']) && check_admin_referer('rainyun_clear_log')) {
            delete_transient('rainyun_ros_debug_log');
            echo '<meta http-equiv="refresh" content="0">';
            return;
        }
        
        // 插件状态检测
        $plugin_loaded = get_transient('rainyun_ros_loaded');
        $hooks_status = [
            'wp_handle_upload_prefilter' => has_filter('wp_handle_upload_prefilter', [$this, 'intercept_upload']),
            'wp_handle_upload' => has_filter('wp_handle_upload', [$this, 'handle_upload']),
            'add_attachment' => has_action('add_attachment', [$this, 'save_ros_key']),
        ];
        $debug_enabled = get_option('rainyun_ros_debug_enabled', false);
        ?>
        <div class="wrap">
            <style>
                .ros-card {
                    background: #fff;
                    border: 1px solid #ccd0d4;
                    border-radius: 8px;
                    padding: 20px;
                    margin-bottom: 20px;
                    box-shadow: 0 1px 3px rgba(0,0,0,0.04);
                }
                .ros-card h2 {
                    margin-top: 0;
                    padding-bottom: 10px;
                    border-bottom: 1px solid #eee;
                    font-size: 16px;
                }
                .ros-status-grid {
                    display: grid;
                    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
                    gap: 15px;
                    margin-bottom: 15px;
                }
                .ros-status-item {
                    padding: 12px 15px;
                    border-radius: 6px;
                    font-size: 13px;
                }
                .ros-status-ok { background: #d4edda; color: #155724; }
                .ros-status-warn { background: #fff3cd; color: #856404; }
                .ros-status-error { background: #f8d7da; color: #721c24; }
                .ros-form-table th { width: 150px; }
                .ros-form-table input[type="text"],
                .ros-form-table input[type="password"],
                .ros-form-table select {
                    width: 100%;
                    max-width: 400px;
                }
                .ros-section-toggle {
                    cursor: pointer;
                    user-select: none;
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                }
                .ros-section-toggle::after {
                    content: '\f140';
                    font: normal 20px/1 dashicons;
                    transition: transform 0.2s;
                }
                .ros-section-toggle.active::after {
                    transform: rotate(180deg);
                }
                .ros-section-content {
                    display: none;
                }
                .ros-section-content.active {
                    display: block;
                }
                .ros-log-table {
                    width: 100%;
                    border-collapse: collapse;
                    font-size: 12px;
                }
                .ros-log-table th, .ros-log-table td {
                    padding: 8px 10px;
                    text-align: left;
                    border-bottom: 1px solid #eee;
                }
                .ros-log-table th {
                    background: #f9f9f9;
                    font-weight: 600;
                }
                .ros-log-table pre {
                    margin: 0;
                    max-height: 80px;
                    overflow: auto;
                    font-size: 11px;
                    background: #f5f5f5;
                    padding: 5px;
                    border-radius: 3px;
                }
                .ros-btn-group {
                    display: flex;
                    gap: 10px;
                    margin-top: 15px;
                }
                .ros-switch {
                    position: relative;
                    display: inline-block;
                    width: 50px;
                    height: 26px;
                }
                .ros-switch input { opacity: 0; width: 0; height: 0; }
                .ros-slider {
                    position: absolute;
                    cursor: pointer;
                    top: 0; left: 0; right: 0; bottom: 0;
                    background-color: #ccc;
                    transition: .3s;
                    border-radius: 26px;
                }
                .ros-slider:before {
                    position: absolute;
                    content: "";
                    height: 20px;
                    width: 20px;
                    left: 3px;
                    bottom: 3px;
                    background-color: white;
                    transition: .3s;
                    border-radius: 50%;
                }
                input:checked + .ros-slider { background-color: #2271b1; }
                input:checked + .ros-slider:before { transform: translateX(24px); }
                .ros-footer {
                    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                    border: none;
                    color: #fff;
                    margin-top: 30px;
                }
                .ros-footer-content {
                    display: flex;
                    justify-content: space-between;
                    align-items: flex-start;
                    gap: 30px;
                    flex-wrap: wrap;
                }
                .ros-footer-left { flex: 1; min-width: 250px; }
                .ros-footer-right { flex: 0 0 280px; }
                .ros-copyright {
                    font-size: 16px;
                    margin: 0 0 15px 0;
                    display: flex;
                    align-items: center;
                    gap: 8px;
                }
                .ros-copyright .dashicons { font-size: 20px; }
                .ros-links { margin: 0; display: flex; flex-wrap: wrap; gap: 10px; }
                .ros-link-btn {
                    display: inline-flex;
                    align-items: center;
                    gap: 5px;
                    padding: 6px 12px;
                    background: rgba(255,255,255,0.15);
                    border-radius: 4px;
                    color: #fff !important;
                    text-decoration: none !important;
                    font-size: 13px;
                    transition: background 0.2s;
                }
                .ros-link-btn:hover { background: rgba(255,255,255,0.25); }
                .ros-link-btn .dashicons { font-size: 16px; }
                .ros-ad-box {
                    background: rgba(255,255,255,0.1);
                    border-radius: 8px;
                    padding: 15px;
                    text-align: center;
                }
                .ros-ad-box p { margin: 0 0 8px 0; font-size: 13px; }
                .ros-ad-box p:first-child { font-size: 15px; }
                .ros-ad-box .button {
                    margin-top: 10px;
                    background: #fff;
                    color: #667eea;
                    border: none;
                    font-weight: 600;
                }
                .ros-ad-box .button:hover {
                    background: #f0f0f1;
                    color: #5a67d8;
                }
                .ros-footer-bottom {
                    margin-top: 20px;
                    padding-top: 15px;
                    border-top: 1px solid rgba(255,255,255,0.2);
                    text-align: center;
                }
                .ros-footer-bottom p { margin: 0; font-size: 12px; opacity: 0.8; }
                @media (max-width: 768px) {
                    .ros-footer-content { flex-direction: column; }
                    .ros-footer-right { flex: 1; width: 100%; }
                }
            </style>

            <h1 style="display:flex;align-items:center;gap:10px;">
                <span class="dashicons dashicons-cloud-upload" style="font-size:30px;width:30px;height:30px;"></span>
                雨云对象存储设置
            </h1>

            <!-- 状态卡片 -->
            <div class="ros-card">
                <div class="ros-status-grid">
                    <div class="ros-status-item <?php echo $plugin_loaded ? 'ros-status-ok' : 'ros-status-warn'; ?>">
                        <strong>插件状态</strong><br>
                        <?php echo $plugin_loaded ? '✅ 已加载' : '⚠️ 请刷新'; ?>
                    </div>
                    <div class="ros-status-item <?php echo !empty($this->options['endpoint']) ? 'ros-status-ok' : 'ros-status-warn'; ?>">
                        <strong>配置状态</strong><br>
                        <?php echo !empty($this->options['endpoint']) ? '✅ 已配置' : '⚠️ 未完成'; ?>
                    </div>
                    <div class="ros-status-item <?php echo !empty($this->options['auto_upload']) ? 'ros-status-ok' : 'ros-status-warn'; ?>">
                        <strong>自动上传</strong><br>
                        <?php echo !empty($this->options['auto_upload']) ? '✅ 已启用' : '⚪ 未启用'; ?>
                    </div>
                    <div class="ros-status-item ros-status-ok">
                        <strong>钩子注册</strong><br>
                        <?php echo count(array_filter($hooks_status)); ?>/3 个已注册
                    </div>
                </div>
            </div>

            <!-- 基本设置 -->
            <div class="ros-card">
                <h2>基本设置</h2>
                <form method="post" action="options.php">
                    <?php
                    settings_fields($this->option_name);
                    ?>
                    <table class="form-table ros-form-table">
                        <tr>
                            <th scope="row">Endpoint 地址</th>
                            <td>
                                <input type="text" name="<?php echo esc_attr($this->option_name); ?>[endpoint]" 
                                       value="<?php echo esc_attr($this->options['endpoint'] ?? ''); ?>" 
                                       placeholder="https://cn-sy1.rains3.com">
                                <p class="description">雨云对象存储的API地址</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Access Key</th>
                            <td>
                                <input type="text" name="<?php echo esc_attr($this->option_name); ?>[access_key]" 
                                       value="<?php echo esc_attr($this->options['access_key'] ?? ''); ?>">
                                <p class="description">在雨云ROS控制台获取</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Secret Key</th>
                            <td>
                                <input type="password" name="<?php echo esc_attr($this->option_name); ?>[secret_key]" 
                                       value="<?php echo esc_attr($this->options['secret_key'] ?? ''); ?>">
                                <p class="description">在雨云ROS控制台获取</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">存储桶名称</th>
                            <td>
                                <input type="text" name="<?php echo esc_attr($this->option_name); ?>[bucket_name]" 
                                       value="<?php echo esc_attr($this->options['bucket_name'] ?? ''); ?>">
                                <p class="description">Bucket名称</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">访问URL前缀</th>
                            <td>
                                <input type="text" name="<?php echo esc_attr($this->option_name); ?>[url_prefix]" 
                                       value="<?php echo esc_attr($this->options['url_prefix'] ?? ''); ?>" 
                                       placeholder="https://cdn.yourdomain.com">
                                <p class="description">自定义CDN域名，留空则使用默认域名</p>
                            </td>
                        </tr>
                    </table>

                    <h3 style="margin-top:30px;">上传选项</h3>
                    <table class="form-table ros-form-table">
                        <tr>
                            <th scope="row">自动上传</th>
                            <td>
                                <label class="ros-switch">
                                    <input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[auto_upload]" value="1" 
                                           <?php checked('1', $this->options['auto_upload'] ?? ''); ?>>
                                    <span class="ros-slider"></span>
                                </label>
                                <span style="margin-left:10px;">上传媒体时自动同步到对象存储</span>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">删除本地文件</th>
                            <td>
                                <label class="ros-switch">
                                    <input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[delete_local]" value="1" 
                                           <?php checked('1', $this->options['delete_local'] ?? ''); ?>>
                                    <span class="ros-slider"></span>
                                </label>
                                <span style="margin-left:10px;">上传成功后删除本地文件（节省空间）</span>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">文件重命名</th>
                            <td>
                                <select name="<?php echo esc_attr($this->option_name); ?>[rename_rule]">
                                    <option value="" <?php selected($this->options['rename_rule'] ?? '', ''); ?>>保持原文件名</option>
                                    <option value="random" <?php selected($this->options['rename_rule'] ?? '', 'random'); ?>>随机字符串</option>
                                    <option value="date" <?php selected($this->options['rename_rule'] ?? '', 'date'); ?>>日期时间</option>
                                    <option value="hash" <?php selected($this->options['rename_rule'] ?? '', 'hash'); ?>>文件哈希</option>
                                    <option value="sequence" <?php selected($this->options['rename_rule'] ?? '', 'sequence'); ?>>序号</option>
                                </select>
                                <p class="description">选择文件重命名规则</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">自定义文件夹</th>
                            <td>
                                <input type="text" name="<?php echo esc_attr($this->option_name); ?>[custom_folder]" 
                                       value="<?php echo esc_attr($this->options['custom_folder'] ?? ''); ?>" 
                                       placeholder="如: images 或 uploads/{year}/{month}">
                                <p class="description">留空使用默认 年/月 结构。支持变量: {year}, {month}, {day}</p>
                            </td>
                        </tr>
                    </table>
                    <?php submit_button('保存设置'); ?>
                </form>
            </div>

            <!-- 测试与调试 -->
            <div class="ros-card">
                <h2 class="ros-section-toggle" onclick="this.classList.toggle('active');this.nextElementSibling.classList.toggle('active');">
                    测试与调试
                </h2>
                <div class="ros-section-content">
                    <p style="margin-bottom:15px;">
                        <strong>测试连接：</strong>点击按钮测试与对象存储的连接是否正常。
                    </p>
                    <div class="ros-btn-group">
                        <form method="post" style="display:inline;">
                            <?php wp_nonce_field('rainyun_test_upload'); ?>
                            <input type="hidden" name="test_upload" value="1">
                            <button type="submit" class="button button-secondary">测试连接</button>
                        </form>
                        <?php if (isset($_POST['test_upload']) && check_admin_referer('rainyun_test_upload')): ?>
                            <div style="margin-left:15px;"><?php $this->test_upload(); ?></div>
                        <?php endif; ?>
                    </div>

                    <hr style="margin:20px 0;">

                    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:15px;">
                        <div>
                            <strong>调试日志</strong>
                            <span style="color:#666;font-weight:normal;margin-left:10px;">
                                状态: <?php echo $debug_enabled ? '<span style="color:green">已开启</span>' : '<span style="color:#999">已关闭</span>'; ?>
                            </span>
                        </div>
                        <form method="post" style="display:flex;gap:10px;">
                            <?php wp_nonce_field('rainyun_toggle_debug'); ?>
                            <button type="submit" name="toggle_debug" class="button">
                                <?php echo $debug_enabled ? '关闭调试' : '开启调试'; ?>
                            </button>
                            <?php if ($debug_enabled): ?>
                                <?php wp_nonce_field('rainyun_clear_log'); ?>
                                <button type="submit" name="clear_log" class="button">清除日志</button>
                            <?php endif; ?>
                        </form>
                    </div>

                    <?php if ($debug_enabled): ?>
                        <?php
                        $logs = get_transient('rainyun_ros_debug_log') ?: [];
                        if (empty($logs)): ?>
                            <p style="color:#666;">暂无日志记录，请上传一张图片测试。</p>
                        <?php else: ?>
                            <div style="max-height:400px;overflow:auto;">
                                <table class="ros-log-table">
                                    <thead>
                                        <tr>
                                            <th style="width:80px;">时间</th>
                                            <th style="width:200px;">消息</th>
                                            <th>数据</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($logs as $log): ?>
                                            <tr>
                                                <td><?php echo esc_html($log['time']); ?></td>
                                                <td><?php echo esc_html($log['message']); ?></td>
                                                <td>
                                                    <?php if (!empty($log['data'])): ?>
                                                        <pre><?php echo esc_html(json_encode($log['data'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); ?></pre>
                                                    <?php else: ?>
                                                        <span style="color:#999;">-</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    <?php else: ?>
                        <p style="color:#999;">调试日志已关闭。开启后将记录上传操作的详细信息。</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- 使用说明 -->
            <div class="ros-card">
                <h2 class="ros-section-toggle" onclick="this.classList.toggle('active');this.nextElementSibling.classList.toggle('active');">
                    使用说明
                </h2>
                <div class="ros-section-content">
                    <ol style="padding-left:20px;">
                        <li>在雨云控制台创建对象存储实例</li>
                        <li>获取 <code>Access Key</code> 和 <code>Secret Key</code></li>
                        <li>创建存储桶(Bucket)</li>
                        <li>填写上方配置并保存</li>
                        <li>启用"自动上传"选项</li>
                        <li>上传图片时会自动同步到对象存储</li>
                    </ol>
                    <p><strong>注意事项：</strong></p>
                    <ul style="list-style:disc;padding-left:20px;">
                        <li>如遇到中文文件名问题，建议开启文件重命名功能</li>
                        <li>删除本地文件选项可节省服务器空间，但请确保对象存储正常工作</li>
                        <li>如有CDN域名，请填写访问URL前缀以加速访问</li>
                    </ul>
                </div>
            </div>

            <!-- 版权与推广 -->
            <div class="ros-card ros-footer">
                <div class="ros-footer-content">
                    <div class="ros-footer-left">
                        <p class="ros-copyright">
                            <span class="dashicons dashicons-cloud-upload"></span>
                            <strong>雨云对象存储上传</strong> v1.0.3
                        </p>
                        <p class="ros-links">
                            <a href="https://www.rainyun.com/MzQ0MTA=_" target="_blank" class="ros-link-btn">
                                <span class="dashicons dashicons-admin-site"></span> 雨云官网
                            </a>
                            <a href="https://www.rainyun.com/docs/category/ros" target="_blank" class="ros-link-btn">
                                <span class="dashicons dashicons-book"></span> 使用文档
                            </a>
                            <a href="https://github.com/OOIUa/rainyun-ros-upload-wp" target="_blank" class="ros-link-btn">
                                <span class="dashicons dashicons-editor-code"></span> GitHub
                            </a>
                        </p>
                    </div>
                    <div class="ros-footer-right">
                        <div class="ros-ad-box">
                            <p><strong>推荐：雨云对象存储</strong></p>
                            <a href="https://www.rainyun.com/MzQ0MTA=_" target="_blank" class="button button-primary">
                                立即体验
                            </a>
                        </div>
                    </div>
                </div>
                <div class="ros-footer-bottom">
                    <p>© <?php echo date('Y'); ?> 雨云对象存储上传插件 | Made By OOIU!</p>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * 测试上传
     */
    private function test_upload()
    {
        $result = $this->upload_to_ros(
            'test_' . time() . '.txt',
            'This is a test file from WordPress.'
        );

        if (is_wp_error($result)) {
            echo '<div class="notice notice-error"><p>测试失败: ' . esc_html($result->get_error_message()) . '</p></div>';
        } else {
            echo '<div class="notice notice-success"><p>测试成功! 文件已上传到: ' . esc_html($result) . '</p></div>';
        }
    }

    /**
     * 插件操作链接
     */
    public function add_plugin_action_links($links)
    {
        $settings_link = '<a href="options-general.php?page=rainyun-ros-uploader">设置</a>';
        array_unshift($links, $settings_link);
        return $links;
    }

    /**
     * 拦截上传 - 直接上传到对象存储
     */
    public function intercept_upload($file)
    {
        $this->log('intercept_upload 触发', ['file' => $file['name'] ?? 'unknown', 'type' => $file['type'] ?? 'unknown']);

        // 检查是否启用自动上传
        if (empty($this->options['auto_upload'])) {
            $this->log('自动上传未启用');
            return $file;
        }

        // 检查必要配置
        if (empty($this->options['endpoint']) || empty($this->options['access_key']) || 
            empty($this->options['secret_key']) || empty($this->options['bucket_name'])) {
            $this->log('配置不完整', [
                'has_endpoint' => !empty($this->options['endpoint']),
                'has_access_key' => !empty($this->options['access_key']),
                'has_secret_key' => !empty($this->options['secret_key']),
                'has_bucket' => !empty($this->options['bucket_name'])
            ]);
            return $file;
        }

        // 只处理图片
        if (!isset($file['type']) || strpos($file['type'], 'image/') !== 0) {
            $this->log('不是图片文件，跳过');
            return $file;
        }

        // 检查文件是否有效
        if (!is_uploaded_file($file['tmp_name'])) {
            $this->log('文件不是有效上传');
            return $file;
        }

        // 读取临时文件内容
        $file_content = file_get_contents($file['tmp_name']);
        if ($file_content === false) {
            $this->log('读取临时文件失败');
            return $file;
        }

        // 生成对象存储路径（使用新的命名规则）
        $object_key = $this->generate_object_key($file['name'], $file_content);
        $filename = basename($object_key);

        $this->log('准备上传到对象存储', ['object_key' => $object_key, 'filename' => $filename, 'size' => strlen($file_content)]);

        // 上传到对象存储
        $result = $this->upload_to_ros($object_key, $file_content, $file['type']);

        if (is_wp_error($result)) {
            $this->log('上传失败', ['error' => $result->get_error_message()]);
            // 上传失败，继续使用本地上传
            return $file;
        }

        $this->log('上传成功', ['url' => $result]);

        // 记录上传成功的文件信息
        $this->uploading_files[$file['tmp_name']] = [
            'object_key' => $object_key,
            'url' => $result,
            'ros_url' => $result,
            'filename' => $filename,
            'original_name' => $file['name'],
        ];
        
        // 修改上传的文件名，让WordPress使用新文件名保存
        $file['name'] = $filename;

        return $file;
    }

    /**
     * 处理上传后的文件
     */
    public function handle_upload($upload, $context = 'upload')
    {
        $this->log('handle_upload 触发', [
            'file' => $upload['file'] ?? 'unknown',
            'url' => $upload['url'] ?? 'unknown',
            'type' => $upload['type'] ?? 'unknown',
            'has_error' => isset($upload['error']) && $upload['error']
        ]);

        if (isset($upload['error']) && $upload['error']) {
            return $upload;
        }

        if (!isset($upload['file']) || !isset($upload['type'])) {
            return $upload;
        }

        // 检查是否启用自动上传
        if (empty($this->options['auto_upload'])) {
            return $upload;
        }

        // 检查必要配置
        if (empty($this->options['endpoint']) || empty($this->options['access_key']) || 
            empty($this->options['secret_key']) || empty($this->options['bucket_name'])) {
            return $upload;
        }

        // 只处理图片
        if (strpos($upload['type'], 'image/') !== 0) {
            return $upload;
        }

        // 检查是否有对应的对象存储信息
        $file_path = $upload['file'];
        $file_name = basename($file_path);
        $found = false;
        $object_key = null;
        $ros_url = null;

        $this->log('检查上传文件匹配', [
            'file_path' => $file_path,
            'uploading_files_count' => count($this->uploading_files)
        ]);

        foreach ($this->uploading_files as $tmp_name => $info) {
            $this->log('匹配检查', [
                'tmp_name' => $tmp_name,
                'info_filename' => $info['filename'] ?? 'unknown',
                'file_name' => $file_name
            ]);
            
            // 通过文件名匹配
            if (isset($info['filename']) && $info['filename'] === $file_name) {
                $found = true;
                $object_key = $info['object_key'];
                $ros_url = $info['ros_url'];
                $this->log('文件名匹配成功');
                break;
            }
            
            if (isset($info['original_name']) && $info['original_name'] === $file_name) {
                $found = true;
                $object_key = $info['object_key'];
                $ros_url = $info['ros_url'];
                $this->log('original_name匹配成功');
                break;
            }
            
            if (isset($info['object_key']) && basename($info['object_key']) === $file_name) {
                $found = true;
                $object_key = $info['object_key'];
                $ros_url = $info['ros_url'];
                $this->log('object_key匹配成功');
                break;
            }
        }

        // 如果之前的预上传没有成功，尝试现在上传
        if (!$found) {
            $this->log('预上传未找到，尝试直接上传');
            
            $file_content = @file_get_contents($file_path);
            if ($file_content !== false) {
                // 使用新的命名规则生成object_key
                $object_key = $this->generate_object_key($file_name, $file_content);
                
                $this->log('直接上传到对象存储', ['object_key' => $object_key]);
                
                $result = $this->upload_to_ros($object_key, $file_content, $upload['type']);
                if (!is_wp_error($result)) {
                    $found = true;
                    $ros_url = $result;
                    $this->log('直接上传成功');
                } else {
                    $this->log('直接上传失败', ['error' => $result->get_error_message()]);
                }
            }
        }

        if (!$found) {
            $this->log('未找到对象存储信息，使用本地');
            return $upload;
        }

        // 更新URL
        if (!empty($this->options['url_prefix'])) {
            $upload['url'] = trailingslashit($this->options['url_prefix']) . $object_key;
        } else {
            $upload['url'] = $ros_url;
        }

        $this->log('URL已更新', ['new_url' => $upload['url']]);

        // 将对象存储信息附加到返回数据中，用于后续保存
        $upload['ros_key'] = $object_key;
        $upload['ros_url'] = $ros_url;
        
        // 标记为已上传到ROS，防止on_add_attachment重复处理
        $this->uploaded_to_ros[$file_path] = $object_key;

        // 删除本地文件
        if (!empty($this->options['delete_local']) && file_exists($file_path)) {
            @unlink($file_path);
            $this->log('本地文件已删除');
        }

        return $upload;
    }

    /**
     * 替换附件URL
     */
    public function replace_attachment_url($url, $attachment_id)
    {
        if (empty($this->options['auto_upload'])) {
            return $url;
        }

        $ros_key = get_post_meta($attachment_id, 'rainyun_ros_key', true);
        if (empty($ros_key)) {
            return $url;
        }

        if (!empty($this->options['url_prefix'])) {
            return trailingslashit($this->options['url_prefix']) . $ros_key;
        }

        return trailingslashit(rtrim($this->options['endpoint'], '/')) . $this->options['bucket_name'] . '/' . $ros_key;
    }

    /**
     * 替换附件src
     */
    public function replace_attachment_src($image, $attachment_id, $size, $icon)
    {
        if (empty($this->options['auto_upload'])) {
            return $image;
        }

        $ros_key = get_post_meta($attachment_id, 'rainyun_ros_key', true);
        if (empty($ros_key)) {
            return $image;
        }

        // 构建对象存储URL
        if (!empty($this->options['url_prefix'])) {
            $base_url = trailingslashit($this->options['url_prefix']);
        } else {
            $base_url = trailingslashit(rtrim($this->options['endpoint'], '/')) . $this->options['bucket_name'] . '/';
        }

        // 处理缩略图
        if ($size && $size !== 'full') {
            $metadata = wp_get_attachment_metadata($attachment_id);
            if ($metadata && isset($metadata['sizes'][$size])) {
                $size_file = $metadata['sizes'][$size]['file'];
                $dir = dirname($ros_key);
                $ros_size_key = ($dir !== '.') ? $dir . '/' . $size_file : $size_file;
                
                if (isset($image[0])) {
                    $image[0] = $base_url . $ros_size_key;
                }
                return $image;
            }
        }

        if (isset($image[0])) {
            $image[0] = $base_url . $ros_key;
        }

        return $image;
    }

    /**
     * 保存ROS key到附件meta
     */
    public function save_ros_key($attachment_id)
    {
        $file = get_attached_file($attachment_id);
        
        $this->log('save_ros_key 触发', [
            'attachment_id' => $attachment_id,
            'file' => $file
        ]);
        
        if (!$file) {
            return;
        }

        $file_name = basename($file);
        $found = false;
        $object_key = null;

        // 首先检查 uploaded_to_ros（handle_upload已处理的情况）
        if (isset($this->uploaded_to_ros[$file])) {
            $object_key = $this->uploaded_to_ros[$file];
            update_post_meta($attachment_id, 'rainyun_ros_key', $object_key);
            $this->log('ROS key已保存(来自uploaded_to_ros)', ['attachment_id' => $attachment_id, 'object_key' => $object_key]);
            return;
        }

        // 检查是否有正在上传的文件信息
        foreach ($this->uploading_files as $tmp_name => $info) {
            if (isset($info['filename']) && $info['filename'] === $file_name) {
                $object_key = $info['object_key'];
                update_post_meta($attachment_id, 'rainyun_ros_key', $object_key);
                $this->log('ROS key已保存', ['attachment_id' => $attachment_id, 'object_key' => $object_key]);
                $found = true;
                break;
            }
            if (isset($info['original_name']) && $info['original_name'] === $file_name) {
                $object_key = $info['object_key'];
                update_post_meta($attachment_id, 'rainyun_ros_key', $object_key);
                $this->log('ROS key已保存(匹配original_name)', ['attachment_id' => $attachment_id, 'object_key' => $object_key]);
                $found = true;
                break;
            }
        }
        
        if (!$found) {
            $this->log('未找到匹配的ROS信息', ['file_name' => $file_name, 'uploaded_to_ros' => $this->uploaded_to_ros]);
        }
    }

    /**
     * 附件添加时的备用处理 - 确保文件上传到对象存储
     */
    public function on_add_attachment($attachment_id)
    {
        $this->log('on_add_attachment 触发', ['attachment_id' => $attachment_id]);
        
        // 检查是否启用自动上传
        if (empty($this->options['auto_upload'])) {
            return;
        }
        
        // 检查是否已经有ROS key
        $existing_key = get_post_meta($attachment_id, 'rainyun_ros_key', true);
        if (!empty($existing_key)) {
            $this->log('已有ROS key，跳过', ['key' => $existing_key]);
            return;
        }
        
        $file = get_attached_file($attachment_id);
        if (!$file) {
            $this->log('文件路径为空');
            return;
        }
        
        // 检查文件是否已被handle_upload处理（可能已删除本地文件）
        $file_name = basename($file);
        foreach ($this->uploaded_to_ros as $path => $key) {
            if (basename($path) === $file_name || $path === $file) {
                // 文件已被处理，直接保存key
                update_post_meta($attachment_id, 'rainyun_ros_key', $key);
                $this->log('文件已在handle_upload中处理，保存ROS key', ['key' => $key]);
                return;
            }
        }
        
        // 检查本地文件是否存在
        if (!file_exists($file)) {
            $this->log('本地文件不存在，可能已被删除', ['file' => $file]);
            return;
        }
        
        // 检查文件类型
        $mime_type = get_post_mime_type($attachment_id);
        if (strpos($mime_type, 'image/') !== 0) {
            $this->log('不是图片，跳过', ['mime' => $mime_type]);
            return;
        }
        
        // 读取文件内容
        $file_content = @file_get_contents($file);
        if ($file_content === false) {
            $this->log('读取文件失败');
            return;
        }
        
        // 生成新的对象存储路径（使用新的命名规则）
        $original_filename = basename($file);
        $object_key = $this->generate_object_key($original_filename, $file_content);
        
        $this->log('备用上传：准备上传到对象存储', [
            'original' => $original_filename,
            'object_key' => $object_key,
            'size' => strlen($file_content)
        ]);
        
        // 上传到对象存储
        $result = $this->upload_to_ros($object_key, $file_content, $mime_type);
        
        if (is_wp_error($result)) {
            $this->log('备用上传失败', ['error' => $result->get_error_message()]);
            return;
        }
        
        // 保存ROS key
        update_post_meta($attachment_id, 'rainyun_ros_key', $object_key);
        $this->log('备用上传成功', ['url' => $result, 'object_key' => $object_key]);
        
        // 删除本地文件
        if (!empty($this->options['delete_local'])) {
            @unlink($file);
            $this->log('本地文件已删除');
        }
    }

    /**
     * 处理缩略图上传
     */
    public function handle_thumbnails($metadata, $attachment_id)
    {
        if (empty($this->options['auto_upload'])) {
            return $metadata;
        }

        $ros_key = get_post_meta($attachment_id, 'rainyun_ros_key', true);
        if (empty($ros_key)) {
            return $metadata;
        }

        if (!isset($metadata['sizes']) || !is_array($metadata['sizes'])) {
            return $metadata;
        }

        $upload_dir = wp_upload_dir();
        $base_dir = $upload_dir['basedir'];
        $dir = dirname($ros_key);

        foreach ($metadata['sizes'] as $size => $size_info) {
            $file_path = $base_dir . '/' . ($dir !== '.' ? $dir . '/' : '') . $size_info['file'];
            
            if (!file_exists($file_path)) {
                continue;
            }

            $file_content = file_get_contents($file_path);
            if ($file_content === false) {
                continue;
            }

            $size_key = ($dir !== '.') ? $dir . '/' . $size_info['file'] : $size_info['file'];
            $mime_type = 'image/' . pathinfo($size_info['file'], PATHINFO_EXTENSION);
            
            $result = $this->upload_to_ros($size_key, $file_content, $mime_type);

            if (!is_wp_error($result) && !empty($this->options['delete_local'])) {
                @unlink($file_path);
            }
        }

        return $metadata;
    }

    /**
     * 从ROS删除文件
     */
    public function delete_from_ros($attachment_id)
    {
        $object_key = get_post_meta($attachment_id, 'rainyun_ros_key', true);
        
        if (empty($object_key)) {
            return;
        }

        $this->delete_object($object_key);
        
        // 删除缩略图
        $metadata = wp_get_attachment_metadata($attachment_id);
        if ($metadata && isset($metadata['sizes'])) {
            $dir = dirname($object_key);
            foreach ($metadata['sizes'] as $size) {
                $size_key = ($dir !== '.') ? $dir . '/' . $size['file'] : $size['file'];
                $this->delete_object($size_key);
            }
        }
    }

    /**
     * 上传到ROS (S3兼容)
     */
    private function upload_to_ros($object_key, $content, $content_type = 'application/octet-stream')
    {
        $endpoint = rtrim($this->options['endpoint'], '/');
        $bucket = $this->options['bucket_name'];
        $access_key = $this->options['access_key'];
        $secret_key = $this->options['secret_key'];

        // 对object_key进行URL编码（处理中文文件名）
        $encoded_object_key = implode('/', array_map('rawurlencode', explode('/', $object_key)));
        
        // 构建URL
        $url = $endpoint . '/' . $bucket . '/' . $encoded_object_key;
        $host = parse_url($endpoint, PHP_URL_HOST);

        // AWS Signature Version 4
        $region = 'cn-sy1'; // 默认区域
        $service = 's3';
        $method = 'PUT';
        $date = gmdate('Ymd\THis\Z');
        $date_short = gmdate('Ymd');

        // 创建规范请求 - 注意：签名中的URI需要编码
        $canonical_uri = '/' . $bucket . '/' . $encoded_object_key;
        $canonical_querystring = '';
        
        // payload hash
        $payload_hash = hash('sha256', $content);
        
        // 规范头部 - 注意顺序和格式
        $canonical_headers = "host:" . $host . "\n" .
                            "x-amz-content-sha256:" . $payload_hash . "\n" .
                            "x-amz-date:" . $date . "\n";
        $signed_headers = 'host;x-amz-content-sha256;x-amz-date';

        $canonical_request = $method . "\n" .
                            $canonical_uri . "\n" .
                            $canonical_querystring . "\n" .
                            $canonical_headers . "\n" .
                            $signed_headers . "\n" .
                            $payload_hash;

        // 创建待签名字符串
        $credential_scope = $date_short . '/' . $region . '/' . $service . '/aws4_request';
        $canonical_request_hash = hash('sha256', $canonical_request);
        $string_to_sign = "AWS4-HMAC-SHA256\n" .
                         $date . "\n" .
                         $credential_scope . "\n" .
                         $canonical_request_hash;

        // 计算签名
        $k_date = hash_hmac('sha256', $date_short, 'AWS4' . $secret_key, true);
        $k_region = hash_hmac('sha256', $region, $k_date, true);
        $k_service = hash_hmac('sha256', $service, $k_region, true);
        $k_signing = hash_hmac('sha256', 'aws4_request', $k_service, true);
        $signature = hash_hmac('sha256', $string_to_sign, $k_signing);

        // 创建授权头
        $authorization_header = "AWS4-HMAC-SHA256 " .
                               "Credential=" . $access_key . "/" . $credential_scope . ", " .
                               "SignedHeaders=" . $signed_headers . ", " .
                               "Signature=" . $signature;

        // 发送请求
        $args = [
            'method' => 'PUT',
            'headers' => [
                'Host' => $host,
                'Authorization' => $authorization_header,
                'x-amz-date' => $date,
                'x-amz-content-sha256' => $payload_hash,
                'Content-Type' => $content_type,
            ],
            'body' => $content,
            'timeout' => 60,
        ];

        $this->log('S3请求详情', [
            'url' => $url,
            'method' => $method,
            'object_key' => $object_key,
            'encoded_key' => $encoded_object_key,
            'content_length' => strlen($content)
        ]);

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        
        $this->log('S3响应', [
            'code' => $code,
            'body_preview' => substr($body, 0, 500)
        ]);
        
        if ($code >= 200 && $code < 300) {
            return $url;
        }

        return new WP_Error(
            'upload_failed',
            '上传失败: HTTP ' . $code . ' - ' . $body
        );
    }

    /**
     * 删除对象
     */
    private function delete_object($object_key)
    {
        $endpoint = rtrim($this->options['endpoint'], '/');
        $bucket = $this->options['bucket_name'];
        $access_key = $this->options['access_key'];
        $secret_key = $this->options['secret_key'];

        $url = $endpoint . '/' . $bucket . '/' . $object_key;
        $host = parse_url($endpoint, PHP_URL_HOST);

        $region = 'cn-sy1';
        $service = 's3';
        $method = 'DELETE';
        $date = gmdate('Ymd\THis\Z');
        $date_short = gmdate('Ymd');

        $canonical_uri = '/' . $bucket . '/' . $object_key;
        $canonical_querystring = '';
        $canonical_headers = "host:" . $host . "\n" .
                            "x-amz-content-sha256:" . hash('sha256', '') . "\n" .
                            "x-amz-date:" . $date . "\n";
        $signed_headers = 'host;x-amz-content-sha256;x-amz-date';
        $payload_hash = hash('sha256', '');

        $canonical_request = $method . "\n" .
                            $canonical_uri . "\n" .
                            $canonical_querystring . "\n" .
                            $canonical_headers . "\n" .
                            $signed_headers . "\n" .
                            $payload_hash;

        $credential_scope = $date_short . '/' . $region . '/' . $service . '/aws4_request';
        $canonical_request_hash = hash('sha256', $canonical_request);
        $string_to_sign = "AWS4-HMAC-SHA256\n" .
                         $date . "\n" .
                         $credential_scope . "\n" .
                         $canonical_request_hash;

        $k_date = hash_hmac('sha256', $date_short, 'AWS4' . $secret_key, true);
        $k_region = hash_hmac('sha256', $region, $k_date, true);
        $k_service = hash_hmac('sha256', $service, $k_region, true);
        $k_signing = hash_hmac('sha256', 'aws4_request', $k_service, true);
        $signature = hash_hmac('sha256', $string_to_sign, $k_signing);

        $authorization_header = "AWS4-HMAC-SHA256 " .
                               "Credential=" . $access_key . "/" . $credential_scope . ", " .
                               "SignedHeaders=" . $signed_headers . ", " .
                               "Signature=" . $signature;

        $args = [
            'method' => 'DELETE',
            'headers' => [
                'Host' => $host,
                'Authorization' => $authorization_header,
                'x-amz-date' => $date,
                'x-amz-content-sha256' => $payload_hash,
            ],
            'timeout' => 30,
        ];

        wp_remote_request($url, $args);
    }
}

// 初始化插件
new RainyunROSUploader();
