#
# "internal_code" is the ctrl.label field of the fixture table, but it is
# deliberately missing from TCA "columns", so TYPO3 does not create it.
#
CREATE TABLE tx_testfilterfixture_item (
	internal_code varchar(255) DEFAULT '' NOT NULL
);
