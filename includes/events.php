<?php
defined('ABSPATH') || exit;

function tkg_vk_event_allowed($body, $config, $gid) {
    return $gid > 0 && ($config['gid'] ?? null) === $gid
        && ($body['group_id'] ?? null) === $gid
        && !empty($config['secret']) && is_string($body['secret'] ?? null)
        && hash_equals($config['secret'], $body['secret']);
}

function tkg_vk_event_article($item) {
    $text = (string) ($item['text'] ?? '');
    foreach (($item['attachments'] ?? array()) as $a) {
        if (isset($a['link']['url'])) { $text .= ' ' . $a['link']['url']; }
    }
    preg_match_all('~https?://[^\s<>\]]+~iu', $text, $matches);
    $ids = array();
    foreach (array_slice(array_unique($matches[0]), 0, 12) as $url) {
        $url = rtrim($url, '.,)');
        if (parse_url($url, PHP_URL_HOST) !== parse_url(home_url(), PHP_URL_HOST)) { continue; }
        $id = url_to_postid($url);
        if ($id && tkg_vk_matches_article(array('text'=>$url), $id)) { $ids[$id] = true; }
    }
    return count($ids) === 1 ? (int) key($ids) : 0;
}

add_action('rest_api_init', function () {
    register_rest_route('tkg-vk/v1', '/events', array(
        'methods'=>'POST',
        'permission_callback'=>function ($req) {
            return strlen($req->get_body()) <= 524288 &&
                tkg_vk_event_allowed($req->get_json_params(), get_option('tkg_vk_events', array()), tkg_vk_group_id());
        },
        'callback'=>function ($req) {
            $data = $req->get_json_params();
            $config = get_option('tkg_vk_events');
            $type = $data['type'] ?? '';
            if ($type === 'confirmation') {
                update_option('tkg_vk_handshake', time(), false);
                return new WP_REST_Response($config['code']);
            }
            $obj = $data['object'] ?? array();
            $gid = $config['gid'];
            if ($type === 'wall_post_new' && ($obj['owner_id'] ?? null) === -$gid
                && ($obj['from_id'] ?? null) === -$gid && is_int($obj['id'] ?? null) && $obj['id'] > 0) {
                $id = tkg_vk_event_article($obj);
                if ($id && (int)get_post_meta($id, '_tkg_vk_posted', true) !== $obj['id']) {
                    $args = array($id, $gid, $obj['id'], 0);
                    if (!wp_next_scheduled('tkg_vk_read_event', $args) &&
                        !wp_schedule_single_event(time(), 'tkg_vk_read_event', $args) &&
                        !wp_next_scheduled('tkg_vk_read_event', $args)) {
                        return new WP_Error('queue', 'Retry', array('status'=>503));
                    }
                }
            }
            return new WP_REST_Response('ok');
        }
    ));
});
add_filter('rest_pre_serve_request', function ($served, $result, $req) {
    if (!$served && $req->get_route() === '/tkg-vk/v1/events' && $result->get_status() === 200
        && is_string($result->get_data())) {
        header('Content-Type: text/plain; charset=UTF-8');
        echo $result->get_data();
        return true;
    }
    return $served;
}, 10, 3);

add_action('tkg_vk_read_event', function ($id, $gid, $wall, $attempt) {
    if (tkg_vk_group_id() !== $gid || (int)get_post_meta($id, '_tkg_vk_posted', true)) { return; }
    tkg_vk_process($id, 'verify', 0, $gid, $wall);
    if ($attempt < 3 && !(int)get_post_meta($id, '_tkg_vk_posted', true)) {
        wp_schedule_single_event(time()+60*($attempt+1), 'tkg_vk_read_event', array($id,$gid,$wall,$attempt+1));
    }
}, 10, 4);

