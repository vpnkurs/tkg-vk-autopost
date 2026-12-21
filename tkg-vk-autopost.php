<?php
/**
 * Plugin Name: ТКГ — Автопостинг новостей во ВКонтакте
 * Description: При публикации записи постит на стену сообщества ВК заголовок, описание, рубрики-хэштеги, ссылку и обложку. Авторизация через VK ID (OAuth 2.1 + PKCE) с автоматическим продлением токена, защита от дублей, журнал, обновление с GitHub.
 * Version: 1.0.14
 * Author: подготовлено для ТК «Грузовоз»
 * Update URI: https://github.com/vpnkurs/tkg-vk-autopost
 */

if (!defined('ABSPATH')) { exit; }

define('TKG_VK_VERSION', '1.0.14');
define('TKG_VK_API_V', '5.199');
define('TKG_VK_GH_REPO', 'vpnkurs/tkg-vk-autopost');
define('TKG_VK_ID_AUTH_URL', 'https://id.vk.com/authorize');
define('TKG_VK_ID_TOKEN_URL', 'https://id.vk.com/oauth2/auth');

function tkg_vk_post_types() { return array('post'); }

function tkg_vk_client_id() {
    if (defined('TKG_VK_CLIENT_ID') && TKG_VK_CLIENT_ID) { return trim((string) TKG_VK_CLIENT_ID); }
    return trim((string) get_option('tkg_vk_client_id', ''));
}

function tkg_vk_redirect_uri() {
    return home_url('/wp-json/tkg-vk/v1/callback');
}

function tkg_vk_scope() {
    $scope = trim((string) get_option('tkg_vk_scope', 'wall photos groups'));
    return $scope ? $scope : 'wall photos groups';
}

function tkg_vk_sanitize_group_id($val) {
    $val = trim((string) $val);
    $val = ltrim($val, '-');
    if (preg_match('/^(?:club|public)(\d+)$/i', $val, $m)) {
        return (int) $m[1];
    }
    if (ctype_digit($val)) {
        return (int) $val;
    }
    return 0;
}

function tkg_vk_base64url($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function tkg_vk_random_str($len = 48) {
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $out = '';
    $max = strlen($chars) - 1;
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, $max)];
    }
    return $out;
}

function tkg_vk_refresh_access_token() {
    $client_id = tkg_vk_client_id();
    $refresh   = trim((string) get_option('tkg_vk_refresh_token', ''));
    $device_id = trim((string) get_option('tkg_vk_device_id', ''));

    if (!$client_id || !$refresh || !$device_id) {
        return array('', 'недостаточно данных для обновления токена VK ID (client_id / refresh_token / device_id)');
    }

    if (get_transient('tkg_vk_refresh_lock')) {
        $existing = trim((string) get_option('tkg_vk_token', ''));
        if ($existing) { return array($existing, ''); }
    }
    set_transient('tkg_vk_refresh_lock', 1, 15);

    $resp = wp_remote_post(TKG_VK_ID_TOKEN_URL, array(
        'timeout' => 30,
        'headers' => array('Content-Type' => 'application/x-www-form-urlencoded'),
        'body'    => array(
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id'     => $client_id,
            'device_id'     => $device_id,
            'state'         => tkg_vk_random_str(32),
        ),
    ));

    delete_transient('tkg_vk_refresh_lock');

    if (is_wp_error($resp)) {
        $err = $resp->get_error_message();
        update_option('tkg_vk_last_auth_err', $err);
        return array('', 'HTTP refresh: ' . $err);
    }

    $code = wp_remote_retrieve_response_code($resp);
    $body = wp_remote_retrieve_body($resp);
    $data = json_decode($body, true);

    if (!is_array($data) || empty($data['access_token'])) {
        $err = 'HTTP ' . $code . ': ' . (is_array($data) ? wp_json_encode($data, JSON_UNESCAPED_UNICODE) : substr((string) $body, 0, 300));
        update_option('tkg_vk_last_auth_err', $err);
        return array('', 'VK ID refresh: ' . $err);
    }

    update_option('tkg_vk_token', $data['access_token']);
    if (!empty($data['refresh_token'])) {
        update_option('tkg_vk_refresh_token', $data['refresh_token']);
    }
    $expires_in = !empty($data['expires_in']) ? (int) $data['expires_in'] : 3600;
    update_option('tkg_vk_token_expires', time() + $expires_in);
    if (!empty($data['user_id'])) {
        update_option('tkg_vk_user_id', (int) $data['user_id']);
    }
    delete_option('tkg_vk_last_auth_err');

    return array($data['access_token'], '');
}

