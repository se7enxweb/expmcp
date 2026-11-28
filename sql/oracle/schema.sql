-- expmcp: the tables expmcp_token, expmcp_audit, expmcp_session (oracle).
-- Generated from expMcpSchema::definition() by bin/php/schema.php --write-files;
-- ext:expmcp:schema --install creates the same tables in a running installation.

BEGIN
  EXECUTE IMMEDIATE 'CREATE SEQUENCE se_expmcp_token';
EXCEPTION WHEN OTHERS THEN
  IF SQLCODE != -955 THEN RAISE; END IF;
END;
/

CREATE TABLE expmcp_token (
  created INTEGER DEFAULT 0 NOT NULL,
  created_by INTEGER DEFAULT 0 NOT NULL,
  expires INTEGER DEFAULT 0 NOT NULL,
  id INTEGER NOT NULL,
  last_used INTEGER DEFAULT 0 NOT NULL,
  name VARCHAR2(100),
  prefix VARCHAR2(8),
  revoked INTEGER DEFAULT 0 NOT NULL,
  scopes VARCHAR2(255),
  token_hash VARCHAR2(64),
  user_id INTEGER DEFAULT 0 NOT NULL,
  PRIMARY KEY ( id )
);

CREATE OR REPLACE TRIGGER expmcp_token_id_tr
BEFORE INSERT ON expmcp_token FOR EACH ROW WHEN (new.id IS NULL)
BEGIN
  SELECT se_expmcp_token.nextval INTO :new.id FROM dual;
END;
/

CREATE UNIQUE INDEX expmcp_token_prefix ON expmcp_token ( prefix );
CREATE INDEX expmcp_token_user ON expmcp_token ( user_id );
BEGIN
  EXECUTE IMMEDIATE 'CREATE SEQUENCE se_expmcp_audit';
EXCEPTION WHEN OTHERS THEN
  IF SQLCODE != -955 THEN RAISE; END IF;
END;
/

CREATE TABLE expmcp_audit (
  action VARCHAR2(255),
  arguments CLOB,
  correlation VARCHAR2(32),
  created INTEGER DEFAULT 0 NOT NULL,
  id INTEGER NOT NULL,
  outcome CLOB,
  phase VARCHAR2(16),
  siteaccess VARCHAR2(100),
  token_id INTEGER DEFAULT 0 NOT NULL,
  tool VARCHAR2(100),
  transport VARCHAR2(16),
  user_id INTEGER DEFAULT 0 NOT NULL,
  PRIMARY KEY ( id )
);

CREATE OR REPLACE TRIGGER expmcp_audit_id_tr
BEFORE INSERT ON expmcp_audit FOR EACH ROW WHEN (new.id IS NULL)
BEGIN
  SELECT se_expmcp_audit.nextval INTO :new.id FROM dual;
END;
/

CREATE INDEX expmcp_audit_corr ON expmcp_audit ( correlation );
CREATE INDEX expmcp_audit_created ON expmcp_audit ( created );
CREATE INDEX expmcp_audit_phase ON expmcp_audit ( phase, created );
CREATE TABLE expmcp_session (
  created INTEGER DEFAULT 0 NOT NULL,
  data CLOB,
  expires INTEGER DEFAULT 0 NOT NULL,
  id VARCHAR2(36),
  token_id INTEGER DEFAULT 0 NOT NULL,
  updated INTEGER DEFAULT 0 NOT NULL,
  PRIMARY KEY ( id )
);

CREATE INDEX expmcp_session_expires ON expmcp_session ( expires );
CREATE INDEX expmcp_session_token ON expmcp_session ( token_id );
