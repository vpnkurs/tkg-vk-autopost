<?php
if (!defined('ABSPATH')) { exit; }

function tkg_vk_permission_bits() {
    return array('photos' => 4, 'wall' => 8192, 'groups' => 262144);
}

function tkg_vk_sanitize_token($value) {
    $value = trim((string) $value);
    $old = (string) get_option('tkg_vk_token', '');
    if ($value === '') { return $old; }
    if ($value !== $old && ($_POST['option_page'] ?? '') === 'tkg_vk_group') {
        delete_option('tkg_vk_refresh_token');
        delete_option('tkg_vk_device_id');
        delete_option('tkg_vk_user_id');
        delete_option('tkg_vk_token_expires');
        delete_option('tkg_vk_grants');
        delete_option('tkg_vk_last_auth_err');
    }
    return $value;
}

function tkg_vk_safe_auth_notice($error) {
    if ($error === '') { return ''; }
    // Old releases sometimes stored full JSON returned by the authorization server.
    if (preg_match('/[{}<>]|https?:|[A-Za-z0-9._-]{28,}/i', $error)) {
        return 'Ошибка авторизации VK ID. Проверьте подключение.';
    }
    return $error;
}

function tkg_vk_capture_grants($data, $interactive) {
    if (isset($data['scope']) && is_string($data['scope'])) {
        $names = preg_split('/[\s,]+/', trim($data['scope']), -1, PREG_SPLIT_NO_EMPTY);
        $grants = array_values(array_intersect(array_keys(tkg_vk_permission_bits()), $names));
        update_option('tkg_vk_grants', $grants, false);
    } elseif ($interactive) {
        delete_option('tkg_vk_grants');
    }
    delete_option('tkg_vk_diagnostics');
}

function tkg_vk_forget_check() {
    delete_option('tkg_vk_diagnostics');
    delete_option('tkg_vk_group_probe');
}
foreach (array('tkg_vk_client_id', 'tkg_vk_group_id', 'tkg_vk_token', 'tkg_vk_scope') as $option) {
    add_action('update_option_' . $option, 'tkg_vk_forget_check', 10, 0);
}
unset($option);

function tkg_vk_check_access() {
    $gid = tkg_vk_group_id();
    $permissions = tkg_vk_api('account.getAppPermissions');
    $mask = $permissions['response'] ?? null;
    if (!is_int($mask) || $mask < 0) { $mask = null; }
    $probe = $gid
        ? tkg_vk_api('photos.getWallUploadServer', array('group_id' => $gid))
        : array();
    $check = array(
        'time' => time(),
        'gid' => $gid,
        'client' => tkg_vk_client_id(),
        'mask' => $mask,
        'mask_error' => $mask === null ? tkg_vk_err_text($permissions) : '',
        'photo' => !empty($probe['response']['upload_url']),
        'photo_error' => $gid ? tkg_vk_err_text($probe) : 'укажите ID сообщества',
    );
    if ($check['photo']) { $check['photo_error'] = ''; }
    // No signed upload URL, token or API request parameters in the report.
    update_option('tkg_vk_diagnostics', $check, false);
    return $check;
}

function tkg_vk_probe_group($key) {
    $gid = tkg_vk_group_id();
    if (!$gid || !is_string($key) || !preg_match('/^[a-zA-Z0-9._=-]{20,1024}$/D', $key)) {
        return false;
    }
    $result = tkg_vk_api('groups.getTokenPermissions', array(), true, false, $key);
    $mask = $result['response']['mask'] ?? null;
    $valid = is_int($mask) && $mask >= 0;
    $rights = array();
    foreach ((array) ($result['response']['permissions'] ?? array()) as $item) {
        $name = $item['name'] ?? '';
        if (in_array($name, array('wall', 'photos'), true)) {
            $rights[] = $name . '=' . (isset($item['setting']) ? (int) $item['setting'] : '?');
        }
    }
    $probe = $valid ? tkg_vk_api('photos.getWallUploadServer', array('group_id' => $gid), true, false, $key) : array();
    $report = array(
        'gid' => $gid, 'time' => time(),
        'rights' => $valid ? 'маска ' . $mask . ' · ' . ($rights ? implode(', ', $rights) : 'wall и photos не указаны') : tkg_vk_err_text($result),
        'upload' => !$valid ? 'пропущено' : (!empty($probe['response']['upload_url']) ? 'адрес загрузки получен' : tkg_vk_err_text($probe)),
    );
    update_option('tkg_vk_group_probe', $report, false);
    return $report;
}

