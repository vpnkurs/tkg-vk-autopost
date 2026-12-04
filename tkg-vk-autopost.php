<?php
/**
 * Plugin Name: ТКГ — Автопостинг новостей во ВКонтакте
 * Description: При публикации записи постит на стену сообщества ВК заголовок, описание, рубрики-хэштеги, ссылку и обложку (с конвертацией в JPEG). Защита от дублей, страница настроек, ручной тест, лог, авто-обновление с GitHub.
 * Version: 1.0.8
 * Author: подготовлено для ТК «Грузовоз»
 * Update URI: https://github.com/vpnkurs/tkg-vk-autopost
 */

if (!defined('ABSPATH')) { exit; }

define('TKG_VK_API_V', '5.199');
define('TKG_VK_GH_REPO', 'vpnkurs/tkg-vk-autopost');

function tkg_vk_post_types() { return array('post'); }

function tkg_vk_token() {
    if (defined('TKG_VK_TOKEN') && TKG_VK_TOKEN) { return TKG_VK_TOKEN; }
    return trim((string) get_option('tkg_vk_token', ''));
}

add_action('plugins_loaded', function () {
    if (is_admin() && !empty($_GET['force-check'])) {
        delete_transient('tkg_vk_gh_release');
    }
});

add_action('admin_menu', function () {
    add_options_page('ВК автопостинг', 'ВК автопостинг', 'manage_options', 'tkg-vk', 'tkg_vk_settings_page');
});

add_action('admin_init', function () {
    register_setting('tkg_vk_group', 'tkg_vk_token', array('type' => 'string', 'sanitize_callback' => 'trim', 'default' => ''));
});

function tkg_vk_settings_page() {
    $has_const = defined('TKG_VK_TOKEN') && TKG_VK_TOKEN;
    $gid = (int) get_option('tkg_vk_group_id');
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
        <p>Статус ключа: <strong><?php echo tkg_vk_token() ? 'задан' : 'не задан'; ?></strong>. ID сообщества: <strong><?php echo $gid ? (int) $gid : 'ещё не определён'; ?></strong>.</p>
        <p>Версия плагина: <strong>1.0.8</strong>. <a href="<?php echo esc_url(admin_url('update-core.php?force-check=1')); ?>">Проверить обновление с GitHub</a></p>
    </div>
    <?php
}

function tkg_vk_api($method, $params = array(), $use_post = false) {
    $token = tkg_vk_token();
    if (!$token) { return array('error' => 'нет ключа (настройте плагин)'); }
    $params['access_token'] = $token;
    $params['v'] = TKG_VK_API_V;
    $url = 'https://api.vk.com/method/' . $method;
    $args = array('timeout' => 30);
    if ($use_post) {
        $resp = wp_remote_post($url, array('timeout' => 30, 'body' => $params));
    } else {
        $resp = wp_remote_get(add_query_arg($params, $url), $args);
    }
    if (is_wp_error($resp)) { return array('error' => $resp->get_error_message()); }
    $code = wp_remote_retrieve_response_code($resp);
    $body = wp_remote_retrieve_body($resp);
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return array('error' => 'пустой или не-JSON ответ HTTP ' . $code);
    }
    return $data;
}

