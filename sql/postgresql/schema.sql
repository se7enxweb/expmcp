-- expmcp: the tables expmcp_token, expmcp_audit, expmcp_session (postgresql).
-- Generated from expMcpSchema::definition() by bin/php/schema.php --write-files;
-- ext:expmcp:schema --install creates the same tables in a running installation.

CREATE SEQUENCE IF NOT EXISTS expmcp_token_id_seq
  START 1
  INCREMENT 1
  MAXVALUE 9223372036854775807
  MINVALUE 1
  CACHE 1;
CREATE TABLE IF NOT EXISTS expmcp_token (
  created integer DEFAULT 0 NOT NULL,
  created_by integer DEFAULT 0 NOT NULL,
  expires integer DEFAULT 0 NOT NULL,
  id integer DEFAULT nextval('expmcp_token_id_seq'::text) NOT NULL,
  last_used integer DEFAULT 0 NOT NULL,
  name character varying(100) DEFAULT ''::character varying NOT NULL,
  prefix character varying(8) DEFAULT ''::character varying NOT NULL,
  revoked integer DEFAULT 0 NOT NULL,
  scopes character varying(255) DEFAULT ''::character varying NOT NULL,
  token_hash character varying(64) DEFAULT ''::character varying NOT NULL,
  user_id integer DEFAULT 0 NOT NULL
);

CREATE UNIQUE INDEX expmcp_token_prefix ON expmcp_token USING btree ( prefix );
CREATE INDEX expmcp_token_user ON expmcp_token USING btree ( user_id );
ALTER TABLE ONLY expmcp_token ADD CONSTRAINT expmcp_token_pkey PRIMARY KEY ( id );
CREATE SEQUENCE IF NOT EXISTS expmcp_audit_id_seq
  START 1
  INCREMENT 1
  MAXVALUE 9223372036854775807
  MINVALUE 1
  CACHE 1;
CREATE TABLE IF NOT EXISTS expmcp_audit (
  "action" character varying(255) DEFAULT ''::character varying NOT NULL,
  arguments text NOT NULL,
  correlation character varying(32) DEFAULT ''::character varying NOT NULL,
  created integer DEFAULT 0 NOT NULL,
  id integer DEFAULT nextval('expmcp_audit_id_seq'::text) NOT NULL,
  outcome text NOT NULL,
  phase character varying(16) DEFAULT ''::character varying NOT NULL,
  siteaccess character varying(100) DEFAULT ''::character varying NOT NULL,
  token_id integer DEFAULT 0 NOT NULL,
  tool character varying(100) DEFAULT ''::character varying NOT NULL,
  transport character varying(16) DEFAULT ''::character varying NOT NULL,
  user_id integer DEFAULT 0 NOT NULL
);

CREATE INDEX expmcp_audit_corr ON expmcp_audit USING btree ( correlation );
CREATE INDEX expmcp_audit_created ON expmcp_audit USING btree ( created );
CREATE INDEX expmcp_audit_phase ON expmcp_audit USING btree ( phase, created );
ALTER TABLE ONLY expmcp_audit ADD CONSTRAINT expmcp_audit_pkey PRIMARY KEY ( id );
CREATE TABLE IF NOT EXISTS expmcp_session (
  created integer DEFAULT 0 NOT NULL,
  data text NOT NULL,
  expires integer DEFAULT 0 NOT NULL,
  id character varying(36) DEFAULT ''::character varying NOT NULL,
  token_id integer DEFAULT 0 NOT NULL,
  updated integer DEFAULT 0 NOT NULL
);

CREATE INDEX expmcp_session_expires ON expmcp_session USING btree ( expires );
CREATE INDEX expmcp_session_token ON expmcp_session USING btree ( token_id );
ALTER TABLE ONLY expmcp_session ADD CONSTRAINT expmcp_session_pkey PRIMARY KEY ( id );
