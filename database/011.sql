ALTER TABLE alerts ADD COLUMN category VARCHAR(20) NOT NULL DEFAULT 'work', ADD COLUMN detail VARCHAR(200) NOT NULL DEFAULT '', ADD INDEX alert_category(user_id,category,id);
UPDATE alerts SET category=CASE WHEN kind='New chat message' THEN 'chat' WHEN kind='Meeting scheduled' THEN 'meetings' ELSE 'work' END;
DROP TRIGGER IF EXISTS alert_chat;
CREATE TRIGGER alert_chat AFTER INSERT ON messages FOR EACH ROW
 INSERT INTO alerts(user_id,kind,category,detail,destination,created)
 SELECT u.id,'New chat message','chat',CONCAT(a.name,IF(NEW.recipient IS NULL,' · Workspace chat',' · Direct message')),IF(NEW.recipient IS NULL,'/?p=chat',CONCAT('/?p=chat&id=',NEW.author)),UTC_TIMESTAMP()
 FROM users u JOIN users a ON a.id=NEW.author WHERE u.org=NEW.org AND u.enabled=1 AND u.id<>NEW.author AND (NEW.recipient IS NULL OR NEW.recipient=u.id);
DROP TRIGGER IF EXISTS alert_meeting;
CREATE TRIGGER alert_meeting AFTER INSERT ON meetings FOR EACH ROW
 INSERT INTO alerts(user_id,kind,category,destination,created) SELECT id,'Meeting scheduled','meetings','/?p=meetings',UTC_TIMESTAMP()
 FROM users WHERE org=NEW.org AND enabled=1 AND id<>NEW.host;
