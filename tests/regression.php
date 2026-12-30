<?php
// Run with php -n tests/regression.php. These WordPress stubs never use the network.
define('ABSPATH', __DIR__ . '/');
$actions = $options = $meta = $posts = $events = $calls = $wall = $uploaded = array();
$options['tkg_vk_group_id'] = 73;
$options['tkg_vk_token'] = 'fixture-token';
$mask = 270340;
$deny = 0;
$wall_mode = 'ok';
$readable = true;
$cover = __FILE__;
if (!extension_loaded('gd') && !extension_loaded('imagick')) {
    class Imagick {
        public function readImageBlob($data) {}
        public function getImageFormat() { return 'JPEG'; }
        public function getImageBlob() { return 'fixture jpeg'; }
        public function clear() {}
    }
}

function add_action($name, $handler) { $GLOBALS['actions'][$name] = $handler; }
function add_filter(...$args) {}
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value) { $GLOBALS['options'][$key] = $value; return true; }
function add_option($key, $value) {
    if (isset($GLOBALS['options'][$key])) { return false; }
    return update_option($key, $value);
}
function delete_option($key) { unset($GLOBALS['options'][$key]); }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function get_post_meta($id, $key, $single) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; return true; }
function add_post_meta($id, $key, $value, $unique) {
    if ($unique && isset($GLOBALS['meta'][$id][$key])) { return false; }
    return update_post_meta($id, $key, $value);
}
function delete_post_meta($id, $key) { unset($GLOBALS['meta'][$id][$key]); }
function wp_date($format) { return gmdate($format); }
function wp_next_scheduled($name, $args) { return $GLOBALS['events'][implode('-', $args)] ?? false; }
function wp_schedule_single_event($time, $name, $args, $errors) {
    $GLOBALS['events'][implode('-', $args)] = $time;
    return true;
}
function get_the_title($id) { return "Проверка отправки статьи $id"; }
function get_permalink($id) { return "https://example.invalid/article-$id/"; }
function wp_get_shortlink($id) { return "https://example.invalid/?p=$id"; }
function home_url($path='') { return 'https://example.invalid' . $path; }
function get_post_timestamp($post) { return time() - 300; }
function wp_get_post_terms(...$args) { return array('Тест'); }
function get_post_thumbnail_id($id) { return get_post_meta($id, '_thumbnail_id', true); }
function get_attached_file($id) { return $GLOBALS['cover']; }
function sanitize_file_name($name) { return $name; }
function is_wp_error($value) { return $value === false; }
function wp_remote_retrieve_body($value) { return json_encode($value); }
function wp_remote_retrieve_response_code($value) { return 200; }
function wp_generate_password($length, $special) { return str_repeat('x', $length); }
function api_denial($code) {
    return array('error' => array('error_code' => $code, 'error_subcode' => $code === 15 ? 1133 : 0,
        'request_params' => array('access_token' => 'fixture-token')));
}
function wp_remote_post($url, $args) {
    global $mask, $deny, $calls, $wall, $wall_mode, $readable, $uploaded;
    if ($url === 'https://upload.example.invalid/private') {
        $uploaded[] = $args['body'];
        return array('photo' => '[1]', 'server' => 1, 'hash' => 'fixture');
    }
    $method = basename($url);
    $p = $args['body'];
    $calls[] = $method;
    if ($p['access_token'] === 'test-community-credential') {
        if ($method === 'groups.getTokenPermissions') {
            return !empty($GLOBALS['reject_group']) ? api_denial(5) : array('response' => array('mask'=>12,'permissions'=>array(array('name'=>'photos','setting'=>4),array('name'=>'wall','setting'=>0))));
        }
        if ($method === 'photos.getWallUploadServer' && $p['group_id'] === 73) {
            return !empty($GLOBALS['deny_group']) ? api_denial(15) : array('response'=>array('upload_url'=>'https://example.invalid/signed'));
        }
        throw new RuntimeException('Unexpected community method');
    }
    if ($p['access_token'] !== 'fixture-token' || str_contains($url, 'fixture-token')) {
        throw new RuntimeException('Unexpected token handling');
    }
    switch ($method) {
        case 'account.getAppPermissions':
            return $mask === null ? api_denial(15) : array('response' => $mask);
        case 'photos.getWallUploadServer':
            return $deny ? api_denial($deny) : array('response' => array('upload_url' => 'https://upload.example.invalid/private'));
        case 'photos.saveWallPhoto':
            return array('response' => array(array('id' => 9, 'owner_id' => -73, 'access_key' => 'private-key')));
        case 'wall.get':
            if (!$readable) { return api_denial(15); }
            return array('response' => array('items' => array_values($wall), 'count' => count($wall)));
        case 'wall.getById':
            if (!$readable) { return api_denial(15); }
            return array('response' => array('items' => isset($wall[$p['posts']]) ? array($wall[$p['posts']]) : array()));
        case 'wall.post':
            if ($wall_mode === 'rejected') { return api_denial(15); }
            if ($p['attachments'] !== 'photo-73_9_private-key' || $p['owner_id'] !== -73 || empty($p['guid'])) {
                throw new RuntimeException('Missing photo or community ID');
            }
            $id = 50 + count($wall);
            $wall["-73_$id"] = array('id' => $id, 'owner_id' => -73, 'text' => $p['message'], 'date' => time(),
                'attachments' => $wall_mode === 'stripped' ? array() : array(array('type' => 'photo', 'photo' => array('id' => 9, 'owner_id' => -73))));
            if ($wall_mode === 'timeout') { return false; }
            return array('response' => array('post_id' => $id));
    }
    throw new RuntimeException('Unexpected request');
}
require dirname(__DIR__) . '/tkg-vk-autopost.php';
function check($ok, $name) {
    if (!$ok) {
        throw new RuntimeException($name . ' ' . json_encode($GLOBALS['r'] ?? '', JSON_UNESCAPED_UNICODE));
    }
    echo "PASS: $name\n";
}
function call_count($method) { return count(array_keys($GLOBALS['calls'], $method, true)); }
function article($id) {
    $GLOBALS['meta'][$id] = array('_thumbnail_id' => 11, '_seopress_titles_desc' => 'Описание');
    return $GLOBALS['posts'][$id] = (object) array('ID' => $id, 'post_type' => 'post', 'post_status' => 'publish', 'post_password' => '');
}

