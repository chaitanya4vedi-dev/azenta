CREATE TABLE IF NOT EXISTS business_companies (
 org BIGINT NOT NULL, company INT UNSIGNED NOT NULL, name VARCHAR(180) NOT NULL,
 address TEXT NOT NULL, tax_id VARCHAR(80) NOT NULL DEFAULT '', font VARCHAR(20) NOT NULL DEFAULT 'sans',
 logo MEDIUMBLOB NULL, logo_mime VARCHAR(20) NULL, tally_key_hash CHAR(64) NULL,
 PRIMARY KEY(org,company), UNIQUE(org,name), FOREIGN KEY(org) REFERENCES organizations(id)
);
INSERT INTO business_companies(org,company,name,address,tax_id,font,logo,logo_mime)
 SELECT o.id,0,COALESCE(b.company,o.name),COALESCE(b.address,''),COALESCE(b.tax_id,''),COALESCE(b.font,'sans'),b.logo,b.logo_mime
 FROM organizations o LEFT JOIN business_brand b ON b.org=o.id;
ALTER TABLE business_catalog ADD COLUMN company INT UNSIGNED NOT NULL DEFAULT 0, DROP INDEX org, ADD UNIQUE KEY company_catalog_reference(org,company,kind,source,external_id), ADD INDEX company_catalog_list(org,company,kind,name);
ALTER TABLE business_jobs ADD COLUMN company INT UNSIGNED NOT NULL DEFAULT 0, DROP INDEX org, ADD UNIQUE KEY company_job_reference(org,company,kind,source,external_id), ADD INDEX company_job_list(org,company,kind,state,due);
ALTER TABLE business_imports ADD COLUMN company INT UNSIGNED NOT NULL DEFAULT 0, ADD INDEX company_import_history(org,company,id);
ALTER TABLE accounting_ingress ADD COLUMN company INT UNSIGNED NOT NULL DEFAULT 0, DROP PRIMARY KEY, ADD PRIMARY KEY(org,company,digest);
