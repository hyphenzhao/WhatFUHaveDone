/** Diary state/interaction checks, especially date switches while requests are pending. */
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm'),assert=require('node:assert/strict');
let checks=0;const check=(ok,label)=>{assert.ok(ok,label);checks++;};
const clone=value=>JSON.parse(JSON.stringify(value)),tick=()=>new Promise(resolve=>setImmediate(resolve));
const escapeHtml=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const A='2026-11-02',B='2026-11-01';
function fixture(id,date,content){return {id,entry_date:date,content,version:1,created_at:'2026-11-02T09:30:00+08:00',updated_at:'2026-11-02T09:30:00+08:00'};}
class Element {
    value='';innerHTML='';textContent='';disabled=false;handlers={};focused=false;
    addEventListener(type,handler){this.handlers[type]=handler;}
    emit(type,extra={}){return this.handlers[type]?.({target:this,preventDefault(){},...extra});}
    querySelector(){return null;}
    focus(){this.focused=true;}
}
function environment(initial={}) {
    const elements=new Map(),database=new Map(Object.entries(clone(initial))),tokens=new Map();let next=10;
    const calls={list:[],add:[],update:[],remove:[]};
    const get=id=>{if(!elements.has(id))elements.set(id,new Element());return elements.get(id);};
    const api={
        async list(date){calls.list.push(date);return {data:{items:clone(database.get(date)||[])}};},
        async add(date,content,token){calls.add.push({date,content,token});let entry=tokens.get(token);if(!entry){entry=fixture(++next,date,content);database.set(date,[...(database.get(date)||[]),entry]);tokens.set(token,entry);}return {data:clone(entry)};},
        async update(id,content,version){calls.update.push({id,content,version});const entry=[...database.values()].flat().find(e=>e.id===id);if(!entry||entry.version!==version)throw Error('日记已在其他页面更新');entry.content=content;entry.version++;return {data:clone(entry)};},
        async remove(id,version){calls.remove.push({id,version});for(const [date,items] of database)database.set(date,items.filter(e=>e.id!==id));return {data:null};}
    };
    const ctx=vm.createContext({console,Map,Set,Date,Math,API:{diary:api},document:{getElementById:get,addEventListener(){}},
        App:{selectedDate:A},today:()=>A,formatDate:d=>d,escapeHtml});
    const diary=vm.runInContext(fs.readFileSync(path.join(__dirname,'../assets/js/work-diary.js'),'utf8')+'\nWorkDiary;',ctx);
    return {diary,get,database,api,calls,fill(text){get('diaryInput').value=text;get('diaryInput').emit('input');}};
}
(async()=>{
    const e=environment();await e.diary.selectDate(A);
    check(e.get('diaryEntries').innerHTML.includes('还没有日记') && e.get('diaryAdd').disabled,'empty day provides clear guidance and no empty submission');
    e.fill('完成实验\n<script>literal</script>');await e.diary.add();
    check(e.database.get(A).length===1 && !e.get('diaryInput').value && e.get('diaryInput').focused,'entry saved independently, input clears and stays ready for the next item');
    check(e.get('diaryEntries').innerHTML.includes('&lt;script&gt;') && !e.get('diaryEntries').innerHTML.includes('<script>'),'entry content is plain text, never executable HTML');
    e.fill('第二条');await e.diary.add();
    check(e.get('diaryCount').textContent==='2 条' && e.database.get(A).length===2,'multiple submissions produce separate ordered entries');
    e.fill('今天未提交的草稿');await e.diary.selectDate(B);e.fill('昨天的草稿');await e.diary.selectDate(A);
    check(e.get('diaryInput').value==='今天未提交的草稿','changing dates retains each day draft');
    const loaded=e.calls.list.length;await e.diary.selectDate(B);await e.diary.selectDate(A);
    check(e.calls.list.length===loaded,'recent days use memory cache instead of repeated requests');
    const id=e.database.get(A)[0].id;await e.diary.action('edit',id);const edit=e.diary.edits.get(A);edit.content='编辑中的文字';
    await e.diary.action('edit',e.database.get(A)[1].id);check(e.diary.edits.get(A)===edit,'opening another edit cannot discard the first unsaved edit');
    await e.diary.selectDate(B);await e.diary.selectDate(A);check(e.diary.edits.get(A).content==='编辑中的文字','edit draft also survives a date switch');
    await e.diary.action('save',id);check(e.database.get(A)[0].content==='编辑中的文字' && !e.diary.edits.has(A),'edit saves only its own entry');
    await e.diary.action('delete',id);check(e.get('diaryEntries').innerHTML.includes('确认删除') && !e.calls.remove.length,'delete asks for explicit confirmation');
    await e.diary.action('cancel-delete',id);check(!e.calls.remove.length && !e.diary.deleting,'cancelling delete leaves data intact');
    await e.diary.action('delete',id);await e.diary.action('confirm-delete',id);check(e.database.get(A).length===1 && e.database.get(A)[0].content==='第二条','confirmed delete removes only that entry');

    const lost=environment();await lost.diary.selectDate(A);const realAdd=lost.api.add;let loseResponse=true;
    lost.api.add=async(...args)=>{const result=await realAdd(...args);if(loseResponse){loseResponse=false;throw Error('模拟响应丢失');}return result;};
    lost.fill('只保存一次');await lost.diary.add();
    check(lost.get('diaryInput').value==='只保存一次' && lost.get('diaryStatus').textContent.includes('文字已保留'),'failed request keeps the typed text');
    await lost.diary.add();check(lost.database.get(A).length===1 && lost.calls.add[0].token===lost.calls.add[1].token,'retry after a committed but lost response reuses its token');

    const race=environment();await race.diary.selectDate(A);let releaseAdd;const saveOriginal=race.api.add;
    race.api.add=(...args)=>new Promise(resolve=>{releaseAdd=()=>resolve(saveOriginal(...args));});
    race.fill('保存给今天');const saving=race.diary.add();await race.diary.add();await race.diary.selectDate(B);race.fill('昨天还没保存');
    releaseAdd();await saving;
    check(race.diary.date===B && race.get('diaryInput').value==='昨天还没保存' && race.database.get(A).length===1,'late save uses its captured day and cannot clear another day input');
    check(race.calls.add.length===1,'double submission is ignored while saving');

    const out=environment({[A]:[fixture(1,A,'今天记录')],[B]:[fixture(2,B,'昨天记录')]});
    let resolveA,resolveB;out.api.list=date=>new Promise(resolve=>{if(date===A)resolveA=resolve;else resolveB=resolve;});
    const pendingA=out.diary.selectDate(A);await tick();const pendingB=out.diary.selectDate(B);await tick();
    resolveB({data:{items:[fixture(2,B,'昨天记录')]}});await pendingB;resolveA({data:{items:[fixture(1,A,'今天记录')]}});await pendingA;
    check(out.get('diaryEntries').innerHTML.includes('昨天记录') && !out.get('diaryEntries').innerHTML.includes('今天记录'),'out-of-order reads never replace the selected day');

    const stale=environment();await stale.diary.selectDate(A);const listOriginal=stale.api.list;let resolveOld,old=true;
    stale.api.list=date=>{if(old){old=false;return new Promise(resolve=>{resolveOld=resolve;});}return listOriginal(date);};
    const oldRead=stale.diary.load(A,true);await tick();stale.fill('新保存的记录');await stale.diary.add();resolveOld({data:{items:[]}});await oldRead;
    check(stale.diary.cache.get(A).items.length===1 && stale.get('diaryEntries').innerHTML.includes('新保存的记录'),'a GET started before a save cannot overwrite the saved result');

    const conflict=environment({[A]:[fixture(1,A,'最初记录')]});await conflict.diary.selectDate(A);await conflict.diary.action('edit',1);
    conflict.diary.edits.get(A).content='本页还没保存的文字';conflict.database.get(A)[0].content='另一页面的新文字';conflict.database.get(A)[0].version=2;
    await conflict.diary.action('save',1);
    check(conflict.diary.edits.get(A).content==='本页还没保存的文字' && conflict.database.get(A)[0].content==='另一页面的新文字' && conflict.get('diaryEntries').innerHTML.includes('diary-conflict'),'conflicting edits preserve both the server text and unsaved input');
    console.log(`PASS: ${checks} diary drafts / retry / cache / date-race / editing checks`);
})().catch(error=>{console.error(error);process.exitCode=1;});
