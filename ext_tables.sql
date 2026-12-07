# Define table and fields since it has no TCA
CREATE TABLE tx_recordslisttypes_canvas_layout (
	uid int(11) unsigned NOT NULL auto_increment,
	be_user int(11) unsigned DEFAULT '0' NOT NULL,
	page_uid int(11) unsigned DEFAULT '0' NOT NULL,
	scope varchar(64) DEFAULT '' NOT NULL,
	layout mediumtext,
	tstamp int(11) unsigned DEFAULT '0' NOT NULL,

	PRIMARY KEY (uid),
	UNIQUE KEY user_page_scope (be_user,page_uid,scope)
);
