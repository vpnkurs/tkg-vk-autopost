<?php
if (!defined('ABSPATH')) { exit; }

function tkg_vk_legacy_summary($text) {
    // Older entries may contain API parameters. Keep only the stage and numeric codes.
    $stage = 'Предыдущая попытка';
    if (preg_match('/photos\.getWallUploadServer|photos\.saveWallPhoto|wall\.post|основная обложка не назначена|OK #\d+|SKIP:/u', $text, $match)) {
        $stage .= ' — ' . $match[0];
    }
    if (preg_match('/"error_code"\s*:\s*(\d+)/', $text, $match)) {
        $stage .= ' · VK ' . $match[1];
        if (preg_match('/"error_subcode"\s*:\s*(\d+)/', $text, $sub)) {
            $stage .= '/' . $sub[1];
        }
    }
    return $stage;
}

function tkg_vk_record($id, $message) {
    $history = get_post_meta($id, '_tkg_vk_history', true);
    if (!is_array($history)) {
        $old = get_post_meta($id, '_tkg_vk_log', true);
        $history = $old ? array(tkg_vk_legacy_summary((string) $old)) : array();
    }
    $history[] = wp_date('d.m.Y H:i:s') . ' · ' . $message;
    update_post_meta($id, '_tkg_vk_history', array_slice($history, -10));
    update_post_meta($id, '_tkg_vk_log', $message);
    return $message;
}

function tkg_vk_schedule($id, $attempt, $gid) {
    $args = array($id, $attempt, $gid);
    if (wp_next_scheduled('tkg_vk_delivery', $args)) { return 'QUEUED'; }
    $delays = array(15, 60, 180);
    $scheduled = wp_schedule_single_event(time() + $delays[$attempt], 'tkg_vk_delivery', $args, true);
    if (is_wp_error($scheduled) || !$scheduled) {
        return tkg_vk_record($id, 'ERR: WordPress не смог поставить отправку в очередь');
    }
    $reason = $attempt ? 'ожидаем сохранения обложки, повтор ' . $attempt : 'отправка через WP-Cron';
    return tkg_vk_record($id, 'QUEUED: ' . $reason);
}

// REST attaches featured_media after the status transition. Wait for the complete save.
add_action('wp_after_insert_post', function ($id, $post, $update, $before) {
    if ($post->post_type !== 'post' || $post->post_status !== 'publish' || $post->post_password !== '') { return; }
    if ($before && $before->post_status === 'publish') { return; }
    if (get_post_meta($id, '_tkg_vk_posted', true) || get_post_meta($id, '_tkg_vk_pending', true)) { return; }
    tkg_vk_schedule($id, 0, tkg_vk_group_id());
}, 10, 4);

add_action('tkg_vk_delivery', function ($id, $attempt, $gid) {
    tkg_vk_process($id, 'auto', $attempt, $gid);
}, 10, 3);

function tkg_vk_message($post) {
    $id = $post->ID;
    $title = html_entity_decode(get_the_title($id), ENT_QUOTES, 'UTF-8');
    $desc = get_post_meta($id, '_seopress_titles_desc', true);
    if (!$desc) {
        $desc = has_excerpt($id) ? get_the_excerpt($id) : wp_trim_words(wp_strip_all_tags($post->post_content), 40, '…');
    }
    $tags = array();
    $cats = wp_get_post_terms($id, 'category', array('fields' => 'names'));
    if (!is_wp_error($cats)) {
        foreach ($cats as $category) {
            $tags[] = '#' . preg_replace('/\s+/u', '', $category);
        }
    }
    return "🚚 " . $title . "\n\n" . $desc . "\n" . implode(' ', $tags) . "\n\n" . get_permalink($id);
}

function tkg_vk_matches_article($item, $id) {
    $text = (string) ($item['text'] ?? '');
    $urls = array(get_permalink($id), wp_get_shortlink($id));
    foreach (($item['attachments'] ?? array()) as $attachment) {
        if (!empty($attachment['link']['url'])) { $text .= "\n" . $attachment['link']['url']; }
    }
    foreach (array_filter($urls) as $url) {
        $path = preg_replace('~^https?://~i', '', rtrim($url, '/'));
        if ($path && preg_match('~https?://' . preg_quote($path, '~') . '(?:[/?#\s\]\),]|$)~iu', $text)) {
            return true;
        }
    }
    return false;
}

