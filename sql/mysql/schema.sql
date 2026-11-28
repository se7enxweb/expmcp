-- expmcp: the tables expmcp_token, expmcp_audit, expmcp_session (mysql).
-- Generated from expMcpSchema::definition() by bin/php/schema.php --write-files;
-- ext:expmcp:schema --install creates the same tables in a running installation.

CREATE TABLE expmcp_token (
  created int(11) NOT NULL DEFAULT '0',
  created_by int(11) NOT NULL DEFAULT '0',
  expires int(11) NOT NULL DEFAULT '0',
  id int(11) NOT NULL AUTO_INCREMENT,
  last_used int(11) NOT NULL DEFAULT '0',
  name varchar(100) NOT NULL DEFAULT '',
  prefix varchar(8) NOT NULL DEFAULT '',
  revoked int(11) NOT NULL DEFAULT '0',
  scopes varchar(255) NOT NULL DEFAULT '',
  token_hash varchar(64) NOT NULL DEFAULT '',
  user_id int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY ( id ),
  UNIQUE KEY expmcp_token_prefix ( prefix ),
  KEY expmcp_token_user ( user_id )
) ENGINE=InnoDB;

CREATE TABLE expmcp_audit (
  action varchar(255) NOT NULL DEFAULT '',
  arguments longtext NOT NULL,
  correlation varchar(32) NOT NULL DEFAULT '',
  created int(11) NOT NULL DEFAULT '0',
  id int(11) NOT NULL AUTO_INCREMENT,
  outcome longtext NOT NULL,
  phase varchar(16) NOT NULL DEFAULT '',
  siteaccess varchar(100) NOT NULL DEFAULT '',
  token_id int(11) NOT NULL DEFAULT '0',
  tool varchar(100) NOT NULL DEFAULT '',
  transport varchar(16) NOT NULL DEFAULT '',
  user_id int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY ( id ),
  KEY expmcp_audit_corr ( correlation ),
  KEY expmcp_audit_created ( created ),
  KEY expmcp_audit_phase ( phase, created )
) ENGINE=InnoDB;

CREATE TABLE expmcp_session (
  created int(11) NOT NULL DEFAULT '0',
  data longtext NOT NULL,
  expires int(11) NOT NULL DEFAULT '0',
  id varchar(36) NOT NULL DEFAULT '',
  token_id int(11) NOT NULL DEFAULT '0',
  updated int(11) NOT NULL DEFAULT '0',
  PRIMARY KEY ( id ),
  KEY expmcp_session_expires ( expires ),
  KEY expmcp_session_token ( token_id )
) ENGINE=InnoDB;

