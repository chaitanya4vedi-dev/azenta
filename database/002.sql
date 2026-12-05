CREATE TABLE IF NOT EXISTS alerts (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, user_id BIGINT NOT NULL, kind VARCHAR(32) NOT NULL,
 destination VARCHAR(120) NOT NULL, created DATETIME NOT NULL,
 FOREIGN KEY(user_id) REFERENCES users(id), INDEX(user_id,id)
);
CREATE TABLE IF NOT EXISTS devices (
 token_hash CHAR(64) PRIMARY KEY, device_token VARCHAR(2048) NOT NULL, user_id BIGINT NOT NULL,
 delivered BIGINT NOT NULL DEFAULT 0, FOREIGN KEY(user_id) REFERENCES users(id), INDEX(user_id)
);
CREATE TRIGGER IF NOT EXISTS alert_chat AFTER INSERT ON messages FOR EACH ROW
 INSERT INTO alerts(user_id,kind,destination,created)
 SELECT id,'New chat message',IF(NEW.recipient IS NULL,'/?p=chat',CONCAT('/?p=chat&id=',NEW.author)),UTC_TIMESTAMP()
 FROM users WHERE org=NEW.org AND enabled=1 AND id<>NEW.author AND (NEW.recipient IS NULL OR NEW.recipient=id);
CREATE TRIGGER IF NOT EXISTS alert_task AFTER INSERT ON tasks FOR EACH ROW
 INSERT INTO alerts(user_id,kind,destination,created) VALUES(NEW.owner,'Task assigned',CONCAT('/?p=objective&id=',NEW.objective),UTC_TIMESTAMP());
CREATE TRIGGER IF NOT EXISTS alert_goal AFTER INSERT ON objectives FOR EACH ROW
 INSERT INTO alerts(user_id,kind,destination,created) VALUES(NEW.owner,'Objective assigned',CONCAT('/?p=objective&id=',NEW.id),UTC_TIMESTAMP());
CREATE TRIGGER IF NOT EXISTS alert_meeting AFTER INSERT ON meetings FOR EACH ROW
 INSERT INTO alerts(user_id,kind,destination,created) SELECT id,'Meeting scheduled','/?p=meetings',UTC_TIMESTAMP()
 FROM users WHERE org=NEW.org AND enabled=1 AND id<>NEW.host;

