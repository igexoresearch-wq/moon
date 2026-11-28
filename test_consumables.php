<?php
declare(strict_types=1);
/**
 * Moon Program consumables test bench.
 * This is a development-only administrative tool, not simulated hardware.
 * It does not reset objects, sim_clock, DSKY, or component reliability states.
 */
require_once __DIR__.'/common.php';
moonSimSessionStart();
header('Cache-Control: no-store, private');
header('X-Frame-Options: DENY');

function moonTestEscape(string $v):string {
 return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function moonTestAmount(float $v):string {
 return number_format($v, 3, '.', '');
}
function moonTestPasswordHash():string {
 // Configure outside the repository: via hosting environment or moon/db.php.
 $fromDb=isset($GLOBALS['moon_test_password_hash']) ? (string)$GLOBALS['moon_test_password_hash'] : '';
 return $fromDb!=='' ? $fromDb : (string)(getenv('MOON_TEST_PASSWORD_HASH') ?: '');
}
function moonTestResources(mysqli $db):array {
 $items=[];
 if($db->query("SHOW TABLES LIKE 'rcs'")->fetch_row()){
  $q=$db->query('SELECT craft_id,system_name,fuel_kg,fuel_capacity_kg,oxidizer_kg,oxidizer_capacity_kg FROM rcs ORDER BY craft_id');
  foreach($q->fetch_all(MYSQLI_ASSOC) as $r){
   foreach(['fuel'=>'Fuel','oxidizer'=>'Oxidizer'] as $type=>$label){
    $items[]=['kind'=>'rcs_'.$type,'id'=>(int)$r['craft_id'],
     'group'=>'Reaction control system (RCS)','label'=>(string)$r['system_name'].' — '.$label,
     'amount'=>(float)$r[$type.'_kg'],'capacity'=>(float)$r[$type.'_capacity_kg']];
   }
  }
 }
 if($db->query("SHOW TABLES LIKE 'propulsion_tanks'")->fetch_row()){
  $q=$db->query('SELECT vehicle_id,description,remaining_kg,capacity_kg FROM propulsion_tanks ORDER BY vehicle_id');
  foreach($q->fetch_all(MYSQLI_ASSOC) as $r)
   $items[]=['kind'=>'propulsion','id'=>(int)$r['vehicle_id'],
    'group'=>'Main propulsion (combined fuel and oxidizer)',
    'label'=>(string)$r['description'].' (vehicle '.(int)$r['vehicle_id'].')',
    'amount'=>(float)$r['remaining_kg'],'capacity'=>(float)$r['capacity_kg']];
 }
 return $items;
}

$hash=moonTestPasswordHash();
$configured=$hash!=='' && password_get_info($hash)['algo']!==null;
$error='';$notice='';
if(!isset($_SESSION['moon_test_csrf']))$_SESSION['moon_test_csrf']=bin2hex(random_bytes(32));
$csrf=(string)$_SESSION['moon_test_csrf'];
$authorized=!empty($_SESSION['moon_test_authorized']) && $configured;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 $token=(string)($_POST['csrf']??'');
 if(!hash_equals($csrf,$token)){http_response_code(403);exit('Invalid test-bench token');}
 $action=(string)($_POST['action']??'');
 if($action==='login'&&$configured){
  $locked=(int)($_SESSION['moon_test_lock_until']??0)>time();
  $pass=(string)($_POST['password']??'');
  if($locked){$error='Too many attempts. Try again later.';}
  elseif(password_verify($pass,$hash)){
   session_regenerate_id(true);$_SESSION['moon_test_authorized']=true;
   $_SESSION['moon_test_attempts']=0;$_SESSION['moon_test_lock_until']=0;
   $_SESSION['moon_test_csrf']=bin2hex(random_bytes(32));
   header('Location: test_consumables.php',true,303);exit;
  }else{
   $n=(int)($_SESSION['moon_test_attempts']??0)+1;
   $_SESSION['moon_test_attempts']=$n;
   if($n>=5)$_SESSION['moon_test_lock_until']=time()+900;
   $error='Incorrect password.';
  }
 }elseif($action==='logout'){
  unset($_SESSION['moon_test_authorized']);
  header('Location: test_consumables.php',true,303);exit;
 }elseif($action==='adjust'&&$authorized){
  $kind=(string)($_POST['kind']??'');$id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
  $raw=(string)($_POST['amount']??'');
  if(!in_array($kind,['rcs_fuel','rcs_oxidizer','propulsion'],true)||
     $id===false||$id===null||$id<=0||
     !preg_match('/^\d{1,9}(?:\.\d{1,3})?$/D',$raw)){
   $error='Invalid resource or amount.';
  }else{
   try{
    $conn->begin_transaction();
    if($kind==='propulsion'){
     $sql='SELECT remaining_kg AS amount, capacity_kg AS capacity FROM propulsion_tanks WHERE vehicle_id=? FOR UPDATE';
     $column='remaining_kg';$table='propulsion_tanks';$idColumn='vehicle_id';
    }else{
     $base=$kind==='rcs_fuel'?'fuel':'oxidizer';
     $column=$base.'_kg';$table='rcs';$idColumn='craft_id';
     $sql="SELECT $column AS amount, ".$base."_capacity_kg AS capacity FROM rcs WHERE craft_id=? FOR UPDATE";
    }
    $q=$conn->prepare($sql);$q->bind_param('i',$id);$q->execute();$row=$q->get_result()->fetch_assoc();
    if(!$row)throw new RuntimeException('Resource row missing.');
    $capacity=(float)$row['capacity'];$old=(float)$row['amount'];$new=(float)$raw;
    if(!is_finite($new)||!is_finite($capacity)||$capacity<0||$new<0||$new>$capacity+1e-8)
     throw new DomainException('Amount must be within the tank capacity.');
    $new=min($capacity,$new);
    $q=$conn->prepare("UPDATE $table SET $column=? WHERE $idColumn=?");
    $q->bind_param('di',$new,$id);$q->execute();
    $conn->commit();
    error_log(sprintf('Moon TEST consumables changed %s %d from %.3f to %.3f kg',$kind,$id,$old,$new));
    $_SESSION['moon_test_flash']=sprintf('%s #%d changed from %.3f kg to %.3f kg (%+.3f kg).',$kind,$id,$old,$new,$new-$old);
    header('Location: test_consumables.php',true,303);exit;
   }catch(Throwable $e){
    $conn->rollback();
    error_log('Moon consumables test bench: '.$e->getMessage());
    $error=$e instanceof DomainException||$e instanceof RuntimeException?$e->getMessage():'Adjustment failed.';
   }
  }
 }else{$error='Not authorized for this action.';}
}
if(isset($_SESSION['moon_test_flash'])){
 $notice=(string)$_SESSION['moon_test_flash'];unset($_SESSION['moon_test_flash']);
}
$resources=$authorized?moonTestResources($conn):[];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Moon — Consumables Test Bench</title>
<style>
:root{color-scheme:dark}*{box-sizing:border-box}body{margin:0;background:#202426;color:#e6eee9;font:16px system-ui,Arial,sans-serif}
main{max-width:1080px;margin:32px auto;padding:0 18px 40px}
a{color:#ade5c3}h1{font-size:1.7rem;margin-bottom:5px}h2{font-size:1.2rem;margin:25px 0 12px}
p{line-height:1.5}.muted{color:#b4c2bd}.notice{padding:12px;background:#304939;border:1px solid #64856e;border-radius:6px}
.error{padding:12px;background:#563332;border:1px solid #be7671;border-radius:6px}
.warning{padding:12px;border-left:4px solid #f1bc66;background:#37322b;margin:16px 0}
.top{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap}
.panel{border:1px solid #58605d;border-radius:8px;background:#2a3030;padding:18px;margin:13px 0}
.name{font-weight:700}.amounts{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:9px 0 10px}
output{font-variant-numeric:tabular-nums}input[type=range]{display:block;width:100%;accent-color:#89d4a0;margin:13px 0}
.controls{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap}
button{background:#8dd3a2;color:#0e2417;font-weight:700;border:0;padding:11px 16px;border-radius:5px;cursor:pointer}
button.secondary{background:#48564f;color:white}
input[type=password]{background:#171c1c;color:white;border:1px solid #737e78;border-radius:5px;padding:12px;width:min(100%,360px)}
.small{font-size:.9rem}
</style>
</head><body><main>
<div class="top"><div><h1>Consumables Test Bench</h1><p class="muted">Mission testing • quantities in kilograms</p></div>
<div><a href="index.php">Back to Moon</a>
<?php if($authorized): ?>
<form method="post" style="display:inline-block;margin-left:15px"><input type="hidden" name="csrf" value="<?=moonTestEscape($csrf)?>">
<input type="hidden" name="action" value="logout"><button class="secondary">Lock test page</button></form>
<?php endif; ?></div></div>
<div class="warning"><strong>TESTING ONLY:</strong> Changes take effect in the live simulation database. Do not adjust quantities during an active burn or RCS maneuver. This page does not change engine states, reliability failures, navigation estimates, or mission time.</div>
<?php if($error!==''): ?><div class="error"><?=moonTestEscape($error)?></div><?php endif; ?>
<?php if($notice!==''): ?><div class="notice"><?=moonTestEscape($notice)?></div><?php endif; ?>
<?php if(!$configured): ?>
<div class="panel"><h2>Testing access not configured</h2>
<p>For safety this page is locked until a test password hash is configured <strong>outside GitHub</strong> in the existing <code>moon/db.php</code>:</p>
<pre style="white-space:pre-wrap;overflow-wrap:anywhere">$moon_test_password_hash = 'PASTE_PASSWORD_HASH_HERE';</pre>
<p class="muted">Generate the hash with PHP <code>password_hash('your-private-password', PASSWORD_DEFAULT)</code>. Alternatively supply <code>MOON_TEST_PASSWORD_HASH</code> as a server environment variable. Do not commit the password or hash to the repository.</p></div>
<?php elseif(!$authorized): ?>
<div class="panel"><h2>Unlock testing controls</h2><form method="post">
<input type="hidden" name="csrf" value="<?=moonTestEscape($csrf)?>">
<input type="hidden" name="action" value="login">
<label for="pw">Test-bench password</label><p><input type="password" id="pw" name="password" required autocomplete="current-password"></p>
<button type="submit">Unlock</button></form></div>
<?php else: ?>
<p>Drag any slider toward <strong>0 kg</strong> to subtract, or toward its tank capacity to replenish. Each resource is saved separately. A slider never changes another tank or exceeds its capacity.</p>
<?php
$previousGroup='';
foreach($resources as $r):
 $group=$r['group'];
 if($group!==$previousGroup):
  if($previousGroup!=='')echo '</section>';
  echo '<section><h2>'.moonTestEscape($group).'</h2>';$previousGroup=$group;
 endif;
 $amount=$r['amount'];$capacity=$r['capacity'];$uid='resource-'.moonTestEscape($r['kind']).'-'.$r['id'];
?>
<form method="post" class="panel resource" data-original="<?=moonTestEscape(moonTestAmount($amount))?>">
<div class="name"><?=moonTestEscape($r['label'])?></div>
<div class="amounts"><span>Current: <strong><?=moonTestEscape(moonTestAmount($amount))?> kg</strong></span>
<span>Capacity: <?=moonTestEscape(moonTestAmount($capacity))?> kg</span></div>
<input type="hidden" name="csrf" value="<?=moonTestEscape($csrf)?>">
<input type="hidden" name="action" value="adjust">
<input type="hidden" name="kind" value="<?=moonTestEscape($r['kind'])?>">
<input type="hidden" name="id" value="<?=$r['id']?>">
<label for="<?=$uid?>" class="small">Set remaining amount</label>
<input id="<?=$uid?>" type="range" name="amount" min="0" max="<?=moonTestEscape(moonTestAmount($capacity))?>"
 step="0.001" value="<?=moonTestEscape(moonTestAmount($amount))?>" <?= $capacity<=0?'disabled':''?>>
<div class="controls"><span>New amount: <output class="target"><?=moonTestEscape(moonTestAmount($amount))?></output> kg
(<output class="delta">+0.000</output> kg)</span>
<button type="submit" <?= $capacity<=0?'disabled':''?>>Apply change</button></div>
</form>
<?php endforeach;if($previousGroup!=='')echo '</section>'; ?>
<?php if(!$resources): ?><p class="error">No RCS or main propulsion tanks were found in the database.</p><?php endif; ?>
<?php endif; ?>
</main>
<script>
document.querySelectorAll('.resource').forEach(form=>{
 const slider=form.querySelector('input[type=range]');
 const target=form.querySelector('.target');
 const delta=form.querySelector('.delta');
 const original=Number(form.dataset.original);
 if(!slider)return;
 const refresh=()=>{
  const amount=Number(slider.value);
  target.textContent=amount.toFixed(3);
  const difference=amount-original;
  delta.textContent=(difference>=0?'+':'')+difference.toFixed(3);
 };
 slider.addEventListener('input',refresh);
 refresh();
});
</script>
</body></html>
