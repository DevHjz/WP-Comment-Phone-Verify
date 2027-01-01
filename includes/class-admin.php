<?php

if (!defined('ABSPATH')) {
    exit;
}

class DPV_Admin {
    private $aliyun_templates = array(
        '100001' => array(
            'name' => '登录/注册模板',
            'content' => '您的验证码为${code}。尊敬的客户，以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        ),
        '100002' => array(
            'name' => '修改绑定手机号模板',
            'content' => '尊敬的客户，您正在进行修改手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        ),
        '100003' => array(
            'name' => '重置密码模板',
            'content' => '尊敬的客户，您正在进行重置密码操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        ),
        '100004' => array(
            'name' => '绑定新手机号模板',
            'content' => '尊敬的客户，您正在进行绑定手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        ),
        '100005' => array(
            'name' => '验证绑定手机号模板',
            'content' => '尊敬的客户，您正在验证绑定手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。',
        ),
    );

    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('admin_post_dpv_recreate_tables', array($this, 'handle_recreate_tables'));
        add_filter('manage_edit-comments_columns', array($this, 'add_comment_phone_column'));
        add_action('manage_comments_custom_column', array($this, 'show_comment_phone_column'), 10, 2);
        add_action('admin_notices', array($this, 'check_database_status'));
    }

    public function add_admin_menu() {
        add_options_page(
            '手机验证设置',
            '手机验证',
            'manage_options',
            'dpv-settings',
            array($this, 'admin_page')
        );
    }

    public function register_settings() {
        register_setting('dpv_settings_group', 'dpv_sms_provider', array('sanitize_callback' => array($this, 'sanitize_provider')));
        register_setting('dpv_settings_group', 'dpv_code_generator', array('sanitize_callback' => array($this, 'sanitize_generator')));
        register_setting('dpv_settings_group', 'dpv_template_id', array('sanitize_callback' => array($this, 'sanitize_spug_template')));
        register_setting('dpv_settings_group', 'dpv_aliyun_access_key_id', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('dpv_settings_group', 'dpv_aliyun_access_key_secret', array('sanitize_callback' => array($this, 'sanitize_aliyun_secret')));
        register_setting('dpv_settings_group', 'dpv_aliyun_sign_name', array('sanitize_callback' => 'sanitize_text_field'));
        register_setting('dpv_settings_group', 'dpv_aliyun_scheme_name', array('sanitize_callback' => array($this, 'sanitize_scheme_name')));
        register_setting('dpv_settings_group', 'dpv_aliyun_template_code', array('sanitize_callback' => array($this, 'sanitize_aliyun_template')));
        register_setting('dpv_settings_group', 'dpv_aliyun_valid_minutes', array('sanitize_callback' => array($this, 'sanitize_valid_minutes')));
        register_setting('dpv_settings_group', 'dpv_aliyun_interval_seconds', array('sanitize_callback' => array($this, 'sanitize_aliyun_interval')));
        register_setting('dpv_settings_group', 'dpv_blacklist_prefixes', array('sanitize_callback' => array($this, 'sanitize_prefixes')));
        register_setting('dpv_settings_group', 'dpv_daily_limit', array('sanitize_callback' => array($this, 'sanitize_daily_limit')));
        register_setting('dpv_settings_group', 'dpv_ip_limit_minutes', array('sanitize_callback' => array($this, 'sanitize_limit_minutes')));
        register_setting('dpv_settings_group', 'dpv_phone_limit_minutes', array('sanitize_callback' => array($this, 'sanitize_limit_minutes')));
    }

    public function sanitize_provider($value) {
        return in_array($value, array('spug', 'aliyun'), true) ? $value : 'spug';
    }

    public function sanitize_generator($value) {
        return in_array($value, array('plugin', 'aliyun'), true) ? $value : 'plugin';
    }

    public function sanitize_spug_template($value) {
        $value = trim(sanitize_text_field((string) $value));
        if ($value === '' || !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $value)) {
            return (string) get_option('dpv_template_id', '');
        }
        return $value;
    }

    public function sanitize_aliyun_secret($value) {
        if (current_user_can('manage_options') && isset($_POST['dpv_aliyun_clear_secret']) && (string) wp_unslash($_POST['dpv_aliyun_clear_secret']) === '1') {
            return '';
        }
        $value = trim((string) $value);
        return $value === '' ? (string) get_option('dpv_aliyun_access_key_secret', '') : sanitize_text_field($value);
    }

    public function sanitize_scheme_name($value) {
        $value = trim(sanitize_text_field((string) $value));
        return function_exists('mb_substr') ? mb_substr($value, 0, 20) : substr($value, 0, 20);
    }

    public function sanitize_aliyun_template($value) {
        $value = (string) $value;
        return array_key_exists($value, $this->aliyun_templates) ? $value : '100001';
    }

    public function sanitize_valid_minutes($value) {
        return max(1, min(30, absint($value)));
    }

    public function sanitize_aliyun_interval($value) {
        return max(60, min(3600, absint($value)));
    }

    public function sanitize_prefixes($value) {
        $prefixes = array_filter(array_map('trim', explode(',', sanitize_text_field((string) $value))));
        $prefixes = array_values(array_unique(array_filter($prefixes, function ($prefix) {
            return preg_match('/^\d{3}$/', $prefix) === 1;
        })));
        return implode(',', $prefixes);
    }

    public function sanitize_daily_limit($value) {
        return max(1, min(100, absint($value)));
    }

    public function sanitize_limit_minutes($value) {
        return max(1, min(60, absint($value)));
    }

    public function enqueue_admin_scripts($hook) {
        if ($hook !== 'settings_page_dpv-settings') {
            return;
        }

        wp_enqueue_style('dpv-admin-style', DPV_PLUGIN_URL . 'assets/css/admin.css', array(), DPV_VERSION);
        wp_enqueue_script('dpv-admin-script', DPV_PLUGIN_URL . 'assets/js/admin.js', array('jquery'), DPV_VERSION, true);
    }

    public function add_comment_phone_column($columns) {
        $columns['phone'] = '手机号';
        return $columns;
    }

    public function show_comment_phone_column($column, $comment_id) {
        if ($column !== 'phone') {
            return;
        }

        $phone = DPV_Database::get_comment_phone($comment_id);
        if (!$phone) {
            echo '<span style="color:#999">未验证</span>';
            return;
        }

        if (current_user_can('manage_options')) {
            echo '<span>' . esc_html($phone) . '</span>';
        } else {
            echo '<span>' . esc_html(substr($phone, 0, 3) . '****' . substr($phone, -4)) . '</span>';
        }
    }

    public function check_database_status() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'settings_page_dpv-settings') {
            return;
        }

        global $wpdb;
        $missing_tables = array();
        foreach ($this->get_tables() as $suffix => $description) {
            $table_name = $wpdb->prefix . $suffix;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name)) !== $table_name) {
                $missing_tables[] = $description . ' (' . $table_name . ')';
            }
        }

        if ($missing_tables) {
            echo '<div class="notice notice-error"><p><strong>手机验证插件数据库错误：</strong><br>';
            echo esc_html(implode('；', $missing_tables));
            echo '<br>请停用并重新激活插件，或使用下方数据库修复操作。</p></div>';
        }
    }

    public function admin_page() {
        if (!current_user_can('manage_options')) {
            wp_die('您没有权限访问此页面。');
        }

        $provider = get_option('dpv_sms_provider', 'spug');
        $generator = get_option('dpv_code_generator', 'plugin');
        $template_code = (string) get_option('dpv_aliyun_template_code', '100001');
        $template = isset($this->aliyun_templates[$template_code]) ? $this->aliyun_templates[$template_code] : $this->aliyun_templates['100001'];
        $secret_configured = $this->has_saved_or_environment_secret();
        ?>
        <div class="wrap">
            <h1>手机验证设置</h1>
            <?php $this->show_database_status(); ?>
            <?php if (isset($_GET['dpv_tables_recreated']) && (string) wp_unslash($_GET['dpv_tables_recreated']) === '1') : ?>
                <div class="notice notice-success is-dismissible"><p>数据库表已重新创建。</p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('dpv_settings_group'); ?>
                <h2>短信服务</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="dpv_sms_provider">短信发送通道</label></th>
                        <td>
                            <select id="dpv_sms_provider" name="dpv_sms_provider">
                                <option value="spug" <?php selected($provider, 'spug'); ?>>Spug 推送</option>
                                <option value="aliyun" <?php selected($provider, 'aliyun'); ?>>阿里云短信认证（个人开发者）</option>
                            </select>
                            <p class="description">选择一个实际发送通道；验证码和手机号频率限制均由本插件继续执行。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_template_id">Spug 短信模板 ID</label></th>
                        <td>
                            <input id="dpv_template_id" type="text" name="dpv_template_id" value="<?php echo esc_attr(get_option('dpv_template_id', '')); ?>" class="regular-text" autocomplete="off" />
                            <p class="description">仅在选择 Spug 通道时使用。模板 ID 仅允许字母、数字、下划线和连字符。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_code_generator">验证码由谁生成</label></th>
                        <td>
                            <select id="dpv_code_generator" name="dpv_code_generator">
                                <option value="plugin" <?php selected($generator, 'plugin'); ?>>本插件生成并传给阿里云（默认）</option>
                                <option value="aliyun" <?php selected($generator, 'aliyun'); ?>>阿里云生成并由阿里云核验</option>
                            </select>
                            <p class="description">仅在阿里云通道下生效。插件生成时由本站安全保存并核验；阿里云生成时使用 SendSmsVerifyCode 和 CheckSmsVerifyCode。</p>
                        </td>
                    </tr>
                </table>

                <h2>阿里云号码认证服务（PNVS）</h2>
                <p>个人实名认证账号可使用号码认证服务的系统赠送签名和模板。AccessKey 只用于服务器端 SDK 调用，页面不回显已保存的 Secret。</p>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="dpv_aliyun_access_key_id">AccessKey ID</label></th>
                        <td><input id="dpv_aliyun_access_key_id" type="text" name="dpv_aliyun_access_key_id" value="<?php echo esc_attr(get_option('dpv_aliyun_access_key_id', '')); ?>" class="regular-text" autocomplete="off" />
                            <p class="description">可在此配置；留空时也会读取 DPV_ALIYUN_ACCESS_KEY_ID 常量或 ALIBABA_CLOUD_ACCESS_KEY_ID 环境变量。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_aliyun_access_key_secret">AccessKey Secret</label></th>
                        <td>
                            <input id="dpv_aliyun_access_key_secret" type="password" name="dpv_aliyun_access_key_secret" value="" class="regular-text" autocomplete="new-password" />
                            <p class="description">留空会保留当前已保存值。当前状态：<?php echo $secret_configured ? '<strong>已配置</strong>' : '<strong>未配置</strong>'; ?>。更安全的方式是使用 RAM 子账号并设置服务器环境变量。</p>
                            <label><input type="checkbox" name="dpv_aliyun_clear_secret" value="1" /> 清除后台已保存的 Secret</label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_aliyun_sign_name">赠送签名名称</label></th>
                        <td><input id="dpv_aliyun_sign_name" type="text" name="dpv_aliyun_sign_name" value="<?php echo esc_attr(get_option('dpv_aliyun_sign_name', '')); ?>" class="regular-text" />
                            <p class="description">填写号码认证控制台中系统赠送的签名名称，必须与赠送模板配套。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_aliyun_scheme_name">方案名称（可选）</label></th>
                        <td><input id="dpv_aliyun_scheme_name" type="text" name="dpv_aliyun_scheme_name" value="<?php echo esc_attr(get_option('dpv_aliyun_scheme_name', '')); ?>" class="regular-text" maxlength="20" />
                            <p class="description">发送和核验时会使用相同方案名称；留空使用阿里云默认方案。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_aliyun_template_code">阿里云系统模板</label></th>
                        <td>
                            <select id="dpv_aliyun_template_code" name="dpv_aliyun_template_code">
                                <?php foreach ($this->aliyun_templates as $code => $item) : ?>
                                    <option value="<?php echo esc_attr($code); ?>" <?php selected($template_code, $code); ?>><?php echo esc_html($item['name'] . '（' . $code . '）'); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">当前内容：<?php echo esc_html($template['content']); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_aliyun_valid_minutes">验证码有效时间（分钟）</label></th>
                        <td><input id="dpv_aliyun_valid_minutes" type="number" name="dpv_aliyun_valid_minutes" value="<?php echo esc_attr(get_option('dpv_aliyun_valid_minutes', 5)); ?>" min="1" max="30" />
                            <p class="description">此值用于模板变量 ${min}，同时设置本站及阿里云有效期。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_aliyun_interval_seconds">阿里云发送间隔（秒）</label></th>
                        <td><input id="dpv_aliyun_interval_seconds" type="number" name="dpv_aliyun_interval_seconds" value="<?php echo esc_attr(get_option('dpv_aliyun_interval_seconds', 60)); ?>" min="60" max="3600" />
                            <p class="description">阿里云接口端的号码频控间隔；本站自己的发送频率限制也会同时生效。</p>
                        </td>
                    </tr>
                </table>

                <h2>发送限制</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="dpv_blacklist_prefixes">黑名单号段</label></th>
                        <td><input id="dpv_blacklist_prefixes" type="text" name="dpv_blacklist_prefixes" value="<?php echo esc_attr(get_option('dpv_blacklist_prefixes', '170,171,162,165,167')); ?>" class="regular-text" />
                            <p class="description">禁止绑定的手机号前三位，用逗号分隔。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_daily_limit">每日发送限制</label></th>
                        <td><input id="dpv_daily_limit" type="number" name="dpv_daily_limit" value="<?php echo esc_attr(get_option('dpv_daily_limit', 5)); ?>" min="1" max="100" />
                            <p class="description">每个手机号每天最多发送验证码次数。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_ip_limit_minutes">IP 限制时间（分钟）</label></th>
                        <td><input id="dpv_ip_limit_minutes" type="number" name="dpv_ip_limit_minutes" value="<?php echo esc_attr(get_option('dpv_ip_limit_minutes', 2)); ?>" min="1" max="60" />
                            <p class="description">同一来源 IP 地址发送验证码的间隔时间。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dpv_phone_limit_minutes">手机号限制时间（分钟）</label></th>
                        <td><input id="dpv_phone_limit_minutes" type="number" name="dpv_phone_limit_minutes" value="<?php echo esc_attr(get_option('dpv_phone_limit_minutes', 2)); ?>" min="1" max="60" />
                            <p class="description">同一手机号发送验证码的间隔时间。</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>

            <hr>
            <h2>数据库状态</h2>
            <p>数据库版本：<?php echo esc_html(get_option('dpv_db_version', '未知')); ?>（插件要求 1.7.0）</p>
            <?php $this->show_table_status(); ?>

            <h2>数据库修复</h2>
            <p>重新创建数据库表会删除验证码、发送记录、手机号绑定及评论关联数据。</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('确定重新创建数据库表并清除相关记录吗？');">
                <input type="hidden" name="action" value="dpv_recreate_tables" />
                <?php wp_nonce_field('dpv_recreate_tables'); ?>
                <?php submit_button('重新创建数据库表', 'secondary', 'submit', false); ?>
            </form>
        </div>
        <?php
    }

    private function has_saved_or_environment_secret() {
        $saved_id = (string) get_option('dpv_aliyun_access_key_id', '');
        $saved_secret = (string) get_option('dpv_aliyun_access_key_secret', '');
        $env_id = defined('DPV_ALIYUN_ACCESS_KEY_ID') ? (string) DPV_ALIYUN_ACCESS_KEY_ID : (string) getenv('ALIBABA_CLOUD_ACCESS_KEY_ID');
        $env_secret = defined('DPV_ALIYUN_ACCESS_KEY_SECRET') ? (string) DPV_ALIYUN_ACCESS_KEY_SECRET : (string) getenv('ALIBABA_CLOUD_ACCESS_KEY_SECRET');
        return ($saved_id !== '' || $env_id !== '') && ($saved_secret !== '' || $env_secret !== '');
    }

    private function get_tables() {
        return array(
            'dpv_phone_verifications' => '手机验证记录表',
            'dpv_send_logs' => '发送记录表',
            'dpv_user_phones' => '用户手机绑定表',
            'dpv_comment_phones' => '评论手机号关联表',
        );
    }

    private function show_database_status() {
        global $wpdb;
        $all_exist = true;
        foreach ($this->get_tables() as $suffix => $description) {
            $table_name = $wpdb->prefix . $suffix;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name)) !== $table_name) {
                $all_exist = false;
                break;
            }
        }

        if ($all_exist && version_compare(get_option('dpv_db_version', '0'), '1.7.0', '>=')) {
            echo '<div class="notice notice-success"><p><strong>数据库状态：</strong>所需数据表和结构已就绪。</p></div>';
        }
    }

    private function show_table_status() {
        global $wpdb;
        echo '<table class="widefat striped"><thead><tr><th>表名</th><th>说明</th><th>状态</th><th>记录数</th></tr></thead><tbody>';
        foreach ($this->get_tables() as $suffix => $description) {
            $table_name = $wpdb->prefix . $suffix;
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name)) === $table_name;
            echo '<tr><td><code>' . esc_html($table_name) . '</code></td><td>' . esc_html($description) . '</td>';
            if ($exists) {
                $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `" . esc_sql($table_name) . "`");
                echo '<td><span style="color:green">存在</span></td><td>' . esc_html((string) $count) . '</td>';
            } else {
                echo '<td><span style="color:red">不存在</span></td><td>—</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    public function handle_recreate_tables() {
        if (!current_user_can('manage_options')) {
            wp_die('您没有权限执行此操作。', 403);
        }
        check_admin_referer('dpv_recreate_tables');

        global $wpdb;
        foreach (array_keys($this->get_tables()) as $suffix) {
            $table_name = $wpdb->prefix . $suffix;
            $wpdb->query('DROP TABLE IF EXISTS `' . esc_sql($table_name) . '`');
        }

        $plugin = new DuxPhoneVerification();
        $reflection = new ReflectionClass($plugin);
        $method = $reflection->getMethod('create_tables');
        $method->setAccessible(true);
        $method->invoke($plugin);
        update_option('dpv_db_version', '1.7.0');

        wp_safe_redirect(add_query_arg('dpv_tables_recreated', '1', admin_url('options-general.php?page=dpv-settings')));
        exit;
    }
}
