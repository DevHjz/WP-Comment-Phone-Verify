<?php

if (!defined('ABSPATH')) {
    exit;
}

class DPV_Database {
    
    // 检查表是否存在
    private static function table_exists($table_name) {
        global $wpdb;
        $result = $wpdb->get_var("SHOW TABLES LIKE '$table_name'");
        return $result === $table_name;
    }
    
    // 保存验证码。插件生成模式只保存使用 WordPress auth salt 计算的 HMAC。
    public static function save_verification_code($phone, $code, $mode = 'plugin', $valid_seconds = 300) {
        global $wpdb;

        $table_name = $wpdb->prefix . 'dpv_phone_verifications';
        if (!self::table_exists($table_name)) {
            error_log('DPV Plugin: Table ' . $table_name . ' does not exist');
            return false;
        }

        $mode = $mode === 'aliyun' ? 'aliyun' : 'plugin';
        $valid_seconds = max(60, min(1800, (int) $valid_seconds));
        $stored_code = $mode === 'plugin'
            ? hash_hmac('sha256', (string) $code, wp_salt('auth'))
            : '';
        $ip_address = self::get_client_ip();
        $user_id = is_user_logged_in() ? get_current_user_id() : null;

        // 一个手机号只保留最近一次未完成的验证码请求。
        $wpdb->delete($table_name, array('phone' => $phone, 'verified' => 0), array('%s', '%d'));

        $current_time = current_time('mysql', true);
        $expires_at = date('Y-m-d H:i:s', strtotime($current_time) + $valid_seconds);
        $result = $wpdb->insert(
            $table_name,
            array(
                'phone' => $phone,
                'code' => $stored_code,
                'code_mode' => $mode,
                'attempts' => 0,
                'user_id' => $user_id,
                'ip_address' => $ip_address,
                'created_at' => $current_time,
                'expires_at' => $expires_at,
                'verified' => 0
            ),
            array('%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d')
        );

        if ($result === false) {
            return false;
        }
        return (int) $wpdb->insert_id;
    }