// Only this read-back can mark an attachment as confirmed. An ID alone blocks retries.
function tkg_vk_lookup($post, $gid, $vk_id = 0) {
    if ($vk_id) {
        $response = tkg_vk_api('wall.getById', array('posts' => '-' . $gid . '_' . $vk_id));
    } else {
        $response = tkg_vk_api('wall.get', array('owner_id' => -$gid, 'count' => 100, 'filter' => 'owner'));
    }
    $body = $response['response'] ?? null;
    $items = $body['items'] ?? ($vk_id && isset($body[0]) ? $body : null);
    if (!is_array($items)) {
        return array('unknown', 'Проверка стены — ' . tkg_vk_err_text($response));
    }
    $oldest = PHP_INT_MAX;
    $similar = false;
    $title = html_entity_decode(get_the_title($post->ID), ENT_QUOTES, 'UTF-8');
    foreach ($items as $item) {
        if ((int) ($item['owner_id'] ?? 0) !== -$gid || empty($item['id'])) { continue; }
        if (empty($item['is_pinned']) && !empty($item['date'])) {
            $oldest = min($oldest, (int) $item['date']);
        }
        if ($vk_id && (int) $item['id'] !== $vk_id) { continue; }
        if (!tkg_vk_matches_article($item, $post->ID)) {
            if (strlen($title) >= 24 && strpos((string) ($item['text'] ?? ''), $title) !== false) {
                $similar = true;
            }
            continue;
        }
        $found = (int) $item['id'];
        update_post_meta($post->ID, '_tkg_vk_gid', $gid);
        update_post_meta($post->ID, '_tkg_vk_posted', $found);
        if ((int) get_post_meta($post->ID, '_tkg_vk_posted', true) === $found) {
            delete_post_meta($post->ID, '_tkg_vk_pending');
        }
        foreach (($item['attachments'] ?? array()) as $attachment) {
            $photo = $attachment['photo'] ?? array();
            if (($attachment['type'] ?? '') === 'photo' && !empty($photo['id'])) {
                $photo_id = (int) ($photo['owner_id'] ?? 0) . '_' . (int) $photo['id'];
                return array('found', "OK #$found — подтверждено фото $photo_id");
            }
        }
        return array('found', "VK #$found — запись найдена без фото, повтор заблокирован");
    }
    if ($vk_id) { return array('unknown', "VK #$vk_id — содержимое записи не подтверждено"); }
    if ($similar) { return array('unknown', 'На стене совпал заголовок. Проверьте возможный дубль'); }
    if (!isset($body['count']) || ((int) $body['count'] > count($items) && $oldest > get_post_timestamp($post))) {
        return array('unknown', 'Истории стены недостаточно для проверки дублей');
    }
    return array('absent', 'В проверенных записях стены совпадений нет');
}

function tkg_vk_send_photo_post($post, $gid, $image) {
    $id = $post->ID;
    list($attachment, $photo_error) = tkg_vk_upload_image($gid, $image);
    if (!$attachment) {
        return tkg_vk_record($id, 'BLOCKED: не удалось загрузить фото — ' . $photo_error);
    }
    $params = array(
        'owner_id' => -$gid,
        'from_group' => 1,
        'message' => tkg_vk_message($post),
        'attachments' => $attachment,
        'guid' => substr(hash('sha256', home_url('/') . '|' . $gid . '|' . $id), 0, 16),
    );
    // Re-check the publication after network I/O. Persist uncertainty before wall.post.
    $current = get_post($id);
    if (!$current || $current->post_status !== 'publish' || $current->post_password !== '' || $gid !== tkg_vk_group_id()) {
        return tkg_vk_record($id, 'BLOCKED: изменился статус записи или сообщество');
    }
    if (!add_post_meta($id, '_tkg_vk_pending', $gid, true)) {
        return tkg_vk_record($id, 'BLOCKED: требуется сверка предыдущей отправки');
    }
    $result = tkg_vk_api('wall.post', $params);
    $vk_id = (int) ($result['response']['post_id'] ?? 0);
    if ($vk_id <= 0) {
        if (!empty($result['error']['error_code'])) {
            delete_post_meta($id, '_tkg_vk_pending');
            return tkg_vk_record($id, 'ERR: wall.post — ' . tkg_vk_err_text($result));
        }
        return tkg_vk_record($id, 'CHECK: ответ wall.post не получен. Перед повтором нужна сверка со стеной');
    }
    update_post_meta($id, '_tkg_vk_gid', $gid);
    update_post_meta($id, '_tkg_vk_posted', $vk_id);
    tkg_vk_record($id, "VK #$vk_id — получен ID, проверяем фото");
    list(, $message) = tkg_vk_lookup($post, $gid, $vk_id);
    return tkg_vk_record($id, $message);
}

