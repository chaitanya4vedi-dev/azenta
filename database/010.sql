CREATE TABLE IF NOT EXISTS business_catalog (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, org BIGINT NOT NULL, kind VARCHAR(12) NOT NULL,
 source VARCHAR(12) NOT NULL, external_id VARCHAR(160) NOT NULL,
 name VARCHAR(180) NOT NULL, phone VARCHAR(60) NOT NULL DEFAULT '', email VARCHAR(254) NOT NULL DEFAULT '',
 details TEXT NOT NULL, attributes JSON NOT NULL, updated DATETIME NOT NULL,
 FOREIGN KEY(org) REFERENCES organizations(id), UNIQUE(org,kind,source,external_id), INDEX(org,kind,name)
);
CREATE TABLE IF NOT EXISTS business_jobs (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, org BIGINT NOT NULL, kind VARCHAR(12) NOT NULL,
 source VARCHAR(12) NOT NULL, external_id VARCHAR(160) NOT NULL, title VARCHAR(180) NOT NULL,
 party BIGINT NULL, product BIGINT NULL, currency CHAR(3) NOT NULL, amount BIGINT UNSIGNED NOT NULL DEFAULT 0,
 balance BIGINT UNSIGNED NOT NULL DEFAULT 0, due DATE NULL, promised DATETIME NULL,
 state VARCHAR(20) NOT NULL DEFAULT 'Open', details TEXT NOT NULL, attributes JSON NOT NULL, created DATETIME NOT NULL,
 FOREIGN KEY(org) REFERENCES organizations(id), FOREIGN KEY(party) REFERENCES business_catalog(id),
 FOREIGN KEY(product) REFERENCES business_catalog(id), UNIQUE(org,kind,source,external_id), INDEX(org,kind,state,due)
);
CREATE TABLE IF NOT EXISTS business_assignees (
 job BIGINT NOT NULL, member BIGINT NOT NULL, PRIMARY KEY(job,member), INDEX(member,job),
 FOREIGN KEY(job) REFERENCES business_jobs(id), FOREIGN KEY(member) REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS business_events (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, job BIGINT NOT NULL, author BIGINT NULL, event VARCHAR(30) NOT NULL,
 details TEXT NOT NULL, happened DATETIME NOT NULL, promised DATETIME NULL,
 FOREIGN KEY(job) REFERENCES business_jobs(id), FOREIGN KEY(author) REFERENCES users(id), INDEX(job,id)
);
CREATE TABLE IF NOT EXISTS business_offers (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, job BIGINT NOT NULL, vendor BIGINT NOT NULL, author BIGINT NOT NULL,
 unit_amount BIGINT UNSIGNED NOT NULL, specs VARCHAR(500) NOT NULL, spec_hash CHAR(64) NOT NULL,
 valid_until DATE NOT NULL, lead_time VARCHAR(180) NOT NULL, note TEXT NOT NULL, created DATETIME NOT NULL,
 FOREIGN KEY(job) REFERENCES business_jobs(id), FOREIGN KEY(vendor) REFERENCES business_catalog(id),
 FOREIGN KEY(author) REFERENCES users(id), INDEX(job,vendor,spec_hash,valid_until)
);
CREATE TABLE IF NOT EXISTS business_brand (
 org BIGINT PRIMARY KEY, company VARCHAR(180) NOT NULL, address TEXT NOT NULL, tax_id VARCHAR(80) NOT NULL,
 font VARCHAR(20) NOT NULL, logo MEDIUMBLOB NULL, logo_mime VARCHAR(20) NULL,
 FOREIGN KEY(org) REFERENCES organizations(id)
);
CREATE TABLE IF NOT EXISTS business_quotes (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, job BIGINT NOT NULL, author BIGINT NOT NULL,
 snapshot JSON NOT NULL, logo MEDIUMBLOB NULL, logo_mime VARCHAR(20) NULL, created DATETIME NOT NULL,
 FOREIGN KEY(job) REFERENCES business_jobs(id), FOREIGN KEY(author) REFERENCES users(id), INDEX(job,id)
);
CREATE TABLE IF NOT EXISTS business_imports (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, org BIGINT NOT NULL, author BIGINT NULL, source VARCHAR(12) NOT NULL,
 row_count INT NOT NULL, created DATETIME NOT NULL, FOREIGN KEY(org) REFERENCES organizations(id),
 FOREIGN KEY(author) REFERENCES users(id), INDEX(org,id)
);
CREATE TABLE IF NOT EXISTS business_reminders (
 job BIGINT NOT NULL, reminder VARCHAR(20) NOT NULL, target DATETIME NOT NULL,
 PRIMARY KEY(job,reminder,target), FOREIGN KEY(job) REFERENCES business_jobs(id)
);
CREATE TABLE IF NOT EXISTS privacy_acknowledgements (
 user_id BIGINT NOT NULL, version VARCHAR(20) NOT NULL, acknowledgement DATETIME NOT NULL,
 PRIMARY KEY(user_id,version), FOREIGN KEY(user_id) REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS privacy_cases (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, requester BIGINT NOT NULL, category VARCHAR(30) NOT NULL,
 subject VARCHAR(180) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'Received', created DATETIME NOT NULL,
 FOREIGN KEY(requester) REFERENCES users(id), INDEX(requester,id), INDEX(status,id)
);
CREATE TABLE IF NOT EXISTS privacy_replies (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, case_id BIGINT NOT NULL, author BIGINT NOT NULL, body TEXT NOT NULL,
 created DATETIME NOT NULL, FOREIGN KEY(case_id) REFERENCES privacy_cases(id), FOREIGN KEY(author) REFERENCES users(id), INDEX(case_id,id)
);
CREATE TABLE IF NOT EXISTS notification_preferences (
 user_id BIGINT NOT NULL, category VARCHAR(20) NOT NULL, device_enabled TINYINT NOT NULL,
 PRIMARY KEY(user_id,category), FOREIGN KEY(user_id) REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS operational_incidents (
 fingerprint CHAR(64) PRIMARY KEY, component VARCHAR(80) NOT NULL, first_seen DATETIME NOT NULL,
 last_seen DATETIME NOT NULL, occurrences INT NOT NULL DEFAULT 1, last_notified DATETIME NULL, resolved DATETIME NULL
);
CREATE TABLE IF NOT EXISTS android_release_announcements (
 version INT PRIMARY KEY, published DATETIME NOT NULL
);
