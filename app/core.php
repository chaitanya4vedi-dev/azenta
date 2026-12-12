<?php
declare(strict_types=1);
date_default_timezone_set('UTC');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; connect-src 'self' wss://*.pusher.com; script-src 'self'; style-src 'self'; img-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
session_name('azenta');
ini_set('session.use_strict_mode','1');
session_set_cookie_params(['lifetime'=>604800,'httponly'=>true,'secure'=>getenv('COOKIE_SECURE') !== '0','samesite'=>'Lax','path'=>'/']);
ini_set('session.gc_maxlifetime','604800');
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
final class InputError extends RuntimeException {}
function fail(string $message): never { throw new InputError($message); }
function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); }
function indiaZone(): DateTimeZone {
    static $zone;
    return $zone??=new DateTimeZone('Asia/Kolkata');
}
function indiaToday(string $format='Y-m-d'): string {
    return (new DateTimeImmutable('now',indiaZone()))->format($format);
}
function indiaTime(?string $utc,string $format='j M Y, g:i A'): string {
    if (!$utc) return '—';
    return (new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone(indiaZone())->format($format);
}
function indiaDate(?string $date): string {
    return $date?(new DateTimeImmutable($date,indiaZone()))->format('j M Y'):'—';
}
function localInputTime(string $value,string $zone): string {
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,new DateTimeZone($zone));
    if (!$date || $date->format('Y-m-d\TH:i')!==$value || (int)substr($value,0,4)<1000) fail('Enter a valid date and time.');
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function db(): PDO {
    static $conn;
    if (!$conn) {
        $config = is_file(dirname(__DIR__).'/config.php') ? require dirname(__DIR__).'/config.php' : [];
        $dsn = $config['dsn'] ?? getenv('DB_DSN');
        if (!$dsn) throw new RuntimeException('Database configuration missing');
        $conn = new PDO($dsn,$config['user'] ?? getenv('DB_USER'),$config['password'] ?? getenv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    }
    return $conn;
}
function query(string $sql,array $args=[]): PDOStatement { $s=db()->prepare($sql); $s->execute($args); return $s; }
function one(string $sql,array $args=[]): ?array { return query($sql,$args)->fetch() ?: null; }
function rows(string $sql,array $args=[]): array { return query($sql,$args)->fetchAll(); }
function field(string $key,int $limit=180,bool $optional=false): string {
    $v=$_POST[$key]??''; if (!is_string($v)) fail('Invalid field.');
    $v=trim($v);
    if ((!$optional && $v==='') || strlen($v)>$limit) fail('Check the '.str_replace('_',' ',$key).' field.');
    return $v;
}
function number(string $key,int $min=1): int {
    $v=filter_var($_POST[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>2147483647]]);
    if ($v===false) fail('Enter a valid number for '.$key.'.'); return $v;
}
function choice(string $key,array $allowed): string { $v=field($key); if (!in_array($v,$allowed,true)) fail('Invalid selection.'); return $v; }
function day(string $key): string { $v=field($key,10); $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v); if (!$d || $d->format('Y-m-d')!==$v || (int)substr($v,0,4)<1000) fail('Enter a valid date.'); return $v; }
function emailField(): string { $v=strtolower(field('email',254)); if (!filter_var($v,FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address.'); return $v; }
function passwordField(): string { $v=$_POST['password']??''; if (!is_string($v)||strlen($v)<12||strlen($v)>72) fail('Use a password of 12–72 bytes.'); return password_hash($v,PASSWORD_DEFAULT); }
const PLATFORM_ADMIN_EMAIL='chaitanya4vedi.dev@gmail.com';
function isPlatformAdmin(array $account): bool {
    return (bool)$account['platform'] && $account['email']===PLATFORM_ADMIN_EMAIL;
}
function me(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $account=one('SELECT u.*,o.name AS workspace,o.plan,o.expires,o.seats,o.owner_id,s.designation FROM users u JOIN organizations o ON o.id=u.org
        LEFT JOIN staff_onboarding s ON s.claimed_user=u.id WHERE u.id=? AND u.enabled=1 AND u.pass=?',[$_SESSION['uid'],$_SESSION['version']??'']);
    if ($account) $account['platform']=isPlatformAdmin($account);
    return $account;
}
function workspaceRole(array $account,?int $owner): string {
    if ((int)$account['id']===$owner) return 'Workspace owner';
    return ($account['designation']??'')==='Director'?'Director':$account['role'];
}
function signedIn(int $id): void { session_regenerate_id(true); $_SESSION=['uid'=>$id,'version'=>one('SELECT pass FROM users WHERE id=?',[$id])['pass'],'csrf'=>bin2hex(random_bytes(32))]; }
function jump(string $page='home',int $id=0,string $section=''): never {
    header('Location: /?p='.rawurlencode($page).($id?'&id='.$id:'').($section!==''?'#'.rawurlencode($section):''),true,303);
    exit;
}
function notice(string $text): void { $_SESSION['notice']=$text; }
function allow(bool $ok): void { if (!$ok) fail('You do not have access to this action.'); }
function txn(callable $fn): mixed { db()->beginTransaction(); try { $v=$fn(); db()->commit(); return $v; } catch(Throwable $e){ db()->rollBack(); throw $e; } }
const PAGE_SIZES=[10,25,50,100];
function pagination(int $total,string $key='page',int $default=25,?int $focusOffset=null): array {
    $sizeKey=$key==='page'?'size':$key.'_size';
    $requested=filter_var($_GET[$sizeKey]??null,FILTER_VALIDATE_INT);
    $size=in_array($requested,PAGE_SIZES,true)?$requested:$default;
    $pages=max(1,(int)ceil($total/$size));
    $fallback=$focusOffset===null?1:intdiv($focusOffset,$size)+1;
    $page=max(1,min($pages,filter_var($_GET[$key]??null,FILTER_VALIDATE_INT)?:$fallback));
    return ['page'=>$page,'pages'=>$pages,'size'=>$size,'total'=>$total,'offset'=>($page-1)*$size];
}
function pageItems(array $items,array $page): array {
    return array_slice($items,$page['offset'],$page['size']);
}
function queryPage(string $select,string $from,string $order,array $args,string $key='page',int $default=25): array {
    $page=pagination((int)one('SELECT COUNT(*) AS n'.$from,$args)['n'],$key,$default);
    $items=$page['total']?rows($select.$from.$order.' LIMIT '.$page['size'].' OFFSET '.$page['offset'],$args):[];
    return [$items,$page];
}
const ROLES=['Employee','Team lead','Manager','Senior manager','General manager','Admin'];
const STATES=['Planned','In progress','Blocked','Done'];
function people(array $u): array {
    $all=rows('SELECT u.id,u.name,u.role,u.manager,u.email,u.enabled,u.platform,s.designation,s.responsibilities
        FROM users u LEFT JOIN staff_onboarding s ON s.claimed_user=u.id WHERE u.org=? ORDER BY u.name',[$u['org']]);
    foreach ($all as &$person) {
        $person['platform']=isPlatformAdmin($person);
        $person['roleLabel']=workspaceRole($person,(int)$u['owner_id']);
    }
    unset($person);
    if ($u['role']==='Admin') return $all;
    $ids=[(int)$u['id']=>true];
    do { $size=count($ids); foreach ($all as $p) if (isset($ids[(int)$p['manager']])) $ids[(int)$p['id']]=true; } while(count($ids)>$size);
    return array_values(array_filter($all,fn($p)=>isset($ids[(int)$p['id']])));
}
function manages(array $u,int $id): bool { return in_array($id,array_map('intval',array_column(people($u),'id')),true); }
function taskAssignees(array $u): array {
    if (($u['designation']??null)==='Director' && $u['role']==='General manager' && ($u['staff_company']??null)!==null) {
        $reports=rows("SELECT id,name,role,enabled FROM users WHERE org=? AND enabled=1 AND staff_company=?
            AND (id=? OR role IN ('Employee','Team lead','Manager','Senior manager')) ORDER BY name,id",[$u['org'],$u['staff_company'],$u['id']]);
        return $reports;
    }
    return array_values(array_filter(people($u),fn($person)=>(bool)$person['enabled']));
}
function canAssignTask(array $u,int $owner): bool {
    return in_array($owner,array_map('intval',array_column(taskAssignees($u),'id')),true);
}
function visibleObjectiveScope(array $members): string {
    if (!$members) return '1=0';
    $ids=implode(',',array_map('intval',array_column($members,'id')));
    return "(o.owner IN ($ids) OR EXISTS(SELECT 1 FROM tasks assigned WHERE assigned.objective=o.id AND assigned.owner IN ($ids)))";
}
function goals(array $u): array {
    $scope=visibleObjectiveScope(people($u));
    return rows("SELECT o.*,u.name AS owner_name,COALESCE((SELECT amount FROM updates WHERE objective=o.id ORDER BY id DESC LIMIT 1),0) AS achieved,(SELECT COUNT(*) FROM tasks WHERE objective=o.id) AS task_count FROM objectives o JOIN users u ON u.id=o.owner WHERE o.org=? AND $scope ORDER BY o.due,o.id",[$u['org']]);
}
function goal(array $u,int $id): array { foreach(goals($u) as $g) if ((int)$g['id']===$id) return $g; fail('Objective unavailable.'); }
function folder(): string { $cfg=is_file(dirname(__DIR__).'/config.php') ? require dirname(__DIR__).'/config.php' : []; return $cfg['storage'] ?? (getenv('AZENTA_STORAGE') ?: '/var/lib/azenta'); }
function throttle(string $action): void {
    $key=hash('sha256',$action.'|'.($_SERVER['REMOTE_ADDR']??'unknown')); $now=time();
    query('INSERT INTO attempts(fingerprint,started,failures) VALUES(?,?,1) ON DUPLICATE KEY UPDATE failures=IF(started<?,1,failures+1), started=IF(started<?,VALUES(started),started)',[$key,$now,$now-900,$now-900]);
    if ((int)one('SELECT failures FROM attempts WHERE fingerprint=?',[$key])['failures']>30) fail('Too many attempts. Try again in 15 minutes.');
}