if (extension_loaded('gd') && !isset($argv[1])) {
    $cover = tempnam(sys_get_temp_dir(), 'cover');
    imagejpeg(imagecreatetruecolor(10, 10), $cover);
    register_shutdown_function('unlink', $cover);
}
foreach (array_slice($argv, 1) as $path) {
    $cover = $path;
    list($data, $name, $err) = tkg_vk_jpeg_bytes($cover);
    check(!$err && getimagesizefromstring($data)['mime'] === 'image/jpeg', 'JPEG ' . basename(dirname($path)));
}

check(TKG_VK_VERSION === '1.0.17', 'release version');
$mask = 0;
$deny = 15;
$r = tkg_vk_check_access();
check($r['mask'] === 0 && !$r['photo'] && str_contains($r['photo_error'], '15/1133'), 'zero permissions and method denial');
$mask = null;
$deny = 27;
$r = tkg_vk_check_access();
check(is_null($r['mask']) && str_contains($r['photo_error'], '27'), 'unknown grants and community token');
$mask = 270340;
$deny = 0;
$r = tkg_vk_check_access();
check($r['photo'] && $r['mask'] === array_sum(tkg_vk_permission_bits()) && !$wall && !$uploaded, 'read-only permission probe');
check(!str_contains(json_encode($r), 'private'), 'discard signed URL');
tkg_vk_capture_grants(array('scope' => 'photos wall email'), true);
check(get_option('tkg_vk_grants') === array('photos','wall') && !get_option('tkg_vk_diagnostics'), 'refresh invalidates previous probe');
check(tkg_vk_sanitize_token('') === 'fixture-token', 'empty settings field preserves existing token');

$a = article(10);
$a->post_status = 'draft';
$enqueue = $actions['wp_after_insert_post'];
$enqueue(10, $a, false, null);
check(!$events && str_starts_with(tkg_vk_publish_post(10), 'SKIP'), 'draft is not sent');
$a->post_status = 'publish';
$enqueue(10, $a, true, clone $a);
check(!$events, 'editing a published post does not queue');
$enqueue(10, $a, false, null);
$enqueue(10, $a, false, null);
check(count($events) === 1 && !$wall, 'one deferred job');
unset($meta[10]['_thumbnail_id']);
$actions['tkg_vk_delivery'](10, 0, 73);
check(isset($events['10-1-73']) && !$wall, 'wait for late cover');
check(str_starts_with(tkg_vk_process(10, 'auto', 2, 73), 'BLOCKED') && !$wall, 'bounded retries without cover');
$meta[10]['_thumbnail_id'] = 11;
$deny = 15;
$r = tkg_vk_process(10, 'auto', 1, 73);
check(str_contains($r, '15/1133') && !$wall && !$uploaded, 'denial before file upload');
$deny = 0;
$readable = false;
check(str_contains(tkg_vk_publish_post(10), '15/1133') && !$wall, 'cannot check for duplicates');
$readable = true;
$wall_mode = 'rejected';
$r = tkg_vk_publish_post(10);
check(str_starts_with($r, 'ERR') && call_count('wall.post') === 1 && empty($meta[10]['_tkg_vk_pending']), 'explicit rejection without fallback');
$wall_mode = 'ok';
$r = tkg_vk_publish_post(10);
check(str_starts_with($r, 'OK #50') && $meta[10]['_tkg_vk_posted'] === 50 && str_contains($uploaded[0], 'name="photo"'), 'multipart photo and read-back');
check(str_starts_with(tkg_vk_publish_post(10), 'SKIP') && call_count('wall.post') === 2, 'successful retry is idempotent');
unset($meta[10]['_tkg_vk_posted']);
check(str_starts_with(tkg_vk_publish_post(10), 'OK #50') && call_count('wall.post') === 2, 'find existing post by URL');

