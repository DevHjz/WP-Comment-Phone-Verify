<?php

if (!defined('ABSPATH')) {
    exit;
}

class DPV_Ajax {
    public function __construct() {
        add_action('wp_ajax_dpv_send_code', array($this, 'send_verification_code'));
        add_action('wp_ajax_nopriv_dpv_send_code', array($this, 'send_verification_code'));
        add_action('wp_ajax_dpv_verify_code', array($this, 'verify_code'));
        add_action('wp_ajax_nopriv_dpv_verify_code', array($this, 'verify_code'));
        add_action('wp_ajax_dpv_get_captcha', array($this, 'get_captcha_image'));
        add_action('wp_ajax_nopriv_dpv_get_captcha', array($this, 'get_captcha_image'));
        add_action('wp_scheduled_delete', array($this, 'cleanup_expired_data'));
    }

    public function send_verification_code() {
        if (!$this->has_valid_nonce()) {
            wp_send_json_error(array('message' => '安全验证失败，请刷新页面后重试。'));
        }

        $phone = isset($_POST['phone']) ? sanitize_text_field(wp_unslash($_POST['phone'])) : '';
        $captcha_code = isset($_POST['captcha_code']) ? sanitize_text_field(wp_unslash($_POST['captcha_code'])) : '';

        if (!$this->validate_phone($phone)) {
            wp_send_json_error(array('message' => '手机号格式不正确！'));
        }

        $captcha = new DPV_Captcha();
        if (!$captcha->verify_captcha($captcha_code)) {
            wp_send_json_error(array('message' => '图片验证码错误或已过期！'));
        }

        if ($this->is_blacklisted_phone($phone)) {
            wp_send_json_error(array('message' => '禁止该号段绑定！'));
        }

        $ip_limit = max(1, (int) get_option('dpv_ip_limit_minutes', 2));
        if (DPV_Database::check_ip_limit($ip_limit)) {
            wp_send_json_error(array('message' => "发送短信频率过快，请{$ip_limit}分钟后再试。"));
        }

        $phone_limit = max(1, (int) get_option('dpv_phone_limit_minutes', 2));
        if (DPV_Database::check_phone_limit($phone, $phone_limit)) {
            wp_send_json_error(array('message' => "发送短信频率过快，请{$phone_limit}分钟后再试。"));
        }

        $daily_limit = max(1, (int) get_option('dpv_daily_limit', 5));
        if (DPV_Database::check_daily_limit($phone, $daily_limit)) {
            wp_send_json_error(array('message' => '今日发送次数已达上限！'));
        }

        $provider = get_option('dpv_sms_provider', 'spug') === 'aliyun' ? 'aliyun' : 'spug';
        $generator = ($provider === 'aliyun' && get_option('dpv_code_generator', 'plugin') === 'aliyun')
            ? 'aliyun'
            : 'plugin';

        try {
            $code = $generator === 'plugin' ? sprintf('%06d', random_int(100000, 999999)) : '';
        } catch (\Throwable $error) {
            wp_send_json_error(array('message' => '验证码生成失败，请稍后重试。'));
        }

        $valid_seconds = $provider === 'aliyun'
            ? max(60, min(1800, (int) get_option('dpv_aliyun_valid_minutes', 5) * 60))
            : 300;

        $verification_id = DPV_Database::save_verification_code($phone, $code, $generator, $valid_seconds);
        if (!$verification_id) {
            wp_send_json_error(array('message' => '验证码保存失败，请稍后重试。'));
        }

        // 先写入发送日志；日志写入失败时不调用计费短信接口，避免绕过发送限制。
        if (!DPV_Database::log_send_attempt($phone)) {
            DPV_Database::delete_pending_verification($phone, (int) $verification_id);
            wp_send_json_error(array('message' => '发送记录暂时不可用，请稍后重试。'));
        }

        $sms_result = $provider === 'aliyun'
            ? DPV_Aliyun_PNVS::send_code($phone, $code, $generator)
            : $this->send_spug_sms($phone, $code);

        if (is_wp_error($sms_result)) {
            DPV_Database::delete_pending_verification($phone, (int) $verification_id);
            wp_send_json_error(array('message' => $sms_result->get_error_message()));
        }

        wp_send_json_success(array('message' => '验证码发送成功！'));
    }

