<?php
require_once __DIR__.'/includes/bootstrap.php';
require_login();require_permission('announcements.view');

$pdo=db();
$error='';

function ann_has_column(PDO $pdo,string $column): bool {
    $s=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA=DATABASE()
                      AND TABLE_NAME='announcements'
                      AND COLUMN_NAME=?");
    $s->execute([$column]);
    return (int)$s->fetchColumn()>0;
}

$announcementColumns=[
    'priority'=>"ALTER TABLE announcements ADD COLUMN priority VARCHAR(20) NOT NULL DEFAULT 'Normal' AFTER message",
    'starts_at'=>"ALTER TABLE announcements ADD COLUMN starts_at DATETIME NULL AFTER priority",
    'ends_at'=>"ALTER TABLE announcements ADD COLUMN ends_at DATETIME NULL AFTER starts_at",
    'created_by'=>"ALTER TABLE announcements ADD COLUMN created_by INT NULL AFTER ends_at",
    'status'=>"ALTER TABLE announcements ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'Active' AFTER created_by",
    'created_at'=>"ALTER TABLE announcements ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP AFTER status",
    'unit_id'=>"ALTER TABLE announcements ADD COLUMN unit_id INT NULL AFTER ends_at",
    'branch_id'=>"ALTER TABLE announcements ADD COLUMN branch_id INT NULL AFTER unit_id"
];
foreach($announcementColumns as $column=>$alter){
    if(!ann_has_column($pdo,$column)){try{$pdo->exec($alter);}catch(Throwable $e){}}
}

$hasPriority=ann_has_column($pdo,'priority');
$hasUnit=ann_has_column($pdo,'unit_id');
$hasBranch=ann_has_column($pdo,'branch_id');

if($_SERVER['REQUEST_METHOD']==='POST'){
    require_permission('announcements.manage');
    verify_csrf();
    $announcementId=(int)($_POST['id']??0);

    $columns=['title','message'];
    $values=[
        trim($_POST['title']??''),
        trim($_POST['message']??'')
    ];

    if($hasPriority){$columns[]='priority';$values[]=$_POST['priority']??'Normal';}
    foreach(['starts_at'=>(($_POST['starts_at']??'')?:null),'ends_at'=>(($_POST['ends_at']??'')?:null),'created_by'=>current_user()['id'],'status'=>'Active'] as $column=>$value){
        if(ann_has_column($pdo,$column)){$columns[]=$column;$values[]=$value;}
    }

    if($hasUnit){
        $columns[]='unit_id';
        $values[]=($_POST['unit_id']??'')?:null;
    }
    if($hasBranch){
        $columns[]='branch_id';
        $values[]=($_POST['branch_id']??'')?:null;
    }

    if($announcementId){
        $sets=implode(',',array_map(fn($column)=>$column.'=?',$columns));
        $values[]=$announcementId;
        $pdo->prepare("UPDATE announcements SET $sets WHERE id=?")->execute($values);
    }else{
        $placeholders=implode(',',array_fill(0,count($columns),'?'));
        $sql="INSERT INTO announcements(".implode(',',$columns).") VALUES($placeholders)";
        $pdo->prepare($sql)->execute($values);
    }

    set_flash('success',$announcementId?'Announcement updated.':'Announcement published.');
    redirect('announcements.php');
}

if(isset($_GET['delete'])){
    require_permission('announcements.manage');
    $pdo->prepare("DELETE FROM announcements WHERE id=?")->execute([(int)$_GET['delete']]);
    set_flash('success','Announcement deleted.');
    redirect('announcements.php');
}

$edit=['id'=>0,'title'=>'','message'=>'','priority'=>'Normal','unit_id'=>'','branch_id'=>'','starts_at'=>'','ends_at'=>''];
if(isset($_GET['edit'])&&has_permission('announcements.manage')){
    $editStmt=$pdo->prepare("SELECT * FROM announcements WHERE id=? LIMIT 1");$editStmt->execute([(int)$_GET['edit']]);
    if($loaded=$editStmt->fetch())$edit=array_merge($edit,$loaded);
}

$select="SELECT a.*,usr.name creator_name";
$joins=" LEFT JOIN users usr ON usr.id=a.created_by";

if($hasUnit){
    $select.=",u.name unit_name";
    $joins.=" LEFT JOIN units u ON u.id=a.unit_id";
}else{
    $select.=",NULL unit_name";
}