function tkg_vk_token($force_refresh = false) {
    if (defined('TKG_VK_TOKEN') && TKG_VK_TOKEN) {
        return TKG_VK_TOKEN;
    }

    $token   = trim((string) get_option('tkg_vk_token', ''));
    $refresh = trim((string) get_option('tkg_vk_refresh_token', ''));
    $expires = (int) get_option('tkg_vk_token_expires', 0);

    if ($refresh && ($force_refresh || !$token || ($expires > 0 && time() >= ($expires - 120)))) {
        list($new_token, $err) = tkg_vk_refresh_access_token();
        if ($new_token) {
            return $new_token;
        }
    }

    return $token;
}


function tkg_vk_consume_oauth_code($code_in, $state_in, $device_id) {
    if (!is_user_logged_in() || !current_user_can('manage_options')) {
        auth_redirect();
        exit;
    }
    $uid = get_current_user_id();
    $saved = get_transient('tkg_vk_pkce_' . $uid);
    delete_transient('tkg_vk_pkce_' . $uid);
    $state_in = sanitize_text_field((string) $state_in);
    $code_in = sanitize_text_field((string) $code_in);
    $device_id = sanitize_text_field((string) $device_id);

    if (!is_array($saved) || empty($saved['state']) || !hash_equals($saved['state'], $state_in)) {
        update_option('tkg_vk_last_auth_err', 'Не совпал параметр state (попробуйте подключить VK ID ещё раз).');
        wp_safe_redirect(admin_url('options-general.php?page=tkg-vk&tkg_vk_msg=err'));
        exit;
    }
    if (!$device_id) {
        update_option('tkg_vk_last_auth_err', 'VK ID не передал device_id.');
        wp_safe_redirect(admin_url('options-general.php?page=tkg-vk&tkg_vk_msg=err'));
        exit;
    }

    $resp = wp_remote_post(TKG_VK_ID_TOKEN_URL, array(
        'timeout' => 30,
        'headers' => array('Content-Type' => 'application/x-www-form-urlencoded'),
        'body'    => array(
            'grant_type'    => 'authorization_code',
            'code'          => $code_in,
            'code_verifier' => $saved['verifier'],
            'client_id'     => tkg_vk_client_id(),
            'device_id'     => $device_id,
            'redirect_uri'  => tkg_vk_redirect_uri(),
            'state'         => tkg_vk_random_str(32),
        ),
    ));

    if (is_wp_error($resp)) {
        update_option('tkg_vk_last_auth_err', $resp->get_error_message());
        wp_safe_redirect(admin_url('options-general.php?page=tkg-vk&tkg_vk_msg=err'));
        exit;
    }

    $body = wp_remote_retrieve_body($resp);
    $data = json_decode($body, true);

    if (!is_array($data) || empty($data['access_token'])) {
        $err = is_array($data) ? wp_json_encode($data, JSON_UNESCAPED_UNICODE) : substr((string) $body, 0, 300);
        update_option('tkg_vk_last_auth_err', 'Обмен кода на токен: ' . $err);
        wp_safe_redirect(admin_url('options-general.php?page=tkg-vk&tkg_vk_msg=err'));
        exit;
    }

    update_option('tkg_vk_token', $data['access_token']);
    if (!empty($data['refresh_token'])) {
        update_option('tkg_vk_refresh_token', $data['refresh_token']);
    }
    update_option('tkg_vk_device_id', $device_id);
    $expires_in = !empty($data['expires_in']) ? (int) $data['expires_in'] : 3600;
    update_option('tkg_vk_token_expires', time() + $expires_in);
    if (!empty($data['user_id'])) {
        update_option('tkg_vk_user_id', (int) $data['user_id']);
    }
    delete_option('tkg_vk_last_auth_err');

    wp_safe_redirect(admin_url('options-general.php?page=tkg-vk&tkg_vk_msg=connected'));
    exit;
}

add_filter('rest_authentication_errors', function ($result) {
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
    if (strpos($uri, '/tkg-vk/v1/callback') === false) {
        return $result;
    }
    return true;
}, 20);

add_action('rest_api_init', function () {
    register_rest_route('tkg-vk/v1', '/callback', array(
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => function (WP_REST_Request $req) {
            tkg_vk_consume_oauth_code(
                (string) $req->get_param('code'),
                (string) $req->get_param('state'),
                (string) $req->get_param('device_id')
            );
            return new WP_REST_Response(null, 302);
        },
    ));
});

