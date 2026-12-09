ALTER TABLE business_jobs ADD COLUMN invoice_date DATE NULL,
 ADD INDEX company_invoice_date(org,company,kind,invoice_date,id);
UPDATE business_jobs
SET invoice_date=CASE
 WHEN JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.invoice_date')) REGEXP '^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$'
 THEN STR_TO_DATE(JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.invoice_date')),'%Y-%m-%d')
 WHEN JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.invoice_date')) REGEXP '^[1-9][0-9]{7}$'
 THEN STR_TO_DATE(JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.invoice_date')),'%Y%m%d')
 WHEN JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.invoice_date')) REGEXP '^[0-9]{1,2}-[A-Za-z]{3}-[0-9]{4}$'
 THEN STR_TO_DATE(JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.invoice_date')),'%e-%b-%Y')
 WHEN JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.invoice_date')) REGEXP '^[0-9]{1,2}-[A-Za-z]{3}-[0-9]{2}$'
 THEN STR_TO_DATE(JSON_UNQUOTE(JSON_EXTRACT(attributes,'$.invoice_date')),'%e-%b-%y')
 ELSE NULL END
WHERE kind='bill' AND source='tally' AND invoice_date IS NULL;
