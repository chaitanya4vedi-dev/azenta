ALTER TABLE invoice_files
 ADD COLUMN generated_snapshot CHAR(64) NULL,
 ADD UNIQUE KEY invoice_file_snapshot(job,generated_snapshot);