function tkg_vk_err_text($r) {
    if (!isset($r['error'])) { return 'unknown'; }
    if (is_array($r['error'])) { return wp_json_encode($r['error'], JSON_UNESCAPED_UNICODE); }
    return (string) $r['error'];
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
            $im->setImageCompressionQuality(85);
            $out = $im->getImageBlob();
            $im->clear();
            if ($out) { return $out; }
        }
    } catch (Throwable $e) {
        /* ниже GD */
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

function tkg_vk_save_uploaded($u, $gid, $kind) {
    if (!empty($u['photo']) && $u['photo'] !== '[]' && isset($u['server'], $u['hash'])) {
        $method = $kind === 'messages' ? 'photos.saveMessagesPhoto' : 'photos.saveWallPhoto';
        $params = array('photo' => $u['photo'], 'server' => $u['server'], 'hash' => $u['hash']);
        if ($kind !== 'messages') { $params['group_id'] = $gid; }
        $s = tkg_vk_api($method, $params, true);
        if (!empty($s['response'][0])) { return array(tkg_vk_photo_ref($s['response'][0]), ''); }
        return array('', $method . ': ' . tkg_vk_err_text($s));
    }
    $file = isset($u['files']['file1']) ? $u['files']['file1'] : array();
    if (!empty($file['sha']) && isset($file['secret'])) {
        $s = tkg_vk_api('photos.saveMessagesPhoto', array(
            'photo'  => $file['sha'] . '_' . $file['secret'],
            'server' => isset($u['server']) ? $u['server'] : 0,
            'hash'   => isset($u['hash']) ? $u['hash'] : '',
        ), true);
        if (!empty($s['response'][0])) { return array(tkg_vk_photo_ref($s['response'][0]), ''); }
        return array('', 'saveMessagesPhoto: ' . tkg_vk_err_text($s));
    }
    return array('', 'ВК не принял файл обложки');
}

function tkg_vk_upload_image($gid, $image) {
    list($data, $fname, $read_err) = tkg_vk_jpeg_bytes($image);
    if ($read_err) { return array('', $read_err); }

    $notes = array();
    $wall = tkg_vk_api('photos.getWallUploadServer', array('group_id' => $gid));
    if (!empty($wall['response']['upload_url'])) {
        $u = tkg_vk_post_file($wall['response']['upload_url'], 'photo', $fname, $data);
        list($ref, $err) = tkg_vk_save_uploaded($u, $gid, 'wall');
        if ($ref) { return array($ref, ''); }
        $notes[] = $err;
    } else {
        $notes[] = 'wall: ' . tkg_vk_err_text($wall);
    }

    $msg = tkg_vk_api('photos.getMessagesUploadServer');
    if (empty($msg['response']['upload_url'])) {
        $notes[] = 'messages: ' . tkg_vk_err_text($msg);
        return array('', implode('; ', $notes));
    }
    $u = tkg_vk_post_file($msg['response']['upload_url'], 'photo', $fname, $data);
    if (empty($u['photo']) && empty($u['files']['file1'])) {
        $u = tkg_vk_post_file($msg['response']['upload_url'], 'file1', $fname, $data);
    }
    list($ref, $err) = tkg_vk_save_uploaded($u, $gid, 'messages');
    if ($ref) { return array($ref, ''); }
    $notes[] = $err;
    return array('', implode('; ', $notes));
}

function tkg_vk_publish_post($post_id, $force = false) {
    $lines = array();
    $write = function ($text) use ($post_id, &$lines) {
        $lines[] = $text;
        update_post_meta($post_id, '_tkg_vk_log', implode(' | ', $lines));
        return implode(' | ', $lines);
    };

    try {
        $posted = get_post_meta($post_id, '_tkg_vk_posted', true);
        if ($posted && !$force) {
            return $write('SKIP: уже опубликовано #' . $posted);
        }

        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, tkg_vk_post_types(), true)) {
            $type = $post ? $post->post_type : 'нет записи';
            return $write('ERR: неподходящий тип записи (' . $type . ')');
        }
        if (!tkg_vk_token()) {
            return $write('ERR: не задан ключ ВК');
        }

        $gid = tkg_vk_group_id();
        if (!$gid) {
            return $write('ERR: не удалось определить ID сообщества');
        }

        $title = html_entity_decode(get_the_title($post_id), ENT_QUOTES, 'UTF-8');
        $url   = get_permalink($post_id);
        $desc = get_post_meta($post_id, '_seopress_titles_desc', true);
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

        $att = '';
        $thumb = get_post_thumbnail_id($post_id);
        if ($thumb) {
            $img = get_attached_file($thumb);
            if (!$img) { $img = wp_get_attachment_url($thumb); }
            try {
                list($att, $photo_err) = tkg_vk_upload_image($gid, $img);
            } catch (Throwable $e) {
                $att = '';
                $photo_err = $e->getMessage();
            }
            if ($photo_err) { $lines[] = 'фото пропущено: ' . $photo_err; }
        }

        $attempts = array();
        if ($att) { $attempts[] = $att; }
        $attempts[] = '';

        $r = null;
        $used = '';
        foreach ($attempts as $attachment) {
            $params = array('owner_id' => '-' . $gid, 'from_group' => 1, 'message' => $message);
            if ($attachment !== '') { $params['attachments'] = $attachment; }
            $r = tkg_vk_api('wall.post', $params, true);
            $used = $attachment === '' ? 'без вложения' : 'с фото';
            if (!empty($r['response']['post_id'])) { break; }
            $lines[] = 'попытка ' . $used . ': ' . tkg_vk_err_text($r);
        }

        if (!empty($r['response']['post_id'])) {
            update_post_meta($post_id, '_tkg_vk_posted', (int) $r['response']['post_id']);
            return $write('OK #' . $r['response']['post_id'] . ' (' . $used . ') ' . gmdate('c'));
        }
        return $write('ERR: ' . tkg_vk_err_text($r));
    } catch (Throwable $e) {
        return $write('EX: ' . $e->getMessage());
    }
}

add_action('transition_post_status', function ($new, $old, $post) {
    if ($new === 'publish' && $old !== 'publish' && $post instanceof WP_Post) {
        tkg_vk_publish_post($post->ID);
    }
}, 10, 3);

add_action('admin_init', function () {
    if (!current_user_can('manage_options') || !isset($_GET['tkg_vk_test'])) { return; }
    $pid = intval($_GET['tkg_vk_test']);
    delete_post_meta($pid, '_tkg_vk_posted');
    wp_cache_delete($pid, 'post_meta');
    $log = tkg_vk_publish_post($pid, true);
    wp_die('VK автопостинг — результат для записи ' . $pid . ': ' . esc_html($log));
});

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