add_action('plugins_loaded', function () {
    if (is_admin() && !empty($_GET['force-check'])) {
        delete_transient('tkg_vk_gh_release');
    }
});

add_action('admin_menu', function () {
    add_options_page('ВК автопостинг', 'ВК автопостинг', 'manage_options', 'tkg-vk', 'tkg_vk_settings_page');
});

add_action('admin_init', function () {
    register_setting('tkg_vk_group', 'tkg_vk_client_id', array('type' => 'string', 'sanitize_callback' => 'trim', 'default' => ''));
    register_setting('tkg_vk_group', 'tkg_vk_group_id', array('type' => 'integer', 'sanitize_callback' => 'tkg_vk_sanitize_group_id', 'default' => 0));
    register_setting('tkg_vk_group', 'tkg_vk_scope', array('type' => 'string', 'sanitize_callback' => 'trim', 'default' => 'wall photos groups'));
    register_setting('tkg_vk_group', 'tkg_vk_redirect_uri', array('type' => 'string', 'sanitize_callback' => 'esc_url_raw', 'default' => ''));
    register_setting('tkg_vk_group', 'tkg_vk_token', array('type' => 'string', 'sanitize_callback' => 'trim', 'default' => ''));

    if (!current_user_can('manage_options')) { return; }

    if (!empty($_GET['page']) && $_GET['page'] === 'tkg-vk' && !empty($_GET['code']) && !empty($_GET['state'])) {
        tkg_vk_consume_oauth_code(
            wp_unslash($_GET['code']),
            wp_unslash($_GET['state']),
            !empty($_GET['device_id']) ? wp_unslash($_GET['device_id']) : ''
        );
    }
});

add_action('admin_post_tkg_vk_start_oauth', function () {
    if (!current_user_can('manage_options')) { wp_die('Нет прав'); }
    check_admin_referer('tkg_vk_oauth_action');

    $client_id = tkg_vk_client_id();
    if (!$client_id) {
        update_option('tkg_vk_last_auth_err', 'Сначала укажите и сохраните ID приложения VK ID (App ID).');
        wp_safe_redirect(admin_url('options-general.php?page=tkg-vk&tkg_vk_msg=err'));
        exit;
    }

    $uid      = get_current_user_id();
    $state    = tkg_vk_random_str(32);
    $verifier = tkg_vk_random_str(64);
    $challenge = tkg_vk_base64url(hash('sha256', $verifier, true));

    set_transient('tkg_vk_pkce_' . $uid, array(
        'state'    => $state,
        'verifier' => $verifier,
    ), 10 * MINUTE_IN_SECONDS);

    $auth_url = add_query_arg(array(
        'response_type'         => 'code',
        'client_id'             => $client_id,
        'redirect_uri'          => tkg_vk_redirect_uri(),
        'state'                 => $state,
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
        'scope'                 => tkg_vk_scope(),
    ), TKG_VK_ID_AUTH_URL);

    wp_redirect($auth_url);
    exit;
});

add_action('admin_post_tkg_vk_refresh_now', function () {
    if (!current_user_can('manage_options')) { wp_die('Нет прав'); }
    check_admin_referer('tkg_vk_oauth_action');
    list($tok, $err) = tkg_vk_refresh_access_token();
    $msg = $tok ? 'refreshed' : 'err';
    wp_safe_redirect(admin_url('options-general.php?page=tkg-vk&tkg_vk_msg=' . $msg));
    exit;
});

add_action('admin_post_tkg_vk_disconnect', function () {
    if (!current_user_can('manage_options')) { wp_die('Нет прав'); }
    check_admin_referer('tkg_vk_oauth_action');
    delete_option('tkg_vk_token');
    delete_option('tkg_vk_refresh_token');
    delete_option('tkg_vk_device_id');
    delete_option('tkg_vk_token_expires');
    delete_option('tkg_vk_user_id');
    delete_option('tkg_vk_last_auth_err');
    wp_safe_redirect(admin_url('options-general.php?page=tkg-vk&tkg_vk_msg=disconnected'));
    exit;
});

