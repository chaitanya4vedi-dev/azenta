ALTER TABLE organizations ADD COLUMN owner_id BIGINT NULL;
UPDATE organizations o SET owner_id=(SELECT u.id FROM users u WHERE u.org=o.id AND u.role='Admin' AND u.enabled=1 ORDER BY (u.manager IS NULL) DESC,u.id LIMIT 1) WHERE o.owner_id IS NULL;
UPDATE users SET platform=0 WHERE platform<>0 AND BINARY email<>'chaitanya4vedi.dev@gmail.com';
