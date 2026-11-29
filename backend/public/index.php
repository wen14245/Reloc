<?php
declare(strict_types=1);

use PDO;

const API_PREFIX = '/api/v1';
$config = require dirname(__DIR__) . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

function db(): PDO {
    static $pdo;
    global $config;
    if (!$pdo) $pdo = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    return $pdo;
}
function jsonBody(): array { $v = json_decode(file_get_contents('php://input'), true); if (!is_array($v)) fail(400, 'invalid_json'); return $v; }
function out(array $v, int $status=200): never { http_response_code($status); echo json_encode($v, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function fail(int $status, string $code): never { out(['error'=>['code'=>$code]], $status); }
function token(): string { return bin2hex(random_bytes(32)); }
function bearer(): string { $h=$_SERVER['HTTP_AUTHORIZATION'] ?? ''; if (!preg_match('/^Bearer ([a-f0-9]{64})$/', $h, $m)) fail(401,'unauthenticated'); return $m[1]; }
function client(): array { $q=db()->prepare("SELECT s.id,s.user_id,s.binding_epoch,u.display_name,u.status,u.binding_epoch AS current_epoch,b.device_key_hash FROM auth_sessions s JOIN client_accounts u ON u.id=s.user_id JOIN account_device_bindings b ON b.user_id=u.id WHERE s.token_hash=? AND s.expires_at>UTC_TIMESTAMP() AND s.revoked_at IS NULL"); $q->execute([hash('sha256',bearer())]); $u=$q->fetch(); if (!$u || $u['status']!=='active' || (int)$u['binding_epoch']!==(int)$u['current_epoch']) fail(401,'session_expired'); return $u; }
function admin(): void { $q=db()->prepare("SELECT id FROM admin_sessions WHERE token_hash=? AND expires_at>UTC_TIMESTAMP() AND revoked_at IS NULL"); $q->execute([hash('sha256',bearer())]); if (!$q->fetch()) fail(401,'admin_unauthenticated'); }
function issueSession(int $uid, int $epoch): string { $t=token(); db()->prepare('INSERT INTO auth_sessions(id,user_id,binding_epoch,token_hash,expires_at,created_at) VALUES(?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY),UTC_TIMESTAMP())')->execute([random_bytes(16),$uid,$epoch,hash('sha256',$t)]); return $t; }
function audit(string $action,string $target,string $outcome='success',?string $reason=null): void { db()->prepare('INSERT INTO admin_audit(occurred_at,action,target,outcome,reason,request_id) VALUES(UTC_TIMESTAMP(),?,?,?,?,?)')->execute([$action,$target,$outcome,$reason,bin2hex(random_bytes(8))]); }
function routePath(): string { return parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH) ?: '/'; }
function throttle(string $scope,int $limit,int $seconds): void { $ip=$_SERVER['REMOTE_ADDR'] ?? 'unknown';$key=hash('sha256',$scope.'|'.$ip);$q=db()->prepare('INSERT INTO api_rate_limits(bucket_key,window_started,hit_count) VALUES(?,UTC_TIMESTAMP(),1) ON DUPLICATE KEY UPDATE hit_count=IF(window_started<DATE_SUB(UTC_TIMESTAMP(),INTERVAL ? SECOND),1,hit_count+1),window_started=IF(window_started<DATE_SUB(UTC_TIMESTAMP(),INTERVAL ? SECOND),UTC_TIMESTAMP(),window_started)');$q->execute([$key,$seconds,$seconds]);$q=db()->prepare('SELECT hit_count FROM api_rate_limits WHERE bucket_key=?');$q->execute([$key]);if((int)$q->fetchColumn()>$limit)fail(429,'rate_limited'); }
$method=$_SERVER['REQUEST_METHOD'] ?? 'GET'; $path=routePath();
try {
 if ($method==='GET' && $path===API_PREFIX.'/app/bootstrap') {
   $p=db()->query('SELECT enabled,force_update,latest_version,latest_build,minimum_version,minimum_build,update_url,notes FROM app_update_policy WHERE policy_id=1')->fetch() ?: ['enabled'=>false,'force_update'=>false,'latest_version'=>'1.0.6','latest_build'=>7,'minimum_version'=>'1.0.0','minimum_build'=>1,'update_url'=>'','notes'=>''];
   $a=db()->query("SELECT id,title,body,placement,pinned,revision FROM announcements WHERE status='published' AND (starts_at IS NULL OR starts_at<=UTC_TIMESTAMP()) AND (ends_at IS NULL OR ends_at>UTC_TIMESTAMP()) ORDER BY pinned DESC,id DESC")->fetchAll(); out(['policy'=>$p,'announcements'=>$a]);
 }
 if ($method==='GET' && $path===API_PREFIX.'/auth/captcha') { throttle('captcha',30,600);$id=bin2hex(random_bytes(16)); $answer=(string)random_int(10000,99999); db()->prepare('INSERT INTO registration_captcha_challenges(id,answer_hash,expires_at,created_at) VALUES(?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE),UTC_TIMESTAMP())')->execute([hex2bin($id),hash('sha256',$answer)]); $svg='<svg xmlns="http://www.w3.org/2000/svg" width="180" height="56"><rect width="100%" height="100%" fill="#f1f5f9"/><path d="M2 18L178 40M4 48L170 4" stroke="#94a3b8"/>'.'<text x="18" y="39" font-size="30" letter-spacing="8" fill="#14532d">'.$answer.'</text></svg>'; out(['challengeId'=>$id,'image'=>'data:image/svg+xml;base64,'.base64_encode($svg),'expiresIn'=>300]); }
 if ($method==='POST' && in_array($path,[API_PREFIX.'/auth/register',API_PREFIX.'/auth/login'],true)) {
   throttle('auth',10,600);
   $b=jsonBody(); foreach (['email','password','deviceId'] as $k) if (!isset($b[$k]) || !is_string($b[$k])) fail(422,'missing_'.$k);
   if (!filter_var($b['email'],FILTER_VALIDATE_EMAIL)||strlen($b['password'])<10||strlen($b['password'])>200||!preg_match('/^[a-f0-9-]{36}$/i',$b['deviceId'])) fail(422,'invalid_credentials');
   $pdo=db(); $pdo->beginTransaction();
   if ($path===API_PREFIX.'/auth/register') {
     foreach (['displayName','captchaChallengeId','captchaAnswer'] as $k) if (empty($b[$k])||!is_string($b[$k])) { $pdo->rollBack(); fail(422,'missing_'.$k); }
     $challenge=$pdo->prepare('SELECT answer_hash FROM registration_captcha_challenges WHERE id=? AND expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL FOR UPDATE'); $challenge->execute([hex2bin($b['captchaChallengeId'])]); $c=$challenge->fetch();
     if (!$c||!hash_equals($c['answer_hash'],hash('sha256',$b['captchaAnswer']))) { $pdo->rollBack(); fail(422,'captcha_invalid'); }
     $pdo->prepare('UPDATE registration_captcha_challenges SET consumed_at=UTC_TIMESTAMP() WHERE id=?')->execute([hex2bin($b['captchaChallengeId'])]);
     try { $pdo->prepare("INSERT INTO client_accounts(display_name,email,password_hash,status,registered_at,created_at,updated_at) VALUES(?,?,?,'active',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([mb_substr(trim($b['displayName']),0,120),strtolower($b['email']),password_hash($b['password'],PASSWORD_DEFAULT)]); } catch (PDOException $e) { $pdo->rollBack(); if ($e->getCode()==='23000') fail(409,'email_exists'); throw $e; }
     $uid=(int)$pdo->lastInsertId(); $epoch=0;
     try { $pdo->prepare('INSERT INTO account_device_bindings(user_id,device_key_hash,bound_at) VALUES(?,?,UTC_TIMESTAMP())')->execute([$uid,hash('sha256',$b['deviceId'],true)]); } catch (PDOException $e) { $pdo->rollBack(); fail(409,'device_bound'); }
   } else {
     $q=$pdo->prepare("SELECT id,password_hash,status,binding_epoch FROM client_accounts WHERE email=? FOR UPDATE"); $q->execute([strtolower($b['email'])]); $u=$q->fetch();
     if (!$u||$u['status']!=='active'||!password_verify($b['password'],$u['password_hash'])) { $pdo->rollBack(); fail(401,'invalid_credentials'); }
     $uid=(int)$u['id']; $epoch=(int)$u['binding_epoch']; $d=$pdo->prepare('SELECT device_key_hash FROM account_device_bindings WHERE user_id=?'); $d->execute([$uid]); $binding=$d->fetch();
     if (!$binding) { try { $pdo->prepare('INSERT INTO account_device_bindings(user_id,device_key_hash,bound_at) VALUES(?,?,UTC_TIMESTAMP())')->execute([$uid,hash('sha256',$b['deviceId'],true)]); } catch (PDOException $e) { $pdo->rollBack(); fail(409,'device_bound'); } }
     elseif (!hash_equals($binding['device_key_hash'],hash('sha256',$b['deviceId'],true))) { $pdo->rollBack(); fail(403,'device_mismatch_contact_admin'); }
   }
   $access=issueSession($uid,$epoch); $pdo->commit(); $u=$pdo->prepare('SELECT id,display_name,email FROM client_accounts WHERE id=?');$u->execute([$uid]);$profile=$u->fetch(); out(['accessToken'=>$access,'user'=>$profile]);
 }
 if ($method==='POST' && $path===API_PREFIX.'/auth/logout') { $t=bearer(); db()->prepare('UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([hash('sha256',$t)]); out(['ok'=>true]); }
 if ($method==='GET' && $path===API_PREFIX.'/me') { $u=client(); out(['id'=>(int)$u['user_id'],'displayName'=>$u['display_name']]); }
 if ($method==='POST' && $path===API_PREFIX.'/admin/session') { $b=jsonBody();$q=db()->prepare('SELECT email,password_hash FROM admin_singleton WHERE singleton_id=1');$q->execute();$a=$q->fetch(); if (!$a||strtolower((string)($b['email']??''))!==strtolower($a['email'])||!password_verify((string)($b['password']??''),$a['password_hash'])) { audit('admin.login','singleton','denied'); fail(401,'invalid_credentials'); } $t=token();db()->prepare('INSERT INTO admin_sessions(token_hash,expires_at,created_at) VALUES(?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 8 HOUR),UTC_TIMESTAMP())')->execute([hash('sha256',$t)]);audit('admin.login','singleton');out(['accessToken'=>$t]); }
 if (str_starts_with($path,API_PREFIX.'/admin/')) {
   admin();
   if ($method==='GET' && $path===API_PREFIX.'/admin/users') { $rows=db()->query('SELECT u.id,u.display_name,u.email,u.status,u.registered_at,b.bound_at,HEX(b.device_key_hash) device_hash FROM client_accounts u LEFT JOIN account_device_bindings b ON b.user_id=u.id ORDER BY u.id DESC LIMIT 500')->fetchAll();out(['users'=>$rows]); }
   if (preg_match('#^'.preg_quote(API_PREFIX,'#').'/admin/users/(\d+)$#',$path,$m)&&$method==='PATCH') { $b=jsonBody(); if (!in_array($b['status']??'', ['active','disabled'],true)) fail(422,'invalid_status');db()->beginTransaction();$q=db()->prepare('SELECT status FROM client_accounts WHERE id=? FOR UPDATE');$q->execute([$m[1]]);$old=$q->fetch();if(!$old){db()->rollBack();fail(404,'user_not_found');}db()->prepare('UPDATE client_accounts SET status=?,updated_at=UTC_TIMESTAMP() WHERE id=?')->execute([$b['status'],$m[1]]);if($b['status']==='disabled')db()->prepare('UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP() WHERE user_id=? AND revoked_at IS NULL')->execute([$m[1]]);audit('user.status',$m[1],'success',substr((string)($b['reason']??''),0,1000));db()->commit();out(['ok'=>true]); }
   if (preg_match('#^'.preg_quote(API_PREFIX,'#').'/admin/users/(\d+)/unbind$#',$path,$m)&&$method==='POST') { $b=jsonBody();$reason=trim((string)($b['reason']??''));if($reason==='')fail(422,'reason_required');db()->beginTransaction();db()->prepare('DELETE FROM account_device_bindings WHERE user_id=?')->execute([$m[1]]);db()->prepare('UPDATE client_accounts SET binding_epoch=binding_epoch+1,updated_at=UTC_TIMESTAMP() WHERE id=?')->execute([$m[1]]);db()->prepare('UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP() WHERE user_id=? AND revoked_at IS NULL')->execute([$m[1]]);audit('device.unbind',$m[1],'success',substr($reason,0,1000));db()->commit();out(['ok'=>true]); }
   if ($method==='GET' && $path===API_PREFIX.'/admin/announcements') out(['announcements'=>db()->query('SELECT * FROM announcements ORDER BY id DESC')->fetchAll()]);
   if ($method==='POST' && $path===API_PREFIX.'/admin/announcements') { $b=jsonBody();if(trim((string)($b['title']??''))===''||trim((string)($b['body']??''))==='')fail(422,'title_and_body_required');$status=in_array($b['status']??'draft',['draft','published','archived'],true)?$b['status']:'draft';db()->prepare('INSERT INTO announcements(title,body,status,placement,pinned,revision,updated_at) VALUES(?,?,?,?,?,1,UTC_TIMESTAMP())')->execute([mb_substr($b['title'],0,200),$b['body'],$status,in_array($b['placement']??'banner',['banner','modal','both'],true)?$b['placement']:'banner',!empty($b['pinned'])]);$id=db()->lastInsertId();audit('announcement.create',(string)$id);out(['id'=>(int)$id],201); }
   if ($method==='GET' && $path===API_PREFIX.'/admin/update-policy') out(['policy'=>db()->query('SELECT * FROM app_update_policy WHERE policy_id=1')->fetch()]);
   if ($method==='PUT' && $path===API_PREFIX.'/admin/update-policy') { $b=jsonBody();$required=['enabled','force_update','latest_version','latest_build','minimum_version','minimum_build','update_url','notes'];foreach($required as $k)if(!array_key_exists($k,$b))fail(422,'missing_'.$k);if(!filter_var($b['update_url'],FILTER_VALIDATE_URL)||!str_starts_with($b['update_url'],'https://'))fail(422,'https_update_url_required');db()->prepare('UPDATE app_update_policy SET enabled=?,force_update=?,latest_version=?,latest_build=?,minimum_version=?,minimum_build=?,update_url=?,notes=?,updated_at=UTC_TIMESTAMP() WHERE policy_id=1')->execute([(int)(bool)$b['enabled'],(int)(bool)$b['force_update'],substr($b['latest_version'],0,32),(int)$b['latest_build'],substr($b['minimum_version'],0,32),(int)$b['minimum_build'],$b['update_url'],substr($b['notes'],0,4000)]);audit('update_policy.update','singleton');out(['ok'=>true]); }
   if ($method==='GET' && $path===API_PREFIX.'/admin/audit') out(['events'=>db()->query('SELECT id,occurred_at,action,target,outcome,reason,request_id FROM admin_audit ORDER BY id DESC LIMIT 500')->fetchAll()]);
 }
 fail(404,'not_found');
} catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); error_log('Reloc API error: '.$e->getMessage()); fail(500,'internal_error'); }