function tkg_vk_settings_page() {
    $has_token_const = defined('TKG_VK_TOKEN') && TKG_VK_TOKEN;
    $has_gid_const   = defined('TKG_VK_GROUP_ID') && TKG_VK_GROUP_ID;
    $has_cid_const   = defined('TKG_VK_CLIENT_ID') && TKG_VK_CLIENT_ID;
    $gid        = tkg_vk_group_id();
    $client_id  = tkg_vk_client_id();
    $has_refresh = (bool) get_option('tkg_vk_refresh_token', '');
    $expires    = (int) get_option('tkg_vk_token_expires', 0);
    $vk_uid     = (int) get_option('tkg_vk_user_id', 0);
    $last_err   = (string) get_option('tkg_vk_last_auth_err', '');
    $msg        = !empty($_GET['tkg_vk_msg']) ? sanitize_text_field(wp_unslash($_GET['tkg_vk_msg'])) : '';
    ?>
    <div class="wrap">
        <h1>ВК автопостинг (VK ID)</h1>

        <?php if ($msg === 'connected') : ?>
            <div class="notice notice-success is-dismissible"><p>VK ID успешно подключён. Получены <code>access_token</code> и <code>refresh_token</code>.</p></div>
        <?php elseif ($msg === 'refreshed') : ?>
            <div class="notice notice-success is-dismissible"><p>Токен VK ID успешно обновлён.</p></div>
        <?php elseif ($msg === 'disconnected') : ?>
            <div class="notice notice-info is-dismissible"><p>Авторизация VK ID отключена, сохранённые токены удалены.</p></div>
        <?php elseif ($msg === 'err' && $last_err) : ?>
            <div class="notice notice-error is-dismissible"><p><strong>Ошибка VK ID:</strong> <?php echo esc_html($last_err); ?></p></div>
        <?php endif; ?>

        <form method="post" action="options.php">
            <?php settings_fields('tkg_vk_group'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="tkg_vk_client_id">ID приложения VK ID (App ID)</label></th>
                    <td>
                        <?php if ($has_cid_const) : ?>
                            <p><em>Задан в wp-config.php (<code>TKG_VK_CLIENT_ID</code>).</em></p>
                        <?php endif; ?>
                        <input type="text" id="tkg_vk_client_id" name="tkg_vk_client_id" value="<?php echo esc_attr($client_id); ?>" class="regular-text" placeholder="Например: 52123456" />
                        <p class="description">Создайте веб-приложение в кабинете <a href="https://id.vk.com/about/business/go" target="_blank" rel="noopener">VK ID для бизнеса</a> и скопируйте его ID.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="tkg_vk_group_id">ID сообщества ВК (число, без минуса)</label></th>
                    <td>
                        <?php if ($has_gid_const) : ?>
                            <p><em>Задан в wp-config.php (<code>TKG_VK_GROUP_ID</code>).</em></p>
                        <?php endif; ?>
                        <input type="text" id="tkg_vk_group_id" name="tkg_vk_group_id" value="<?php echo esc_attr($gid ? (string) $gid : ''); ?>" class="regular-text" placeholder="Например: 221234567" />
                        <p class="description">Числовой ID вашей группы ВК (только цифры из <code>club123456789</code>). Авторизованный аккаунт VK ID должен быть администратором этого сообщества.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="tkg_vk_redirect_uri">Доверенный Redirect URI</label></th>
                    <td>
                        <input type="text" id="tkg_vk_redirect_uri" name="tkg_vk_redirect_uri" value="<?php echo esc_attr(tkg_vk_redirect_uri()); ?>" class="large-text code" readonly="readonly" />
                        <p class="description">Вставьте в поле «Доверенный Redirect URL» этот адрес целиком. Знак вопроса и параметры VK не принимает.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="tkg_vk_scope">Права доступа (scope)</label></th>
                    <td>
                        <input type="text" id="tkg_vk_scope" name="tkg_vk_scope" value="<?php echo esc_attr(tkg_vk_scope()); ?>" class="regular-text code" />
                        <p class="description">По умолчанию: <code>wall photos groups</code> (через пробел).</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="tkg_vk_token">Токен доступа (заполняется автоматически)</label></th>
                    <td>
                        <?php if ($has_token_const) : ?>
                            <p><em>Токен задан в wp-config.php (<code>TKG_VK_TOKEN</code>).</em></p>
                        <?php endif; ?>
                        <input type="password" id="tkg_vk_token" name="tkg_vk_token" value="<?php echo esc_attr(get_option('tkg_vk_token', '')); ?>" class="regular-text" autocomplete="off" />
                        <p class="description">После нажатия «Подключить VK ID» ниже поле заполнится само, а <code>refresh_token</code> будет продлевать его автоматически.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button('Сохранить настройки'); ?>
        </form>

        <hr />
        <h2>Авторизация VK ID (OAuth 2.1 + PKCE)</h2>
        <p>
            Статус токена: <strong><?php echo get_option('tkg_vk_token', '') || $has_token_const ? 'задан' : 'не задан'; ?></strong> |
            Автопродление (<code>refresh_token</code>): <strong><?php echo $has_refresh ? 'активно' : 'нет'; ?></strong>
            <?php if ($vk_uid) : ?> | Аккаунт VK ID: <strong>id<?php echo (int) $vk_uid; ?></strong><?php endif; ?>
            <?php if ($expires) : ?> | Истекает: <strong><?php echo esc_html(wp_date('Y-m-d H:i:s', $expires)); ?></strong><?php endif; ?>
        </p>

        <?php if ($last_err && $msg !== 'err') : ?>
            <p style="color:#b32d2e;">Последняя ошибка авторизации: <?php echo esc_html($last_err); ?></p>
        <?php endif; ?>

        <p style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                <?php wp_nonce_field('tkg_vk_oauth_action'); ?>
                <input type="hidden" name="action" value="tkg_vk_start_oauth" />
                <button type="submit" class="button button-primary" <?php disabled(!$client_id); ?>>Подключить VK ID</button>
            </form>

            <?php if ($has_refresh) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                    <?php wp_nonce_field('tkg_vk_oauth_action'); ?>
                    <input type="hidden" name="action" value="tkg_vk_refresh_now" />
                    <button type="submit" class="button">Обновить токен сейчас</button>
                </form>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                    <?php wp_nonce_field('tkg_vk_oauth_action'); ?>
                    <input type="hidden" name="action" value="tkg_vk_disconnect" />
                    <button type="submit" class="button">Отключить VK ID</button>
                </form>
            <?php endif; ?>
        </p>

        <hr />
        <p>Версия плагина: <strong><?php echo esc_html(TKG_VK_VERSION); ?></strong>. <a href="<?php echo esc_url(admin_url('update-core.php?force-check=1')); ?>">Проверить обновление с GitHub</a></p>
    </div>
    <?php
}

function tkg_vk_api($method, $params = array(), $use_post = false, $retried = false) {
    $token = tkg_vk_token();
    if (!$token) { return array('error' => 'нет токена (подключите VK ID в настройках плагина)'); }
    $req_params = $params;
    $req_params['access_token'] = $token;
    $req_params['v'] = TKG_VK_API_V;
    $url = 'https://api.vk.com/method/' . $method;
    if ($use_post) {
        $resp = wp_remote_post($url, array('timeout' => 30, 'body' => $req_params));
    } else {
        $resp = wp_remote_get(add_query_arg($req_params, $url), array('timeout' => 30));
    }
    if (is_wp_error($resp)) { return array('error' => $resp->get_error_message()); }
    $code = wp_remote_retrieve_response_code($resp);
    $body = wp_remote_retrieve_body($resp);
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return array('error' => 'пустой или не-JSON ответ HTTP ' . $code);
    }

    /* Если токен протух (код 5) и есть refresh_token — обновляем и повторяем запрос один раз */
    if (!$retried && isset($data['error']['error_code']) && (int) $data['error']['error_code'] === 5 && get_option('tkg_vk_refresh_token', '')) {
        $new_token = tkg_vk_token(true);
        if ($new_token && $new_token !== $token) {
            return tkg_vk_api($method, $params, $use_post, true);
        }
    }

    return $data;
}

