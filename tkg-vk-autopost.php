<?php
/**
 * Plugin Name: ТКГ — Автопостинг новостей во ВКонтакте
 * Description: При публикации записи постит на стену сообщества ВК заголовок, описание, рубрики-хэштеги, ссылку и обложку (с конвертацией в JPEG). Защита от дублей, страница настроек, ручной тест, лог, авто-обновление с GitHub.
 * Version: 1.0.4
 * Author: подготовлено для ТК «Грузовоз»
 * Update URI: https://github.com/vpnkurs/tkg-vk-autopost
 */

if (!defined('ABSPATH')) { exit; }

/* ==================== НАСТРОЙКИ ==================== */

define('TKG_VK_API_V', '5.199');
define('TKG_VK_GH_REPO', 'vpnkurs/tkg-vk-autopost');

function tkg_vk_post_types() { return array('post'); }

function tkg_vk_token() {
    if (defined('TKG_VK_TOKEN') && TKG_VK_TOKEN) { return TKG_VK_TOKEN; }
    return trim((string) get_option('tkg_vk_token', ''));
}

/* ==================== СТРАНИЦА НАСТРОЕК ==================== */

add_action('admin_menu', function () {
    add_options_page('ВК автопостинг', 'ВК автопостинг', 'manage_options', 'tkg-vk', 'tkg_vk_settings_page');
});

add_action('admin_init', function () {
    register_setting('tkg_vk_group', 'tkg_vk_token', array('type' => 'string', 'sanitize_callback' => 'trim', 'default' => ''));
});

