<?php
declare(strict_types=1);

function companyProfiles(int $org): array {
    $profiles=rows('SELECT company,name FROM business_companies WHERE org=? ORDER BY company',[$org]);
    if ($profiles) return $profiles;
    $workspace=one('SELECT name FROM organizations WHERE id=?',[$org]);
    return $workspace?[['company'=>0,'name'=>$workspace['name']]]:[];
}

function permittedCompanyProfiles(array $u): array {
    $profiles=companyProfiles((int)$u['org']);
    if (($u['staff_company']??null)===null) return $profiles;
    return array_values(array_filter($profiles,fn($company)=>(int)$company['company']===(int)$u['staff_company']));
}

function businessCompany(int $org,int $company,bool $withLogo=false): array {
    $columns=$withLogo?'*':'company,name,address,tax_id,font,logo_mime,tally_key_hash,profile_email,profile_phone,website,registration,signatory,stamp_mime,tally_details,tally_received_at';
    $row=one("SELECT $columns FROM business_companies WHERE org=? AND company=?",[$org,$company]);
    if ($row) return $row;
    $workspace=$company===0?one('SELECT name FROM organizations WHERE id=?',[$org]):null;
    if (!$workspace) fail('This company is unavailable in your workspace.');
    return ['company'=>0,'name'=>$workspace['name'],'address'=>'','tax_id'=>'','font'=>'sans','logo'=>null,'logo_mime'=>null,'tally_key_hash'=>null,'profile_email'=>'','profile_phone'=>'','website'=>'','registration'=>'','signatory'=>'','stamp_mime'=>null];
}

function companyProfileReady(array $company): bool {
    return trim($company['name'])!=='' && trim($company['address'])!=='' &&
        ($company['profile_email']!=='' || $company['profile_phone']!=='');
}

function profileEmail(string $key): string {
    $email=field($key,254,true);
    if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) fail('Enter a valid business email address.');
    return $email;
}

function profilePhone(string $key): string {
    $phone=field($key,60,true);
    if ($phone!=='') {
        $digits=preg_replace('/[^0-9]/','',$phone);
        if (!preg_match('/^\+?[0-9() .-]+$/D',$phone) || strlen($digits)<5 || strlen($digits)>20) {
            fail('Enter a valid business phone number, including its country code where applicable.');
        }
    }
    return $phone;
}

function employeeProfile(array $u): ?array {
    return one('SELECT name,designation,employee_id,email,phone FROM employee_profiles WHERE user_id=?',[$u['id']]);
}

function saveEmployeeProfile(array $u): never {
    $quote=filter_var($_POST['quote_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($quote!==false) businessJob($u,$quote,'quote');
    $company=null;
    if (isset($_POST['quote_company'])) {
        allow(businessLead($u));
        $company=requestedCompany($u,$_POST['quote_company']);
    }
    $profile=[field('name',120),field('designation',120),field('employee_id',60,true),profileEmail('email'),profilePhone('phone')];
    query('INSERT INTO employee_profiles(user_id,name,designation,employee_id,email,phone) VALUES(?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE name=VALUES(name),designation=VALUES(designation),employee_id=VALUES(employee_id),email=VALUES(email),phone=VALUES(phone)',
        [$u['id'],...$profile]);
    notice('Employee profile saved.');
    if ($quote!==false) jump('quote',$quote);
    if ($company!==null) companyJump('quote_create',$company);
    jump('employee_profile');
}

function employeeProfilePage(array $u): void {
    $profile=employeeProfile($u)??[];
    $quote=max(0,(int)($_GET['quote']??0));
    if ($quote) businessJob($u,$quote,'quote');
    $company=null;
    if (isset($_GET['quote_company'])) {
        allow(businessLead($u));
        $company=requestedCompany($u,$_GET['quote_company']);
    }
    intro('Account','Employee profile','New quotations show your name and designation. Customers can also see any employee ID or work contact details you add here.');
    panel('Quotation contact details');
    form('employee_profile',$quote?['quote_id'=>$quote]:($company!==null?['quote_company'=>$company]:[]));
    input('Full name','name','text',true,$profile['name']??$u['name']);
    input('Designation','designation','text',true,$profile['designation']??'');
    input('Employee ID','employee_id','text',false,$profile['employee_id']??'');
    input('Public work email','email','email',false,$profile['email']??'');
    input('Public work phone','phone','tel',false,$profile['phone']??'');
    endform('Save employee profile');
    echo '</section>';
    if ($quote) echo '<p><a href="/?p=quote&amp;id='.$quote.'">Back to pricing request</a></p>';
    if ($company!==null) echo '<p><a href="/?p=quote_create&amp;company='.$company.'">Back to quotation composer</a></p>';
}

function requestedCompany(array $u,mixed $value=0): int {
    $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]);
    if ($id===false) fail('Choose a company.');
    if (($u['staff_company']??null)!==null) {
        $assigned=(int)$u['staff_company'];
        allow($id===0 || $id===$assigned);
        $id=$assigned;
    }
    return (int)businessCompany((int)$u['org'],$id)['company'];
}

function activeBusinessCompany(array $u): int {
    if (array_key_exists('company',$_GET)) return requestedCompany($u,$_GET['company']);
    if (isset($u['staff_company'])) return (int)$u['staff_company'];
    if (isset($u['business_company'])) return requestedCompany($u,$u['business_company']);
    $catalogCompanies=rows('SELECT DISTINCT company FROM business_catalog WHERE org=? ORDER BY company LIMIT 2',[$u['org']]);
    return count($catalogCompanies)===1?(int)$catalogCompanies[0]['company']:0;
}

function switchBusinessCompany(array $u): never {
    $page=choice('page',['business','bills','quotes','quote_create','business_search','catalog','imports','companies']);
    if ($page==='quote_create') allow(businessLead($u));
    if (in_array($page,['imports','companies'],true)) allow($u['role']==='Admin');
    if ($page==='catalog') allow(businessCanBrowseCatalog($u));
    $company=requestedCompany($u,number('selected_company',0));
    query('UPDATE users SET business_company=? WHERE id=? AND org=? AND staff_company IS NULL',[$company,$u['id'],$u['org']]);
    companyJump($page,$company);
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
        notice('Company added. Complete its profile to issue quotations.');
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