function tkg_vk_err_text($r) {
    if (!isset($r['error'])) { return 'unknown'; }
    if (is_array($r['error'])) { return wp_json_encode($r['error'], JSON_UNESCAPED_UNICODE); }
    return (string) $r['error'];
}

function tkg_vk_group_id() {
    if (defined('TKG_VK_GROUP_ID') && TKG_VK_GROUP_ID) {
        return abs((int) TKG_VK_GROUP_ID);
    }
    return abs((int) get_option('tkg_vk_group_id', 0));
}

function tkg_vk_to_jpeg($data) {
    try {
        if (class_exists('Imagick')) {
            $im = new Imagick();
            $im->readImageBlob($data);
            if (strtoupper($im->getImageFormat()) === 'JPEG') {
                $out = $im->getImageBlob();
                $im->clear();
                return $out;
            }
            $im->setImageBackgroundColor('white');
            if (method_exists($im, 'mergeImageLayers')) {
                $flat = $im->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                if ($flat instanceof Imagick) { $im->clear(); $im = $flat; }
            } elseif (method_exists($im, 'flattenImages')) {
                $flat = $im->flattenImages();
                if ($flat instanceof Imagick) { $im->clear(); $im = $flat; }
            }
            $im->setImageFormat('jpeg');
            $im->setImageCompressionQuality(88);
            $out = $im->getImageBlob();
            $im->clear();
            if ($out) { return $out; }
        }
    } catch (Throwable $e) {
        /* fallback к GD */
    }
    if (function_exists('imagecreatefromstring')) {
        $img = @imagecreatefromstring($data);
        if ($img) {
            $w = imagesx($img); $h = imagesy($img);
            $bg = imagecreatetruecolor($w, $h);
            $white = imagecolorallocate($bg, 255, 255, 255);
            imagefilledrectangle($bg, 0, 0, $w, $h, $white);
            imagecopy($bg, $img, 0, 0, 0, 0, $w, $h);
            ob_start(); imagejpeg($bg, null, 88); $out = ob_get_clean();
            imagedestroy($img); imagedestroy($bg);
            if ($out) { return $out; }
        }
    }
    return '';
}

