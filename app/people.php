<?php
declare(strict_types=1);
function changeMember(array $u): never {
    allow($u['role']==='Admin');
    txn(function()use($u){
        $license=one('SELECT * FROM organizations WHERE id=? FOR UPDATE',[$u['org']]);
        $person=one('SELECT * FROM users WHERE org=? AND id=? FOR UPDATE',[$u['org'],number('person')]);
        allow($person && (int)$person['id']!==(int)$u['id'] && !$person['platform']);
        $boss=number('manager'); $role=choice('role',ROLES); $active=number('enabled',0); allow($active<=1);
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
    if ($u['role']!=='Admin' || (int)$u['id']===(int)$p['id'] || $p['platform']) return;
    drawer('Manage member'); form('member',['person'=>$p['id']]);
    selectBox('Role','role',choices(ROLES),$p['role']); selectBox('Reports to','manager',ownerOptions($u),$p['manager']);
    selectBox('Access','enabled',[1=>'Active',0=>'Disabled'],$p['enabled']); endform('Save access'); echo '</details>';
}

