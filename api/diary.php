<?php
/** Daily diary CRUD. Entries belong to a user and date, independently of tasks. */
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/response.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth.php';
$db=get_db();$uid=current_user_id();$method=get_method();$parts=get_path_parts();
$id=isset($parts[2]) ? filter_var($parts[2],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : null;
if (isset($parts[3]) || (isset($parts[2]) && !$id)) json_error('日记不存在',404);

function diary_date($value): string {
    if (!is_string($value) || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D',$value) || !validate_date($value)) json_error('请选择有效日期');
    return $value;
}
function diary_content(array $data): string {
    $text=$data['content']??null;
    if (!is_string($text)) json_error('请输入日记内容');
    $text=trim(str_replace(["\r\n","\r"],"\n",$text));
    if ($text==='' || preg_match('/^\s*$/u',$text)) json_error('请输入日记内容');
    if (str_contains($text,"\0") || mb_strlen($text,'UTF-8')>10000) json_error('每条日记最多 10000 字，请分条记录');
    return $text;
}
function diary_public(array $row): array {
    return ['id'=>(int)$row['id'],'entry_date'=>$row['entry_date'],'content'=>$row['content'],'version'=>(int)$row['version'],
        'created_at'=>date(DATE_ATOM,(int)$row['created_ts']),'updated_at'=>date(DATE_ATOM,(int)$row['updated_ts'])];
}
function diary_find(PDO $db,int $uid,int $id): ?array {
    $s=$db->prepare('SELECT *,UNIX_TIMESTAMP(created_at) AS created_ts,UNIX_TIMESTAMP(updated_at) AS updated_ts FROM work_diary_entries WHERE id=? AND user_id=?');
    $s->execute([$id,$uid]);return $s->fetch() ?: null;
}

if ($method==='GET' && !$id) {
    $date=diary_date($_GET['date']??today());
    $s=$db->prepare('SELECT *,UNIX_TIMESTAMP(created_at) AS created_ts,UNIX_TIMESTAMP(updated_at) AS updated_ts FROM work_diary_entries WHERE user_id=? AND entry_date=? ORDER BY id ASC');
    $s->execute([$uid,$date]);$items=array_map('diary_public',$s->fetchAll());
    json_success(['date'=>$date,'items'=>$items,'total'=>count($items)]);
}
if ($method==='POST' && !$id) {
    $data=get_json_input();$date=diary_date($data['entry_date']??null);$content=diary_content($data);$token=$data['client_token']??null;
    if (!is_string($token) || !preg_match('/^[A-Za-z0-9-]{16,64}$/D',$token)) json_error('保存标识无效，请刷新页面重试');
    // A retry after a lost response returns the original entry rather than duplicating it.
    $s=$db->prepare('INSERT INTO work_diary_entries(user_id,entry_date,content,client_token) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
    $s->execute([$uid,$date,$content,$token]);$row=diary_find($db,$uid,(int)$db->lastInsertId());
    if ($row['entry_date']!==$date || $row['content']!==$content) json_error('这条日记已保存，请刷新查看后再添加新内容',409);
    json_success(diary_public($row),'日记已保存');
}
if ($id && in_array($method,['GET','PUT','DELETE'],true)) {
    $row=diary_find($db,$uid,$id);if (!$row) json_error('日记不存在',404);
    if ($method==='GET') json_success(diary_public($row));
    $data=get_json_input();$version=filter_var($data['version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$version) json_error('请先加载最新日记后重试');
    if ($method==='PUT') {
        $content=diary_content($data);
        $s=$db->prepare('UPDATE work_diary_entries SET content=?,version=version+1 WHERE id=? AND user_id=? AND version=?');
        $s->execute([$content,$id,$uid,$version]);
    } else {
        $s=$db->prepare('DELETE FROM work_diary_entries WHERE id=? AND user_id=? AND version=?');
        $s->execute([$id,$uid,$version]);
    }
    if (!$s->rowCount()) json_error('日记已在其他页面更新，请刷新后重试；当前输入不会清除',409);
    $updated=$method==='PUT' ? diary_find($db,$uid,$id) : null;
    if ($method==='PUT' && !$updated) json_error('这条日记已被删除，当前输入不会清除',404);
    json_success($updated ? diary_public($updated) : null,$method==='PUT'?'日记已更新':'日记已删除');
}
json_error('Method not allowed',405);
