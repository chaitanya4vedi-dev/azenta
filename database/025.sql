CREATE TABLE IF NOT EXISTS business_contact_activity (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, job BIGINT NOT NULL, contact BIGINT NULL,
 author BIGINT NOT NULL, channel VARCHAR(12) NOT NULL, outcome VARCHAR(30) NULL, contact_name VARCHAR(180) NULL,
 notes TEXT NOT NULL, request_id CHAR(32) NOT NULL, happened DATETIME NOT NULL,
 FOREIGN KEY(job) REFERENCES business_jobs(id), FOREIGN KEY(contact) REFERENCES business_catalog(id),
 FOREIGN KEY(author) REFERENCES users(id), UNIQUE(author,request_id), INDEX(job,id)
);
