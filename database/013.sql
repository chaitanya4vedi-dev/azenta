CREATE TABLE IF NOT EXISTS accounting_ingress (
 org BIGINT NOT NULL, digest CHAR(64) NOT NULL, received DATETIME NOT NULL, row_count INT NOT NULL,
 PRIMARY KEY(org,digest), INDEX(received), FOREIGN KEY(org) REFERENCES organizations(id)
);
