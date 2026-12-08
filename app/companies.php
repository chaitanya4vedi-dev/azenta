<?php
declare(strict_types=1);

function companyProfiles(int $org): array {
    $profiles=rows('SELECT company,name FROM business_companies WHERE org=? ORDER BY company',[$org]);
    if ($profiles) return $profiles;
    $workspace=one('SELECT name FROM organizations WHERE id=?',[$org]);
    return $workspace?[['company'=>0,'name'=>$workspace['name']]]:[];
}

function businessCompany(int $org,int $company,bool $withLogo=false): array {
    $columns=$withLogo?'*':'company,name,address,tax_id,font,logo_mime,tally_key_hash';
    $row=one("SELECT $columns FROM business_companies WHERE org=? AND company=?",[$org,$company]);
    if ($row) return $row;
    $workspace=$company===0?one('SELECT name FROM organizations WHERE id=?',[$org]):null;
    if (!$workspace) fail('This company is unavailable in your workspace.');
    return ['company'=>0,'name'=>$workspace['name'],'address'=>'','tax_id'=>'','font'=>'sans','logo'=>null,'logo_mime'=>null,'tally_key_hash'=>null];
}

function requestedCompany(array $u,mixed $value=0): int {
    $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]);
    if ($id===false) fail('Choose a company.');
    return (int)businessCompany((int)$u['org'],$id)['company'];
}

function companyJump(string $page,int $company,int $id=0): never {
    header('Location: /?'.http_build_query(['p'=>$page,'company'=>$company]+($id?['id'=>$id]:[])),true,303);
    exit;
}

function manageCompany(array $u,string $op,int $company): never {
    allow($u['role']==='Admin');
    $org=(int)$u['org'];
    if ($op==='business_company_create') {
        $name=field('company_name');
        $company=txn(function() use($org,$name) {
            one('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$org]);
            $primary=businessCompany($org,0);
            query("INSERT INTO business_companies(org,company,name,address) VALUES(?,0,?,'') ON DUPLICATE KEY UPDATE company=0",[$org,$primary['name']]);
            if (one('SELECT company FROM business_companies WHERE org=? AND name=?',[$org,$name])) fail('That company already exists.');
            $id=1+(int)one('SELECT MAX(company) AS latest FROM business_companies WHERE org=?',[$org])['latest'];
            query("INSERT INTO business_companies(org,company,name,address) VALUES(?,?,?,'')",[$org,$id,$name]);
            advanceBusinessWorkspace($org);
            return $id;
        });
        notice('Company added. Add its quotation branding or import its accounting data.');
        companyJump('companies',$company);
    }
    if ($op==='business_tally_key') {
        $key=bin2hex(random_bytes(32));
        $primary=businessCompany($org,$company);
        query("INSERT INTO business_companies(org,company,name,address,tally_key_hash) VALUES(?,?,?,'',?) ON DUPLICATE KEY UPDATE tally_key_hash=VALUES(tally_key_hash)",[$org,$company,$primary['name'],hash('sha256',$key)]);
        $_SESSION['tally_setup']=['company'=>$company,'key'=>$key];
        notice('Tally connection key created. Save the workstation configuration now.');
        companyJump('companies',$company);
    }
    if ($op==='business_tally_revoke') {
        query('UPDATE business_companies SET tally_key_hash=NULL WHERE org=? AND company=?',[$org,$company]);
        unset($_SESSION['tally_setup']);
        notice('Tally connection key revoked.');
        companyJump('companies',$company);
    }
    fail('Unknown company action.');
}

function accountingConnections(array $config,int $org,int $company): array {
    return $config['accounting_companies'][$org][$company]??($company===0?($config['accounting'][$org]??[]):[]);
}
