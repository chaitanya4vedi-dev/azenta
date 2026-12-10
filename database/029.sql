ALTER TABLE business_jobs ADD COLUMN selected_offer BIGINT NULL;
ALTER TABLE business_events ADD COLUMN metadata JSON NULL;
ALTER TABLE business_quotes ADD COLUMN issue_request CHAR(32) NULL,
 ADD UNIQUE KEY quotation_issue_request(author,issue_request);
