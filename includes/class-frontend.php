<?php

if (!defined('ABSPATH')) {
    exit;
}

class DPV_Frontend {
    
    public function __construct() {
        add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('pre_comment_on_post', array($this, 'validate_comment_phone'));
        add_action('comment_post', array($this, 'save_comment_phone'));
    }
    
    // 加载前端资源
    public function enqueue_scripts() {
        if ((is_single() || is_page()) && comments_open()) {
            wp_enqueue_style(
                'dpv-frontend-style',
                DPV_PLUGIN_URL . 'assets/css/frontend.css',
                array(),
                DPV_VERSION
            );
            
            wp_enqueue_script(
                'dpv-frontend-script',
                DPV_PLUGIN_URL . 'assets/js/frontend.js',
                array('jquery'),
                DPV_VERSION,
                true
            );
            
            wp_localize_script('dpv-frontend-script', 'dpv_ajax', array(
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('dpv_nonce'),
                'is_user_logged_in' => is_user_logged_in(),
                'user_phone_verified' => $this->is_user_phone_verified(),
                'session_phone_verified' => $this->is_phone_verified()
            ));
        }
    }
    
    // 检查用户是否已绑定手机号
    private function is_user_phone_verified() {
        if (!is_user_logged_in()) {
            return false;
        }
        
        $user_id = get_current_user_id();
        $phone = DPV_Database::get_user_phone($user_id);
        return !empty($phone);
    }
    
    // 检查是否已验证手机号（session/签名 Cookie）。
    private function is_phone_verified() {
        self::start_session();
        $current_user_id = is_user_logged_in() ? get_current_user_id() : 0;
        if (isset($_SESSION['dpv_phone_verified'])
            && $_SESSION['dpv_phone_verified'] === true
            && !empty($_SESSION['dpv_verified_phone'])
            && isset($_SESSION['dpv_verified_user_id'])
            && (int) $_SESSION['dpv_verified_user_id'] === $current_user_id) {
            return true;
        }

        if (!empty($_COOKIE['dpv_phone_verified'])) {
            $parts = explode(':', sanitize_text_field(wp_unslash($_COOKIE['dpv_phone_verified'])));
            if (count($parts) === 4
                && ctype_digit($parts[0])
                && ctype_digit($parts[1])
                && preg_match('/^1[3-9]\d{9}$/', $parts[2])) {
                $expires = (int) $parts[0];
                $cookie_user_id = (int) $parts[1];
                $payload = $parts[0] . ':' . $parts[1] . ':' . $parts[2];
                $expected = hash_hmac('sha256', $payload, wp_salt('auth'));
                if ($cookie_user_id === $current_user_id
                    && $expires >= time()
                    && $expires <= time() + 86400
                    && hash_equals($expected, $parts[3])) {
                    $_SESSION['dpv_phone_verified'] = true;
                    $_SESSION['dpv_verified_phone'] = $parts[2];
                    $_SESSION['dpv_verified_user_id'] = $cookie_user_id;
                    return true;
                }
            } elseif (count($parts) === 3
                && $current_user_id === 0
                && ctype_digit($parts[0])
                && preg_match('/^1[3-9]\d{9}$/', $parts[1])) {
                // 仅兼容升级前的匿名访客 Cookie，不允许继承到登录账户。
                $expires = (int) $parts[0];
                $payload = $parts[0] . ':' . $parts[1];
                $expected = hash_hmac('sha256', $payload, wp_salt('auth'));
                if ($expires >= time() && $expires <= time() + 86400 && hash_equals($expected, $parts[2])) {
                    $_SESSION['dpv_phone_verified'] = true;
                    $_SESSION['dpv_verified_phone'] = $parts[1];
                    $_SESSION['dpv_verified_user_id'] = 0;
                    return true;
                }
            }
        }
        return false;
    }
    
    // 验证评论提交时的手机号
    public function validate_comment_phone($comment_post_ID) {
        // 已登录且绑定手机号的用户可直接评论；未绑定用户仍需完成验证。
        if (is_user_logged_in()) {
            $user_id = get_current_user_id();
            $phone = DPV_Database::get_user_phone($user_id);
            if ($phone) {
                return;
            }
        }
        
        // 检查是否已验证手机号
        if (!$this->is_phone_verified()) {
            header('Content-Type: text/plain; charset=utf-8');
            http_response_code(405);
            echo '请先完成手机验证再提交！';
            exit;
        }
    }
    
    // 保存评论的手机号
    public function save_comment_phone($comment_id) {
        self::start_session();

        if (is_user_logged_in()) {
            $user_id = get_current_user_id();
            $bound_phone = DPV_Database::get_user_phone($user_id);
            if ($bound_phone) {
                DPV_Database::save_comment_phone($comment_id, $bound_phone);
                return;
            }
        }
        
        // 获取已验证的手机号
        $phone = '';
        $current_user_id = is_user_logged_in() ? get_current_user_id() : 0;
        if (isset($_SESSION['dpv_verified_phone'])
            && isset($_SESSION['dpv_verified_user_id'])
            && (int) $_SESSION['dpv_verified_user_id'] === $current_user_id) {
            $phone = $_SESSION['dpv_verified_phone'];
        }
        
        if ($phone) {
            DPV_Database::save_comment_phone($comment_id, $phone);
            
            // 如果是已登录用户，绑定手机号到用户
            if (is_user_logged_in()) {
                $user_id = get_current_user_id();
                DPV_Database::bind_phone_to_user($user_id, $phone);
            }
        }
    }
    
    // 设置手机验证状态（静态方法，供外部调用）
    public static function set_phone_verified($phone) {
        self::start_session();

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        
        $user_id = is_user_logged_in() ? get_current_user_id() : 0;
        $_SESSION['dpv_phone_verified'] = true;
        $_SESSION['dpv_verified_phone'] = $phone;
        $_SESSION['dpv_verified_user_id'] = $user_id;
        
        // 以 HMAC 签名 Cookie 作为 session 丢失时的 24 小时回退凭据。
        $expires = time() + 86400;
        $payload = $expires . ':' . $user_id . ':' . $phone;
        $cookie_value = $payload . ':' . hash_hmac('sha256', $payload, wp_salt('auth'));
        setcookie('dpv_phone_verified', $cookie_value, array(
            'expires' => $expires,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    }
    
    // 清除手机验证状态
    public static function clear_phone_verified() {
        self::start_session();
        
        unset($_SESSION['dpv_phone_verified']);
        unset($_SESSION['dpv_verified_phone']);
        unset($_SESSION['dpv_verified_user_id']);
        
        setcookie('dpv_phone_verified', '', array(
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ));
    }

    private static function start_session() {
        if (session_status() !== PHP_SESSION_NONE || headers_sent()) {
            return;
        }
        session_set_cookie_params(array(
            'lifetime' => 0,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ));
        session_start();
    }
}