    // 核验本站生成的验证码，错误尝试最多五次。
    public static function verify_code($phone, $code) {
        global $wpdb;

        $table_name = $wpdb->prefix . 'dpv_phone_verifications';
        if (!self::table_exists($table_name)) {
            error_log('DPV Plugin: Table ' . $table_name . ' does not exist');
            return false;
        }

        $record = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table_name
             WHERE phone = %s AND code_mode = %s AND verified = 0
               AND attempts < 5 AND expires_at > %s
             ORDER BY created_at DESC LIMIT 1",
            $phone,
            'plugin',
            current_time('mysql', true)
        ));
        if (!$record) {
            return false;
        }

        $submitted_hash = hash_hmac('sha256', (string) $code, wp_salt('auth'));
        // 兼容 1.6.0 之前创建的明文验证码记录，仅可在有效期内使用一次。
        $matches = hash_equals((string) $record->code, $submitted_hash)
            || (preg_match('/^\d{6}$/', (string) $record->code) && hash_equals((string) $record->code, (string) $code));

        if ($matches) {
            $updated = $wpdb->update(
                $table_name,
                array('verified' => 1),
                array('id' => (int) $record->id, 'verified' => 0),
                array('%d'),
                array('%d', '%d')
            );
            return $updated === 1;
        }

        $wpdb->query($wpdb->prepare(
            "UPDATE $table_name
             SET attempts = attempts + 1
             WHERE id = %d AND verified = 0 AND attempts < 5",
            (int) $record->id
        ));
        return false;
    }

    // 获取仍有效的最近一次验证码请求。
    public static function get_pending_verification($phone) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'dpv_phone_verifications';
        if (!self::table_exists($table_name)) {
            return null;
        }

        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table_name
             WHERE phone = %s AND verified = 0 AND expires_at > %s
             ORDER BY created_at DESC LIMIT 1",
            $phone,
            current_time('mysql', true)
        ));
    }

    // 每次阿里云托管验证码核验仅可保留一次服务端调用额度。
    public static function reserve_aliyun_verification_attempt($record_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'dpv_phone_verifications';
        if (!self::table_exists($table_name)) {
            return false;
        }

        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE $table_name SET attempts = attempts + 1
             WHERE id = %d AND code_mode = %s AND verified = 0
               AND attempts < 5 AND expires_at > %s",
            (int) $record_id,
            'aliyun',
            current_time('mysql', true)
        ));
        return $updated === 1;
    }

    // 标记已完成的阿里云托管验证码请求。
    public static function mark_verification_completed($record_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'dpv_phone_verifications';
        if (!self::table_exists($table_name)) {
            return false;
        }

        return $wpdb->update(
            $table_name,
            array('verified' => 1),
            array('id' => (int) $record_id, 'verified' => 0),
            array('%d'),
            array('%d', '%d')
        ) === 1;
    }

    // 删除发送失败时创建的待验证记录。
    public static function delete_pending_verification($phone, $record_id = 0) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'dpv_phone_verifications';
        if (!self::table_exists($table_name)) {
            return false;
        }
        $where = array('phone' => $phone, 'verified' => 0);
        $formats = array('%s', '%d');
        if ((int) $record_id > 0) {
            $where['id'] = (int) $record_id;
            $formats[] = '%d';
        }
        return $wpdb->delete($table_name, $where, $formats) !== false;
    }
    
    // 检查IP发送限制
    public static function check_ip_limit($minutes) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'dpv_send_logs';
        
        // 检查表是否存在
        if (!self::table_exists($table_name)) {
            error_log('DPV Plugin: Table ' . $table_name . ' does not exist');
            return false;
        }
        
        $ip_address = self::get_client_ip();
        $time_limit = date('Y-m-d H:i:s', time() - ($minutes * 60));
        
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name 
             WHERE ip_address = %s 
             AND sent_at > %s",
            $ip_address,
            $time_limit
        ));
        
        return $count > 0;
    }
    
    // 检查手机号发送限制
    public static function check_phone_limit($phone, $minutes) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'dpv_send_logs';
        
        // 检查表是否存在
        if (!self::table_exists($table_name)) {
            error_log('DPV Plugin: Table ' . $table_name . ' does not exist');
            return false;
        }
        
        $time_limit = date('Y-m-d H:i:s', time() - ($minutes * 60));
        
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name 
             WHERE phone = %s 
             AND sent_at > %s",
            $phone,
            $time_limit
        ));
        
        return $count > 0;
    }
    
    // 检查每日发送限制
    public static function check_daily_limit($phone, $limit) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'dpv_send_logs';
        
        // 检查表是否存在
        if (!self::table_exists($table_name)) {
            error_log('DPV Plugin: Table ' . $table_name . ' does not exist');
            return false;
        }
        
        $today_start = date('Y-m-d 00:00:00');
        
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name 
             WHERE phone = %s 
             AND sent_at >= %s",
            $phone,
            $today_start
        ));
        
        return $count >= $limit;
    }
    
    // 记录发送日志
    public static function log_send_attempt($phone) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'dpv_send_logs';
        
        // 检查表是否存在
        if (!self::table_exists($table_name)) {
            error_log('DPV Plugin: Table ' . $table_name . ' does not exist');
            return false;
        }
        
        $ip_address = self::get_client_ip();
        
        return $wpdb->insert(
            $table_name,
            array(
                'phone' => $phone,
                'ip_address' => $ip_address,
                'sent_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s')
        );
    }
    
    // 绑定手机号到用户
    public static function bind_phone_to_user($user_id, $phone) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'dpv_user_phones';
        
        // 检查表是否存在
        if (!self::table_exists($table_name)) {
            error_log('DPV Plugin: Table ' . $table_name . ' does not exist');
            return false;
        }
        
        // 先删除用户的旧绑定
        $wpdb->delete(
            $table_name,
            array('user_id' => $user_id),
            array('%d')
        );
        
        // 删除该手机号的其他绑定
        $wpdb->delete(
            $table_name,
            array('phone' => $phone),
            array('%s')
        );
        
        // 插入新绑定
        return $wpdb->insert(
            $table_name,
            array(
                'user_id' => $user_id,
                'phone' => $phone,
                'verified_at' => current_time('mysql')
            ),
            array('%d', '%s', '%s')
        );
    }
    
    // 获取用户绑定的手机号
    public static function get_user_phone($user_id) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'dpv_user_phones';
        
        // 检查表是否存在
        if (!self::table_exists($table_name)) {
            error_log('DPV Plugin: Table ' . $table_name . ' does not exist');
            return '';
        }
        
        return $wpdb->get_var($wpdb->prepare(
            "SELECT phone FROM $table_name WHERE user_id = %d",
            $user_id
        ));
    }
    
    // 保存评论的手机号
    public static function save_comment_phone($comment_id, $phone) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'dpv_comment_phones';
        
        // 检查表是否存在，如果不存在则尝试创建
        if (!self::table_exists($table_name)) {
            self::create_comment_phones_table();
            
            // 再次检查
            if (!self::table_exists($table_name)) {
                error_log('DPV Plugin: Failed to create table ' . $table_name);
                return false;
            }
        }
        
        // 先删除该评论的旧记录
        $wpdb->delete(
            $table_name,
            array('comment_id' => $comment_id),
            array('%d')
        );
        
        // 插入新记录
        return $wpdb->insert(
            $table_name,
            array(
                'comment_id' => $comment_id,
                'phone' => $phone,
                'created_at' => current_time('mysql')
            ),
            array('%d', '%s', '%s')
        );
    }
    
    // 获取评论的手机号
    public static function get_comment_phone($comment_id) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'dpv_comment_phones';
        
        // 检查表是否存在
        if (!self::table_exists($table_name)) {
            // 尝试创建表
            self::create_comment_phones_table();
            
            // 如果仍然不存在，返回空字符串
            if (!self::table_exists($table_name)) {
                error_log('DPV Plugin: Table ' . $table_name . ' does not exist and failed to create');
                return '';
            }
        }
        
        $phone = $wpdb->get_var($wpdb->prepare(
            "SELECT phone FROM $table_name WHERE comment_id = %d",
            $comment_id
        ));
        
        return $phone ? $phone : '';
    }
    
    // 创建评论手机号关联表
    private static function create_comment_phones_table() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'dpv_comment_phones';
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE $table_name (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            comment_id bigint(20) NOT NULL,
            phone varchar(20) NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY comment_id (comment_id),
            KEY phone (phone)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
        
        // 记录创建日志
        if (self::table_exists($table_name)) {
            error_log('DPV Plugin: Successfully created table ' . $table_name);
        } else {
            error_log('DPV Plugin: Failed to create table ' . $table_name);
        }
    }
    
    // 仅在 REMOTE_ADDR 属于明确可信的代理时，读取代理转发的客户端 IP。
    private static function get_client_ip() {
        $remote_addr = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : '';
        if (!filter_var($remote_addr, FILTER_VALIDATE_IP)) {
            return '127.0.0.1';
        }

        $trusted_proxies = defined('DPV_TRUSTED_PROXY_IPS') && is_array(DPV_TRUSTED_PROXY_IPS)
            ? DPV_TRUSTED_PROXY_IPS
            : array();
        $trusted_proxies = array_values(array_filter(array_map('trim', $trusted_proxies)));
        if (!in_array($remote_addr, $trusted_proxies, true)) {
            return $remote_addr;
        }

        foreach (array('HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP') as $header) {
            if (!empty($_SERVER[$header])) {
                $candidate = trim((string) $_SERVER[$header]);
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
        }

        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $chain = array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']));
            foreach (array_reverse($chain) as $candidate) {
                if (!filter_var($candidate, FILTER_VALIDATE_IP)) {
                    continue;
                }
                if (!in_array($candidate, $trusted_proxies, true)) {
                    return $candidate;
                }
            }
        }

        return $remote_addr;
    }
    
    // 清理过期数据
    public static function cleanup_expired_data() {
        global $wpdb;
        
        // 清理过期的验证码
        $table_name = $wpdb->prefix . 'dpv_phone_verifications';
        if (self::table_exists($table_name)) {
            $current_time = current_time('mysql', true);
            $wpdb->query($wpdb->prepare(
                "DELETE FROM $table_name WHERE expires_at < %s",
                $current_time
            ));
        }
        
        // 清理7天前的发送记录
        $table_name2 = $wpdb->prefix . 'dpv_send_logs';
        if (self::table_exists($table_name2)) {
            $week_ago = date('Y-m-d H:i:s', time() - (7 * 24 * 60 * 60));
            $wpdb->query($wpdb->prepare(
                "DELETE FROM $table_name2 WHERE sent_at < %s",
                $week_ago
            ));
        }
    }
}
