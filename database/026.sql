CREATE TABLE IF NOT EXISTS workspace_license_reminders (
 org BIGINT NOT NULL, expires DATE NOT NULL, days_remaining SMALLINT NOT NULL,
 PRIMARY KEY(org,expires,days_remaining), FOREIGN KEY(org) REFERENCES organizations(id)
);
