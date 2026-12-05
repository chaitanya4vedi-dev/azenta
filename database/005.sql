CREATE TABLE IF NOT EXISTS devices (
 token_hash CHAR(64) PRIMARY KEY, device_token VARCHAR(2048) NOT NULL, user_id BIGINT NOT NULL,
 delivered BIGINT NOT NULL DEFAULT 0, FOREIGN KEY(user_id) REFERENCES users(id), INDEX(user_id)
);