function tkg_vk_admin_form($operation, $id, $title) {
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
        <?php wp_nonce_field('tkg_vk_' . $operation . '_' . $id); ?>
        <input type="hidden" name="action" value="tkg_vk_operation" />
        <input type="hidden" name="operation" value="<?php echo esc_attr($operation); ?>" />
        <input type="hidden" name="post_id" value="<?php echo (int) $id; ?>" />
        <?php if ($operation === 'group_probe' && !defined('TKG_VK_COMMUNITY_TOKEN')) : ?>
            <label>Одноразовый ключ сообщества
                <input name="tkg_probe_key" type="password" autocomplete="off" required maxlength="1024" />
            </label>
        <?php endif; ?>
        <button type="submit" class="button"><?php echo esc_html($title); ?></button>
    </form>
    <?php
}

add_action('admin_post_tkg_vk_operation', function () {
    if (!current_user_can('manage_options')) { wp_die('Нет прав'); }
    $operation = sanitize_key($_POST['operation'] ?? '');
    $id = absint($_POST['post_id'] ?? 0);
    check_admin_referer('tkg_vk_' . $operation . '_' . $id);
    if ($operation === 'group_probe') {
        if (!is_ssl()) { wp_die('Требуется HTTPS'); }
        $key = defined('TKG_VK_COMMUNITY_TOKEN') ? TKG_VK_COMMUNITY_TOKEN : ($_POST['tkg_probe_key'] ?? '');
        unset($_POST['tkg_probe_key'], $_REQUEST['tkg_probe_key']);
        if (!tkg_vk_probe_group(is_string($key) ? trim($key) : '')) { wp_die('Проверьте ключ и ID сообщества'); }
        $anchor = 'tkg-vk-access';
    } elseif ($operation === 'check') {
        tkg_vk_check_access();
        $anchor = 'tkg-vk-access';
    } elseif ($id && in_array($operation, array('retry', 'verify'), true)) {
        if (!current_user_can('edit_post', $id) || !current_user_can('publish_posts')) {
            wp_die('Нет прав для работы с этой записью');
        }
        tkg_vk_process($id, $operation);
        $anchor = 'tkg-vk-' . $id;
    } else {
        wp_die('Неизвестная операция');
    }
    wp_safe_redirect(admin_url('options-general.php?page=tkg-vk#' . $anchor));
    exit;
});