    public function verify_code() {
        if (!$this->has_valid_nonce()) {
            wp_send_json_error(array('message' => '安全验证失败，请刷新页面后重试。'));
        }

        $phone = isset($_POST['phone']) ? sanitize_text_field(wp_unslash($_POST['phone'])) : '';
        $code = isset($_POST['code']) ? sanitize_text_field(wp_unslash($_POST['code'])) : '';

        if (!$this->validate_phone($phone)) {
            wp_send_json_error(array('message' => '手机号格式不正确！'));
        }
        if (!preg_match('/^\d{6}$/', $code)) {
            wp_send_json_error(array('message' => '验证码格式不正确！'));
        }

        $record = DPV_Database::get_pending_verification($phone);
        if (!$record || !isset($record->code_mode)) {
            wp_send_json_error(array('message' => '验证码错误或已过期！'));
        }

        $current_user_id = is_user_logged_in() ? get_current_user_id() : 0;
        $record_user_id = isset($record->user_id) ? (int) $record->user_id : 0;
        if ($record_user_id !== $current_user_id) {
            wp_send_json_error(array('message' => '登录状态已变化，请重新获取验证码。'));
        }

        if ($record->code_mode === 'aliyun') {
            if ((int) $record->attempts >= 5 || !DPV_Database::reserve_aliyun_verification_attempt((int) $record->id)) {
                wp_send_json_error(array('message' => '验证码尝试次数已达上限，请重新获取验证码。'));
            }

            $verified = DPV_Aliyun_PNVS::verify_code($phone, $code);
            if (is_wp_error($verified)) {
                wp_send_json_error(array('message' => $verified->get_error_message()));
            }
            if (!$verified || !DPV_Database::mark_verification_completed((int) $record->id)) {
                wp_send_json_error(array('message' => '验证码错误或已过期！'));
            }
        } elseif ($record->code_mode === 'plugin') {
            if (!DPV_Database::verify_code($phone, $code)) {
                wp_send_json_error(array('message' => '验证码错误或已过期！'));
            }
        } else {
            wp_send_json_error(array('message' => '验证码请求无效，请重新获取验证码。'));
        }

        DPV_Frontend::set_phone_verified($phone);
        wp_send_json_success(array('message' => '验证成功！'));
    }

    private function has_valid_nonce() {
        $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
        return $nonce !== '' && wp_verify_nonce($nonce, 'dpv_nonce');
    }

    private function validate_phone($phone) {
        return preg_match('/^1[3-9]\d{9}$/', $phone) === 1;
    }

    private function is_blacklisted_phone($phone) {
        $blacklist = (string) get_option('dpv_blacklist_prefixes', '');
        if ($blacklist === '') {
            return false;
        }
        $prefixes = array_filter(array_map('trim', explode(',', $blacklist)));
        return in_array(substr($phone, 0, 3), $prefixes, true);
    }

    private function send_spug_sms($phone, $code) {
        $template_id = trim((string) get_option('dpv_template_id', ''));
        if ($template_id === '') {
            // 向后兼容旧版设置名称。
            $template_id = trim((string) get_option('dpv_sms_template_id', ''));
        }
        if ($template_id === '' || !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $template_id)) {
            return new WP_Error('dpv_spug_template_missing', 'Spug 短信模板未配置或格式不正确，请联系管理员。');
        }

        $body = wp_json_encode(
            array(
                'action' => '评论',
                'code' => $code,
                'targets' => $phone,
            ),
            JSON_UNESCAPED_UNICODE
        );
        if (!is_string($body)) {
            return new WP_Error('dpv_spug_encode_failed', '短信请求生成失败，请稍后重试。');
        }

        $response = wp_remote_post('https://push.spug.cc/send/' . rawurlencode($template_id), array(
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'body' => $body,
            'timeout' => 30,
            'sslverify' => true,
        ));

        if (is_wp_error($response)) {
            return new WP_Error('dpv_spug_network_error', 'Spug 短信服务暂时不可用，请稍后重试。');
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        $response_body = json_decode(wp_remote_retrieve_body($response), true);
        if ($status_code !== 200 || !is_array($response_body) || !isset($response_body['code'])) {
            return new WP_Error('dpv_spug_response_error', 'Spug 短信服务返回异常，请稍后重试。');
        }

        if ((string) $response_body['code'] === '200') {
            return true;
        }
        if ((string) $response_body['code'] === '204') {
            return new WP_Error('dpv_spug_rate_limit', 'Spug 短信服务操作频繁，请稍后重试。');
        }

        $message = isset($response_body['msg']) ? sanitize_text_field((string) $response_body['msg']) : '';
        return new WP_Error(
            'dpv_spug_send_failed',
            $message !== '' ? 'Spug 发送失败：' . $message : 'Spug 短信发送失败，请稍后重试。'
        );
    }

    public function cleanup_expired_data() {
        DPV_Database::cleanup_expired_data();
    }

    public function get_captcha_image() {
        $captcha = new DPV_Captcha();
        $captcha->generate_captcha();
    }
}
