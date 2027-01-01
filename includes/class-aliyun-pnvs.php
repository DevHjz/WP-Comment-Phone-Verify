<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 阿里云号码认证服务（PNVS）短信验证码客户端。
 */
class DPV_Aliyun_PNVS {
    /**
     * 发送短信验证码。
     *
     * @param string $phone 手机号
     * @param string $code 插件生成模式下的验证码；阿里云生成模式下传空字符串
     * @param string $generator plugin 或 aliyun
     * @return true|WP_Error
     */
    public static function send_code($phone, $code, $generator) {
        $client = self::create_client();
        if (is_wp_error($client)) {
            return $client;
        }

        $minutes = max(1, min(30, (int) get_option('dpv_aliyun_valid_minutes', 5)));
        $template_code = self::get_template_code();
        $sign_name = trim((string) get_option('dpv_aliyun_sign_name', ''));

        if ($sign_name === '' || $template_code === '') {
            return new WP_Error('dpv_aliyun_template_missing', '阿里云签名或短信模板未配置，请联系管理员。');
        }

        $template_param = wp_json_encode(
            array(
                'code' => $generator === 'aliyun' ? '###' : $code,
                'min' => (string) $minutes,
            ),
            JSON_UNESCAPED_UNICODE
        );
        if (!is_string($template_param)) {
            return new WP_Error('dpv_aliyun_template_param', '短信模板参数生成失败。');
        }

        $request_args = array(
            'phoneNumber' => $phone,
            'countryCode' => '86',
            'signName' => $sign_name,
            'templateCode' => $template_code,
            'templateParam' => $template_param,
            'codeLength' => 6,
            'codeType' => 1,
            'validTime' => $minutes * 60,
            'interval' => max(60, (int) get_option('dpv_aliyun_interval_seconds', 60)),
            'duplicatePolicy' => 1,
            'returnVerifyCode' => false,
            'autoRetry' => 1,
        );

        $scheme_name = trim((string) get_option('dpv_aliyun_scheme_name', ''));
        if ($scheme_name !== '') {
            $request_args['schemeName'] = $scheme_name;
        }

        try {
            $request = new \AlibabaCloud\SDK\Dypnsapi\V20170525\Models\SendSmsVerifyCodeRequest($request_args);
            $response = $client->sendSmsVerifyCodeWithOptions(
                $request,
                new \AlibabaCloud\Dara\Models\RuntimeOptions(array())
            );
            $body = isset($response->body) ? $response->body : null;

            if (!$body || $body->success !== true || $body->code !== 'OK') {
                $message = $body && is_string($body->message) ? sanitize_text_field($body->message) : '';
                return new WP_Error(
                    'dpv_aliyun_send_failed',
                    $message !== '' ? '阿里云短信发送失败：' . $message : '阿里云短信发送失败，请检查服务配置后重试。'
                );
            }
        } catch (\Throwable $error) {
            // 不回显 SDK 异常详情，避免将请求上下文或基础设施信息暴露给匿名访问者。
            return new WP_Error('dpv_aliyun_send_exception', '阿里云短信接口暂时不可用，请稍后重试。');
        }

        return true;
    }

    /**
     * 使用阿里云 CheckSmsVerifyCode 校验其自行生成的验证码。
     *
     * @param string $phone 手机号
     * @param string $code 用户输入的验证码
     * @return true|false|WP_Error
     */
    public static function verify_code($phone, $code) {
        $client = self::create_client();
        if (is_wp_error($client)) {
            return $client;
        }

        $request_args = array(
            'phoneNumber' => $phone,
            'countryCode' => '86',
            'verifyCode' => $code,
            'caseAuthPolicy' => 1,
        );
        $scheme_name = trim((string) get_option('dpv_aliyun_scheme_name', ''));
        if ($scheme_name !== '') {
            $request_args['schemeName'] = $scheme_name;
        }

        try {
            $request = new \AlibabaCloud\SDK\Dypnsapi\V20170525\Models\CheckSmsVerifyCodeRequest($request_args);
            $response = $client->checkSmsVerifyCodeWithOptions(
                $request,
                new \AlibabaCloud\Dara\Models\RuntimeOptions(array())
            );
            $body = isset($response->body) ? $response->body : null;

            if (!$body || $body->success !== true || $body->code !== 'OK') {
                $message = $body && is_string($body->message) ? sanitize_text_field($body->message) : '';
                return new WP_Error(
                    'dpv_aliyun_verify_failed',
                    $message !== '' ? '阿里云验证码校验失败：' . $message : '阿里云验证码校验暂时不可用，请稍后重试。'
                );
            }

            // API Success 仅表示请求成功，必须再检查 Model.VerifyResult 是否为 PASS。
            return isset($body->model) && $body->model->verifyResult === 'PASS';
        } catch (\Throwable $error) {
            return new WP_Error('dpv_aliyun_verify_exception', '阿里云验证码校验暂时不可用，请稍后重试。');
        }
    }

    /**
     * 创建服务客户端。优先使用后台保存值，同时兼容服务器环境变量和 wp-config.php 常量。
     *
     * @return \AlibabaCloud\SDK\Dypnsapi\V20170525\Dypnsapi|WP_Error
     */
    private static function create_client() {
        if (!class_exists('\AlibabaCloud\SDK\Dypnsapi\V20170525\Dypnsapi')) {
            return new WP_Error('dpv_aliyun_sdk_missing', '阿里云 SDK 未加载，请检查插件文件是否完整。');
        }

        $access_key_id = trim((string) get_option('dpv_aliyun_access_key_id', ''));
        $access_key_secret = (string) get_option('dpv_aliyun_access_key_secret', '');

        if ($access_key_id === '' && defined('DPV_ALIYUN_ACCESS_KEY_ID')) {
            $access_key_id = (string) DPV_ALIYUN_ACCESS_KEY_ID;
        }
        if ($access_key_secret === '' && defined('DPV_ALIYUN_ACCESS_KEY_SECRET')) {
            $access_key_secret = (string) DPV_ALIYUN_ACCESS_KEY_SECRET;
        }
        if ($access_key_id === '') {
            $access_key_id = (string) getenv('ALIBABA_CLOUD_ACCESS_KEY_ID');
        }
        if ($access_key_secret === '') {
            $access_key_secret = (string) getenv('ALIBABA_CLOUD_ACCESS_KEY_SECRET');
        }

        if ($access_key_id === '' || $access_key_secret === '') {
            return new WP_Error('dpv_aliyun_credentials_missing', '阿里云 AccessKey ID/Secret 未配置，请联系管理员。');
        }

        try {
            $config = new \Darabonba\OpenApi\Models\Config(
                array(
                    'accessKeyId' => $access_key_id,
                    'accessKeySecret' => $access_key_secret,
                    'endpoint' => 'dypnsapi.aliyuncs.com',
                )
            );
            $config->endpoint = 'dypnsapi.aliyuncs.com';
            return new \AlibabaCloud\SDK\Dypnsapi\V20170525\Dypnsapi($config);
        } catch (\Throwable $error) {
            return new WP_Error('dpv_aliyun_client_error', '阿里云客户端初始化失败，请检查后台配置。');
        }
    }

    /**
     * 获取后台选择的固定赠送模板编号。
     *
     * @return string
     */
    private static function get_template_code() {
        $allowed = array('100001', '100002', '100003', '100004', '100005');
        $template_code = (string) get_option('dpv_aliyun_template_code', '100001');
        return in_array($template_code, $allowed, true) ? $template_code : '100001';
    }
}
