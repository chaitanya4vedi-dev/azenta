ALTER TABLE users
 ADD COLUMN staff_company INT NULL,
 ADD COLUMN company_review TINYINT NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS staff_onboarding (
 id BIGINT PRIMARY KEY AUTO_INCREMENT,
 org BIGINT NOT NULL,
 company INT NOT NULL,
 name VARCHAR(120) NOT NULL,
 role VARCHAR(20) NOT NULL,
 designation VARCHAR(120) NOT NULL,
 responsibilities VARCHAR(250) NOT NULL DEFAULT '',
 manager BIGINT NOT NULL,
 pending_manager BIGINT NULL,
 token_hash CHAR(64) NULL UNIQUE,
 expires DATETIME NULL,
 claimed_user BIGINT NULL UNIQUE,
 UNIQUE(org,company,name),
 FOREIGN KEY(org) REFERENCES organizations(id),
 FOREIGN KEY(manager) REFERENCES users(id),
 FOREIGN KEY(pending_manager) REFERENCES staff_onboarding(id),
 FOREIGN KEY(claimed_user) REFERENCES users(id)
);