article(11);
$wall_mode = 'timeout';
$r = tkg_vk_publish_post(11);
check(str_starts_with($r, 'CHECK') && !empty($meta[11]['_tkg_vk_pending']), 'unknown result kept for reconciliation');
check(str_starts_with(tkg_vk_publish_post(11), 'OK #51') && call_count('wall.post') === 3, 'timeout after delivery does not duplicate');
article(14);
$wall['-73_60'] = array('id' => 60, 'owner_id' => -73, 'text' => get_the_title(14), 'date' => time());
check(str_contains(tkg_vk_publish_post(14), 'дубль') && empty($meta[14]['_tkg_vk_posted']), 'title alone cannot verify a photo');
unset($wall['-73_60']);
article(12);
$wall_mode = 'stripped';
$r = tkg_vk_publish_post(12);
check(str_contains($r, 'без фото') && !empty($meta[12]['_tkg_vk_posted']), 'missing attachment cannot be a success');
article(13);
$options['tkg_vk_lock_13'] = time();
check(str_starts_with(tkg_vk_publish_post(13), 'SKIP'), 'concurrent sender blocked');
unset($options['tkg_vk_lock_13']);
check(str_starts_with(tkg_vk_process(13, 'auto', 0, 74), 'BLOCKED'), 'changed destination');
article(13);
$meta[13]['_tkg_vk_log'] = 'BLOCKED photos.getWallUploadServer: {"error_code":15,"error_subcode":1133,"access_token":"fixture-token"}';
tkg_vk_record(13, 'CHECK');
check(str_contains($meta[13]['_tkg_vk_history'][0], '15/1133'), 'keep sanitized prior failure');
for ($i = 0; $i < 15; $i++) { tkg_vk_record(10, 'CHECK'); }
check(count($meta[10]['_tkg_vk_history']) === 10 && !preg_match('/fixture-token|private-key/', json_encode($meta)), 'bounded journal without secrets');
$calls=array();
$key='test-community-credential';
$options['tkg_vk_refresh_token']='keep-refresh';
check(!tkg_vk_probe_group('') && !$calls, 'reject empty key');
check(isset(tkg_vk_api('wall.post',array(),true,false,$key)['error']) && !$calls,'read only probe');
$reject_group=true;
tkg_vk_probe_group($key);
check($calls===array('groups.getTokenPermissions'),'invalid key never falls back to OAuth');
$reject_group=false;
$deny_group=true;
$report=tkg_vk_probe_group($key);
check(str_contains($report['upload'],'15') && str_contains($report['rights'],'photos=4, wall=0'),'independent photo denial');
$deny_group=false;
$report=tkg_vk_probe_group($key);
check($report['upload']==='адрес загрузки получен','group upload probe');
check(!preg_match('/test-community-credential|example.invalid/',json_encode($report)) && $options['tkg_vk_refresh_token']==='keep-refresh','no group secret or signed URL stored');

function url_to_postid($url) { return preg_match('~/article-(\d+)~',$url,$m) ? (int)$m[1] : 0; }
$config=['gid'=>73,'secret'=>'fixture'];
$body=['group_id'=>73,'secret'=>'fixture'];
check(tkg_vk_event_allowed($body,$config,73),'valid event');
check(!tkg_vk_event_allowed($body,$config,74),'wrong group');
check(!tkg_vk_event_allowed(['group_id'=>73],$config,73),'missing secret');
check(!tkg_vk_event_allowed(['secret'=>'bad']+$body,$config,73),'wrong secret');
check(tkg_vk_event_article(['text'=>get_permalink(43)])===43,'event article');
check(!tkg_vk_event_article(['text'=>get_permalink(43).' '.get_permalink(44)]),'ambiguous');
check(!tkg_vk_event_article(['text'=>'https://other.invalid/article-43/']),'foreign');
check(tkg_vk_event_article(['attachments'=>[['link'=>['url'=>get_permalink(45)]]]])===45,'link attachment');
article(145);
$readable=true;
$wall['-73_712']=['id'=>712,'owner_id'=>-73,'text'=>get_permalink(145),'attachments'=>[['type'=>'photo','photo'=>['owner_id'=>-73,'id'=>77]]]];
$before=call_count('wall.post');
$actions['tkg_vk_read_event'](145,73,712,0);
check(get_post_meta(145,'_tkg_vk_posted',true)===712,'read back callback post');
$actions['tkg_vk_read_event'](145,73,712,0);
check(call_count('wall.post')===$before,'callback never sends');
