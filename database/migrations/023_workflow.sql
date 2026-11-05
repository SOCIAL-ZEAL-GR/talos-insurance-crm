-- Preview 23: additive workflow tables. Existing portfolio tables are unchanged.
CREATE TABLE wf_tickets (
 id CHAR(32) PRIMARY KEY, office_id CHAR(32) NOT NULL, customer_id CHAR(32) NULL,
 policy_id CHAR(32) NULL, number BIGINT AUTO_INCREMENT UNIQUE,
 topic VARCHAR(180) NOT NULL, category VARCHAR(30) NOT NULL, status VARCHAR(30) NOT NULL DEFAULT 'new',
 priority VARCHAR(20) NOT NULL DEFAULT 'normal', assignee_id CHAR(32) NULL,
 contact_name VARCHAR(180) NULL, contact_email VARCHAR(190) NULL, contact_phone VARCHAR(80) NULL,
 due_on DATE NULL, created_by CHAR(32) NULL, legacy_id CHAR(32) NULL UNIQUE,
 version INT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
 INDEX wf_ticket_scope(office_id,customer_id,status), INDEX wf_ticket_assignee(office_id,assignee_id),
 FOREIGN KEY(office_id) REFERENCES offices(id), FOREIGN KEY(customer_id) REFERENCES customers(id),
 FOREIGN KEY(policy_id) REFERENCES policies(id), FOREIGN KEY(assignee_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE wf_import_snapshots (
 id CHAR(32) PRIMARY KEY, office_id CHAR(32) NOT NULL, source_id CHAR(32) NOT NULL,
 before_json LONGTEXT NOT NULL, after_json LONGTEXT NOT NULL, input_json LONGTEXT NOT NULL,
 changes_json LONGTEXT NOT NULL, status VARCHAR(30) NOT NULL, created_at DATETIME NOT NULL,
 INDEX wf_import_scope(office_id,created_at), FOREIGN KEY(id) REFERENCES import_runs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE wf_messages (
 id CHAR(32) PRIMARY KEY, office_id CHAR(32) NOT NULL, ticket_id CHAR(32) NOT NULL,
 author_id CHAR(32) NULL, internal TINYINT NOT NULL DEFAULT 0, body TEXT NOT NULL, created_at DATETIME NOT NULL,
 INDEX wf_message_ticket(office_id,ticket_id,created_at), FOREIGN KEY(ticket_id) REFERENCES wf_tickets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE wf_tasks (
 id CHAR(32) PRIMARY KEY, office_id CHAR(32) NOT NULL, customer_id CHAR(32) NULL,
 policy_id CHAR(32) NULL, ticket_id CHAR(32) NULL, payment_id CHAR(32) NULL,
 title VARCHAR(180) NOT NULL, body TEXT NULL, kind VARCHAR(30) NOT NULL DEFAULT 'general',
 status VARCHAR(30) NOT NULL DEFAULT 'pending', priority VARCHAR(20) NOT NULL DEFAULT 'normal',
 assignee_id CHAR(32) NULL, due_on DATE NOT NULL, remind_on DATE NULL, next_action VARCHAR(500) NULL,
 wait_reason VARCHAR(500) NULL, review_on DATE NULL, outcome TEXT NULL,
 renewal_stage VARCHAR(30) NULL, cycle_expires_on DATE NULL, renewed_policy_id CHAR(32) NULL,
 customer_visible TINYINT NOT NULL DEFAULT 0, source_key VARCHAR(190) NULL,
 parent_id CHAR(32) NULL, next_title VARCHAR(180) NULL, next_due_on DATE NULL,
 version INT NOT NULL DEFAULT 1, created_by CHAR(32) NULL, completed_at DATETIME NULL,
 created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
 UNIQUE KEY wf_task_source(office_id,source_key), INDEX wf_task_scope(office_id,customer_id,status,due_on),
 INDEX wf_task_assignee(office_id,assignee_id,status), FOREIGN KEY(office_id) REFERENCES offices(id),
 FOREIGN KEY(customer_id) REFERENCES customers(id), FOREIGN KEY(policy_id) REFERENCES policies(id),
 FOREIGN KEY(ticket_id) REFERENCES wf_tickets(id), FOREIGN KEY(assignee_id) REFERENCES users(id),
 FOREIGN KEY(payment_id) REFERENCES payments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE wf_documents (
 id CHAR(32) PRIMARY KEY, office_id CHAR(32) NOT NULL, document_id CHAR(32) NOT NULL,
 ticket_id CHAR(32) NULL, task_id CHAR(32) NULL, message_id CHAR(32) NULL,
 created_at DATETIME NOT NULL, INDEX wf_document_ticket(office_id,ticket_id), INDEX wf_document_task(office_id,task_id),
 FOREIGN KEY(document_id) REFERENCES documents(id), FOREIGN KEY(ticket_id) REFERENCES wf_tickets(id),
 FOREIGN KEY(task_id) REFERENCES wf_tasks(id), FOREIGN KEY(message_id) REFERENCES wf_messages(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE wf_events (
 id CHAR(32) PRIMARY KEY, office_id CHAR(32) NOT NULL, entity_type VARCHAR(20) NOT NULL,
 entity_id CHAR(32) NOT NULL, customer_id CHAR(32) NULL, actor_id CHAR(32) NULL,
 description VARCHAR(500) NOT NULL, internal TINYINT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL,
 INDEX wf_event_scope(office_id,customer_id,created_at), INDEX wf_event_entity(office_id,entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE wf_notifications (
 id CHAR(32) PRIMARY KEY, office_id CHAR(32) NOT NULL, user_id CHAR(32) NOT NULL,
 title VARCHAR(180) NOT NULL, target_page VARCHAR(20) NOT NULL, target_id CHAR(32) NOT NULL,
 source_key VARCHAR(190) NOT NULL, read_at DATETIME NULL, created_at DATETIME NOT NULL,
 UNIQUE KEY wf_notice_once(user_id,source_key), INDEX wf_notice_user(office_id,user_id,read_at),
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