function tkg_vk_jpeg_bytes($image) {
    $data = null; $fname = 'image.jpg';
    if (@is_file($image)) {
        $data = @file_get_contents($image);
        $fname = basename($image);
    } else {
        $g = wp_remote_get($image, array('timeout' => 30));
        if (!is_wp_error($g)) {
            $data = wp_remote_retrieve_body($g);
            $path = parse_url($image, PHP_URL_PATH);
            if ($path) { $fname = basename($path); }
        }
    }
    if (!$data) { return array('', '', 'не прочитан файл обложки'); }
    $data = tkg_vk_to_jpeg($data);
    if (!$data) { return array('', '', 'не удалось конвертировать обложку в JPEG'); }
    $fname = preg_replace('/\.[A-Za-z0-9]+$/', '', $fname) . '.jpg';
    return array($data, $fname, '');
}

function tkg_vk_multipart($field, $fname, $data) {
    $boundary = wp_generate_password(24, false);
    $body  = "--$boundary\r\n";
    $body .= 'Content-Disposition: form-data; name="' . $field . '"; filename="' . $fname . '"' . "\r\n";
    $body .= "Content-Type: image/jpeg\r\n\r\n";
    $body .= $data . "\r\n";
    $body .= "--$boundary--\r\n";
    return array($boundary, $body);
}

