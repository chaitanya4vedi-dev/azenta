<?php
declare(strict_types=1);

function memberRoles(array $u): array {
    return (int)$u['id']===(int)$u['owner_id']?ROLES:array_values(array_diff(ROLES,['Admin']));
}

function canEditMember(array $u,array $person): bool {
    $id=(int)$person['id'];
    return $u['role']==='Admin' && $id!==(int)$u['id'] && $id!==(int)$u['owner_id']
        && !isPlatformAdmin($person) && in_array($person['role'],memberRoles($u),true);
}

function inviteMember(array $u): never {
    allow($u['role']==='Admin');
    $email=emailField(); $manager=number('manager'); $token=bin2hex(random_bytes(24));
    txn(function() use($u,$email,$manager,$token) {
        $workspace=one('SELECT owner_id,expires FROM organizations WHERE id=? FOR UPDATE',[$u['org']]);
        $actor=one('SELECT role,enabled FROM users WHERE id=?',[$u['id']]);
        allow($actor['enabled'] && $actor['role']==='Admin' && businessWritable($workspace));
        $role=choice('role',memberRoles($workspace+['id'=>$u['id']]));
        $m=one('SELECT role FROM users WHERE id=? AND org=? AND enabled=1',[$manager,$u['org']]);
        if (!$m || ($m['role']!=='Admin' && array_search($m['role'],ROLES)<=array_search($role,ROLES))) fail('Choose an active reporting manager with a higher role.');
        if (one('SELECT id FROM users WHERE email=?',[$email])) fail('This email already has an Azenta account.');
        query('DELETE FROM invites WHERE org=? AND email=?',[$u['org'],$email]);
        query('INSERT INTO invites(token,org,manager,role,email,expires) VALUES(?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 7 DAY)',[hash('sha256',$token),$u['org'],$manager,$role,$email]);
    });
    $_SESSION['invitation']=['email'=>$email,'token'=>$token];
    jump('team');
}

function changeMember(array $u): never {
    allow($u['role']==='Admin');
    txn(function()use($u){
        $license=one('SELECT * FROM organizations WHERE id=? FOR UPDATE',[$u['org']]);
        $person=one('SELECT * FROM users WHERE org=? AND id=? FOR UPDATE',[$u['org'],number('person')]);
        $actor=one('SELECT role,enabled FROM users WHERE id=?',[$u['id']]);
        $access=['id'=>$u['id'],'role'=>$actor['role'],'owner_id'=>$license['owner_id']];
        allow($person && $actor['enabled'] && businessWritable($license) && canEditMember($access,$person));
        $boss=number('manager'); $role=choice('role',memberRoles($access)); $active=number('enabled',0); allow($active<=1);
        $directory=rows('SELECT id,manager,enabled,role FROM users WHERE org=?',[$u['org']]); $byId=array_column($directory,null,'id');
        $manager=$byId[$boss]??null;
        if (!$manager || !$manager['enabled'] || ($manager['role']!=='Admin' && array_search($manager['role'],ROLES)<=array_search($role,ROLES))) fail('Choose an active manager with a higher role.');
        $seen=[(int)$person['id']=>true];
        for ($at=$boss;$at;$at=(int)$byId[$at]['manager']) { if(isset($seen[$at])) fail('This reporting line would create a cycle.'); $seen[$at]=true; }
        foreach($directory as $child) if ((int)$child['manager']===(int)$person['id'] && $child['enabled'] && (!$active || ($role!=='Admin' && array_search($role,ROLES)<=array_search($child['role'],ROLES)))) fail('Reassign direct reports before making this change.');
        if ($active && !$person['enabled'] && (int)one('SELECT COUNT(*) n FROM users WHERE org=? AND enabled=1',[$u['org']])['n'] >= (int)$license['seats']) fail('The seat limit has been reached.');
        if (!$active && (one("SELECT id FROM tasks WHERE owner=? AND status<>'Done' LIMIT 1",[$person['id']]) || one('SELECT id FROM objectives WHERE owner=? LIMIT 1',[$person['id']]))) fail('Transfer owned objectives and open tasks before deactivating this member.');
        query('UPDATE users SET role=?,manager=?,enabled=? WHERE id=?',[$role,$boss,$active,$person['id']]);
        query('DELETE FROM invites WHERE manager=?',[$person['id']]);
        if (!$active) query('DELETE FROM devices WHERE user_id=?',[$person['id']]);
    });
    notice('Member access updated.'); jump('team');
}
function editMember(array $u,array $p): void {
    if (!businessWritable($u) || !canEditMember($u,$p)) return;
    drawer('Manage member'); form('member',['person'=>$p['id']]);
    selectBox('Role','role',choices(memberRoles($u)),$p['role']); selectBox('Reports to','manager',ownerOptions($u),$p['manager']);
    selectBox('Access','enabled',[1=>'Active',0=>'Disabled'],$p['enabled']); endform('Save access'); echo '</details>';
}

