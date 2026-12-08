ALTER TABLE business_jobs ADD COLUMN assignees_can_issue TINYINT NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS business_quote_shares (
 quotation BIGINT PRIMARY KEY,
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 expires DATETIME NOT NULL,
 FOREIGN KEY(quotation) REFERENCES business_quotes(id)
);
