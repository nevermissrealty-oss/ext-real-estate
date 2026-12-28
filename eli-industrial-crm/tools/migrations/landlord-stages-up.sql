-- Run under a write freeze after review. Retain the journal for rollback.
CREATE TABLE IF NOT EXISTS eli_landlord_stage_journal (
    id VARCHAR(24) PRIMARY KEY,
    old_eli_stage VARCHAR(255) NOT NULL,
    old_stage VARCHAR(255) NULL,
    new_stage VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

START TRANSACTION;
INSERT INTO eli_landlord_stage_journal (id, old_eli_stage, old_stage, new_stage)
SELECT o.id, o.eli_stage, o.stage,
    CASE o.eli_stage
        WHEN 'New leads' THEN 'New lead'
        WHEN 'Unqualified Leads' THEN 'New lead'
        WHEN 'Qualified Leads' THEN 'Qualified'
        WHEN 'Property matching' THEN 'Marketing'
        WHEN 'Properties submitted' THEN 'Marketing'
        WHEN 'Property tour completed' THEN 'Offers'
    END
FROM opportunity o
LEFT JOIN eli_landlord_stage_journal j ON j.id = o.id
WHERE j.id IS NULL AND o.deleted = 0 AND o.eli_pipeline = 'Landlord & Seller Representation'
  AND o.eli_stage IN ('New leads', 'Unqualified Leads', 'Qualified Leads', 'Property matching',
      'Properties submitted', 'Property tour completed');

UPDATE opportunity o JOIN eli_landlord_stage_journal j ON j.id = o.id
SET o.eli_stage = j.new_stage, o.stage = j.new_stage
WHERE o.deleted = 0 AND o.eli_pipeline = 'Landlord & Seller Representation'
  AND o.eli_stage = j.old_eli_stage AND o.stage <=> j.old_stage;
COMMIT;

-- Any remaining rows require individual review. Listing agreement and the two closing stages retain their keys.
SELECT id, eli_stage, stage FROM opportunity
WHERE deleted = 0 AND eli_pipeline = 'Landlord & Seller Representation'
  AND (eli_stage IS NULL OR eli_stage NOT IN ('New lead', 'Qualified', 'Listing pitch',
      'Listing agreement', 'Marketing', 'Offers', 'Negotiation', 'Closed/Won', 'Lost'));
