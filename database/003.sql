CREATE TABLE IF NOT EXISTS attendance (
 meeting BIGINT NOT NULL, member_id BIGINT NOT NULL, response VARCHAR(20) NOT NULL,
 PRIMARY KEY(meeting,member_id), FOREIGN KEY(meeting) REFERENCES meetings(id), FOREIGN KEY(member_id) REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS task_history (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, task BIGINT NOT NULL, author BIGINT NOT NULL,
 old_status VARCHAR(30) NOT NULL, new_status VARCHAR(30) NOT NULL, assignee BIGINT NOT NULL, created DATETIME NOT NULL,
 FOREIGN KEY(task) REFERENCES tasks(id), FOREIGN KEY(author) REFERENCES users(id), FOREIGN KEY(assignee) REFERENCES users(id), INDEX(task,id)
);

