# WP-Comment-Phone-Verify

WordPress 评论区手机号验证插件，兼容 DUX 主题。短信通道可选择 Spug 推送或阿里云号码认证服务（PNVS，支持个人实名认证账号）。验证码默认由本插件生成并传给阿里云，也可以切换为阿里云生成并由阿里云核验。

## 功能

- 未登录用户和未绑定手机号的登录用户评论前需完成手机号验证；已绑定手机号的登录用户可直接评论。
- 短信通道：Spug 推送、阿里云号码认证服务（PNVS）。
- 验证码生成：本插件生成（默认）或阿里云生成；阿里云模式在发送时记录生成方式，切换设置不会影响已发出的验证码。
- 图片验证码、手机号/IP 发送间隔、手机号每日发送上限和黑名单号段。
- 插件生成的验证码使用 WordPress `auth` salt 的 HMAC 保存，不以明文写入新记录；最多尝试 5 次。
- 阿里云生成模式调用阿里云核验接口；最多尝试 5 次，并要求本站存在有效的待核验发送记录。
- 验证成功标记使用签名 Cookie 回退，不再接受可伪造的 `dpv_phone_verified=1`。
- 评论列表中，只有 `manage_options` 管理员可查看完整手机号；其他评论管理权限仅显示脱敏号码。
- 支持数据库版本迁移；卸载时清理插件表和设置。

## 安装

1. 上传插件 ZIP 并在 WordPress 后台激活。
2. 打开「设置 → 手机验证」，选择短信通道并填写所需配置。
3. 阿里云通道需要 PHP cURL 扩展。官方 PHP SDK v2 及运行依赖已随插件包提供，无需在生产站点执行 Composer。

## 阿里云个人短信认证

个人开发者应使用阿里云「号码认证服务（PNVS）」中的短信认证能力，而不是要求企业资质的普通短信服务。阿里云个人开发者说明：[个人开发者如何接入短信验证码服务](https://help.aliyun.com/zh/pnvs/use-cases/sms-verify-for-individual-developers)。开通短信认证功能并从号码认证控制台取得系统赠送签名和模板；赠送签名与赠送模板必须配套使用。

在插件「设置 → 手机验证」中可设置：

- AccessKey ID、AccessKey Secret。插件会在服务器端调用阿里云 SDK，不会将凭据交给前端。后台保存的 Secret 存于 WordPress 选项数据库并且不会在页面回显。更推荐使用权限最小化的 RAM 用户，并从 PHP 环境变量 `ALIBABA_CLOUD_ACCESS_KEY_ID`、`ALIBABA_CLOUD_ACCESS_KEY_SECRET` 或 `wp-config.php` 常量 `DPV_ALIYUN_ACCESS_KEY_ID`、`DPV_ALIYUN_ACCESS_KEY_SECRET` 读取。
- 号码认证控制台中系统赠送的签名名称。
- 可选的方案名称。发送与核验始终使用相同方案；留空使用阿里云默认方案。
- 选择本插件要用的赠送短信模板。默认是登录/注册模板 `100001`。
- 验证码有效分钟数（1–30 分钟）和阿里云侧最小发送间隔（60–3600 秒）。有效期变量 `${min}` 与本地待验证记录期限一致。

| 模板 | CODE | 内容 |
| --- | --- | --- |
| 登录/注册模板 | `100001` | 您的验证码为${code}。尊敬的客户，以上验证码${min}分钟内有效，请注意保密，切勿告知他人。 |
| 修改绑定手机号模板 | `100002` | 尊敬的客户，您正在进行修改手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。 |
| 重置密码模板 | `100003` | 尊敬的客户，您正在进行重置密码操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。 |
| 绑定新手机号模板 | `100004` | 尊敬的客户，您正在进行绑定手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。 |
| 验证绑定手机号模板 | `100005` | 尊敬的客户，您正在验证绑定手机号操作，您的验证码为${code}。以上验证码${min}分钟内有效，请注意保密，切勿告知他人。 |

### 验证码由谁生成

- **本插件生成并传给阿里云（默认）**：插件生成 6 位数字，通过阿里云 `SendSmsVerifyCode` 的模板变量 `code` 发送；阿里云 `CheckSmsVerifyCode` 不支持核验自定义验证码，因此插件将 HMAC 值存入站点数据库并本地核验。
- **阿里云生成并由阿里云核验**：插件发送模板变量 `code=###`，并设置 6 位数字；校验时调用 `CheckSmsVerifyCode`，以 `Model.VerifyResult=PASS` 为通过依据。插件不会把阿里云生成的验证码保存在本地。

API 参考：[SendSmsVerifyCode](https://help.aliyun.com/zh/pnvs/developer-reference/api-dypnsapi-2017-05-25-sendsmsverifycode)、[CheckSmsVerifyCode](https://help.aliyun.com/zh/pnvs/developer-reference/api-dypnsapi-2017-05-25-checksmsverifycode)。使用 Spug 通道时，验证码始终由插件生成。

## Spug 配置

在短信发送通道中选择「Spug 推送」，然后填写 Spug 短信模板 ID。该 ID 仅允许字母、数字、下划线和连字符；请求固定使用 HTTPS，并校验 TLS 证书。

## 反向代理 IP

为了避免伪造 `X-Forwarded-For` 绕过 IP 频控，默认只把 TCP 连接的 `REMOTE_ADDR` 作为客户端来源。若网站通过反向代理，只有在 `wp-config.php` 中显式填写可信代理的**精确 IP 地址**后才读取转发头：

```php
define('DPV_TRUSTED_PROXY_IPS', array('127.0.0.1', '10.0.0.10'));
```

不要把任意公网网段或用户可控地址放入该列表。

## 其他设置和数据

在设置页还可以配置黑名单号段、每日发送限制、IP 发送间隔和手机号发送间隔。插件创建以下数据表：

- `{wp_prefix}_dpv_phone_verifications`：短期验证码状态、过期时间、生成模式和尝试次数。
- `{wp_prefix}_dpv_send_logs`：短信发送记录及限流数据。
- `{wp_prefix}_dpv_user_phones`：已验证用户手机号。
- `{wp_prefix}_dpv_comment_phones`：评论与已验证手机号的关联。

设置页中的「重新创建数据库表」会清空这些表中的现有数据，需要管理员确认。卸载插件会删除表和插件设置。

## 环境要求

- WordPress 6.0+
- PHP 8.1+
- MySQL/MariaDB
- 阿里云通道需要 PHP cURL 扩展

## 许可证

[Apache License 2.0](https://github.com/DevHjz/WP-Comment-Phone-Verify/blob/main/LICENSE)
