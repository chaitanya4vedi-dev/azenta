ALTER TABLE meetings ADD COLUMN duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60;
DROP TRIGGER IF EXISTS alert_meeting;
CREATE TRIGGER alert_meeting AFTER INSERT ON meetings FOR EACH ROW
 INSERT INTO alerts(user_id,kind,category,destination,detail,created)
 SELECT id,'Meeting scheduled','meetings',CONCAT('/?p=meetings&id=',NEW.id,'#meeting-',NEW.id),
 CONCAT(LEFT(NEW.title,155),' · ',DATE_FORMAT(DATE_ADD(NEW.starts,INTERVAL 330 MINUTE),'%e %b %Y, %l:%i %p'),' IST'),UTC_TIMESTAMP()
 FROM users WHERE org=NEW.org AND enabled=1 AND id<>NEW.host;
