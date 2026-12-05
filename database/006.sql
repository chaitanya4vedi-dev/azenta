ALTER TABLE alerts ADD COLUMN read_at DATETIME NULL;
CREATE INDEX alerts_inbox ON alerts(user_id,read_at,id);