function tkg_vk_settings_page() {
    $has_const = defined('TKG_VK_TOKEN') && TKG_VK_TOKEN;
    ?>
    <div class="wrap">
        <h1>ВК автопостинг</h1>
        <form method="post" action="options.php">
            <?php settings_fields('tkg_vk_group'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="tkg_vk_token">Ключ доступа сообщества ВК</label></th>
                    <td>
                        <?php if ($has_const) : ?>
                            <p><em>Ключ задан в wp-config.php (константа <code>TKG_VK_TOKEN</code>) — поле ниже не используется.</em></p>
                        <?php endif; ?>
                        <input type="password" id="tkg_vk_token" name="tkg_vk_token" value="<?php echo esc_attr(get_option('tkg_vk_token', '')); ?>" class="regular-text" autocomplete="off" />
                        <p class="description">Сообщество → Управление → Работа с API → Ключи доступа. Права: управление сообществом, стена, фотографии.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
        <p>Проверить публикацию вручную (под админом): <code><?php echo esc_html(admin_url('?tkg_vk_test=ID_ЗАПИСИ')); ?></code></p>
        <p>Статус ключа: <strong><?php echo tkg_vk_token() ? 'задан' : 'не задан'; ?></strong></p>
    </div>
    <?php
}

/* ==================== ВК API ==================== */

function tkg_vk_api($method, $params = array(), $use_post = false) {
    $token = tkg_vk_token();
    if (!$token) { return array('error' => 'нет ключа (настройте плагин)'); }
    $params['access_token'] = $token;
    $params['v'] = TKG_VK_API_V;
    $url = 'https://api.vk.com/method/' . $method;
    if ($use_post) {
        $resp = wp_remote_post($url, array('timeout' => 30, 'body' => $params));
    } else {
        $resp = wp_remote_get(add_query_arg(array_map('urlencode', $params), $url), array('timeout' => 30));
    }
    if (is_wp_error($resp)) { return array('error' => $resp->get_error_message()); }
    return json_decode(wp_remote_retrieve_body($resp), true);
}

function tkg_vk_group_id() {
    $cached = (int) get_option('tkg_vk_group_id');
    if ($cached) { return $cached; }
    $r = tkg_vk_api('groups.getById');
    $gid = 0;
    if (isset($r['response']['groups'][0]['id'])) { $gid = (int) $r['response']['groups'][0]['id']; }
    elseif (isset($r['response'][0]['id'])) { $gid = (int) $r['response'][0]['id']; }
    if ($gid) { update_option('tkg_vk_group_id', $gid); }
    return $gid;
}

function tkg_vk_to_jpeg($data) {
    if (class_exists('Imagick')) {
        try {
            $im = new Imagick();
            $im->readImageBlob($data);
            if (strtoupper($im->getImageFormat()) === 'JPEG') { $out = $im->getImageBlob(); $im->destroy(); return $out; }
            $im->setImageBackgroundColor('white');
            $im = $im->flattenImages();
            $im->setImageFormat('jpeg');
            $im->setImageCompressionQuality(85);
            $out = $im->getImageBlob();
            $im->destroy();
            if ($out) { return $out; }
        } catch (Exception $e) { /* ниже GD */ }
    }
    if (function_exists('imagecreatefromstring')) {
        $img = @imagecreatefromstring($data);
        if ($img) {
            $w = imagesx($img); $h = imagesy($img);
            $bg = imagecreatetruecolor($w, $h);
            $white = imagecolorallocate($bg, 255, 255, 255);
            imagefilledrectangle($bg, 0, 0, $w, $h, $white);
            imagecopy($bg, $img, 0, 0, 0, 0, $w, $h);
            ob_start(); imagejpeg($bg, null, 85); $out = ob_get_clean();
            imagedestroy($img); imagedestroy($bg);
            if ($out) { return $out; }
        }
    }
    return '';
}

function tkg_vk_upload_image($gid, $image) {
    $r = tkg_vk_api('photos.getWallUploadServer', array('group_id' => $gid));
    if (empty($r['response']['upload_url'])) { return ''; }
    $upload_url = $r['response']['upload_url'];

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
    if (!$data) { return ''; }

    $data = tkg_vk_to_jpeg($data);
    if (!$data) { return ''; }
    $fname = preg_replace('/\.[A-Za-z0-9]+$/', '', $fname) . '.jpg';

    $boundary = wp_generate_password(24, false);
    $body  = "--$boundary\r\n";
    $body .= 'Content-Disposition: form-data; name="photo"; filename="' . $fname . '"' . "\r\n";
    $body .= "Content-Type: application/octet-stream\r\n\r\n";
    $body .= $data . "\r\n";
    $body .= "--$boundary--\r\n";

    $up = wp_remote_post($upload_url, array(
        'timeout' => 60,
        'headers' => array('Content-Type' => 'multipart/form-data; boundary=' . $boundary),
        'body'    => $body,
    ));
    if (is_wp_error($up)) { return ''; }
    $u = json_decode(wp_remote_retrieve_body($up), true);
    if (empty($u['photo']) || $u['photo'] === '[]') { return ''; }

    $s = tkg_vk_api('photos.saveWallPhoto', array(
        'group_id' => $gid,
        'server'   => $u['server'],
        'photo'    => $u['photo'],
        'hash'     => $u['hash'],
    ), true);
    if (empty($s['response'][0])) { return ''; }
    $p = $s['response'][0];
    return 'photo' . $p['owner_id'] . '_' . $p['id'];
}

/* ==================== ПУБЛИКАЦИЯ ==================== */

function tkg_vk_publish_post($post_id) {
    update_post_meta($post_id, '_tkg_vk_log', 'DEBUG: start ' . date('c') . ' posted_meta=' . (get_post_meta($post_id, '_tkg_vk_posted', true) ? 'yes' : 'no'));

    if (get_post_meta($post_id, '_tkg_vk_posted', true)) {
        update_post_meta($post_id, '_tkg_vk_log', 'DEBUG: early return already posted');
        return;
    }

    $post = get_post($post_id);
    if (!$post || !in_array($post->post_type, tkg_vk_post_types(), true)) {
        update_post_meta($post_id, '_tkg_vk_log', 'DEBUG: wrong post type or post not found');
        return;
    }

    if (!tkg_vk_token()) {
        update_post_meta($post_id, '_tkg_vk_log', 'ERR: не задан ключ ВК (настройки плагина) ' . date('c'));
        return;
    }

    $gid = tkg_vk_group_id();
    if (!$gid) {
        update_post_meta($post_id, '_tkg_vk_log', 'ERR: не удалось определить ID сообщества (проверьте ключ) ' . date('c'));
        return;
    }

    $title = html_entity_decode(get_the_title($post_id), ENT_QUOTES, 'UTF-8');
    $url   = get_permalink($post_id);

    $desc = get_post_meta($post_id, '_seopress_titles_desc', true);
    if (!$desc) {
        $desc = has_excerpt($post_id) ? get_the_excerpt($post_id) : wp_trim_words(wp_strip_all_tags($post->post_content), 40, '…');
    }

    $tags = '';
    foreach (wp_get_post_terms($post_id, 'category', array('fields' => 'names')) as $c) {
        $tags .= ' #' . preg_replace('/\s+/u', '', $c);
    }

    $message = "🚚 " . $title . "\n\n" . $desc . "\n" . trim($tags) . "\n\n" . $url;

    $att = '';
    $thumb = get_post_thumbnail_id($post_id);
    if ($thumb) {
        $img = get_attached_file($thumb);
        if (!$img) { $img = wp_get_attachment_url($thumb); }
        $att = tkg_vk_upload_image($gid, $img);
    }

    $params = array('owner_id' => '-' . $gid, 'from_group' => 1, 'message' => $message);
    $params['attachments'] = $att ? $att : $url;

    $r = tkg_vk_api('wall.post', $params, true);

    if (!empty($r['response']['post_id'])) {
        update_post_meta($post_id, '_tkg_vk_posted', (int) $r['response']['post_id']);
        update_post_meta($post_id, '_tkg_vk_log', 'OK #' . $r['response']['post_id'] . ($att ? ' (с фото)' : ' (ссылкой)') . ' ' . date('c'));
    } else {
        $err = isset($r['error']) ? (is_array($r['error']) ? wp_json_encode($r['error'], JSON_UNESCAPED_UNICODE) : $r['error']) : 'unknown';
        update_post_meta($post_id, '_tkg_vk_log', 'ERR: ' . $err . ' ' . date('c'));
    }
}

add_action('transition_post_status', function ($new, $old, $post) {
    if ($new === 'publish' && $old !== 'publish') {
        tkg_vk_publish_post($post->ID);
    }
}, 10, 3);

// Ручной тест/повтор: /wp-admin/?tkg_vk_test=ID_ЗАПИСИ
add_action('admin_init', function () {
    if (current_user_can('manage_options') && isset($_GET['tkg_vk_test'])) {
        $pid = intval($_GET['tkg_vk_test']);
        delete_post_meta($pid, '_tkg_vk_posted');
        tkg_vk_publish_post($pid);
        wp_die('VK автопостинг — результат для записи ' . $pid . ': ' . esc_html(get_post_meta($pid, '_tkg_vk_log', true)));
    }
});

/* ==================== АВТО-ОБНОВЛЕНИЕ С GITHUB RELEASES ==================== */

function tkg_vk_gh_latest_release() {
    $cache = get_transient('tkg_vk_gh_release');
    if ($cache !== false) { return $cache ?: null; }
    $url = 'https://api.github.com/repos/' . TKG_VK_GH_REPO . '/releases/latest';
    $r = wp_remote_get($url, array('timeout' => 15, 'headers' => array(
        'Accept' => 'application/vnd.github+json',
        'User-Agent' => 'tkg-vk-autopost',
    )));
    if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) {
        set_transient('tkg_vk_gh_release', '', 6 * HOUR_IN_SECONDS);
        return null;
    }
    $d = json_decode(wp_remote_retrieve_body($r), true);
    if (empty($d['tag_name'])) { set_transient('tkg_vk_gh_release', '', 6 * HOUR_IN_SECONDS); return null; }
    $zip = isset($d['zipball_url']) ? $d['zipball_url'] : '';
    if (!empty($d['assets'])) {
        foreach ($d['assets'] as $a) {
            if (isset($a['name']) && substr($a['name'], -4) === '.zip') { $zip = $a['browser_download_url']; break; }
        }
    }
    $out = array(
        'version'  => ltrim($d['tag_name'], 'vV'),
        'zip'      => $zip,
        'html_url' => isset($d['html_url']) ? $d['html_url'] : '',
        'notes'    => isset($d['body']) ? $d['body'] : '',
    );
    set_transient('tkg_vk_gh_release', $out, 6 * HOUR_IN_SECONDS);
    return $out;
}

add_filter('pre_set_site_transient_update_plugins', function ($transient) {
    if (empty($transient->checked)) { return $transient; }
    $slug = plugin_basename(__FILE__);
    $current = isset($transient->checked[$slug]) ? $transient->checked[$slug] : '0';
    $rel = tkg_vk_gh_latest_release();
    if ($rel && !empty($rel['zip']) && version_compare($rel['version'], $current, '>')) {
        $transient->response[$slug] = (object) array(
            'slug'        => dirname($slug),
            'plugin'      => $slug,
            'new_version' => $rel['version'],
            'url'         => $rel['html_url'],
            'package'     => $rel['zip'],
        );
    }
    return $transient;
});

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
    if (basename(untrailingslashit($source)) === 'tkg-vk-autopost') { return $source; }
    global $wp_filesystem;
    $desired = trailingslashit($remote_source) . 'tkg-vk-autopost';
    if ($wp_filesystem && $wp_filesystem->move(untrailingslashit($source), untrailingslashit($desired), true)) {
        return trailingslashit($desired);
    }
    return $source;
}, 10, 4);
