-- Status and assignee of the fixture records. They live in the record state table, the TCA no
-- longer has these fields, so the XML import cannot carry them.
DELETE FROM tx_ximatypo3contentplanner_record_state;
INSERT INTO tx_ximatypo3contentplanner_record_state
    (tablename, record_uid, status, assignee, changed_at, assigned_at, crdate, tstamp)
VALUES
    ('pages', 1, 4, 1, 1736812800, 1736812800, 1736812800, 1736812800),
    ('pages', 2, 2, 100, 1736812800, 1736812800, 1736812800, 1736812800),
    ('pages', 3, 1, 101, 1736812800, 1736812800, 1736812800, 1736812800),
    ('pages', 4, 3, 100, 1736812800, 1736812800, 1736812800, 1736812800),
    ('tt_content', 1, 4, 1, 1736812800, 1736812800, 1736812800, 1736812800),
    ('tt_content', 2, 2, 101, 1736812800, 1736812800, 1736812800, 1736812800),
    ('sys_category', 1, 1, 100, 1736812800, 1736812800, 1736812800, 1736812800),
    ('sys_category', 2, 3, 101, 1736812800, 1736812800, 1736812800, 1736812800);
