<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/app/core.php';
if (is_file(dirname(__DIR__).'/vendor/autoload.php')) {
    foreach (['dom','gd','iconv'] as $extension) {
        if (!extension_loaded($extension)) throw new RuntimeException('Quotation PDFs require PHP '.$extension.' before this release can activate.');
    }
}
if ((int)query("SELECT GET_LOCK('azenta_schema',30)")->fetchColumn()!==1) throw new RuntimeException('Another migration is running.');
try {
    query('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(100) PRIMARY KEY, checksum CHAR(64) NOT NULL)');
    foreach(glob(dirname(__DIR__).'/database/*.sql') as $file) {
        $name=basename($file); $hash=hash_file('sha256',$file);
        $done=one('SELECT checksum FROM migrations WHERE name=?',[$name]);
        if ($done) { if (!hash_equals($done['checksum'],$hash)) throw new RuntimeException("Changed applied migration $name"); continue; }
        $sql=file_get_contents($file);
        foreach(preg_split('/;\s*(?:\r?\n|$)/',$sql) as $statement) {
            if (trim($statement)==='') continue;
            db()->exec($statement);
        }
        query('INSERT INTO migrations(name,checksum) VALUES(?,?)',[$name,$hash]); echo "Applied $name\n";
        if ($name==='020.sql') {
            $active=one('SELECT id FROM users WHERE BINARY email=? AND enabled=1 AND platform=1',[PLATFORM_ADMIN_EMAIL]);
            echo $active?"Designated platform super admin is active.\n":"Designated platform super admin is pending activation.\n";
        }
    }
} finally { query("SELECT RELEASE_LOCK('azenta_schema')"); }

