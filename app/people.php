<?php
declare(strict_types=1);

function memberRoles(array $u): array {
    return (int)$u['id']===(int)$u['owner_id']?ROLES:array_values(array_diff(ROLES,['Admin']));
}

function staffInvitation(array $administrator,int $company,string $name,string $role,string $designation,
    string $responsibilities,int $manager,?int $pendingManager=null): string {
    $org=(int)$administrator['org'];
    $token=bin2hex(random_bytes(24));
    txn(function() use($administrator,$org,$company,$name,$role,$designation,$responsibilities,$manager,$pendingManager,$token) {
        $workspace=one('SELECT owner_id,expires FROM organizations WHERE id=? FOR UPDATE',[$org]);
        $actor=one("SELECT id FROM users WHERE id=? AND org=? AND role='Admin' AND enabled=1",[$administrator['id'],$org]);
        allow($actor && $workspace && businessWritable($workspace) && in_array($role,memberRoles($workspace+$actor),true));
        requestedCompany($administrator,$company);
        $managerAccount=one('SELECT role FROM users WHERE id=? AND org=? AND enabled=1',[$manager,$org]);
        if (!staffReportsTo($managerAccount,$role)) fail('Choose an active reporting manager with a higher role.');
        $previous=one('SELECT id,claimed_user FROM staff_onboarding WHERE org=? AND company=? AND name=?',[$org,$company,$name]);
        if ($previous && $previous['claimed_user']) fail('This staff invitation has already been claimed.');
        if ($pendingManager!==null) {
            $supervisor=one('SELECT id,role FROM staff_onboarding WHERE id=? AND org=? AND company=?',[$pendingManager,$org,$company]);
            if (!staffReportsTo($supervisor,$role) || (int)$supervisor['id']===(int)($previous['id']??0)) fail('Choose a higher-role staff member as reporting manager.');
        }
        $params=[$org,$company,$name,$role,$designation,$responsibilities,$manager,$pendingManager,hash('sha256',$token)];
        query('INSERT INTO staff_onboarding(org,company,name,role,designation,responsibilities,manager,pending_manager,token_hash,expires)
            VALUES(?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 7 DAY) ON DUPLICATE KEY UPDATE
            role=VALUES(role),designation=VALUES(designation),responsibilities=VALUES(responsibilities),manager=VALUES(manager),
            pending_manager=VALUES(pending_manager),token_hash=VALUES(token_hash),expires=VALUES(expires)',$params);
    });
    return $token;
}

function staffReportsTo(?array $manager,string $role): bool {
    return $manager!==null && array_search($manager['role'],ROLES,true)>array_search($role,ROLES,true);
}

function staffClaimManager(array $invitation): int {
    $supervisor=$invitation['pending_manager']?one('SELECT u.id,u.role FROM staff_onboarding s JOIN users u ON u.id=s.claimed_user
        WHERE s.id=? AND s.org=? AND u.enabled=1',[$invitation['pending_manager'],$invitation['org']]):null;
    if (staffReportsTo($supervisor,$invitation['role'])) return (int)$supervisor['id'];
    $fallback=one('SELECT id,role FROM users WHERE id=? AND org=? AND enabled=1',[$invitation['manager'],$invitation['org']]);
    if (!staffReportsTo($fallback,$invitation['role'])) fail('Ask your administrator to reissue the invitation with an active manager.');
    return (int)$fallback['id'];
}

function completeStaffClaim(array $invite,int $id,string $email): void {
    query('UPDATE staff_onboarding SET token_hash=NULL,claimed_user=? WHERE id=?',[$id,$invite['id']]);
    query('INSERT INTO employee_profiles(user_id,name,designation,email) VALUES(?,?,?,?)',[$id,$invite['name'],$invite['designation'],$email]);
    foreach (rows('SELECT s.manager,s.claimed_user,u.role FROM staff_onboarding s JOIN users u ON u.id=s.claimed_user
        WHERE s.pending_manager=? AND s.org=? AND u.enabled=1',[$invite['id'],$invite['org']]) as $report) {
        if (staffReportsTo($invite,$report['role'])) query('UPDATE users SET manager=? WHERE id=? AND manager=?',[$id,$report['claimed_user'],$report['manager']]);
    }
}

function inviteStaff(array $u): never {
    allow($u['role']==='Admin');
    $company=requestedCompany($u,$_POST['company_id']??0);
    $reissue=number('reissue',0);
    if ($reissue) {
        $staff=one('SELECT * FROM staff_onboarding WHERE id=? AND org=? AND company=? AND claimed_user IS NULL',[$reissue,$u['org'],$company]);
        allow((bool)$staff);
        $name=$staff['name'];
        $token=staffInvitation($u,$company,$name,$staff['role'],$staff['designation'],$staff['responsibilities'],
            (int)$staff['manager'],$staff['pending_manager']?(int)$staff['pending_manager']:null);
    } else {
        $name=field('name',120);
        $role=choice('role',array_values(array_diff(memberRoles($u),['Admin'])));
        $token=staffInvitation($u,$company,$name,$role,field('designation',120),field('responsibilities',250,true),number('manager'));
    }
    $_SESSION['invitation']=['name'=>$name,'token'=>$token];
    jump('team');
}

function staffOnboardingPanel(array $u): void {
    [$staff,$page]=queryPage('SELECT s.*,m.name AS fallback_name,p.name AS manager_name,c.name AS company_name',
        ' FROM staff_onboarding s JOIN users m ON m.id=s.manager LEFT JOIN staff_onboarding p ON p.id=s.pending_manager
        LEFT JOIN business_companies c ON c.org=s.org AND c.company=s.company WHERE s.org=?',' ORDER BY s.name,s.id',[$u['org']],'invites_page');
    if (!$staff) return;
    echo '<section class="panel staff-signup" id="staff-signup"><h2>Staff signup</h2>';
    echo '<p>Send a private signup link to each person. They can enter their own email and set their own password.</p>';
    foreach ($staff as $person) {
        $joined=(bool)$person['claimed_user'];
        $valid=!$joined && $person['expires']>gmdate('Y-m-d H:i:s');
        $status=$joined?'Joined':($valid?'Invitation pending':'Invitation expired');
        echo '<article class="staff-signup-row"><div><strong>'.h($person['name']).'</strong><small>'.h($person['designation']).'</small>';
        echo '<small>'.h(($person['company_name']??$u['workspace']).' · Reports to '.($person['manager_name']??$person['fallback_name'])).'</small>';
        echo '<span class="tag">'.h($status).'</span>';
        if ($valid) echo '<small>Signup link expires '.h(indiaTime($person['expires'])).' IST</small>';
        echo '</div>';
        if (!$joined) {
            form('staff_invite',['reissue'=>$person['id'],'company_id'=>$person['company']]);
            endform($valid?'Replace signup link':'Renew signup link');
        }
        echo '</article>';
    }
    webPagination($page,'invites_page','Staff signup',anchor:'#staff-signup'); echo '</section>';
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