function tkg_vk_post_file($upload_url, $field, $fname, $data) {
    if (function_exists('curl_init') && class_exists('CURLFile')) {
        $tmp = wp_tempnam($fname);
        if ($tmp && @file_put_contents($tmp, $data) !== false) {
            $ch = curl_init($upload_url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            curl_setopt($ch, CURLOPT_POSTFIELDS, array(
                $field => new CURLFile($tmp, 'image/jpeg', $fname),
            ));
            $resp = curl_exec($ch);
            $curl_err = curl_error($ch);
            curl_close($ch);
            @unlink($tmp);
            if ($resp === false) {
                return array('error' => 'cURL: ' . $curl_err);
            }
            $u = json_decode($resp, true);
            return is_array($u) ? $u : array('error' => 'пустой ответ загрузки (cURL)');
        }
    }

    list($boundary, $body) = tkg_vk_multipart($field, $fname, $data);
    $up = wp_remote_post($upload_url, array(
        'timeout' => 60,
        'headers' => array('Content-Type' => 'multipart/form-data; boundary=' . $boundary),
        'body'    => $body,
    ));
    if (is_wp_error($up)) { return array('error' => $up->get_error_message()); }
    $u = json_decode(wp_remote_retrieve_body($up), true);
    return is_array($u) ? $u : array('error' => 'пустой ответ загрузки');
}

function tkg_vk_photo_ref($p) {
    if (empty($p['id']) || !isset($p['owner_id'])) { return ''; }
    $ref = 'photo' . $p['owner_id'] . '_' . $p['id'];
    if (!empty($p['access_key'])) { $ref .= '_' . $p['access_key']; }
    return $ref;
}

function tkg_vk_upload_image($gid, $image) {
    list($data, $fname, $read_err) = tkg_vk_jpeg_bytes($image);
    if ($read_err) { return array('', $read_err); }

    $wall = tkg_vk_api('photos.getWallUploadServer', array('group_id' => $gid));
    if (empty($wall['response']['upload_url'])) {
        return array('', 'photos.getWallUploadServer: ' . tkg_vk_err_text($wall));
    }

    $u = tkg_vk_post_file($wall['response']['upload_url'], 'photo', $fname, $data);
    if (!empty($u['error'])) {
        return array('', 'upload: ' . tkg_vk_err_text($u));
    }
    if (empty($u['photo']) || $u['photo'] === '[]' || !isset($u['server'], $u['hash'])) {
        return array('', 'ВК не принял файл обложки: ' . wp_json_encode($u, JSON_UNESCAPED_UNICODE));
    }

    $s = tkg_vk_api('photos.saveWallPhoto', array(
        'group_id' => $gid,
        'photo'    => $u['photo'],
        'server'   => $u['server'],
        'hash'     => $u['hash'],
    ), true);

    if (!empty($s['response'][0])) {
        $ref = tkg_vk_photo_ref($s['response'][0]);
        if ($ref) { return array($ref, ''); }
    }
    return array('', 'photos.saveWallPhoto: ' . tkg_vk_err_text($s));
}

function tkg_vk_publish_post($post_id) {
    $lines = array();
    $write = function ($text) use ($post_id, &$lines) {
        $lines[] = $text;
        update_post_meta($post_id, '_tkg_vk_log', implode(' | ', $lines));
        return implode(' | ', $lines);
    };

    try {
        $posted = get_post_meta($post_id, '_tkg_vk_posted', true);
        if ($posted) {
            return $write('SKIP: уже опубликовано #' . $posted);
        }

        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, tkg_vk_post_types(), true)) {
            $type = $post ? $post->post_type : 'нет записи';
            return $write('ERR: неподходящий тип записи (' . $type . ')');
        }
        if (!tkg_vk_token()) {
            return $write('ERR: не задан токен ВК (подключите VK ID в настройках)');
        }

        $gid = tkg_vk_group_id();
        if (!$gid) {
            return $write('ERR: не задан ID сообщества (укажите в Настройки → ВК автопостинг)');
        }

        $title = html_entity_decode(get_the_title($post_id), ENT_QUOTES, 'UTF-8');
        $url   = get_permalink($post_id);
        $desc  = get_post_meta($post_id, '_seopress_titles_desc', true);
        if (!$desc) {
            $desc = has_excerpt($post_id) ? get_the_excerpt($post_id) : wp_trim_words(wp_strip_all_tags($post->post_content), 40, '…');
        }
        $tags = '';
        $cats = wp_get_post_terms($post_id, 'category', array('fields' => 'names'));
        if (!is_wp_error($cats)) {
            foreach ($cats as $c) {
                $tags .= ' #' . preg_replace('/\s+/u', '', $c);
            }
        }
        $message = "🚚 " . $title . "\n\n" . $desc . "\n" . trim($tags) . "\n\n" . $url;

        $thumb = get_post_thumbnail_id($post_id);
        if (!$thumb) {
            return $write('BLOCKED: основная обложка не назначена');
        }

        $image = get_attached_file($thumb);
        if (!$image) {
            $image = wp_get_attachment_url($thumb);
        }
        if (!$image) {
            return $write('BLOCKED: файл основной обложки недоступен');
        }

        list($attachment, $photo_error) = tkg_vk_upload_image($gid, $image);
        if (!$attachment) {
            return $write('BLOCKED: не удалось загрузить фото: ' . $photo_error);
        }

        $params = array(
            'owner_id'    => '-' . $gid,
            'from_group'  => 1,
            'message'     => $message,
            'attachments' => $attachment,
        );
        $response = tkg_vk_api('wall.post', $params, true);
        if (!empty($response['response']['post_id'])) {
            $external_id = (int) $response['response']['post_id'];
            update_post_meta($post_id, '_tkg_vk_posted', $external_id);
            return $write('OK #' . $external_id . ' (с фото ' . $attachment . ') ' . gmdate('c'));
        }

        return $write('ERR: ' . tkg_vk_err_text($response));
    } catch (Throwable $e) {
        return $write('EX: ' . $e->getMessage());
    }
}

add_action('transition_post_status', function ($new, $old, $post) {
    if ($new === 'publish' && $old !== 'publish' && $post instanceof WP_Post) {
        tkg_vk_publish_post($post->ID);
    }
}, 10, 3);