if($hasBranch){
    $select.=",b.name branch_name";
    $joins.=" LEFT JOIN branches b ON b.id=a.branch_id";
}else{
    $select.=",NULL branch_name";
}

$rows=$pdo->query($select." FROM announcements a ".$joins." WHERE a.status='Active' ORDER BY a.id DESC")->fetchAll();

$units=[];
$branches=[];
if($hasUnit){
    try{$units=$pdo->query("SELECT * FROM units ORDER BY name")->fetchAll();}catch(Throwable $e){}
}
if($hasBranch){
    try{$branches=$pdo->query("SELECT * FROM branches ORDER BY name")->fetchAll();}catch(Throwable $e){}
}

$pageTitle='Announcement Board';
require __DIR__.'/includes/layout_top.php';
?>
<div class="grid-2">
<div class="announcement-grid">
<?php if(!$rows):?><div class="panel empty">No active announcements.</div><?php endif;?>
<?php foreach($rows as $r):?>
<div class="announcement-card <?=strtolower($r['priority']??'Normal')?>">
    <div>
        <span><?=e($r['priority']??'Normal')?></span>
        <small><?=e($r['created_at']??'')?></small>
    </div>
    <h2><?=e($r['title'])?></h2>
    <p><?=nl2br(e($r['message']))?></p>
    <footer>
        <?=e($r['unit_name']??'All Hospitals')?> ·
        <?=e($r['branch_name']??'All Branches')?> ·
        By <?=e($r['creator_name']??'Admin')?>
    </footer>
    <?php if(has_permission('announcements.manage')):?><div class="actions"><a class="btn soft" href="?edit=<?=$r['id']?>">Edit</a><a class="btn danger" data-confirm="Delete this announcement?" href="?delete=<?=$r['id']?>">Delete</a></div><?php endif;?>
</div>
<?php endforeach;?>
</div>

<?php if(has_permission('announcements.manage')):?>
<div class="panel">
    <div class="panel-head"><div><h2><?=$edit['id']?'Edit':'Create'?> Announcement</h2><p><?=$edit['id']?'Update the selected announcement':'Publish hospital-wide updates'?></p></div></div>
    <form method="post">
        <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
        <input type="hidden" name="id" value="<?=$edit['id']?>">
        <div class="field"><label>Title</label><input required name="title" value="<?=e($edit['title'])?>"></div><br>
        <div class="field"><label>Message</label><textarea required name="message"><?=e($edit['message'])?></textarea></div><br>
        <div class="field"><label>Priority</label><select name="priority"><?php foreach(['Normal','Important','Critical'] as $priority):?><option <?=$edit['priority']===$priority?'selected':''?>><?=$priority?></option><?php endforeach;?></select></div><br>

        <?php if($hasUnit):?>
        <div class="field"><label>Hospital</label><select name="unit_id"><option value="">All</option><?php foreach($units as $u):?><option value="<?=$u['id']?>" <?=$edit['unit_id']==$u['id']?'selected':''?>><?=e($u['name'])?></option><?php endforeach;?></select></div><br>
        <?php endif;?>

        <?php if($hasBranch):?>
        <div class="field"><label>Branch</label><select name="branch_id"><option value="">All</option><?php foreach($branches as $b):?><option value="<?=$b['id']?>" <?=$edit['branch_id']==$b['id']?'selected':''?>><?=e($b['name'])?></option><?php endforeach;?></select></div><br>
        <?php endif;?>

        <div class="field"><label>Start</label><input type="datetime-local" name="starts_at" value="<?=!empty($edit['starts_at'])?e(date('Y-m-d\\TH:i',strtotime($edit['starts_at']))):''?>"></div><br>
        <div class="field"><label>End</label><input type="datetime-local" name="ends_at" value="<?=!empty($edit['ends_at'])?e(date('Y-m-d\\TH:i',strtotime($edit['ends_at']))):''?>"></div>
        <div class="actions"><button class="btn primary"><?=$edit['id']?'Update':'Publish'?></button><?php if($edit['id']):?><a class="btn soft" href="announcements.php">Cancel</a><?php endif;?></div>
    </form>
</div>
<?php endif;?>
</div>
<?php require __DIR__.'/includes/layout_bottom.php';?>