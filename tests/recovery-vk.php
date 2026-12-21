<?php
// Offline test: no WordPress server, API or credentials.
define('ABSPATH', __DIR__);
function add_action(...$a) {}
function add_filter(...$a) {}
function wp_next_scheduled($h,$a) { return false; }
function wp_schedule_single_event($t,$h,$a,$err) { $GLOBALS['events'][] = [$t,$h,$a]; return true; }
function get_post_meta(...$a) {return '';}
function update_post_meta($id,$key,$v) { $GLOBALS['meta'][$key]=$v; }
function get_post($id) {return (object)['post_status'=>'draft','post_type'=>'post'];}
class FakeDB {
    public $options = 'wp_options';
    public $rows = [];
    function prepare($sql,...$a) {return [$sql,$a];}
    function get_var($p) {return $this->rows[$p[1][0]] ?? null;}
    function query($p) {
        [$name,$value] = $p[1];
        if (isset($this->rows[$name])) return 0;
        $this->rows[$name]=$value; return 1;
    }
    function update($tbl,$data,$where,...$a) {$this->rows[$where['option_name']]=$data['option_value'];return 1;}
}
$wpdb=new FakeDB;
$events=[];
require dirname(__DIR__).'/tkg-vk-autopost.php';
function check($b,$msg) {if (!$b) {fwrite(STDERR,"FAIL: $msg\n"); exit(1);} echo "OK: $msg\n";}
check(tkg_vk_claim_wall(7),'first reservation');
check(!tkg_vk_claim_wall(7),'second reservation rejected');
check(strpos(tkg_vk_gate_status(7),'IN_FLIGHT:')===0,'persistent state');
tkg_vk_set_gate(7,'REVIEW_REQUIRED');
check(!tkg_vk_claim_wall(7),'uncertain send not released');
check(tkg_vk_publish_post(7)==='SKIP: wall request already reserved','worker refuses uncertain resend');
check(strpos(tkg_vk_publish_post(8),'ERR:')===0,'draft is not sent');
check(strpos(tkg_vk_retry(9,0,'cover_missing'),'RETRY_PRE_FLIGHT')===0,'retry queued');
check($events[0][2]===[9,1],'retry arguments');
check(strpos(tkg_vk_retry(9,1,'cover_missing'),'RETRY_PRE_FLIGHT')===0,'second retry');
check(strpos(tkg_vk_retry(9,2,'cover_missing'),'FAILED_PREFLIGHT')===0,'bounded retry');
check(count($events)===2,'no fourth attempt');
check(tkg_vk_err_text(['error'=>['error_code'=>5,'request_params'=>['access_token'=>'SECRET']]])==='VK error code 5','redact error parameters');