add_action('admin_menu', function () {
    add_management_page('ТКГ VK','ТКГ VK','manage_options','tkg-vk-events','tkg_vk_events_page');
});
function tkg_vk_events_page() {
    if (!current_user_can('manage_options')) { return; }
    $gid = tkg_vk_group_id();
    echo '<form method="post">';
    wp_nonce_field('tkg_connect');
    echo '<label>Разовый ключ сообщества (пусто — VK ID) <input type="password" name="community" autocomplete="off"></label> <button name="tkg_connect">Подключить события стены</button></form>';
    if (isset($_POST['tkg_connect'])) {
        check_admin_referer('tkg_connect');
        $key = trim(wp_unslash($_POST['community']));
        echo '<p>'.esc_html(tkg_vk_connect_events($gid, $key === '' ? null : $key)).'</p>';
    }
    $cfg = get_option('tkg_vk_events', array());
    echo '<div class="wrap"><h1>ТКГ VK · Callback API</h1>';
    if (isset($_POST['tkg_config'])) {
        check_admin_referer('tkg_config');
        $code = trim(wp_unslash($_POST['code']));
        $secret = trim(wp_unslash($_POST['secret']));
        if ($gid && preg_match('/^[a-zA-Z0-9]{6,64}$/D', $code) && preg_match('/^[a-zA-Z0-9]{20,50}$/D', $secret)) {
            $cfg = compact('gid','code','secret');
            update_option('tkg_vk_events',$cfg,false);
            delete_option('tkg_vk_handshake');
        } else { echo '<p>Проверьте код, ключ и ID группы.</p>'; }
    }
    echo '<p>'.esc_html(rest_url('tkg-vk/v1/events')).' · '.(int)$gid.' · ';
    echo ($cfg['gid'] ?? null) !== $gid ? 'Не настроено' : (get_option('tkg_vk_handshake') ? 'Запрос подтверждения получен' : 'Ожидание подтверждения');
    echo '</p><form method="post">';
    wp_nonce_field('tkg_config');
    echo '<label>Код подтверждения <input name="code" required></label> <label>Секрет VK (20–50 букв латиницы и цифр) <input name="secret" type="password" autocomplete="new-password" required></label> <button name="tkg_config">Сохранить</button></form>
    <h2>Публикация через браузер</h2><form method="post">';
    wp_nonce_field('tkg_check');
    echo '<label>ID WordPress <input name="article" type="number" min="1" required></label> <button>Сверить со стеной</button></form>';
    if (isset($_POST['article'])) {
        check_admin_referer('tkg_check');
        $id = absint($_POST['article']);
        $status = tkg_vk_process($id,'verify');
        echo '<p>'.esc_html($status).'</p>';
        $wall = (int)get_post_meta($id,'_tkg_vk_posted',true);
        if ($wall && (int)get_post_meta($id,'_tkg_vk_gid',true)===$gid) {
            echo '<a href="https://vk.com/wall-'.$gid.'_'.$wall.'">Открыть пост</a>';
        } elseif (!$wall && $status === 'В проверенных записях стены совпадений нет' && has_post_thumbnail($id)) {
            echo '<p>Проверьте стену ещё раз перед отправкой. Прикрепите файл, вставьте текст и после отправки повторите сверку.</p>
            <textarea readonly rows="9" class="large-text">'.esc_textarea(tkg_vk_message(get_post($id))).'</textarea>
            <a download href="'.esc_url(get_the_post_thumbnail_url($id,'full')).'">Скачать обложку</a> ·
            <a target="_blank" rel="noopener" href="https://vk.com/club'.$gid.'">Открыть сообщество</a>';
        }
    }
    echo '</div>';
}
function tkg_vk_connect_events($gid, $key) {
    $url = rest_url('tkg-vk/v1/events');
    if (!$gid || strpos($url,'https://') !== 0 || !is_ssl()) { return 'Нужны HTTPS и ID сообщества'; }
    $cfg = get_option('tkg_vk_events',array());
    $params = array('group_id'=>$gid);
    if (!$cfg) {
        $r = tkg_vk_api('groups.getCallbackConfirmationCode',$params,true,false,$key);
        $code = $r['response']['code'] ?? '';
        if (!preg_match('/^[a-zA-Z0-9]{6,64}$/D',$code)) {
            return 'Код подтверждения недоступен. VK '.(int)($r['error']['error_code'] ?? 0);
        }
        $secret = bin2hex(random_bytes(16));
        $cfg = compact('gid','code','secret');
        if (!add_option('tkg_vk_events',$cfg,'',false)) { return 'Проверьте сохранённую конфигурацию'; }
        delete_option('tkg_vk_handshake');
        $r = tkg_vk_api('groups.addCallbackServer',$params+array('url'=>$url,'title'=>'TKG WordPress','secret_key'=>$secret),true,false,$key);
        $server = (int)($r['response']['server_id'] ?? 0);
        if (!$server) {
            if (!empty($r['error']['error_code'])) { delete_option('tkg_vk_events'); }
            return 'Создание сервера не подтверждено. Проверьте VK перед повтором. Код '.(int)($r['error']['error_code'] ?? 0);
        }
        $cfg['server'] = $server;
        update_option('tkg_vk_events',$cfg,false);
    }
    if ($cfg['gid'] !== $gid || empty($cfg['server'])) { return 'Существующая конфигурация сохранена. Проверьте сервер в VK'; }
    $r = tkg_vk_api('groups.setCallbackSettings',$params+array('server_id'=>$cfg['server'],'api_version'=>TKG_VK_API_V,'wall_post_new'=>1),true,false,$key);
    return ($r['response'] ?? null) === 1 ? 'VK принял настройки. Проверьте получение события.' : 'Настройка событий не подтверждена. VK '.(int)($r['error']['error_code'] ?? 0);
}