function tkg_vk_render_diagnostics() {
    $check = get_option('tkg_vk_diagnostics', array());
    $grants = get_option('tkg_vk_grants', null);
    if (defined('TKG_VK_TOKEN') && TKG_VK_TOKEN) { $grants = null; }
    $requested = preg_split('/[\s,]+/', tkg_vk_scope());
    if (($check['gid'] ?? null) !== tkg_vk_group_id() || ($check['client'] ?? null) !== tkg_vk_client_id()) {
        $check = array();
    }
    $mask = $check['mask'] ?? null;
    ?>
    <h2 id="tkg-vk-access">Диагностика двух ключей</h2>
    <h3>Ключ сообщества</h3>
    <p>Плагин не сохраняет введённый ключ и не меняет VK ID. Проверяются только права и получение адреса загрузки. Успех не подтверждает право публикации.</p>
    <?php if (is_ssl()) { tkg_vk_admin_form('group_probe', 0, 'Проверить ключ сообщества'); } ?>
    <?php $group = get_option('tkg_vk_group_probe', array());
    if (isset($group['gid']) && $group['gid'] === tkg_vk_group_id()) : ?>
        <p>Последняя проверка для <?php echo (int) $group['gid']; ?> · <?php echo esc_html(wp_date('d.m.Y H:i:s', $group['time'])); ?></p>
        <p>groups.getTokenPermissions — <?php echo esc_html($group['rights']); ?></p>
        <p>photos.getWallUploadServer — <?php echo esc_html($group['upload']); ?></p>
    <?php endif; ?>
    <h3>Действующий ключ публикации (VK ID или вручную заданный ключ)</h3>
    <p>Проверка запрашивает права и адрес загрузки фото для сообщества. Файлы и записи при проверке не отправляются.</p>
    <?php tkg_vk_admin_form('check', 0, 'Проверить права и загрузку фото'); ?>
    <?php if ($check) : ?>
        <p>Проверено <?php echo esc_html(wp_date('d.m.Y H:i:s', $check['time'])); ?> · сообщество <?php echo (int) $check['gid']; ?></p>
        <p><code>account.getAppPermissions</code> — <?php echo esc_html($mask === null ? $check['mask_error'] : 'маска ' . $mask); ?></p>
        <p><code>photos.getWallUploadServer</code> — <strong><?php echo esc_html($check['photo'] ? 'адрес загрузки получен' : $check['photo_error']); ?></strong></p>
    <?php else : ?>
        <p>Для текущих настроек проверка ещё не выполнена.</p>
    <?php endif; ?>
    <table class="widefat striped" style="max-width:740px">
        <thead><tr><th>Право</th><th>Запрошено</th><th>Указано VK ID в ответе</th><th>По маске VK API</th></tr></thead>
        <tbody>
        <?php foreach (tkg_vk_permission_bits() as $name => $bit) : ?>
            <tr>
                <td><?php echo esc_html($name); ?></td>
                <td><?php echo in_array($name, $requested, true) ? 'Да' : 'Нет'; ?></td>
                <td><?php echo !is_array($grants) ? 'Нет данных' : (in_array($name, $grants, true) ? 'Да' : 'Нет'); ?></td>
                <td><?php echo $mask === null ? 'Нет данных' : (($mask & $bit) ? 'Да' : 'Нет'); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

function tkg_vk_render_deliveries() {
    $posts = get_posts(array(
        'post_type' => 'post', 'post_status' => 'publish',
        'meta_key' => '_tkg_vk_log', 'numberposts' => 30,
    ));
    ?>
    <h2>Последние записи и журнал VK</h2>
    <p>«Сверить с VK» ищет запись и проверяет вложение. Повторная отправка сверяет стену перед публикацией. Сохраняются последние 10 событий по каждой статье.</p>
    <table class="widefat striped">
        <thead><tr><th>Статья</th><th>Последнее событие</th><th>Действия</th></tr></thead>
        <tbody>
        <?php foreach ($posts as $post) :
            $id = $post->ID;
            $history = get_post_meta($id, '_tkg_vk_history', true);
            $posted = (int) get_post_meta($id, '_tkg_vk_posted', true);
            $pending = get_post_meta($id, '_tkg_vk_pending', true);
            $gid = (int) get_post_meta($id, '_tkg_vk_gid', true);
            $latest = $history ? end($history) : tkg_vk_legacy_summary(get_post_meta($id, '_tkg_vk_log', true));
            ?>
            <tr id="tkg-vk-<?php echo (int) $id; ?>">
                <td>#<?php echo (int) $id; ?> <a href="<?php echo esc_url(get_permalink($id)); ?>"><?php echo esc_html(get_the_title($id)); ?></a>
                <?php if ($posted && $gid) : ?>
                    <br><a href="<?php echo esc_url('https://vk.com/wall-' . $gid . '_' . $posted); ?>">Запись VK № <?php echo $posted; ?></a>
                <?php elseif ($posted) : ?>
                    <br>Сохранён ID VK <?php echo $posted; ?>
                <?php endif; ?></td>
                <td><?php echo esc_html($latest); ?>
                    <?php if (is_array($history) && count($history) > 1) : ?>
                        <details><summary>Предыдущие события</summary>
                            <?php foreach (array_reverse(array_slice($history, 0, -1)) as $line) : ?>
                                <p><?php echo esc_html($line); ?></p>
                            <?php endforeach; ?>
                        </details>
                    <?php endif; ?>
                </td>
                <td>
                    <?php tkg_vk_admin_form('verify', $id, 'Сверить с VK'); ?>
                    <?php if (!$posted && !$pending) {
                        tkg_vk_admin_form('retry', $id, 'Отправить с обложкой');
                    } ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}