function tkg_vk_process($id, $operation, $attempt = 0, $queued_gid = null, $event_wall = 0) {
    $post = get_post($id);
    if (!$post || $post->post_type !== 'post' || $post->post_status !== 'publish' || $post->post_password !== '') {
        return 'SKIP: запись недоступна для публикации';
    }
    $key = 'tkg_vk_lock_' . (int) $id;
    $lock = (int) get_option($key, 0);
    if ($lock && $lock < time() - 600) {
        // Remove only the expired lease, never one just acquired by another worker.
        global $wpdb;
        $removed = $wpdb->delete($wpdb->options, array('option_name' => $key, 'option_value' => $lock));
        if ($removed) { wp_cache_delete($key, 'options'); }
    }
    if (!add_option($key, time(), '', false)) { return 'SKIP: отправка уже выполняется'; }
    try {
        $gid = tkg_vk_group_id();
        $posted = (int) get_post_meta($id, '_tkg_vk_posted', true);
        $pending = (int) get_post_meta($id, '_tkg_vk_pending', true);
        $previous_gid = (int) get_post_meta($id, '_tkg_vk_gid', true);
        if (!$gid || ($queued_gid !== null && $gid !== (int) $queued_gid) ||
            ($previous_gid && $gid !== $previous_gid) || ($pending && $gid !== $pending)) {
            return tkg_vk_record($id, 'BLOCKED: проверьте ID сообщества');
        }
        if ($posted && $operation !== 'verify') { return "SKIP: уже опубликовано #$posted"; }
        if (!tkg_vk_token()) { return tkg_vk_record($id, 'ERR: нет токена VK ID'); }
        if ($operation === 'verify' || $operation === 'retry' || $pending) {
            list($state, $message) = tkg_vk_lookup($post, $gid, $posted ?: $event_wall);
            if ($pending && $state !== 'found') { $message .= ' · повтор заблокирован до подтверждения'; }
            if ($operation === 'verify' || $state !== 'absent' || $pending) {
                return tkg_vk_record($id, $message);
            }
        }
        $thumb = get_post_thumbnail_id($id);
        $image = $thumb ? get_attached_file($thumb) : '';
        if ($thumb && (!$image || !is_file($image))) { $image = wp_get_attachment_url($thumb); }
        if (!$image) {
            if ($operation === 'auto' && $attempt < 2) {
                return tkg_vk_schedule($id, $attempt + 1, $gid);
            }
            return tkg_vk_record($id, 'BLOCKED: обложка отсутствует или недоступна');
        }
        return tkg_vk_send_photo_post($post, $gid, $image);
    } catch (Throwable $e) {
        error_log(sprintf('TKG VK #%d: %s in %s:%d', $id, get_class($e), basename($e->getFile()), $e->getLine()));
        return tkg_vk_record($id, 'ERR: обработка прервана, проверьте журнал PHP и статус записи VK');
    } finally {
        delete_option($key);
    }
}

// Backwards-compatible entry point for an explicit resend.
function tkg_vk_publish_post($post_id) {
    return tkg_vk_process((int) $post_id, 'retry');
}
