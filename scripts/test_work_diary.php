<?php
/** Isolated diary API tests. Disposable users are always cleaned up. */
if (PHP_SAPI!=='cli') {http_response_code(403);exit('CLI only');}
require_once __DIR__.'/../includes/db.php';
$db=get_db();$users=[];$checks=0;
function wd_check(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;}
function wd_insert(string $table,array $data): int {global $db;$s=$db->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')');$s->execute(array_values($data));return (int)$db->lastInsertId();}
$c=curl_init();curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_COOKIEFILE=>'']);
function wd_http(string $path,string $method='GET',?array $data=null): array {global $c;curl_setopt_array($c,[CURLOPT_URL=>'http://127.0.0.1:8080'.$path,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_POSTFIELDS=>$data===null?null:json_encode($data),CURLOPT_HTTPHEADER=>['Content-Type: application/json']]);$raw=curl_exec($c);if($raw===false)throw new RuntimeException('HTTP failed');return ['status'=>curl_getinfo($c,CURLINFO_RESPONSE_CODE),'body'=>json_decode($raw,true)];}
function wd_items(string $date): array {$r=wd_http('/api/diary?date='.$date);wd_check($r['status']===200,'list date');return $r['body']['data']['items'];}
function wd_user_diaries(int $uid): array {global $db;$s=$db->prepare('SELECT id,entry_date,content,version FROM work_diary_entries WHERE user_id=? ORDER BY id');$s->execute([$uid]);return $s->fetchAll();}
$real=hash('sha256',json_encode(wd_user_diaries(1)));
try {
    wd_check(wd_http('/api/diary?date=2026-11-02')['status']===401,'anonymous request rejected');
    $password=bin2hex(random_bytes(18));$name='diary_test_'.bin2hex(random_bytes(7));
    $uid=wd_insert('users',['username'=>$name,'password_hash'=>password_hash($password,PASSWORD_DEFAULT)]);$users[]=$uid;
    $other=wd_insert('users',['username'=>'diary_other_'.bin2hex(random_bytes(7)),'password_hash'=>'not-a-login']);$users[]=$other;
    $foreign=wd_insert('work_diary_entries',['user_id'=>$other,'entry_date'=>'2026-11-02','content'=>'另一用户的独立记录','client_token'=>'same-fixture-token-01']);
    wd_check(wd_http('/api/auth/login','POST',['username'=>$name,'password'=>$password,'remember'=>false])['status']===200,'test login');
    wd_check(wd_items('2026-11-02')===[],'new user has an empty day without foreign entries');
    $payload=['entry_date'=>'2026-11-02','content'=>"完成实验记录 📖\n<script>alert('literal')</script>",'client_token'=>'same-fixture-token-01'];
    foreach (['2026-02-30','2026-2-03','0001-01-01',"2026-11-02\0",'2026-11-02 OR 1=1'] as $date) wd_check(wd_http('/api/diary','POST',array_replace($payload,['entry_date'=>$date]))['status']===400,'invalid date rejected');
    foreach ([''," \n\t ","\u{00a0}",[],str_repeat('字',10001)] as $content) wd_check(wd_http('/api/diary','POST',array_replace($payload,['content'=>$content]))['status']===400,'invalid or oversized text rejected');
    wd_check(wd_http('/api/diary','POST',array_replace($payload,['client_token'=>'short']))['status']===400,'invalid retry token rejected');
    $r=wd_http('/api/diary','POST',$payload);$entry=$r['body']['data'];$id=$entry['id'];
    wd_check($r['status']===200 && $entry['content']===$payload['content'] && $entry['version']===1,'multiline Unicode and literal HTML saved');
    wd_check(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/',$entry['created_at'])===1,'record timestamp includes an explicit timezone');
    wd_check(wd_http('/api/diary','POST',$payload)['body']['data']['id']===$id && count(wd_items('2026-11-02'))===1,'lost-response retry creates no duplicate');
    wd_check(wd_http('/api/diary','POST',array_replace($payload,['content'=>'不同内容']))['status']===409,'retry token cannot overwrite a saved entry');
    $second=wd_http('/api/diary','POST',array_replace($payload,['content'=>'和同事讨论下一步计划','client_token'=>'second-fixture-token-02']))['body']['data'];
    $past=wd_http('/api/diary','POST',array_replace($payload,['entry_date'=>'2026-11-01','content'=>'补记昨天的事情','client_token'=>'past-fixture-token-0003']))['body']['data'];
    wd_check(array_column(wd_items('2026-11-02'),'id')===[$id,$second['id']] && count(wd_items('2026-11-01'))===1,'entries are separated by date and retain insertion order');
    wd_check(wd_http('/api/diary/'.$id)['body']['data']['content']===$payload['content'],'single entry read');
    $edited=wd_http('/api/diary/'.$id,'PUT',['content'=>'修改后的实验记录','version'=>1])['body']['data'];
    wd_check($edited['version']===2 && $edited['entry_date']==='2026-11-02' && $edited['created_at']===$entry['created_at'],'edit preserves day and original timestamp, increments version');
    wd_check(wd_http('/api/diary/'.$id,'PUT',['content'=>'旧页面覆盖','version'=>1])['status']===409,'stale edit rejected');
    wd_check(wd_http('/api/diary/'.$id,'DELETE',['version'=>1])['status']===409 && wd_http('/api/diary/'.$id)['body']['data']['content']==='修改后的实验记录','stale delete cannot remove a newer edit');
    foreach (['GET','PUT','DELETE'] as $method) wd_check(wd_http('/api/diary/'.$foreign,$method,$method==='GET'?null:['content'=>'越权','version'=>1])['status']===404,'other user entry protected for '.$method);
    wd_check(wd_http('/api/diary/'.$id,'PUT',['content'=>'无版本'])['status']===400,'editing requires version');
    wd_check(wd_http('/api/diary/'.$id,'DELETE',['version'=>2])['status']===200 && wd_http('/api/diary/'.$id)['status']===404,'own entry deleted');
    wd_check(array_column(wd_items('2026-11-02'),'id')===[$second['id']] && wd_items('2026-11-03')===[],'deletion leaves other entries and dates intact');
    $s=$db->prepare('SELECT COUNT(*) FROM tasks WHERE user_id=?');$s->execute([$uid]);wd_check((int)$s->fetchColumn()===0,'diary creates no task or workload dependency');
    wd_check(hash('sha256',json_encode(wd_user_diaries(1)))===$real && count(wd_user_diaries($other))===1,'real and other-user diaries untouched');
    echo "PASS: $checks diary API / dates / ownership / retry / edit-conflict checks\n";
} finally {curl_close($c);foreach(array_reverse($users) as $id)$db->prepare('DELETE FROM users WHERE id=?')->execute([$id]);}
