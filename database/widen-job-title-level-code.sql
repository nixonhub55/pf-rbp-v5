-- Match the level-code width accepted by sp_positionMaster.
ALTER TABLE positionMaster
    MODIFY COLUMN levelCode VARCHAR(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    ALGORITHM=INPLACE,
    LOCK=NONE;