function tkg_vk_gh_latest_release() {
    $force = is_admin() && !empty($_GET['force-check']);
    if ($force) { delete_transient('tkg_vk_gh_release'); }
    if (!$force) {
        $cache = get_transient('tkg_vk_gh_release');
        if (is_array($cache) && !empty($cache['version'])) { return $cache; }
    }
    $url = 'https://api.github.com/repos/' . TKG_VK_GH_REPO . '/releases/latest';
    $r = wp_remote_get($url, array('timeout' => 15, 'headers' => array(
        'Accept' => 'application/vnd.github+json',
        'User-Agent' => 'tkg-vk-autopost',
    )));
    if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) {
        return null;
    }
    $d = json_decode(wp_remote_retrieve_body($r), true);
    if (empty($d['tag_name'])) { return null; }
    $zip = isset($d['zipball_url']) ? $d['zipball_url'] : '';
    if (!empty($d['assets'])) {
        foreach ($d['assets'] as $a) {
            if (!empty($a['name']) && substr($a['name'], -4) === '.zip' && !empty($a['browser_download_url'])) {
                $zip = $a['browser_download_url'];
                break;
            }
        }
    }
    $out = array(
        'version'  => ltrim($d['tag_name'], 'vV'),
        'zip'      => $zip,
        'html_url' => isset($d['html_url']) ? $d['html_url'] : '',
        'notes'    => isset($d['body']) ? $d['body'] : '',
    );
    set_transient('tkg_vk_gh_release', $out, 2 * MINUTE_IN_SECONDS);
    return $out;
}

function tkg_vk_update_payload($file, $rel) {
    return array(
        'id'          => 'https://github.com/vpnkurs/tkg-vk-autopost',
        'slug'        => dirname($file),
        'plugin'      => $file,
        'version'     => $rel['version'],
        'new_version' => $rel['version'],
        'url'         => $rel['html_url'],
        'package'     => $rel['zip'],
        'tested'      => '7.1',
    );
}

function tkg_vk_inject_update($transient) {
    if (!is_object($transient)) { return $transient; }
    if (!isset($transient->response) || !is_array($transient->response)) { $transient->response = array(); }
    $file = plugin_basename(__FILE__);
    $current = '0';
    if (isset($transient->checked[$file])) {
        $current = $transient->checked[$file];
    } elseif (function_exists('get_plugin_data')) {
        $data = get_plugin_data(__FILE__, false, false);
        if (!empty($data['Version'])) { $current = $data['Version']; }
    }
    $rel = tkg_vk_gh_latest_release();
    if ($rel && !empty($rel['zip']) && version_compare($rel['version'], $current, '>')) {
        $transient->response[$file] = (object) tkg_vk_update_payload($file, $rel);
    }
    return $transient;
}

add_filter('update_plugins_github.com', function ($update, $plugin_data, $plugin_file) {
    if ($plugin_file !== plugin_basename(__FILE__)) { return $update; }
    $rel = tkg_vk_gh_latest_release();
    if (!$rel || empty($rel['zip']) || version_compare($rel['version'], $plugin_data['Version'], '<=')) {
        return $update;
    }
    return tkg_vk_update_payload($plugin_file, $rel);
}, 10, 3);

add_filter('pre_set_site_transient_update_plugins', 'tkg_vk_inject_update');
add_filter('site_transient_update_plugins', 'tkg_vk_inject_update');

add_filter('plugins_api', function ($res, $action, $args) {
    if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== dirname(plugin_basename(__FILE__))) { return $res; }
    $rel = tkg_vk_gh_latest_release();
    if (!$rel) { return $res; }
    return (object) array(
        'name'          => 'ТКГ — Автопостинг новостей во ВКонтакте',
        'slug'          => dirname(plugin_basename(__FILE__)),
        'version'       => $rel['version'],
        'author'        => 'ТК «Грузовоз»',
        'homepage'      => $rel['html_url'],
        'download_link' => $rel['zip'],
        'sections'      => array('changelog' => nl2br(esc_html($rel['notes']))),
    );
}, 10, 3);

add_filter('upgrader_source_selection', function ($source, $remote_source, $upgrader, $hook_extra = array()) {
    if (empty($hook_extra['plugin']) || $hook_extra['plugin'] !== plugin_basename(__FILE__)) { return $source; }
    $dest_name = dirname(plugin_basename(__FILE__));
    if ($dest_name === '.' || $dest_name === '') { $dest_name = 'tkg-vk-autopost'; }
    if (basename(untrailingslashit($source)) === $dest_name) { return $source; }
    global $wp_filesystem;
    $desired = trailingslashit($remote_source) . $dest_name;
    if ($wp_filesystem && $wp_filesystem->move(untrailingslashit($source), untrailingslashit($desired), true)) {
        return trailingslashit($desired);
    }
    return $source;
}, 10, 4);
