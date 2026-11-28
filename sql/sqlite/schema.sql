-- expmcp: the tables expmcp_token, expmcp_audit, expmcp_session (sqlite).
-- Generated from expMcpSchema::definition() by bin/php/schema.php --write-files;
-- ext:expmcp:schema --install creates the same tables in a running installation.

CREATE TABLE expmcp_token (
  created INTEGER(11) NOT NULL DEFAULT '0',
  created_by INTEGER(11) NOT NULL DEFAULT '0',
  expires INTEGER(11) NOT NULL DEFAULT '0',
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  last_used INTEGER(11) NOT NULL DEFAULT '0',
  name varchar(100) NOT NULL DEFAULT '',
  prefix varchar(8) NOT NULL DEFAULT '',
  revoked INTEGER(11) NOT NULL DEFAULT '0',
  scopes varchar(255) NOT NULL DEFAULT '',
  token_hash varchar(64) NOT NULL DEFAULT '',
  user_id INTEGER(11) NOT NULL DEFAULT '0'
);

CREATE  UNIQUE INDEX expmcp_token_prefix ON expmcp_token  ( prefix );
CREATE  INDEX expmcp_token_user ON expmcp_token  ( user_id );
CREATE TABLE expmcp_audit (
  action varchar(255) NOT NULL DEFAULT '',
  arguments longtext NOT NULL,
  correlation varchar(32) NOT NULL DEFAULT '',
  created INTEGER(11) NOT NULL DEFAULT '0',
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  outcome longtext NOT NULL,
  phase varchar(16) NOT NULL DEFAULT '',
  siteaccess varchar(100) NOT NULL DEFAULT '',
  token_id INTEGER(11) NOT NULL DEFAULT '0',
  tool varchar(100) NOT NULL DEFAULT '',
  transport varchar(16) NOT NULL DEFAULT '',
  user_id INTEGER(11) NOT NULL DEFAULT '0'
);

CREATE  INDEX expmcp_audit_corr ON expmcp_audit  ( correlation );
CREATE  INDEX expmcp_audit_created ON expmcp_audit  ( created );
CREATE  INDEX expmcp_audit_phase ON expmcp_audit  ( phase, created );
CREATE TABLE expmcp_session (
  created INTEGER(11) NOT NULL DEFAULT '0',
  data longtext NOT NULL,
  expires INTEGER(11) NOT NULL DEFAULT '0',
  id varchar(36) NOT NULL DEFAULT '',
  token_id INTEGER(11) NOT NULL DEFAULT '0',
  updated INTEGER(11) NOT NULL DEFAULT '0',
  PRIMARY KEY ( id )
);

CREATE  INDEX expmcp_session_expires ON expmcp_session  ( expires );
CREATE  INDEX expmcp_session_token ON expmcp_session  ( token_id );
